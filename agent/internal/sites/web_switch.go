package sites

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"io/fs"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/changeset"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/modsec"
	"github.com/NimVor/nimvor/agent/internal/realip"
	"github.com/NimVor/nimvor/agent/internal/webserver"
)

// Switching the web server. The websites are served by exactly one web server, so the change is a cut-over: the live Apache
// instance is written and tested while Nginx keeps serving, every website and the panel are requested from Nginx to learn what
// each answers, Nginx is stopped, Apache is started and the same requests are made again. Anything that does not match, or any
// failure after Nginx was stopped, starts Nginx again. Nginx's own configuration is never touched, and an archive of it is made
// first, so going back is only a restart; an interrupted switch (a crash, a reboot) is undone when the agent starts.
//
// The switch only runs when every condition of webserver.SwitchGate is met.

const switchMarkerFile = "webserver-switch.json"

// switchMarker says a switch is under way. It exists from before Nginx is stopped until the new server has been verified.
type switchMarker struct {
	From    string `json:"from"`
	To      string `json:"to"`
	Backup  string `json:"backup"`
	Started string `json:"started"`
}

func markerPath(e *host.Env) string { return filepath.Join(e.Cfg.StateDir, switchMarkerFile) }

func (m *Manager) readMarker() (switchMarker, bool) {
	var mk switchMarker
	b, err := m.Env.Root.ReadFile(markerPath(m.Env))
	if err != nil || json.Unmarshal(b, &mk) != nil || mk.To == "" {
		return mk, false
	}
	return mk, true
}

func (m *Manager) writeMarker(mk switchMarker) error {
	b, _ := json.MarshalIndent(mk, "", "  ")
	set := m.Env.Changes("webserver-switch-marker")
	set.Write(markerPath(m.Env), b, 0o600, agentfs.RootOwner)
	_, err := set.Commit(nil)
	return err
}

func (m *Manager) clearMarker() {
	set := m.Env.Changes("webserver-switch-marker")
	set.Remove(markerPath(m.Env))
	_, _ = set.Commit(nil)
}

// switchTimings are how long the switch waits for a server to take or give up its ports; tests shorten them.
var switchWait = 20 * time.Second
var switchPoll = 500 * time.Millisecond

// nginxArchive makes a gzip tar of Nginx's whole configuration folder (symbolic links as links, other special files skipped).
func (m *Manager) nginxArchive() ([]byte, error) {
	src := filepath.Dir(m.Env.M.NginxAvailable)
	real, err := m.Env.Root.Path(src)
	if err != nil {
		return nil, err
	}
	var buf bytes.Buffer
	gz := gzip.NewWriter(&buf)
	tw := tar.NewWriter(gz)
	err = filepath.WalkDir(real, func(p string, d fs.DirEntry, err error) error {
		if err != nil {
			return nil
		}
		info, err := d.Info()
		if err != nil || (!info.Mode().IsRegular() && info.Mode()&fs.ModeSymlink == 0 && !info.IsDir()) {
			return nil
		}
		rel, _ := filepath.Rel(filepath.Dir(real), p)
		link := ""
		if info.Mode()&fs.ModeSymlink != 0 {
			link, _ = os.Readlink(p)
		}
		hdr, err := tar.FileInfoHeader(info, link)
		if err != nil {
			return nil
		}
		hdr.Name = rel
		if err := tw.WriteHeader(hdr); err != nil {
			return err
		}
		if info.Mode().IsRegular() {
			f, err := os.Open(p)
			if err != nil {
				return nil
			}
			defer f.Close()
			_, err = io.Copy(tw, f)
			return err
		}
		return nil
	})
	if err != nil {
		return nil, err
	}
	if err := tw.Close(); err != nil {
		return nil, err
	}
	if err := gz.Close(); err != nil {
		return nil, err
	}
	return buf.Bytes(), nil
}

// waitOwner waits until the processes of engine own port 80 (and 443 when a website has HTTPS), or - with engine "" - until
// nobody does. It returns false when that did not happen in time.
func (m *Manager) waitOwner(ctx context.Context, engine string, ports []int) bool {
	deadline := time.Now().Add(switchWait)
	for {
		ls, err := webserver.ListenersOn(ctx, m.Env, ports)
		if err == nil {
			ok := true
			if engine == "" {
				ok = len(ls) == 0
			} else {
				for _, p := range ports {
					found := false
					for _, l := range ls {
						found = found || l.Port == p && l.Engine == engine
					}
					ok = ok && found
				}
			}
			if ok {
				return true
			}
		}
		if time.Now().After(deadline) || ctx.Err() != nil {
			return false
		}
		time.Sleep(switchPoll)
	}
}

// probeResults requests every website's home page over HTTP and the panel over HTTPS, on the loopback address of the real ports.
func (m *Manager) probeAll(ctx context.Context, log io.Writer, who string, specs []Spec, panelPort int) (map[string]ProbeResult, ProbeResult) {
	site, tlsProbe := probeSite, probeTLS
	if m.probeSite != nil {
		site = m.probeSite
	}
	if m.probeTLS != nil {
		tlsProbe = m.probeTLS
	}
	res := map[string]ProbeResult{}
	for _, sp := range specs {
		if !sp.Enabled {
			continue
		}
		addr := siteProbeAddr(sp)
		res[sp.Domain] = site(ctx, addr, sp.Domain)
		fmt.Fprintf(log, "  %s answers %s on %s: %s\n", who, sp.Domain, addr, describeProbe(res[sp.Domain]))
	}
	var panel ProbeResult
	if panelPort > 0 {
		panel = tlsProbe(ctx, "127.0.0.1:"+strconv.Itoa(panelPort))
		fmt.Fprintf(log, "  %s answers the panel on port %d: %s\n", who, panelPort, describeProbe(panel))
	}
	return res, panel
}

// siteProbeAddr is where a website is asked: the address it is bound to when that is one of the server's own, else the loopback
// address (a website bound to one address does not answer on another).
func siteProbeAddr(s Spec) string {
	if s.IPv4 != "" && isLocalHost(s.IPv4) {
		return s.IPv4 + ":80"
	}
	return "127.0.0.1:80"
}

func describeProbe(r ProbeResult) string {
	switch {
	case r.Error != "":
		return r.Error
	case r.Location != "":
		return fmt.Sprintf("%d, redirect to %s", r.Status, r.Location)
	}
	return fmt.Sprintf("%d", r.Status)
}

// sameAnswer: both answered, with the same status and the same redirect target.
func sameAnswer(a, b ProbeResult) bool {
	return a.Error == "" && b.Error == "" && a.Status == b.Status && a.Location == b.Location
}

// goBackToNginx stops the live Apache and starts Nginx again, and checks that Nginx owns its ports.
func (m *Manager) goBackToNginx(ctx context.Context, log io.Writer, ports []int) error {
	e := m.Env
	fmt.Fprintln(log, "Going back to Nginx.")
	if e.UnitActive(ctx, webserver.LiveUnit) {
		if err := e.Systemctl(ctx, "stop", webserver.LiveUnit); err != nil {
			fmt.Fprintf(log, "The live Apache did not stop cleanly: %v\n", err)
		}
	}
	if !m.waitOwner(ctx, "", ports) {
		fmt.Fprintln(log, "Something still holds the web ports after Apache was stopped.")
	}
	if err := e.Systemctl(ctx, "start", e.M.NginxUnit); err != nil {
		return fmt.Errorf("Nginx could not be started again: %w", err)
	}
	if !m.waitOwner(ctx, "nginx", ports) {
		return fmt.Errorf("Nginx was started but does not own the web ports; its configuration and the archive of it are under %s", filepath.Join(e.Cfg.StateDir, "webserver-switch"))
	}
	fmt.Fprintln(log, "Nginx is serving again.")
	return nil
}

// webPorts are the ports Nginx owns today: 80, and 443 when a website or the panel uses HTTPS.
func webPorts(specs []Spec) []int {
	ports := []int{80}
	for _, s := range specs {
		if s.Enabled && s.HTTPS {
			return []int{80, 443}
		}
	}
	return ports
}

// writeLive writes the live Apache instance: every enabled website, NimVor's own site with its snippets, webmail, the real visitor
// address, the main configuration (on the real ports) and the service file, and tests it with Apache's own test. It returns the
// port of the panel's HTTPS site (0 when there is none). Nothing is started.
func (m *Manager) writeLive(ctx context.Context, specs []Spec) (int, error) {
	port, lost, err := m.writeLiveCore(ctx, specs, false)
	if err == nil && len(lost) > 0 {
		sort.Strings(lost)
		return 0, actions.Conflict("These settings have no Apache translation yet and would be lost: " + strings.Join(lost, "; ") + ". Nothing was changed.")
	}
	return port, err
}

// liveMu serialises every write of the live instance (the switch and the refresh after a change).
var liveMu sync.Mutex

// writeLiveCore renders the live instance. With allowLost false, settings without an Apache translation make it stop before
// anything is written (the switch's rule); with true they are returned, and everything else is written (the refresh after a
// change made while Apache already is the web server).
func (m *Manager) writeLiveCore(ctx context.Context, specs []Spec, allowLost bool) (int, []string, error) {
	liveMu.Lock()
	defer liveMu.Unlock()
	e := m.Env
	bin := apacheBinary(e)
	if bin == "" {
		return 0, nil, actions.Conflict("Apache is not installed.")
	}
	dir := webserver.LiveDir
	set := e.Changes("apache-live")
	set.Mkdir(dir, 0o755, agentfs.RootOwner)
	set.Mkdir(filepath.Join(dir, "sites"), 0o755, agentfs.RootOwner)
	set.Mkdir(webserver.LiveRunDir, 0o755, agentfs.RootOwner)
	set.Mkdir(webserver.LiveLogDir, 0o755, agentfs.RootOwner)
	keep := map[string]bool{}
	files := map[string]string{}
	ls := &listenSet{addrs: map[string]bool{}}
	mods := map[string]bool{}
	anySSL := false
	var lost []string
	for _, s := range specs {
		if !s.Enabled {
			continue
		}
		if err := s.Normalize(e.Cfg.SitesRoot, e.Cfg.StateDir); err != nil {
			return 0, nil, actions.InvalidParams("website " + s.Domain + ": " + err.Error())
		}
		l := m.layout(s)
		l.ModSecActive = e.Root.Exists(modsec.SitePath(e, s.Domain))
		l.ApacheDir = dir
		pv := RenderApache(s, m.withProtection(l, s.Domain))
		for path, text := range pv.Files {
			files[path] = text
		}
		if pageCacheOn(s) {
			// The cache folder belongs to Apache's account alone, like the Nginx one.
			if web, err := e.WebUser(); err == nil {
				owner := agentfs.Owner{UID: web.UID, GID: web.GID}
				set.Mkdir(ApachePageCacheBase, 0o700, owner)
				set.Mkdir(apachePageCacheDir(s.Domain), 0o700, owner)
			}
		}
		for _, f := range pv.Findings {
			if f.Level == "unsupported" || f.Level == "invalid" {
				lost = append(lost, s.Domain+": "+f.Feature)
			}
		}
		name := "nimvor-" + s.Domain + ".conf"
		keep[name] = true
		set.Write(filepath.Join(dir, "sites", name), []byte(pv.Conf), 0o644, agentfs.RootOwner)
		for _, mod := range pv.Modules {
			mods[mod] = true
		}
		anySSL = anySSL || s.HTTPS
		ls.site(s)
	}
	if len(lost) > 0 && !allowLost {
		return 0, lost, nil
	}
	panelPort := 0
	if conf, err := e.Root.ReadFile(panelSitePath(e)); err == nil {
		ps, perr := webserver.ParsePanelSite(string(conf))
		if perr != nil {
			return 0, nil, actions.Conflict("The panel's own site cannot be translated: " + perr.Error())
		}
		panelPort = ps.Ports[0]
		translated := webserver.SnippetsToTranslate(e, ps)
		set.Mkdir(filepath.Join(dir, "panel.d"), 0o755, agentfs.RootOwner)
		snippets := webserver.PanelSnippets(e)
		for _, name := range []string{"dbtools", "streams"} {
			if text := snippets[name]; text != "" {
				set.Write(filepath.Join(dir, "panel.d", name+".conf"), []byte(text), 0o644, agentfs.RootOwner)
				translated[name] = true
			}
		}
		pconf, pmods, pf := webserver.RenderApachePanelAt(ps, "*", strconv.Itoa(panelPort), translated, filepath.Join(dir, "panel.d"))
		for _, f := range pf {
			if f.Level == "unsupported" || f.Level == "invalid" {
				if !allowLost {
					return 0, nil, actions.Conflict("The panel's own site has a part that cannot be translated: " + f.Feature + ". Nothing was changed.")
				}
				lost = append(lost, "the panel's own site: "+f.Feature)
			}
		}
		set.Write(filepath.Join(dir, "sites", "nimvor-panel.conf"), []byte(pconf), 0o644, agentfs.RootOwner)
		keep["nimvor-panel.conf"] = true
		for _, mod := range pmods {
			mods[mod] = true
		}
		anySSL = true
	}
	for _, x := range webserver.ExtraVhosts(e, "*", "80", "443") {
		name := "nimvor-ext-" + x.Name + ".conf"
		set.Write(filepath.Join(dir, "sites", name), []byte(x.Conf), 0o644, agentfs.RootOwner)
		keep[name] = true
		for _, mod := range x.Modules {
			mods[mod] = true
		}
		anySSL = anySSL || strings.Contains(x.Conf, "SSLEngine on")
		ls.extra(x.Conf)
	}
	if old, err := e.Root.Glob(filepath.Join(dir, "sites", "nimvor-*.conf")); err == nil {
		for _, f := range old {
			if !keep[filepath.Base(f)] {
				set.Remove(f)
			}
		}
	}
	realPath := filepath.Join(dir, "realip.conf")
	if rc, rm := realip.ApacheConf(e); rc != "" {
		set.Write(realPath, []byte(rc), 0o644, agentfs.RootOwner)
		for _, mod := range rm {
			mods[mod] = true
		}
	} else if e.Root.Exists(realPath) {
		set.Remove(realPath)
	}
	m.writeSiteFiles(set, dir, files)
	// ModSecurity's rules are global, as they are in Nginx; only websites that turned it on inspect anything.
	modsecConf := filepath.Join(dir, "modsec.conf")
	if mods["security2"] {
		dataDir := modsecDataPath(dir)
		m.modsecDataDir(set, dataDir)
		set.Write(modsecConf, []byte(modsec.ApacheGlobal(e, dataDir)), 0o644, agentfs.RootOwner)
	} else if e.Root.Exists(modsecConf) {
		set.Remove(modsecConf)
	}
	var modList []string
	for mod := range mods {
		modList = append(modList, mod)
	}
	listens := ls.listens()
	if panelPort != 0 && panelPort != 80 && panelPort != 443 {
		listens = append(listens, strconv.Itoa(panelPort))
	}
	httpd, err := instanceConf(e, ctx, bin, modList, anySSL, dir, webserver.LiveRunDir, webserver.LiveLogDir, listens)
	if err != nil {
		return 0, nil, actions.Conflict(err.Error())
	}
	set.Write(filepath.Join(dir, "httpd.conf"), []byte(httpd), 0o644, agentfs.RootOwner)
	unit := strings.NewReplacer("nimvor-apache/", "nimvor-apache-live/", "/etc/nimvor-apache/", dir+"/", "RuntimeDirectory=nimvor-apache", "RuntimeDirectory=nimvor-apache-live", "LogsDirectory=nimvor-apache", "LogsDirectory=nimvor-apache-live", "NimVor Apache staging instance (loopback only)", "NimVor Apache (the web server)", restartPolicy, "Restart=on-failure\n").Replace(stageUnitText(bin))
	set.Write(filepath.Join(e.M.UnitDir, webserver.LiveUnit), []byte(unit), 0o644, agentfs.RootOwner)
	if _, err := set.Commit(func() error { return e.ApacheTest(ctx, bin, webserver.LiveConf()) }); err != nil {
		return 0, nil, host.FailWithValidation("The Apache configuration was not accepted. Nothing was changed.", err)
	}
	_ = e.DaemonReload(ctx)
	return panelPort, lost, nil
}

// savedSpecs are the websites NimVor has applied, with their last settings.
func (m *Manager) savedSpecs() []Spec {
	var out []Spec
	files, _ := m.Env.Root.Glob(filepath.Join(m.Env.Cfg.StateDir, specDir, "*.json"))
	sort.Strings(files)
	for _, f := range files {
		d := strings.TrimSuffix(filepath.Base(f), ".json")
		if s, ok := m.loadSpec(d); ok {
			out = append(out, s)
		}
	}
	return out
}

// refreshLive brings the live Apache instance in line after something that writes Nginx files changed (a stream, a database tool,
// webmail, the real visitor address, a website's protection): everything is rendered again from the saved websites and the
// services' own state, tested with Apache's own test and reloaded. Settings that have no Apache translation are written down as
// warnings, since they cannot take effect; the rest is applied.
func (m *Manager) refreshLive(ctx context.Context) error {
	e := m.Env
	_, lost, err := m.writeLiveCore(ctx, m.savedSpecs(), true)
	if err != nil {
		return fmt.Errorf("the change could not be applied to Apache, so it was not applied: %w", err)
	}
	sort.Strings(lost)
	if werr := webserver.SaveLiveWarnings(e, lost); werr != nil {
		e.Log.Warn("live apache warnings not saved", "error", werr)
	}
	if err := e.WebReload(ctx); err != nil {
		return fmt.Errorf("Apache did not accept the change: %w", err)
	}
	return nil
}

// syncNginx writes every saved website's Nginx configuration again (through the Nginx engine), so that Nginx, which is not
// serving while Apache is, is in line with what changed in the meantime before it takes over again.
func (m *Manager) syncNginx(ctx context.Context, log io.Writer) error {
	e2 := *m.Env
	e2.Web = nil
	nm := &Manager{Env: &e2}
	for _, s := range m.savedSpecs() {
		if _, err := nm.Apply(ctx, s); err != nil {
			return fmt.Errorf("Nginx's configuration for %s could not be brought up to date: %w", s.Domain, err)
		}
	}
	fmt.Fprintln(log, "Nginx's website configuration is up to date.")
	return nil
}

// runSwitchToApache is the cut-over from Nginx to the live Apache instance (see the comment at the top of the file).
func (m *Manager) runSwitchToApache(ctx context.Context, log io.Writer, specs []Spec) (result error) {
	e := m.Env
	var domains []string
	for _, s := range specs {
		if s.Enabled {
			domains = append(domains, s.Domain)
		}
	}
	sort.Strings(domains)
	ports := webPorts(specs)

	m.step(log, "Check that the web server may be switched")
	if webserver.Active(e).ID() != "nginx" {
		return actions.Conflict("Apache is already the web server.")
	}
	if mk, ok := m.readMarker(); ok {
		return actions.Conflict("A switch started at " + mk.Started + " did not finish; it is being undone.")
	}
	if !e.UnitActive(ctx, e.M.NginxUnit) {
		return actions.Conflict("Nginx is not running, so there is nothing to compare Apache with. Start Nginx first.")
	}
	gate, checks := m.gate()
	if !gate {
		var names []string
		for _, c := range checks {
			if !c.Met {
				names = append(names, c.Name)
			}
		}
		return actions.Conflict("The web server cannot be switched yet: " + strings.Join(names, "; "))
	}

	m.step(log, "Write the live Apache configuration, test it and note what Nginx answers (Nginx keeps serving)")
	panelPort, err := m.writeLive(ctx, specs)
	if err != nil {
		return err
	}

	fmt.Fprintln(log, "Asking Nginx what every website and the panel answer.")
	baseSites, basePanel := m.probeAll(ctx, log, "Nginx", specs, panelPort)

	// Does certificate renewal work today? Only if it does is a failure afterwards the switch's doing.
	renewedBefore := m.renewalWorks(ctx, log)

	m.step(log, "Archive Nginx's configuration")
	archive, err := m.nginxArchive()
	if err != nil {
		return actions.Failed("Nginx's configuration could not be archived, so nothing was changed.", err.Error())
	}
	backup := filepath.Join(e.Cfg.StateDir, "webserver-switch", "nginx-"+e.Now().UTC().Format("20060102T150405Z")+".tar.gz")
	bset := e.Changes("webserver-switch-backup")
	bset.Mkdir(filepath.Dir(backup), 0o700, agentfs.RootOwner)
	bset.Write(backup, archive, 0o600, agentfs.RootOwner)
	if _, err := bset.Commit(nil); err != nil {
		return actions.Failed("The archive of Nginx's configuration could not be saved, so nothing was changed.", err.Error())
	}
	fmt.Fprintf(log, "Archive: %s\n", backup)

	if err := m.writeMarker(switchMarker{From: "nginx", To: "apache", Backup: backup, Started: webserver.Stamp(e)}); err != nil {
		return actions.Failed("The switch could not be recorded, so nothing was changed.", err.Error())
	}
	// From here on, any failure puts Nginx back.
	defer func() {
		if result == nil {
			return
		}
		fmt.Fprintf(log, "The switch failed: %v\n", result)
		if rerr := m.goBackToNginx(context.Background(), log, ports); rerr != nil {
			result = fmt.Errorf("%v; and going back failed: %w", result, rerr)
			return // the marker stays: the agent tries again when it starts
		}
		m.clearMarker()
	}()

	m.step(log, "Stop Nginx and start Apache")
	m.pauseBeforeCutover(ctx, log)
	if err := e.Systemctl(ctx, "stop", e.M.NginxUnit); err != nil {
		return fmt.Errorf("Nginx did not stop: %w", err)
	}
	if !m.waitOwner(ctx, "", ports) {
		return fmt.Errorf("the web ports were not freed")
	}
	if err := e.Systemctl(ctx, "start", webserver.LiveUnit); err != nil {
		return fmt.Errorf("Apache did not start: %w", err)
	}
	if !m.waitOwner(ctx, "apache", ports) {
		return fmt.Errorf("Apache does not own the web ports after starting")
	}

	m.step(log, "Ask Apache the same questions and compare")
	afterSites, afterPanel := m.probeAll(ctx, log, "Apache", specs, panelPort)
	var diff []string
	for _, d := range domains {
		if baseSites[d].Error != "" {
			continue // it did not answer on Nginx either: nothing to compare with
		}
		if !sameAnswer(baseSites[d], afterSites[d]) {
			diff = append(diff, fmt.Sprintf("%s (Nginx %d, Apache %d)", d, baseSites[d].Status, afterSites[d].Status))
		}
	}
	if panelPort > 0 && basePanel.Error == "" && !sameAnswer(basePanel, afterPanel) {
		diff = append(diff, fmt.Sprintf("the panel (Nginx %d, Apache %d)", basePanel.Status, afterPanel.Status))
	}
	if len(diff) > 0 {
		return fmt.Errorf("Apache answers differently from Nginx for: %s", strings.Join(diff, "; "))
	}

	if renewedBefore {
		fmt.Fprintln(log, "Trying a certificate renewal (dry run) through Apache.")
		if err := m.renewDry(ctx); err != nil {
			return fmt.Errorf("a certificate renewal that worked on Nginx fails on Apache: %w", err)
		}
	}

	fmt.Fprintln(log, "Apache serves everything the same way. Making it the web server.")
	if err := webserver.SaveState(e, "apache"); err != nil {
		return fmt.Errorf("the choice could not be saved: %w", err)
	}
	_ = e.Systemctl(ctx, "enable", webserver.LiveUnit)
	// Nginx stays installed with its configuration; it just does not start at boot (two servers must not fight for the ports).
	_ = e.Systemctl(ctx, "disable", e.M.NginxUnit)
	e.Web = webserver.Apache
	m.clearMarker()
	fmt.Fprintf(log, "Done. Nginx and its configuration are untouched; the archive is %s.\n", backup)
	return nil
}

// runSwitchToNginx goes back to Nginx on purpose: the same checks the other way round.
func (m *Manager) runSwitchToNginx(ctx context.Context, log io.Writer, specs []Spec) (result error) {
	e := m.Env
	var domains []string
	for _, s := range specs {
		if s.Enabled {
			domains = append(domains, s.Domain)
		}
	}
	ports := webPorts(specs)
	if webserver.Active(e).ID() != "apache" {
		return actions.Conflict("Nginx is already the web server.")
	}
	m.step(log, "Check Nginx's configuration and bring it up to date with the websites")
	if err := e.NginxTest(ctx); err != nil {
		return host.FailWithValidation("Nginx's configuration is not valid, so it was not started. Fix it first.", err)
	}
	panelPort := 0
	if conf, err := e.Root.ReadFile(panelSitePath(e)); err == nil {
		if ps, perr := webserver.ParsePanelSite(string(conf)); perr == nil {
			panelPort = ps.Ports[0]
		}
	}
	// Websites that were created or changed while Apache served exist only in Apache's files: write them for Nginx first.
	if err := m.syncNginx(ctx, log); err != nil {
		return err
	}
	if err := e.NginxTest(ctx); err != nil {
		return host.FailWithValidation("Nginx's configuration is not valid after bringing it up to date, so it was not started.", err)
	}
	m.step(log, "Note what Apache answers for every website and the panel")
	baseSites, basePanel := m.probeAll(ctx, log, "Apache", specs, panelPort)
	m.step(log, "Stop Apache and start Nginx")
	m.pauseBeforeCutover(ctx, log)
	if err := e.Systemctl(ctx, "stop", webserver.LiveUnit); err != nil {
		return fmt.Errorf("Apache did not stop: %w", err)
	}
	if !m.waitOwner(ctx, "", ports) {
		_ = e.Systemctl(ctx, "start", webserver.LiveUnit)
		return fmt.Errorf("the web ports were not freed")
	}
	defer func() {
		if result == nil {
			return
		}
		fmt.Fprintf(log, "Going back to Apache: %v\n", result)
		_ = e.Systemctl(context.Background(), "stop", e.M.NginxUnit)
		m.waitOwner(context.Background(), "", ports)
		if err := e.Systemctl(context.Background(), "start", webserver.LiveUnit); err != nil {
			result = fmt.Errorf("%v; and Apache could not be started again: %w", result, err)
		}
	}()
	if err := e.Systemctl(ctx, "start", e.M.NginxUnit); err != nil {
		return fmt.Errorf("Nginx did not start: %w", err)
	}
	if !m.waitOwner(ctx, "nginx", ports) {
		return fmt.Errorf("Nginx does not own the web ports after starting")
	}
	m.step(log, "Ask Nginx the same questions and compare")
	afterSites, afterPanel := m.probeAll(ctx, log, "Nginx", specs, panelPort)
	var diff []string
	for _, d := range domains {
		if baseSites[d].Error == "" && !sameAnswer(baseSites[d], afterSites[d]) {
			diff = append(diff, d)
		}
	}
	if panelPort > 0 && basePanel.Error == "" && !sameAnswer(basePanel, afterPanel) {
		diff = append(diff, "the panel")
	}
	if len(diff) > 0 {
		return fmt.Errorf("Nginx answers differently from Apache for: %s", strings.Join(diff, "; "))
	}
	if err := webserver.SaveState(e, "nginx"); err != nil {
		return fmt.Errorf("the choice could not be saved: %w", err)
	}
	_ = e.Systemctl(ctx, "enable", e.M.NginxUnit)
	_ = e.Systemctl(ctx, "disable", webserver.LiveUnit)
	e.Web = nil
	fmt.Fprintln(log, "Nginx is the web server again.")
	return nil
}

// recoverSwitch undoes a switch that was interrupted (the marker is still there): Nginx is started again.
func (m *Manager) recoverSwitch() {
	mk, ok := m.readMarker()
	if !ok {
		return
	}
	e := m.Env
	log := &logWriter{e: e}
	fmt.Fprintf(log, "A switch to %s started at %s did not finish: going back to Nginx.\n", mk.To, mk.Started)
	ctx := context.Background()
	if err := m.goBackToNginx(ctx, log, []int{80}); err != nil {
		e.Log.Error("web server switch recovery failed", "error", err)
		return
	}
	_ = webserver.SaveState(e, "nginx")
	m.clearMarker()
}

type logWriter struct{ e *host.Env }

func (w *logWriter) Write(p []byte) (int, error) {
	w.e.Log.Info("web server switch", "message", strings.TrimSpace(string(p)))
	return len(p), nil
}

func (m *Manager) gate() (bool, []webserver.Check) {
	if m.switchGate != nil {
		return m.switchGate()
	}
	return webserver.SwitchGate(m.Env, apacheBinary(m.Env) != "")
}

func (m *Manager) registerSwitch(r *actions.Registry) {
	e := m.Env
	e.Writer.Policy.Patterns = append(e.Writer.Policy.Patterns,
		"/var/lib/nimvor-apache-live", "/var/lib/nimvor-apache-live/modsec-data", webserver.LiveDir, webserver.LiveDir+"/*", webserver.LiveDir+"/sites", webserver.LiveDir+"/sites/*", webserver.LiveDir+"/countries/*", webserver.LiveDir+"/panel.d", webserver.LiveDir+"/panel.d/*",
		webserver.LiveRunDir, webserver.LiveLogDir, filepath.Join(e.M.UnitDir, webserver.LiveUnit),
		e.Cfg.StateDir+"/webserver-switch", e.Cfg.StateDir+"/webserver-switch/*", markerPath(e))
	r.Register(actions.Action{Name: "webserver.switch", Mutating: true, Description: "Switch the web server (Nginx to Apache, or back) as a job: write and test the new configuration while the old server serves, archive Nginx's configuration, compare every website and the panel before and after, and put Nginx back on any failure. Only runs when every condition of the switch checklist is met.", Handler: func(ctx context.Context, p json.RawMessage) (any, error) {
		var in struct {
			To    string `json:"to"`
			Sites []Spec `json:"sites"`
			// AcceptUnmanaged confirms that websites NimVor did not create stop being served by Apache.
			AcceptUnmanaged bool `json:"accept_unmanaged"`
		}
		if err := host.Decode(p, &in); err != nil {
			return nil, err
		}
		if in.To != "apache" && in.To != "nginx" {
			return nil, actions.InvalidParams("to: apache or nginx")
		}
		if len(in.Sites) > stageMaxSites {
			return nil, actions.InvalidParams("at most 500 websites")
		}
		// NimVor writes Apache's configuration only for the websites it manages. Websites found in Nginx's configuration that it did not
		// create would stop being served, so they are named first and the switch needs the administrator's word.
		if in.To == "apache" && !in.AcceptUnmanaged && webserver.Active(e).ID() == "nginx" {
			if un := webserver.UnmanagedSites(ctx, e); len(un) > 0 {
				return nil, actions.Conflict(unmanagedMessage(un))
			}
		}
		j := e.Jobs.Start("webserver.switch", "server:webserver", func(jctx context.Context, log io.Writer) (any, error) {
			var err error
			if in.To == "apache" {
				m.sw = &stepLog{log: log, total: apacheSteps}
				defer func() { m.sw = nil }()
				// Every step before the cut-over, one by one; the first one that fails stops the switch with Nginx untouched.
				if err = m.preflight(jctx, log); err == nil {
					err = m.prepareApache(jctx, m.sw, in.Sites)
				}
				if err == nil {
					err = m.runSwitchToApache(jctx, log, in.Sites)
				}
			} else {
				m.sw = &stepLog{log: log, total: nginxSteps}
				defer func() { m.sw = nil }()
				err = m.runSwitchToNginx(jctx, log, in.Sites)
			}
			if err != nil {
				fmt.Fprintf(log, "\n✗ Stopped: %v\n", err)
				return nil, err
			}
			return map[string]any{"active": in.To}, nil
		})
		return map[string]any{"job_id": j.ID}, nil
	}})
	host.LiveRefresh = func(ctx context.Context, env *host.Env) error {
		if env != m.Env {
			return (&Manager{Env: env}).refreshLive(ctx)
		}
		return m.refreshLive(ctx)
	}
	go m.recoverSwitch()
}

// renewDry runs certbot's own test renewal; it asks the certificate authority's staging service for every certificate that is due
// for a check, through whichever web server answers on port 80, without changing any certificate.
func (m *Manager) renewDry(ctx context.Context) error {
	if m.renewDryRun != nil {
		return m.renewDryRun(ctx)
	}
	e := m.Env
	out, err := e.Runner.RunWith(ctx, "certbot", execx.Opts{Timeout: 4 * time.Minute}, "renew", "--dry-run", "--non-interactive")
	if err != nil {
		return fmt.Errorf("%s", host.Output(out))
	}
	return nil
}

// renewalWorks says whether a test renewal succeeds on the web server that runs now; with no certbot or no certificates there is
// nothing to try and the answer is no (the switch then does not try it on Apache either).
func (m *Manager) renewalWorks(ctx context.Context, log io.Writer) bool {
	e := m.Env
	if m.renewDryRun == nil && !e.Runner.Available("certbot") {
		return false
	}
	if dirs, _ := e.Root.ReadDir(e.M.LiveDir()); len(dirs) == 0 {
		return false
	}
	fmt.Fprintln(log, "Trying a certificate renewal (dry run) through Nginx first.")
	if err := m.renewDry(ctx); err != nil {
		fmt.Fprintln(log, "It does not work on Nginx either, so it is not held against Apache.")
		return false
	}
	return true
}

// modsecDataPath is the folder ModSecurity keeps its counters in (the traffic limits'). It is under /var/lib, not next to the
// configuration: the Apache units run with ProtectSystem=full, which makes /etc read-only, and counters that cannot be written
// are never kept, so no limit would ever answer.
func modsecDataPath(instance string) string {
	return filepath.Join("/var/lib", filepath.Base(instance), "modsec-data")
}

// modsecDataDir makes that folder, writable by the account Apache's workers run as.
func (m *Manager) modsecDataDir(set *changeset.Set, dir string) {
	owner := agentfs.RootOwner
	if u, err := m.Env.WebUser(); err == nil {
		owner = agentfs.Owner{UID: u.UID, GID: u.GID}
	}
	set.Mkdir(filepath.Dir(dir), 0o755, agentfs.RootOwner)
	set.Mkdir(dir, 0o700, owner)
}

// writeSiteFiles writes the files the websites' virtual hosts read (the networks of country restrictions) into an instance's
// folder and removes the ones no website uses any more.
func (m *Manager) writeSiteFiles(set *changeset.Set, instance string, files map[string]string) {
	e := m.Env
	dir := filepath.Join(instance, "countries")
	if len(files) > 0 {
		set.Mkdir(dir, 0o755, agentfs.RootOwner)
	}
	for path, text := range files {
		set.Write(path, []byte(text), 0o644, agentfs.RootOwner)
	}
	if old, err := e.Root.Glob(filepath.Join(dir, "*.txt")); err == nil {
		for _, f := range old {
			if _, keep := files[f]; !keep {
				set.Remove(f)
			}
		}
	}
}

// listenSet collects the addresses and ports Apache listens on, the same ones Nginx listens on for the same websites: a website
// bound to an address is served there only, and port 443 is opened only when a website uses HTTPS (the panel's own port is
// separate). Taking "every address" for everything would expose ports and addresses the website never had on Nginx.
type listenSet struct {
	wild80, wild443 bool
	addrs           map[string]bool
}

func (l *listenSet) site(s Spec) {
	add := func(port string) {
		wild := &l.wild80
		if port == "443" {
			wild = &l.wild443
		}
		if s.IPv4 == "" {
			*wild = true
			return
		}
		l.addrs[s.IPv4+":"+port] = true
		if s.IPv6 != "" {
			l.addrs["["+s.IPv6+"]:"+port] = true
		}
	}
	add("80")
	if s.HTTPS {
		add("443")
	}
}

// extra notes a service's own virtual hosts (webmail, the mail names): they listen on every address, on 80 and, with a
// certificate, on 443.
func (l *listenSet) extra(conf string) {
	l.wild80 = true
	if strings.Contains(conf, ":443>") {
		l.wild443 = true
	}
}

// listens are the Listen arguments: a port is listed once for every address when any website needs all of them, otherwise
// one line per address.
func (l *listenSet) listens() []string {
	var out []string
	if l.wild80 {
		out = append(out, "80")
	}
	if l.wild443 {
		out = append(out, "443")
	}
	var specific []string
	for a := range l.addrs {
		port := a[strings.LastIndex(a, ":")+1:]
		if port == "80" && l.wild80 || port == "443" && l.wild443 {
			continue // already covered by "every address"
		}
		specific = append(specific, a)
	}
	sort.Strings(specific)
	out = append(out, specific...)
	if len(out) == 0 {
		out = []string{"80"}
	}
	return out
}

// unmanagedMessage names the websites a switch to Apache would leave unserved.
func unmanagedMessage(un []webserver.UnmanagedSite) string {
	names := make([]string, 0, len(un))
	for _, u := range un {
		names = append(names, u.Domain)
	}
	shown := names
	more := ""
	if len(shown) > 8 {
		shown, more = shown[:8], fmt.Sprintf(" and %d more", len(names)-8)
	}
	return fmt.Sprintf("%d website(s) in Nginx's configuration were not created by NimVor and would stop being served, because NimVor writes Apache's configuration only for the websites it manages: %s%s. Import them on the Websites page first, or confirm that they may stop being served.", len(un), strings.Join(shown, ", "), more)
}
