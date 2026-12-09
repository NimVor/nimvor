package sites

import (
	"context"
	"crypto/tls"
	"encoding/json"
	"fmt"
	"github.com/NimVor/nimvor/agent/internal/tlsprofile"
	"io"
	"net"
	"net/http"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/modsec"
	"github.com/NimVor/nimvor/agent/internal/pkgs"
	"github.com/NimVor/nimvor/agent/internal/realip"
	"github.com/NimVor/nimvor/agent/internal/systemd"
	"github.com/NimVor/nimvor/agent/internal/webprotect"
	"github.com/NimVor/nimvor/agent/internal/webserver"
)

// The Apache staging instance is a private Apache of NimVor's own: its own configuration (/etc/nimvor-apache), its own
// service (nimvor-apache-stage.service), listening on the loopback address only, on ports 8088 and 8445 (8444 for the panel's own site). It exists so the
// translated virtual hosts can be validated and requested for real while Nginx keeps serving every website on 80 and 443.
// It never owns those ports, never replaces the distribution's Apache service and is never reachable from outside.
const (
	StageDir      = "/etc/nimvor-apache"
	StageUnit     = "nimvor-apache-stage.service"
	StageAddr     = "127.0.0.1"
	StageHTTP     = "8088"
	StageHTTPS    = "8445" // not 8443: that is where NimVor's own HTTPS site listens after a default --public-https install
	StagePanel    = "8444"
	stageMaxSites = 500
)

func panelSitePath(env *host.Env) string {
	return filepath.Join(env.M.NginxAvailable, "nimvor-panel.conf")
}

func stageUnitPath(env *host.Env) string { return filepath.Join(env.M.UnitDir, StageUnit) }

// apacheBinary is the Apache program of this system ("" when none is installed).
func apacheBinary(env *host.Env) string {
	for _, id := range []string{"apache2", "httpd"} {
		if env.Runner.Available(id) {
			return id
		}
	}
	return ""
}

// apachePackages are the packages that give a working Apache without a service of its own on Debian and Ubuntu
// (apache2-bin: the program and its modules, no unit, no configuration), and the httpd packages on AlmaLinux and Rocky.
func apachePackages(env *host.Env) []string {
	if env.Platform.PackageManager() == "dnf" {
		return []string{"httpd", "mod_ssl", "mod_http2"}
	}
	return []string{"apache2-bin"}
}

func apacheModuleDirs() []string {
	return []string{"/usr/lib/apache2/modules", "/usr/lib64/httpd/modules", "/usr/lib/httpd/modules"}
}

// compiledIn lists the modules built into the Apache program (`apache2 -l`), by name without "mod_" and ".c".
func compiledIn(ctx context.Context, env *host.Env, bin string) map[string]bool {
	out, err := env.Runner.Run(ctx, bin, "-l")
	m := map[string]bool{}
	if err != nil {
		return m
	}
	for _, line := range strings.Split(string(out), "\n") {
		line = strings.TrimSpace(line)
		if strings.HasPrefix(line, "mod_") && strings.HasSuffix(line, ".c") {
			m[strings.TrimSuffix(strings.TrimPrefix(line, "mod_"), ".c")] = true
		}
	}
	return m
}

// baseModules every staged virtual host needs, besides the ones its own translation lists.
var baseModules = []string{"mpm_event", "authz_core", "dir", "mime", "log_config", "unixd", "alias", "headers", "rewrite", "setenvif", "autoindex"}

// stageConf renders httpd.conf of the staging instance. modules are the module names to load (without "mod_"); a module
// that is built in is skipped, one that is neither built in nor on disk is an error naming it.
func stageConf(env *host.Env, ctx context.Context, bin string, modules []string, anySSL, panel bool) (string, error) {
	listens := []string{StageAddr + ":" + StageHTTP}
	if anySSL {
		listens = append(listens, StageAddr+":"+StageHTTPS)
	}
	if panel {
		listens = append(listens, StageAddr+":"+StagePanel)
	}
	return instanceConf(env, ctx, bin, modules, anySSL || panel, "/etc/nimvor-apache", "/run/nimvor-apache", "/var/log/nimvor-apache", listens)
}

// instanceConf renders the main configuration of one of NimVor's own Apache instances (the staging one on the loopback address,
// the live one on the real ports): the same modules, limits and refusals, only the folders and the Listen lines differ.
func instanceConf(env *host.Env, ctx context.Context, bin string, modules []string, ssl bool, root, runDir, logDir string, listens []string) (string, error) {
	anySSL := ssl
	panel := false
	_ = panel
	built := compiledIn(ctx, env, bin)
	dir := ""
	for _, d := range apacheModuleDirs() {
		if env.Root.IsDir(d) {
			dir = d
			break
		}
	}
	want := map[string]bool{}
	for _, m := range baseModules {
		want[m] = true
	}
	for _, m := range modules {
		want[m] = true
	}
	if anySSL {
		want["ssl"], want["http2"] = true, true
	}
	var names []string
	for m := range want {
		names = append(names, m)
	}
	sort.Strings(names)
	var b strings.Builder
	fmt.Fprintf(&b, "# %s\n# A private Apache for checking the translated websites: loopback only, never on ports 80 or 443.\n", header)
	fmt.Fprintf(&b, "ServerRoot \"%s\"\nServerName localhost\nServerTokens Prod\nServerSignature Off\n", root)
	fmt.Fprintf(&b, "PidFile %s/apache.pid\nDefaultRuntimeDir %s\nMutex file:%s default\n", runDir, runDir, runDir)
	if want["cache"] {
		// mod_cache's lock folder defaults to /tmp/mod_cache-lock, shared with every other Apache and owned by whoever made it first:
		// when that is not this instance's account the page cache silently stores nothing. Keep it in the instance's own run folder.
		fmt.Fprintf(&b, "CacheLockPath %s/cache-lock\n", runDir)
	}
	fmt.Fprintf(&b, "User %s\nGroup %s\n", env.M.WebUser, env.M.WebUser)
	fmt.Fprintf(&b, "ErrorLog %s/error.log\nLogLevel warn\n", logDir)
	b.WriteString("LogFormat \"%h %l %u %t \\\"%r\\\" %>s %b\" combined\nLogFormat \"%{%s}t.%{msec_frac}t %>s %{ms}Tms\" nimvor_rt\nTypesConfig /etc/mime.types\n")
	for _, l := range listens {
		fmt.Fprintf(&b, "Listen %s\n", l)
	}
	for _, m := range names {
		if built[m] {
			continue
		}
		if dir == "" || !env.Root.Exists(filepath.Join(dir, "mod_"+m+".so")) {
			return "", fmt.Errorf("the Apache module %q is not installed", m)
		}
		fmt.Fprintf(&b, "LoadModule %s_module %s/mod_%s.so\n", m, dir, m)
	}
	b.WriteString("StartServers 1\nServerLimit 2\nThreadsPerChild 5\nMinSpareThreads 5\nMaxSpareThreads 10\nThreadLimit 10\nMaxRequestWorkers 10\n")
	b.WriteString("<Directory />\n    AllowOverride None\n    Require all denied\n</Directory>\n")
	if anySSL {
		b.WriteString("SSLSessionCache none\n")
		b.WriteString(apacheTLSLines(tlsprofile.Load(env)))
	}
	fmt.Fprintf(&b, "IncludeOptional %s/realip.conf\nIncludeOptional %s/modsec.conf\nIncludeOptional %s/sites/*.conf\n", root, root, root)
	return b.String(), nil
}

// apacheTLSLines is the server-wide TLS profile (SSL/TLS → TLS configuration) as Apache server-level directives, so the panel, the
// websites, webmail and the mail host names on Apache follow it as they follow the Nginx snippet: the protocols, the TLS 1.2 ciphers
// of the chosen list (Apache's own default list when "default"), the client's cipher order, and whether session tickets are kept.
func apacheTLSLines(p tlsprofile.Profile) string {
	var b strings.Builder
	if p.Protocols == "tls13" {
		b.WriteString("SSLProtocol -all +TLSv1.3\n")
	} else {
		b.WriteString("SSLProtocol -all +TLSv1.2 +TLSv1.3\n")
	}
	if p.Ciphers == "intermediate" && p.Protocols != "tls13" {
		b.WriteString("SSLCipherSuite " + tlsprofile.IntermediateCiphers + "\n")
	}
	b.WriteString("SSLHonorCipherOrder off\n")
	if !p.SessionTickets {
		b.WriteString("SSLSessionTickets off\n")
	}
	return b.String()
}

// restartPolicy is the line that decides what happens when Apache exits: the staging copy stays down (a start that fails must say so, not
// loop), and the live unit replaces it with Restart=on-failure.
const restartPolicy = "Restart=no\n"

func stageUnitText(bin string) string {
	return "# " + header + "\n[Unit]\nDescription=NimVor Apache staging instance (loopback only)\nAfter=network.target\n\n[Service]\nType=simple\n" +
		"ExecStart=/usr/sbin/" + bin + " -f /etc/nimvor-apache/httpd.conf -DFOREGROUND\n" +
		// A reload with a configuration that does not pass the test would make Apache exit: it is refused instead.
		"ExecReload=/usr/sbin/" + bin + " -f /etc/nimvor-apache/httpd.conf -t\nExecReload=/bin/kill -USR1 $MAINPID\n" +
		"RuntimeDirectory=nimvor-apache\nLogsDirectory=nimvor-apache\n" + restartPolicy + "NoNewPrivileges=true\nProtectSystem=full\nPrivateTmp=true\n\n[Install]\nWantedBy=multi-user.target\n"
}

// StageStatus describes the staging instance.
func (m *Manager) stageStatus(ctx context.Context) map[string]any {
	e := m.Env
	bin := apacheBinary(e)
	out := map[string]any{"apache_installed": bin != "", "packages": apachePackages(e), "staged": e.Root.Exists(filepath.Join(StageDir, "httpd.conf")), "running": false, "panel_staged": false, "panel_port": StagePanel, "http_port": StageHTTP, "https_port": StageHTTPS, "address": StageAddr, "sites": []string{}}
	if sts, err := (systemd.Client{Runner: e.Runner}).Status(ctx, []string{StageUnit}); err == nil && len(sts) > 0 && sts[0].LoadState == "loaded" {
		out["running"] = sts[0].Running
	}
	if files, err := e.Root.Glob(filepath.Join(StageDir, "sites", "nimvor-*.conf")); err == nil {
		var names []string
		for _, f := range files {
			n := strings.TrimSuffix(strings.TrimPrefix(filepath.Base(f), "nimvor-"), ".conf")
			if n == "panel" {
				out["panel_staged"] = true
				continue
			}
			if strings.HasPrefix(n, "ext-") {
				continue
			}
			names = append(names, n)
		}
		sort.Strings(names)
		if names != nil {
			out["sites"] = names
		}
	}
	return out
}

func (m *Manager) registerApacheStage(r *actions.Registry) {
	e := m.Env
	e.Writer.Policy.Patterns = append(e.Writer.Policy.Patterns, StageDir, StageDir+"/*", StageDir+"/countries/*", StageDir+"/sites/*", StageDir+"/panel.d", StageDir+"/panel.d/*", StageDir+"/realip.conf", stageUnitPath(e), "/run/nimvor-apache", "/var/log/nimvor-apache", "/var/lib/nimvor-apache", "/var/lib/nimvor-apache/modsec-data")

	r.Register(actions.Action{Name: "webserver.stage_status", Description: "The Apache staging instance: whether Apache is installed, whether the websites are staged and the instance runs (loopback only).", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		return m.stageStatus(ctx), nil
	}})

	r.Register(actions.Action{Name: "webserver.apache_install", Mutating: true, Description: "Install the Apache program and modules without starting any Apache service (a job). Apache never takes port 80 or 443 from this.", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		if apacheBinary(e) != "" {
			return map[string]any{"installed": true, "already": true}, nil
		}
		if !pkgs.Available(e) {
			return nil, actions.Failed("The package manager is not available on this system.", "")
		}
		j := e.Jobs.Start("webserver.apache_install", "server:packages", func(ctx context.Context, log io.Writer) (any, error) {
			return m.installApache(ctx, log)
		})
		return map[string]any{"job_id": j.ID}, nil
	}})

	r.Register(actions.Action{Name: "webserver.stage_apply", Mutating: true, Description: "Write the translated virtual hosts of the given websites into the Apache staging instance (loopback only), validated with the Apache config test and rolled back if refused.", Handler: func(ctx context.Context, p json.RawMessage) (any, error) {
		var in struct {
			Sites []Spec `json:"sites"`
		}
		if err := host.Decode(p, &in); err != nil {
			return nil, err
		}
		return m.stageApply(ctx, in.Sites)
	}})

	r.Register(actions.Action{Name: "webserver.stage_control", Mutating: true, Description: "Start, stop or restart the Apache staging instance (loopback only; ports 80 and 443 are never used).", Handler: func(ctx context.Context, p json.RawMessage) (any, error) {
		var in struct {
			Op string `json:"op"`
		}
		if err := host.Decode(p, &in); err != nil {
			return nil, err
		}
		switch in.Op {
		case "start", "stop", "restart":
		default:
			return nil, actions.InvalidParams("op must be start, stop or restart")
		}
		res, err := m.stageControl(ctx, in.Op)
		if err == nil && in.Op != "stop" {
			err = m.confirmStageRunning(ctx)
			if err == nil {
				res = m.stageStatus(ctx)
			}
		}
		return res, err
	}})

	r.Register(actions.Action{Name: "webserver.stage_remove", Mutating: true, Description: "Stop the Apache staging instance and remove its configuration and service file.", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		defer e.LockWebConfig()()
		if e.UnitActive(ctx, StageUnit) {
			_ = e.Systemctl(ctx, "stop", StageUnit)
		}
		set := e.Changes("apache-stage-remove")
		if files, err := e.Root.Glob(filepath.Join(StageDir, "sites", "nimvor-*.conf")); err == nil {
			for _, f := range files {
				set.Remove(f)
			}
		}
		set.Remove(filepath.Join(StageDir, "httpd.conf"))
		if e.Root.Exists(filepath.Join(StageDir, "realip.conf")) {
			set.Remove(filepath.Join(StageDir, "realip.conf"))
		}
		set.Remove(stageUnitPath(e))
		if _, err := set.Apply(); err != nil {
			return nil, actions.Failed("The staging configuration could not be removed.", err.Error())
		}
		_ = e.DaemonReload(ctx)
		return m.stageStatus(ctx), nil
	}})

	r.Register(actions.Action{Name: "webserver.stage_probe", Mutating: true, Description: "Request each staged website from the Apache staging instance and from Nginx (both on the loopback address) and compare the answers. It changes no website or server setting; it only saves the result for the switch checklist.", Handler: func(ctx context.Context, p json.RawMessage) (any, error) {
		var in struct {
			Domains []string `json:"domains"`
			Panel   bool     `json:"panel"`
		}
		if err := host.Decode(p, &in); err != nil {
			return nil, err
		}
		return m.stageProbe(ctx, in.Domains, in.Panel)
	}})
}

// ProbeResult is the answer of one web server to a request for a website's home page.
type ProbeResult struct {
	Status   int    `json:"status"`
	Location string `json:"location,omitempty"`
	Error    string `json:"error,omitempty"`
}

// probeSite requests "/" of domain from addr (the loopback address or one of the server's own) with the website's Host header, without following redirects.
func probeSite(ctx context.Context, addr, domain string) ProbeResult {
	host, _, _ := net.SplitHostPort(addr)
	if !isLocalHost(host) {
		return ProbeResult{Error: "refused: not an address of this server"}
	}
	ctx, cancel := context.WithTimeout(ctx, 6*time.Second)
	defer cancel()
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, "http://"+addr+"/", nil)
	if err != nil {
		return ProbeResult{Error: err.Error()}
	}
	req.Host = domain
	req.Header.Set("User-Agent", "NimVor-probe")
	client := &http.Client{CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }, Timeout: 6 * time.Second}
	resp, err := client.Do(req)
	if err != nil {
		return ProbeResult{Error: "no answer"}
	}
	defer resp.Body.Close()
	return ProbeResult{Status: resp.StatusCode, Location: resp.Header.Get("Location")}
}

// probeTLS requests "/" over HTTPS from a loopback address, without verifying the certificate (the panel's own is usually
// self-signed, and the address is the loopback one) and without following redirects.
func probeTLS(ctx context.Context, addr string) ProbeResult {
	host, _, _ := net.SplitHostPort(addr)
	if ip := net.ParseIP(host); ip == nil || !ip.IsLoopback() {
		return ProbeResult{Error: "refused: not a loopback address"}
	}
	ctx, cancel := context.WithTimeout(ctx, 6*time.Second)
	defer cancel()
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, "https://"+addr+"/", nil)
	if err != nil {
		return ProbeResult{Error: err.Error()}
	}
	req.Header.Set("User-Agent", "NimVor-probe")
	client := &http.Client{
		Timeout:       6 * time.Second,
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
		Transport:     &http.Transport{TLSClientConfig: &tls.Config{InsecureSkipVerify: true}, DisableKeepAlives: true},
	}
	resp, err := client.Do(req)
	if err != nil {
		return ProbeResult{Error: "no answer"}
	}
	defer resp.Body.Close()
	loc := resp.Header.Get("Location")
	// A redirect to the panel's own login is the same on both whatever the port in it.
	if i := strings.Index(loc, "://"); i >= 0 {
		if j := strings.Index(loc[i+3:], "/"); j >= 0 {
			loc = loc[i+3+j:]
		}
	}
	return ProbeResult{Status: resp.StatusCode, Location: loc}
}

// isLocalHost says whether host is the loopback address or an address of one of this server's own interfaces: the probes only ever
// ask the server itself.
func isLocalHost(host string) bool {
	ip := net.ParseIP(host)
	if ip == nil {
		return false
	}
	if ip.IsLoopback() {
		return true
	}
	addrs, err := net.InterfaceAddrs()
	if err != nil {
		return false
	}
	for _, a := range addrs {
		if n, ok := a.(*net.IPNet); ok && n.IP.Equal(ip) {
			return true
		}
	}
	return false
}

// stageApply writes the translated virtual hosts of the given websites (and the panel's own site) into the staging instance.
func (m *Manager) stageApply(ctx context.Context, sites []Spec) (any, error) {
	e := m.Env
	in := struct{ Sites []Spec }{Sites: sites}
	if len(in.Sites) > stageMaxSites {
		return nil, actions.InvalidParams("at most 500 websites can be staged at once")
	}
	bin := apacheBinary(e)
	if bin == "" {
		return nil, actions.Conflict("Apache is not installed. Install it first.")
	}
	defer e.LockWebConfig()()
	// The hook certbot runs after a renewal must know NimVor's Apache before it can be the web server.
	if host.RefreshCertHook != nil {
		_ = host.RefreshCertHook(e)
	}
	set := e.Changes("apache-stage")
	// Folders first: the changes are applied in the order they were added.
	set.Mkdir(StageDir, 0o755, agentfs.RootOwner)
	set.Mkdir(filepath.Join(StageDir, "sites"), 0o755, agentfs.RootOwner)
	// The configuration test needs the runtime and log folders to exist; the service's own RuntimeDirectory and
	// LogsDirectory keep them afterwards.
	set.Mkdir("/run/nimvor-apache", 0o755, agentfs.RootOwner)
	set.Mkdir("/var/log/nimvor-apache", 0o755, agentfs.RootOwner)
	keep := map[string]bool{}
	files := map[string]string{}
	modset := map[string]bool{}
	anySSL := false
	var previews []ApachePreview
	for _, s := range in.Sites {
		if err := s.Normalize(e.Cfg.SitesRoot, e.Cfg.StateDir); err != nil {
			previews = append(previews, ApachePreview{Domain: s.Domain, Modules: []string{}, Findings: []ApacheFinding{{Domain: s.Domain, Feature: "Website", Level: "invalid", Message: "Not staged: " + err.Error()}}})
			continue
		}
		l := m.layout(s)
		l.ModSecActive = e.Root.Exists(modsec.SitePath(e, s.Domain))
		l.ProtectActive = e.Root.Exists(webprotect.SitePath(e, s.Domain))
		l.ApacheAddr, l.ApacheHTTPPort, l.ApacheHTTPSPort = StageAddr, StageHTTP, StageHTTPS
		l.ApacheDir = StageDir
		pv := RenderApache(s, m.withProtection(l, s.Domain))
		previews = append(previews, pv)
		if !s.Enabled {
			continue
		}
		name := "nimvor-" + s.Domain + ".conf"
		keep[name] = true
		set.Write(filepath.Join(StageDir, "sites", name), []byte(pv.Conf), 0o644, agentfs.RootOwner)
		for _, mod := range pv.Modules {
			modset[mod] = true
		}
		for path, text := range pv.Files {
			files[path] = text
		}
		anySSL = anySSL || s.HTTPS
	}
	m.writeSiteFiles(set, StageDir, files)
	// NimVor's own HTTPS site (the panel): translated too, on its own staging port.
	panelStaged := false
	extras := 0
	var panelFindings []webserver.Finding
	if conf, perr := e.Root.ReadFile(panelSitePath(e)); perr == nil {
		ps, err := webserver.ParsePanelSite(string(conf))
		if err != nil {
			panelFindings = append(panelFindings, webserver.Finding{Feature: "Panel site", Level: "invalid", Message: "Not staged: " + err.Error()})
		} else {
			// The panel's snippets (database tools, radio streams) in their Apache form, included by the panel's site.
			translated := webserver.SnippetsToTranslate(e, ps)
			set.Mkdir(filepath.Join(StageDir, "panel.d"), 0o755, agentfs.RootOwner)
			snippets := webserver.PanelSnippets(e)
			for _, name := range []string{"dbtools", "streams"} {
				text := snippets[name]
				path := filepath.Join(StageDir, "panel.d", name+".conf")
				if text != "" {
					set.Write(path, []byte(text), 0o644, agentfs.RootOwner)
					translated[name] = true
				} else if e.Root.Exists(path) {
					set.Remove(path)
				}
			}
			pconf, pmods, pf := webserver.RenderApachePanel(ps, StageAddr, StagePanel, translated)
			panelFindings = pf
			set.Write(filepath.Join(StageDir, "sites", "nimvor-panel.conf"), []byte(pconf), 0o644, agentfs.RootOwner)
			keep["nimvor-panel.conf"] = true
			for _, mod := range pmods {
				modset[mod] = true
			}
			panelStaged = true
		}
	}
	// NimVor's other own virtual hosts (webmail, the mail names), in Apache form.
	var extraFindings []webserver.Finding
	for _, x := range webserver.ExtraVhosts(e, StageAddr, StageHTTP, StageHTTPS) {
		name := "nimvor-ext-" + x.Name + ".conf"
		set.Write(filepath.Join(StageDir, "sites", name), []byte(x.Conf), 0o644, agentfs.RootOwner)
		keep[name] = true
		extras++
		for _, mod := range x.Modules {
			modset[mod] = true
		}
		anySSL = anySSL || strings.Contains(x.Conf, "SSLEngine on")
		extraFindings = append(extraFindings, x.Findings...)
	}
	// Staged files of websites that are gone or disabled are removed.
	if old, err := e.Root.Glob(filepath.Join(StageDir, "sites", "nimvor-*.conf")); err == nil {
		for _, f := range old {
			if !keep[filepath.Base(f)] {
				set.Remove(f)
			}
		}
	}
	// The visitor's address behind Cloudflare is global, as it is in Nginx.
	realConf, realMods := realip.ApacheConf(e)
	realPath := filepath.Join(StageDir, "realip.conf")
	if realConf != "" {
		set.Write(realPath, []byte(realConf), 0o644, agentfs.RootOwner)
		for _, mod := range realMods {
			modset[mod] = true
		}
	} else if e.Root.Exists(realPath) {
		set.Remove(realPath)
	}
	modsecPath := filepath.Join(StageDir, "modsec.conf")
	if modset["security2"] {
		dataDir := modsecDataPath(StageDir)
		m.modsecDataDir(set, dataDir)
		set.Write(modsecPath, []byte(modsec.ApacheGlobal(e, dataDir)), 0o644, agentfs.RootOwner)
	} else if e.Root.Exists(modsecPath) {
		set.Remove(modsecPath)
	}
	var mods []string
	for mod := range modset {
		mods = append(mods, mod)
	}
	conf, err := stageConf(e, ctx, bin, mods, anySSL, panelStaged)
	if err != nil {
		return nil, actions.Conflict(err.Error())
	}
	set.Write(filepath.Join(StageDir, "httpd.conf"), []byte(conf), 0o644, agentfs.RootOwner)
	set.Write(stageUnitPath(e), []byte(stageUnitText(bin)), 0o644, agentfs.RootOwner)
	a, err := set.Commit(func() error { return e.ApacheTest(ctx, bin, filepath.Join(StageDir, "httpd.conf")) })
	if err != nil {
		return nil, host.FailWithValidation("The Apache configuration was not accepted and nothing was changed.", err)
	}
	if len(a.Changed) > 0 {
		_ = e.DaemonReload(ctx)
		if e.UnitActive(ctx, StageUnit) {
			if err := e.Systemctl(ctx, "restart", StageUnit); err != nil {
				return nil, actions.Failed("The staging Apache could not be restarted.", err.Error())
			}
		}
	}
	n := len(keep) - extras
	if panelStaged {
		n--
	}
	lost := 0
	for _, pv := range previews {
		for _, f := range pv.Findings {
			if f.Level == "unsupported" || f.Level == "invalid" {
				lost++
			}
		}
	}
	for _, f := range append(append([]webserver.Finding{}, panelFindings...), extraFindings...) {
		if f.Level == "unsupported" || f.Level == "invalid" {
			lost++
		}
	}
	webserver.UpdateEvidence(e, func(ev *webserver.Evidence) {
		ev.StagedAt, ev.Websites, ev.LostSettings, ev.PanelStaged = webserver.Stamp(e), n, lost, panelStaged
		// What was compared belongs to the previous staging.
		ev.ProbedAt, ev.ProbeSites, ev.ProbeSame, ev.PanelSame = "", 0, 0, nil
	})
	return map[string]any{"staged": n, "panel_staged": panelStaged, "panel_findings": panelFindings, "extra_vhosts": extras, "realip": realConf != "", "extra_findings": extraFindings, "previews": previews, "status": m.stageStatus(ctx)}, nil
}

// stageControl starts, stops or restarts the staging instance. A start is only reported when the service is still running a moment later.
func (m *Manager) stageControl(ctx context.Context, op string) (any, error) {
	e := m.Env
	if !e.Root.Exists(filepath.Join(StageDir, "httpd.conf")) {
		return nil, actions.Conflict("Nothing is staged yet. Stage the websites first.")
	}
	if op != "stop" {
		if err := e.ApacheTest(ctx, apacheBinary(e), filepath.Join(StageDir, "httpd.conf")); err != nil {
			return nil, host.FailWithValidation("The staged Apache configuration is not valid; it was not started.", err)
		}
	}
	if err := e.Systemctl(ctx, op, StageUnit); err != nil {
		return nil, actions.Failed("The staging Apache could not be "+op+"ed.", err.Error())
	}
	return m.stageStatus(ctx), nil
}

// stageProbe requests each staged website (and the panel) from the staging Apache and from Nginx and compares the answers.
func (m *Manager) stageProbe(ctx context.Context, domains []string, panel bool) (any, error) {
	e := m.Env
	site, tlsProbe := probeSite, probeTLS
	if m.probeSite != nil {
		site = m.probeSite
	}
	if m.probeTLS != nil {
		tlsProbe = m.probeTLS
	}
	in := struct {
		Domains []string
		Panel   bool
	}{domains, panel}
	if len(in.Domains) == 0 && !in.Panel {
		return nil, actions.InvalidParams("give domains, or ask for the panel")
	}
	if len(in.Domains) > stageMaxSites {
		return nil, actions.InvalidParams("give at most 500 domains")
	}
	if !e.UnitActive(ctx, StageUnit) {
		return nil, actions.Conflict("The Apache staging instance is not running. Start it first.")
	}
	staged := map[string]bool{}
	for _, d := range m.stageStatus(ctx)["sites"].([]string) {
		staged[d] = true
	}
	var rows []map[string]any
	for _, d := range in.Domains {
		if !staged[d] {
			return nil, actions.InvalidParams("domain: " + d + " is not staged")
		}
		ap := site(ctx, StageAddr+":"+StageHTTP, d)
		// Nginx answers a website at the address the website listens on (the loopback one unless it is bound to another).
		addr := "127.0.0.1:80"
		if sp, ok := m.loadSpec(d); ok {
			addr = siteProbeAddr(sp)
		}
		ng := site(ctx, addr, d)
		rows = append(rows, map[string]any{"domain": d, "apache": ap, "nginx": ng, "same": ap.Error == "" && ng.Error == "" && ap.Status == ng.Status})
	}
	same := 0
	for _, row := range rows {
		if row["same"] == true {
			same++
		}
	}
	out := map[string]any{"results": rows}
	if in.Panel {
		conf, rerr := e.Root.ReadFile(panelSitePath(e))
		if rerr != nil {
			return nil, actions.Conflict("The panel's own HTTPS site does not exist on this server.")
		}
		ps, perr := webserver.ParsePanelSite(string(conf))
		if perr != nil {
			return nil, actions.Conflict(perr.Error())
		}
		if !m.stageStatus(ctx)["panel_staged"].(bool) {
			return nil, actions.Conflict("The panel's site is not staged yet. Stage the websites first.")
		}
		ap := tlsProbe(ctx, StageAddr+":"+StagePanel)
		ng := tlsProbe(ctx, StageAddr+":"+strconv.Itoa(ps.Ports[0]))
		ps2 := ap.Error == "" && ng.Error == "" && ap.Status == ng.Status && ap.Location == ng.Location
		out["panel"] = map[string]any{"apache": ap, "nginx": ng, "same": ps2}
		webserver.UpdateEvidence(e, func(ev *webserver.Evidence) { ev.PanelSame = &ps2 })
	}
	if len(rows) > 0 || len(in.Domains) == 0 {
		webserver.UpdateEvidence(e, func(ev *webserver.Evidence) {
			ev.ProbedAt, ev.ProbeSites, ev.ProbeSame = webserver.Stamp(e), len(rows), same
		})
	}
	return out, nil
}
