package sites

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"context"
	"errors"
	"io"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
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
	s.Nginx = &NginxTuning{}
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
