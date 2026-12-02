package sites

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/modsec"
	"github.com/NimVor/nimvor/agent/internal/testhost"
	"github.com/NimVor/nimvor/agent/internal/webserver"
)

// simSystem is a small model of the two web servers: which units run, which process owns the web ports, and what each server
// answers. It lets the switch be exercised through every path, including the ones that fail.
type simSystem struct {
	running   map[string]bool
	enabled   map[string]bool
	failStart map[string]bool
	answers   map[string]map[string]int // server -> domain -> status
	calls     []string
}

func newSim() *simSystem {
	return &simSystem{
		running:   map[string]bool{"nginx.service": true},
		enabled:   map[string]bool{"nginx.service": true},
		failStart: map[string]bool{},
		answers:   map[string]map[string]int{"nginx": {"new.test": 200}, "apache": {"new.test": 200}},
	}
}

func (s *simSystem) server() string {
	switch {
	case s.running["nginx.service"]:
		return "nginx"
	case s.running["nimvor-apache.service"]:
		return "apache"
	}
	return ""
}

func (s *simSystem) respond(id string, args []string) (string, error, bool) {
	switch id {
	case "systemctl":
		if len(args) >= 3 && args[1] == "--" {
			verb, unit := args[0], args[2]
			s.calls = append(s.calls, verb+" "+unit)
			switch verb {
			case "start":
				if s.failStart[unit] {
					return "Job failed", errors.New("exit 1"), true
				}
				s.running[unit] = true
				return "", nil, true
			case "stop":
				s.running[unit] = false
				return "", nil, true
			case "enable":
				s.enabled[unit] = true
				return "", nil, true
			case "disable":
				s.enabled[unit] = false
				return "", nil, true
			case "is-active":
				if s.running[unit] {
					return "active", nil, true
				}
				return "inactive", errors.New("exit 3"), true
			}
		}
	case "ss":
		var out string
		switch s.server() {
		case "nginx":
			out = "LISTEN 0 511 0.0.0.0:80 0.0.0.0:* users:((\"nginx\",pid=11,fd=6))\n"
		case "apache":
			out = "LISTEN 0 511 *:80 *:* users:((\"apache2\",pid=22,fd=4))\n"
		}
		return out, nil, true
	}
	return "", nil, false
}

func (s *simSystem) probe(_ context.Context, _ string, domain string) ProbeResult {
	srv := s.server()
	if srv == "" {
		return ProbeResult{Error: "no answer"}
	}
	return ProbeResult{Status: s.answers[srv][domain]}
}

func switchHost(t *testing.T) (*testhost.Host, *Manager, *simSystem) {
	t.Helper()
	h, _ := stageHost(t)
	sim := newSim()
	h.Respond = sim.respond
	os.MkdirAll(filepath.Join(h.Base, "etc/nginx/sites-available"), 0o755)
	os.WriteFile(filepath.Join(h.Base, "etc/nginx/nginx.conf"), []byte("# the real nginx.conf\n"), 0o644)
	os.WriteFile(filepath.Join(h.Base, "etc/nginx/sites-available/nimvor-new.test.conf"), []byte("server { listen 80; }\n"), 0o644)
	m := &Manager{Env: h.Env}
	m.switchGate = func() (bool, []webserver.Check) { return true, nil }
	m.probeSite = sim.probe
	m.probeTLS = func(context.Context, string) ProbeResult { return ProbeResult{Status: 302, Location: "/login"} }
	switchWait, switchPoll = 20*time.Millisecond, time.Millisecond
	return h, m, sim
}

func theSite() []Spec { return []Spec{spec()} }

func TestASuccessfulSwitchVerifiesApacheBeforeItBecomesTheWebServerAndKeepsNginxIntact(t *testing.T) {
	h, m, sim := switchHost(t)
	var log bytes.Buffer
	if err := m.runSwitchToApache(context.Background(), &log, theSite()); err != nil {
		t.Fatalf("%v\n%s", err, log.String())
	}
	if sim.server() != "apache" || sim.running["nginx.service"] {
		t.Error("Apache must be running and Nginx stopped")
	}
	if !sim.enabled["nimvor-apache.service"] || sim.enabled["nginx.service"] {
		t.Errorf("Apache starts at boot and Nginx no longer does: %v", sim.enabled)
	}
	if webserver.LoadState(h.Env).Active != "apache" || webserver.Active(h.Env).ID() != "apache" || m.Env.Engine().ID() != "apache" {
		t.Error("Apache must be the saved and the live engine")
	}
	if _, ok := m.readMarker(); ok {
		t.Error("the marker must be cleared once the switch is verified")
	}
	// Nginx's configuration was never touched and an archive of it exists.
	if h.Read("etc/nginx/nginx.conf") != "# the real nginx.conf\n" {
		t.Error("Nginx's configuration must be untouched")
	}
	matches, _ := filepath.Glob(filepath.Join(h.Base, strings.TrimPrefix(h.Env.Cfg.StateDir, "/"), "webserver-switch", "nginx-*.tar.gz"))
	if len(matches) != 1 {
		t.Fatalf("one archive expected: %v", matches)
	}
	if names := tarNames(t, matches[0]); !strings.Contains(names, "nginx/nginx.conf") || !strings.Contains(names, "nginx/sites-available/nimvor-new.test.conf") {
		t.Errorf("the archive must hold Nginx's configuration: %s", names)
	}
	if !strings.Contains(h.Read("etc/nimvor-apache-live/httpd.conf"), "Listen 80") || !strings.Contains(h.Read("etc/nimvor-apache-live/sites/nimvor-new.test.conf"), "ServerName new.test") {
		t.Error("the live instance must be written on the real port")
	}
	// The order that keeps the website reachable as long as possible: Apache is configured and tested first, Nginx stops last.
	order := strings.Join(sim.calls, ",")
	if strings.Index(order, "stop nginx.service") > strings.Index(order, "start nimvor-apache.service") {
		t.Errorf("Nginx stops, then Apache starts: %s", order)
	}
}

func tarNames(t *testing.T, path string) string {
	t.Helper()
	f, err := os.Open(path)
	if err != nil {
		t.Fatal(err)
	}
	defer f.Close()
	gz, err := gzip.NewReader(f)
	if err != nil {
		t.Fatal(err)
	}
	tr := tar.NewReader(gz)
	var names []string
	for {
		hdr, err := tr.Next()
		if err == io.EOF {
			break
		}
		if err != nil {
			t.Fatal(err)
		}
		names = append(names, hdr.Name)
	}
	return strings.Join(names, " ")
}

func TestApacheThatWillNotStartPutsNginxBack(t *testing.T) {
	h, m, sim := switchHost(t)
	sim.failStart["nimvor-apache.service"] = true
	var log bytes.Buffer
	err := m.runSwitchToApache(context.Background(), &log, theSite())
	if err == nil {
		t.Fatal("a failed start must be an error")
	}
	if sim.server() != "nginx" || !sim.running["nginx.service"] {
		t.Errorf("Nginx must be serving again: %v", sim.running)
	}
	if webserver.LoadState(h.Env).Active == "apache" || m.Env.Engine().ID() != "nginx" {
		t.Error("the choice must not have been saved")
	}
	if _, ok := m.readMarker(); ok {
		t.Error("after a clean rollback the marker is gone")
	}
	if !strings.Contains(log.String(), "Going back to Nginx") {
		t.Errorf("the log must say so:\n%s", log.String())
	}
}

func TestADifferentAnswerFromApacheMeansNginxComesBack(t *testing.T) {
	_, m, sim := switchHost(t)
	sim.answers["apache"]["new.test"] = 500
	var log bytes.Buffer
	err := m.runSwitchToApache(context.Background(), &log, theSite())
	if err == nil || !strings.Contains(err.Error(), "new.test (Nginx 200, Apache 500)") {
		t.Fatalf("the difference must be named: %v", err)
	}
	if sim.server() != "nginx" {
		t.Error("Nginx must be serving again")
	}
	if sim.enabled["nimvor-apache.service"] {
		t.Error("Apache must not have been enabled for the next boot")
	}
}

func TestARenewalThatWorkedOnNginxButFailsOnApacheMeansNginxComesBack(t *testing.T) {
	_, m, sim := switchHost(t)
	runs := 0
	m.renewDryRun = func(context.Context) error {
		runs++
		if sim.server() == "apache" {
			return fmt.Errorf("the challenge was not answered")
		}
		return nil
	}
	var log bytes.Buffer
	err := m.runSwitchToApache(context.Background(), &log, theSite())
	if err == nil || !strings.Contains(err.Error(), "renewal that worked on Nginx fails on Apache") {
		t.Fatalf("the failed renewal must undo the switch: %v", err)
	}
	if runs != 2 || sim.server() != "nginx" || sim.enabled["nimvor-apache.service"] {
		t.Errorf("runs=%d server=%s enabled=%v", runs, sim.server(), sim.enabled)
	}
}

func TestARenewalThatAlreadyFailsOnNginxIsNotHeldAgainstApache(t *testing.T) {
	_, m, sim := switchHost(t)
	runs := 0
	m.renewDryRun = func(context.Context) error { runs++; return fmt.Errorf("rate limited") }
	var log bytes.Buffer
	if err := m.runSwitchToApache(context.Background(), &log, theSite()); err != nil {
		t.Fatalf("%v\n%s", err, log.String())
	}
	if runs != 1 || sim.server() != "apache" {
		t.Errorf("runs=%d server=%s", runs, sim.server())
	}
}

func TestAWebsiteThatAlreadyFailsOnNginxDoesNotBlockTheSwitch(t *testing.T) {
	_, m, sim := switchHost(t)
	m.probeSite = func(ctx context.Context, a, d string) ProbeResult {
		if sim.server() == "nginx" {
			return ProbeResult{Error: "no answer"}
		}
		return ProbeResult{Status: 200}
	}
	if err := m.runSwitchToApache(context.Background(), io.Discard, theSite()); err != nil {
		t.Errorf("a website that did not answer on Nginx has nothing to compare: %v", err)
	}
}

func TestIfNginxCannotBeStartedAgainTheMarkerStaysSoTheAgentTriesAgainLater(t *testing.T) {
	_, m, sim := switchHost(t)
	sim.failStart["nimvor-apache.service"] = true
	sim.failStart["nginx.service"] = true
	err := m.runSwitchToApache(context.Background(), io.Discard, theSite())
	if err == nil || !strings.Contains(err.Error(), "going back failed") {
		t.Fatalf("both failures must be said: %v", err)
	}
	if _, ok := m.readMarker(); !ok {
		t.Error("the marker must stay, so the next start of the agent tries again")
	}
	sim.failStart["nginx.service"] = false
	m.recoverSwitch()
	if sim.server() != "nginx" {
		t.Error("recovery starts Nginx")
	}
	if _, ok := m.readMarker(); ok {
		t.Error("recovery clears the marker once Nginx serves")
	}
}

func TestASwitchThatWasInterruptedIsUndoneWhenTheAgentStarts(t *testing.T) {
	_, m, sim := switchHost(t)
	sim.running["nginx.service"] = false
	sim.running["nimvor-apache.service"] = true
	if err := m.writeMarker(switchMarker{From: "nginx", To: "apache", Started: "2026-01-01T00:00:00Z"}); err != nil {
		t.Fatal(err)
	}
	m.recoverSwitch()
	if sim.server() != "nginx" || sim.running["nimvor-apache.service"] {
		t.Errorf("Nginx must be back and Apache stopped: %v", sim.running)
	}
	if _, ok := m.readMarker(); ok {
		t.Error("the marker is cleared")
	}
}

func TestTheSwitchRefusesBeforeTouchingNginxWhenTheChecklistIsNotMet(t *testing.T) {
	h, m, sim := switchHost(t)
	m.switchGate = func() (bool, []webserver.Check) {
		return false, []webserver.Check{{Name: "Certificate renewal works with Apache"}, {Name: "x", Met: true}}
	}
	err := m.runSwitchToApache(context.Background(), io.Discard, theSite())
	if err == nil || !strings.Contains(err.Error(), "Certificate renewal works with Apache") {
		t.Fatalf("the unmet condition must be named: %v", err)
	}
	if strings.Contains(strings.Join(sim.calls, ","), "stop nginx.service") || h.Exists("etc/nimvor-apache-live/httpd.conf") {
		t.Error("nothing may have changed")
	}
	// The same gate guards the action itself.
	if _, err := call(t, m.registryForTest(h), "webserver.switch", map[string]any{"to": "apache", "sites": theSite()}); err == nil {
		t.Error("the action must refuse too")
	}
}

func (m *Manager) registryForTest(h *testhost.Host) *actions.Registry {
	r := actions.NewRegistry(true)
	m.registerSwitch(r)
	return r
}

func TestAWebsiteWhoseSettingsHaveNoApacheTranslationStopsTheSwitchBeforeNginxIsStopped(t *testing.T) {
	_, m, sim := switchHost(t)
	s := spec()
	s.Nginx = &NginxTuning{FastcgiBufferKB: 32}
	err := m.runSwitchToApache(context.Background(), io.Discard, []Spec{s})
	if err == nil || !strings.Contains(err.Error(), "would be lost") || !strings.Contains(err.Error(), "Nginx tuning") {
		t.Fatalf("what would be lost must be named: %v", err)
	}
	if strings.Contains(strings.Join(sim.calls, ","), "stop nginx.service") {
		t.Error("Nginx must never be stopped for a switch that cannot succeed")
	}
}

func TestNginxMustBeRunningToHaveAnythingToCompareWith(t *testing.T) {
	_, m, sim := switchHost(t)
	sim.running["nginx.service"] = false
	if err := m.runSwitchToApache(context.Background(), io.Discard, theSite()); err == nil || !strings.Contains(err.Error(), "Nginx is not running") {
		t.Errorf("%v", err)
	}
}

func TestGoingBackToNginxOnPurposeComparesAndRestoresTheDefault(t *testing.T) {
	h, m, sim := switchHost(t)
	if err := m.runSwitchToApache(context.Background(), io.Discard, theSite()); err != nil {
		t.Fatal(err)
	}
	if err := m.runSwitchToNginx(context.Background(), io.Discard, theSite()); err != nil {
		t.Fatal(err)
	}
	if sim.server() != "nginx" || webserver.LoadState(h.Env).Active != "nginx" || h.Env.Engine().ID() != "nginx" {
		t.Error("Nginx must be the web server again")
	}
	if !sim.enabled["nginx.service"] || sim.enabled["nimvor-apache.service"] {
		t.Errorf("boot settings follow: %v", sim.enabled)
	}
}

func TestGoingBackIsRefusedWhileNginxsConfigurationIsInvalidAndLeavesApacheRunning(t *testing.T) {
	h, m, sim := switchHost(t)
	if err := m.runSwitchToApache(context.Background(), io.Discard, theSite()); err != nil {
		t.Fatal(err)
	}
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "nginx" && len(args) > 0 && args[0] == "-t" {
			return "nginx: [emerg] bad", errors.New("exit 1"), true
		}
		return sim.respond(id, args)
	}
	if err := m.runSwitchToNginx(context.Background(), io.Discard, theSite()); err == nil {
		t.Fatal("an invalid Nginx configuration must stop the way back")
	}
	if sim.server() != "apache" {
		t.Error("Apache must keep serving")
	}
}

// liveHost is a host on which Apache has already become the web server (as after a switch).
func liveHost(t *testing.T) (*testhost.Host, *Manager, *simSystem) {
	t.Helper()
	h, m, sim := switchHost(t)
	if err := m.runSwitchToApache(context.Background(), io.Discard, theSite()); err != nil {
		t.Fatal(err)
	}
	m.saveSpec(spec())
	return h, m, sim
}

func TestAChangeToTheRealVisitorAddressReachesTheLiveApacheAndReloadsIt(t *testing.T) {
	h, m, sim := liveHost(t)
	sim.calls = nil
	hostLiveRefresh(t, m)
	os.WriteFile(filepath.Join(h.Base, "usr/lib/apache2/modules/mod_remoteip.so"), nil, 0o644)
	p := filepath.Join(h.Base, strings.TrimPrefix(h.Env.Cfg.StateDir, "/"), "realip.json")
	os.WriteFile(p, []byte(`{"enabled":true,"ranges":["203.0.113.0/24"]}`), 0o600)
	// What the real-IP writer does last: reload Nginx.
	if err := h.Env.ReloadNginx(context.Background()); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(h.Read("etc/nimvor-apache-live/realip.conf"), "RemoteIPTrustedProxy 203.0.113.0/24") {
		t.Error("the live instance must have the trusted network")
	}
	if !strings.Contains(h.Read("etc/nimvor-apache-live/httpd.conf"), "LoadModule remoteip_module") {
		t.Error("and the module it needs")
	}
	if !strings.Contains(strings.Join(sim.calls, ","), "reload nimvor-apache.service") || !h.Runner.Called("apache2 -t -f /etc/nimvor-apache-live/httpd.conf") {
		t.Errorf("Apache is tested, then reloaded: %v", sim.calls)
	}
}

// hostLiveRefresh points the hook ReloadNginx calls at this manager (Register does it in production).
func hostLiveRefresh(t *testing.T, m *Manager) {
	t.Helper()
	old := host.LiveRefresh
	host.LiveRefresh = func(ctx context.Context, _ *host.Env) error { return m.refreshLive(ctx) }
	t.Cleanup(func() { host.LiveRefresh = old })
}

func TestASettingWithoutAnApacheTranslationChangedLaterIsAWarningNotAnOutage(t *testing.T) {
	h, m, _ := liveHost(t)
	hostLiveRefresh(t, m)
	msp := filepath.Join(h.Base, modsec.SitePath(h.Env, "new.test"))
	os.MkdirAll(filepath.Dir(msp), 0o755)
	os.WriteFile(msp, []byte(modsec.RenderSite(modsec.Site{Mode: modsec.ModeOn})), 0o644)
	if err := h.Env.ReloadNginx(context.Background()); err != nil {
		t.Fatalf("an untranslatable setting must not stop the refresh: %v", err)
	}
	w := webserver.LoadState(h.Env).LiveWarnings
	if len(w) != 1 || !strings.Contains(w[0], "new.test: ModSecurity") {
		t.Errorf("the lost setting must be written down: %v", w)
	}
	if !strings.Contains(h.Read("etc/nimvor-apache-live/sites/nimvor-new.test.conf"), "ServerName new.test") {
		t.Error("the website itself stays served")
	}
	// And the warning goes away once the setting does.
	os.Remove(msp)
	if err := h.Env.ReloadNginx(context.Background()); err != nil {
		t.Fatal(err)
	}
	if w := webserver.LoadState(h.Env).LiveWarnings; len(w) != 0 {
		t.Errorf("%v", w)
	}
}

func TestARefreshThatApacheRefusesIsAnErrorForTheWriterAndLeavesTheLiveFilesAlone(t *testing.T) {
	h, m, _ := liveHost(t)
	hostLiveRefresh(t, m)
	before := h.Read("etc/nimvor-apache-live/httpd.conf")
	// Something that changes the live files, so that Apache's test is asked about them.
	os.WriteFile(filepath.Join(h.Base, "usr/lib/apache2/modules/mod_remoteip.so"), nil, 0o644)
	os.WriteFile(filepath.Join(h.Base, strings.TrimPrefix(h.Env.Cfg.StateDir, "/"), "realip.json"), []byte(`{"enabled":true,"ranges":["203.0.113.0/24"]}`), 0o600)
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "apache2" && len(args) > 0 && args[0] == "-t" {
			return "AH00526: Syntax error", errors.New("exit 1"), true
		}
		return "", nil, false
	}
	if err := h.Env.ReloadNginx(context.Background()); err == nil || !strings.Contains(err.Error(), "could not be applied to Apache") {
		t.Fatalf("the writer must hear it: %v", err)
	}
	if h.Read("etc/nimvor-apache-live/httpd.conf") != before || h.Exists("etc/nimvor-apache-live/realip.conf") {
		t.Error("a refused configuration must be rolled back")
	}
}

func TestWebsitesMadeWhileApacheServedAreWrittenForNginxBeforeItTakesOverAgain(t *testing.T) {
	h, m, sim := liveHost(t)
	// A website saved while Apache was the web server: no Nginx file exists for it.
	other := spec()
	other.Domain, other.Aliases, other.User = "later.test", nil, "later"
	if _, err := m.Apply(context.Background(), other); err != nil {
		t.Fatal(err)
	}
	if h.Exists("etc/nginx/sites-available/nimvor-later.test.conf") {
		t.Fatal("while Apache is active no Nginx file is written for a website")
	}
	if !h.Exists("etc/nimvor-apache-live/sites/nimvor-later.test.conf") {
		t.Fatal("it is in the live instance")
	}
	sim.answers["nginx"]["later.test"], sim.answers["apache"]["later.test"] = 200, 200
	if err := m.runSwitchToNginx(context.Background(), io.Discard, []Spec{spec(), other}); err != nil {
		t.Fatal(err)
	}
	if !h.Exists("etc/nginx/sites-available/nimvor-later.test.conf") || !h.Exists("etc/nginx/sites-enabled/nimvor-later.test.conf") {
		t.Error("going back must first write Nginx's configuration for every saved website")
	}
}

func TestAWebsiteBoundToOneAddressIsAskedAtThatAddressAndTheJobLogSaysWhatEachServerAnswered(t *testing.T) {
	_, m, _ := switchHost(t)
	var asked []string
	m.probeSite = func(_ context.Context, addr, domain string) ProbeResult {
		asked = append(asked, domain+"@"+addr)
		return ProbeResult{Status: 200}
	}
	bound, plain := spec(), spec()
	bound.Domain, bound.IPv4 = "bound.test", "127.0.0.2" // an address of this server
	plain.Domain = "plain.test"
	foreign := spec()
	foreign.Domain, foreign.IPv4 = "foreign.test", "203.0.113.77" // not an address of this server: never probed there
	var log bytes.Buffer
	m.probeAll(context.Background(), &log, "Nginx", []Spec{bound, plain, foreign}, 0)
	want := "bound.test@127.0.0.2:80,plain.test@127.0.0.1:80,foreign.test@127.0.0.1:80"
	if strings.Join(asked, ",") != want {
		t.Errorf("asked %v, want %s", asked, want)
	}
	if !strings.Contains(log.String(), "Nginx answers bound.test on 127.0.0.2:80: 200") {
		t.Errorf("the log must say what was asked and answered:\n%s", log.String())
	}
	if r := probeSite(context.Background(), "203.0.113.77:80", "x"); r.Error == "" {
		t.Error("the probe must refuse an address that is not this server's")
	}
}

func TestApacheListensWhereNginxDidAndOpens443OnlyForHTTPS(t *testing.T) {
	plain, bound, secure, boundSecure := spec(), spec(), spec(), spec()
	bound.IPv4 = "192.0.2.2"
	secure.HTTPS = true
	boundSecure.IPv4, boundSecure.HTTPS = "192.0.2.3", true
	for _, c := range []struct {
		name  string
		specs []Spec
		extra string
		want  string
	}{
		{"no website uses HTTPS: port 443 stays closed", []Spec{plain}, "", "80"},
		{"a website bound to an address is served there only", []Spec{bound}, "", "192.0.2.2:80"},
		{"HTTPS opens 443", []Spec{secure}, "", "80 443"},
		{"bound and secure", []Spec{boundSecure}, "", "192.0.2.3:443 192.0.2.3:80"},
		{"every address covers the specific ones", []Spec{plain, bound}, "", "80"},
		{"a service's own hosts listen everywhere, 443 with a certificate", []Spec{bound}, "<VirtualHost *:80>\n</VirtualHost>\n<VirtualHost *:443>\n</VirtualHost>", "80 443"},
	} {
		ls := &listenSet{addrs: map[string]bool{}}
		for _, s := range c.specs {
			ls.site(s)
		}
		if c.extra != "" {
			ls.extra(c.extra)
		}
		got := strings.Join(ls.listens(), " ")
		// the order of specific addresses is only stable, so compare as sets
		if !sameSet(got, c.want) {
			t.Errorf("%s: got %q want %q", c.name, got, c.want)
		}
	}
}

func sameSet(a, b string) bool {
	x, y := strings.Fields(a), strings.Fields(b)
	if len(x) != len(y) {
		return false
	}
	m := map[string]bool{}
	for _, s := range x {
		m[s] = true
	}
	for _, s := range y {
		if !m[s] {
			return false
		}
	}
	return true
}

func TestAWebsiteThatGainsHTTPSWhileApacheServesIsListenedForOn443(t *testing.T) {
	h, m, _ := liveHost(t)
	hostLiveRefresh(t, m)
	if strings.Contains(h.Read("etc/nimvor-apache-live/httpd.conf"), "Listen 443") {
		t.Fatal("no website uses HTTPS yet: port 443 must be closed")
	}
	s := spec()
	s.HTTPS = true
	s.CertFile, s.KeyFile = "/etc/letsencrypt/live/new.test/fullchain.pem", "/etc/letsencrypt/live/new.test/privkey.pem"
	for _, f := range []string{s.CertFile, s.KeyFile} {
		os.MkdirAll(filepath.Join(h.Base, filepath.Dir(f)), 0o755)
		os.WriteFile(filepath.Join(h.Base, f), []byte("x"), 0o644)
	}
	m.saveSpec(s) // what applying a website records
	if err := m.reload(context.Background(), newFPMTargets()); err != nil {
		t.Fatal(err)
	}
	conf := h.Read("etc/nimvor-apache-live/httpd.conf")
	if !strings.Contains(conf, "Listen 443") && !strings.Contains(conf, ":443") {
		t.Errorf("the site now has an HTTPS virtual host, so Apache must listen for it:\n%s", conf)
	}
	if !strings.Contains(h.Read("etc/nimvor-apache-live/sites/nimvor-new.test.conf"), ":443>") {
		t.Error("the website's HTTPS virtual host")
	}
}
