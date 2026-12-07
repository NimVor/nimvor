package sites

import (
	"bytes"
	"context"
	"io"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/NimVor/nimvor/agent/internal/testhost"
	"github.com/NimVor/nimvor/agent/internal/webserver"
)

func init() {
	stageSettle = time.Millisecond
	cutoverGrace = 0
}

func TestTheSwitchGoesThroughNumberedStepsInOrderAndEndsOnApache(t *testing.T) {
	_, m, sim := switchHost(t)
	var log bytes.Buffer
	m.sw = &stepLog{log: &log, total: apacheSteps}
	if err := m.preflight(context.Background(), &log); err != nil {
		t.Fatal(err)
	}
	if err := m.prepareApache(context.Background(), m.sw, theSite()); err != nil {
		t.Fatalf("%v\n%s", err, log.String())
	}
	if err := m.runSwitchToApache(context.Background(), &log, theSite()); err != nil {
		t.Fatalf("%v\n%s", err, log.String())
	}
	last := -1
	for i := 1; i <= apacheSteps; i++ {
		at := strings.Index(log.String(), "Step "+strconv.Itoa(i)+" of 10:")
		if at < 0 || at < last {
			t.Fatalf("step %d is missing or out of order:\n%s", i, log.String())
		}
		last = at
	}
	if sim.server() != "apache" {
		t.Error("Apache must be the web server at the end")
	}
	if sim.running[StageUnit] {
		t.Error("the private copy must not stay running")
	}
}

func TestAPrivateApacheThatExitsAtOnceStopsTheSwitchWithItsLogAndNginxKeepsServing(t *testing.T) {
	h, m, sim := switchHost(t)
	inner := h.Respond
	h.Respond = func(id string, a []string) (string, error, bool) {
		if id == "systemctl" && len(a) >= 3 && (a[0] == "start" || a[0] == "restart") && a[2] == StageUnit {
			sim.calls = append(sim.calls, "start "+StageUnit)
			return "", nil, true // the process is launched and then dies: systemctl itself reports success
		}
		if id == "journalctl" {
			return "(13)Permission denied: AH00072: make_sock: could not bind to address 127.0.0.1:8088", nil, true
		}
		return inner(id, a)
	}
	var log bytes.Buffer
	m.sw = &stepLog{log: &log, total: apacheSteps}
	err := m.prepareApache(context.Background(), m.sw, theSite())
	if err == nil || !strings.Contains(err.Error(), "stopped right after") {
		t.Fatalf("a server that is not running must not count as started: %v", err)
	}
	if !strings.Contains(err.Error(), "Nothing was changed: Nginx keeps serving") {
		t.Errorf("the message must say nothing changed: %v", err)
	}
	if !strings.Contains(err.Error(), "could not bind to address 127.0.0.1:8088") {
		t.Errorf("the service's own log must be in the message, it is what says why: %v", err)
	}
	if !sim.running["nginx.service"] || strings.Contains(strings.Join(sim.calls, ","), "stop nginx.service") {
		t.Error("Nginx must not be touched")
	}
	if _, ok := m.readMarker(); ok {
		t.Error("no switch was started, so there is no marker")
	}
}

func TestADifferentAnswerStopsTheSwitchBeforeNginxIsStopped(t *testing.T) {
	_, m, sim := switchHost(t)
	m.probeSite = func(_ context.Context, addr, _ string) ProbeResult {
		if strings.HasSuffix(addr, ":"+StageHTTP) {
			return ProbeResult{Status: 403}
		}
		return ProbeResult{Status: 200}
	}
	var log bytes.Buffer
	m.sw = &stepLog{log: &log, total: apacheSteps}
	err := m.prepareApache(context.Background(), m.sw, theSite())
	if err == nil || !strings.Contains(err.Error(), "answers differently") || !strings.Contains(err.Error(), "Nginx 200") {
		t.Fatalf("the difference must be named: %v", err)
	}
	if strings.Contains(strings.Join(sim.calls, ","), "stop nginx.service") {
		t.Error("Nginx must keep serving")
	}
}

// The staging Apache's runtime folder is removed by systemd whenever the service stops, so the test before every start has to make it again
// (seen on AlmaLinux: "DefaultRuntimeDir must be a valid directory").
func TestApachesConfigurationTestMakesItsRuntimeFolder(t *testing.T) {
	h, _, _ := switchHost(t)
	m := &Manager{Env: h.Env}
	if _, err := m.stageApply(context.Background(), theSite()); err != nil {
		t.Fatal(err)
	}
	run := filepath.Join(h.Base, "run/nimvor-apache")
	if err := os.RemoveAll(run); err != nil {
		t.Fatal(err)
	}
	if err := h.Env.ApacheTest(context.Background(), "apache2", filepath.Join(StageDir, "httpd.conf")); err != nil {
		t.Fatal(err)
	}
	if st, err := os.Stat(run); err != nil || !st.IsDir() {
		t.Error("the runtime folder must exist when Apache's test runs")
	}
}

func TestASwitchThatCannotStartSaysWhy(t *testing.T) {
	_, m, sim := switchHost(t)
	sim.running["nginx.service"] = false
	if err := m.preflight(context.Background(), io.Discard); err == nil || !strings.Contains(err.Error(), "Nginx is not running") {
		t.Errorf("a stopped Nginx must be named: %v", err)
	}
	sim.running["nginx.service"] = true
	if err := m.writeMarker(switchMarker{From: "nginx", To: "apache", Started: "2026-01-01T00:00:00Z"}); err != nil {
		t.Fatal(err)
	}
	if err := m.preflight(context.Background(), io.Discard); err == nil || !strings.Contains(err.Error(), "did not finish") {
		t.Errorf("an unfinished switch must be named: %v", err)
	}
}

// On AlmaLinux, Rocky and RHEL SELinux only lets web servers listen on its http_port_t ports (80, 443, 8008, 8009, 8443, …), so the private
// Apache's 8088 and 8444 were refused and it exited at once (found on a real server).
func TestOnAnEnforcingSystemApacheMayUseItsPortsAndReachTheApplications(t *testing.T) {
	h, m, _ := switchHost(t)
	inner := h.Respond
	var ran []string
	h.Respond = func(id string, a []string) (string, error, bool) {
		switch id {
		case "getenforce":
			return "Enforcing\n", nil, true
		case "getsebool":
			return "httpd_can_network_connect --> off\n", nil, true
		case "semanage", "setsebool":
			ran = append(ran, id+" "+strings.Join(a, " "))
			return "", nil, true
		}
		return inner(id, a)
	}
	var log bytes.Buffer
	if err := m.prepareSELinux(context.Background(), &stepLog{log: &log, total: 10}, theSite()); err != nil {
		t.Fatalf("%v\n%s", err, log.String())
	}
	all := strings.Join(ran, "\n")
	// Every port the private Apache listens on, whatever the numbers are: one that SELinux refuses makes the service exit at once.
	want := []string{"setsebool -P httpd_can_network_connect on"}
	for _, p := range []string{StageHTTP, StageHTTPS, StagePanel} {
		want = append(want, "semanage port -a -t http_port_t -p tcp "+p)
	}
	for _, want := range want {
		if !strings.Contains(all, want) {
			t.Errorf("%q was not run:\n%s", want, all)
		}
	}
	if strings.Contains(all, "tcp 80\n") || strings.Contains(all, "tcp 443") {
		t.Errorf("ports 80 and 443 are allowed already:\n%s", all)
	}
}

// The private Apache must not use a port the panel or anything else holds: 8443 is where NimVor's own HTTPS site listens after a default
// --public-https install, and a staging copy on it died at once (found on a real server).
func TestThePrivateApacheNeverUsesThePanelsPorts(t *testing.T) {
	for _, p := range []string{StageHTTP, StageHTTPS, StagePanel} {
		if p == "8443" || p == "8090" || p == "80" || p == "443" {
			t.Errorf("staging port %s is one NimVor or the web servers use", p)
		}
	}
	if StageHTTP == StageHTTPS || StageHTTPS == StagePanel || StageHTTP == StagePanel {
		t.Error("the staging ports must differ")
	}
}

func TestABusyStagingPortIsNamedBeforeTheStart(t *testing.T) {
	h, m, _ := switchHost(t)
	inner := h.Respond
	h.Respond = func(id string, a []string) (string, error, bool) {
		if id == "ss" {
			return "LISTEN 0 511 0.0.0.0:8445 0.0.0.0:* users:((\"nginx\",pid=11,fd=6))\n", nil, true
		}
		return inner(id, a)
	}
	var log bytes.Buffer
	m.sw = &stepLog{log: &log, total: apacheSteps}
	err := m.prepareApache(context.Background(), m.sw, theSite())
	if err == nil || !strings.Contains(err.Error(), "port 8445") || !strings.Contains(err.Error(), "nginx") {
		t.Fatalf("what holds the port must be named: %v", err)
	}
}

// The private copy must stay down when it fails (a loop of restarts hides the reason and ends in "start request repeated too quickly"),
// while the web server itself restarts on failure.
func TestOnlyTheLiveApacheRestartsOnFailure(t *testing.T) {
	_, m, _ := switchHost(t)
	if !strings.Contains(stageUnitText("apache2"), "Restart=no") || strings.Contains(stageUnitText("apache2"), "on-failure") {
		t.Errorf("the staging unit must not restart:\n%s", stageUnitText("apache2"))
	}
	if _, err := m.writeLive(context.Background(), theSite()); err != nil {
		t.Fatal(err)
	}
	b, err := m.Env.Root.ReadFile(filepath.Join(m.Env.M.UnitDir, webserver.LiveUnit))
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(string(b), "Restart=on-failure") || strings.Contains(string(b), "Restart=no") {
		t.Errorf("the web server's own unit restarts on failure:\n%s", b)
	}
}

// A server with no website yet (found on a real AlmaLinux VPS): every step passes, and the real checklist, not the test stand-in, must let
// the switch through once the panel's own site answers the same.
func TestAServerWithoutWebsitesPassesTheRealChecklistAfterThePreparation(t *testing.T) {
	h, m, _ := switchHost(t)
	m.switchGate = nil // the real checklist
	// The panel's own HTTPS site is what there is to compare.
	panel := "# panel\nserver {\n    listen 8443 ssl;\n    server_name _;\n    ssl_certificate /etc/ssl/certs/nimvor-panel.crt;\n    ssl_certificate_key /etc/ssl/private/nimvor-panel.key;\n    client_max_body_size 256m;\n    location / {\n        proxy_pass http://127.0.0.1:8090;\n    }\n}\n"
	dir := filepath.Join(h.Base, strings.TrimPrefix(h.Env.M.NginxAvailable, "/"))
	os.MkdirAll(dir, 0o755)
	os.WriteFile(filepath.Join(dir, "nimvor-panel.conf"), []byte(panel), 0o644)
	var log bytes.Buffer
	m.sw = &stepLog{log: &log, total: apacheSteps}
	if err := m.prepareApache(context.Background(), m.sw, nil); err != nil {
		t.Fatalf("%v\n%s", err, log.String())
	}
	_, checks := m.gate()
	for _, c := range checks {
		// (Certificate renewal depends on certbot's hook, which this test host does not have.)
		if !c.Met && c.ID != "ssl_renewal" {
			t.Errorf("%q blocks a server with no website after the preparation passed: %s\n%s", c.Name, c.Detail, log.String())
		}
	}
}

// The progress window is still being loaded by the browser that pressed the button when the switch reaches the cut-over, and on a server with
// few websites that is about a second later; the pause gives the page time to arrive.
func TestTheCutoverWaitsSoThePanelCanDeliverItsPage(t *testing.T) {
	_, m, _ := switchHost(t)
	cutoverGrace = 30 * time.Millisecond
	defer func() { cutoverGrace = 0 }()
	var log bytes.Buffer
	start := time.Now()
	m.pauseBeforeCutover(context.Background(), &log)
	if time.Since(start) < 30*time.Millisecond || !strings.Contains(log.String(), "finish loading this page") {
		t.Errorf("the switch must wait and say why: %q", log.String())
	}
	cutoverGrace = 0
	log.Reset()
	m.pauseBeforeCutover(context.Background(), &log)
	if log.Len() != 0 {
		t.Error("no pause, no message")
	}
}

// NimVor writes Apache's configuration only for the websites it manages: a website found in Nginx's configuration that it did not create
// would stop being served, so the switch names it and needs the administrator's word.
func nginxSite(t *testing.T, h *testhost.Host, file, domain string) {
	t.Helper()
	dir := filepath.Join(h.Base, strings.TrimPrefix(h.Env.M.NginxAvailable, "/"))
	enabled := filepath.Join(h.Base, strings.TrimPrefix(h.Env.M.NginxEnabled, "/"))
	os.MkdirAll(dir, 0o755)
	os.MkdirAll(enabled, 0o755)
	// Discovery follows the includes of the main file (the switch tests' own nginx.conf is a bare comment).
	os.WriteFile(filepath.Join(h.Base, "etc/nginx/nginx.conf"), []byte("events {}\nhttp {\n    include /etc/nginx/sites-enabled/*;\n}\n"), 0o644)
	conf := "server {\n    listen 80;\n    server_name " + domain + ";\n    root /var/www/" + domain + ";\n}\n"
	if err := os.WriteFile(filepath.Join(enabled, file), []byte(conf), 0o644); err != nil {
		t.Fatal(err)
	}
}

func domainsOf(un []webserver.UnmanagedSite) string {
	var d []string
	for _, u := range un {
		d = append(d, u.Domain)
	}
	return strings.Join(d, ",")
}

func TestWebsitesNimVorDidNotCreateAreNamedBeforeTheSwitch(t *testing.T) {
	h, m, sim := switchHost(t)
	nginxSite(t, h, "legacy.conf", "legacy.example")
	nginxSite(t, h, "nimvor-new.test.conf", "new.test") // NimVor's own: not a problem
	un := webserver.UnmanagedSites(context.Background(), h.Env)
	// (The test host's own fixture websites are not NimVor's either.)
	if !strings.Contains(domainsOf(un), "legacy.example") || strings.Contains(domainsOf(un), "new.test") {
		t.Fatalf("the website NimVor did not create is named and NimVor's own is not: %s", domainsOf(un))
	}
	r := m.registryForTest(h)
	_, err := call(t, r, "webserver.switch", map[string]any{"to": "apache", "sites": theSite()})
	if err == nil || !strings.Contains(err.Error(), "legacy.example") || !strings.Contains(err.Error(), "would stop being served") {
		t.Fatalf("the switch must name the website and say what happens: %v", err)
	}
	if strings.Contains(strings.Join(sim.calls, ","), "nginx.service") || m.sw != nil {
		t.Error("nothing may have started")
	}
	// With the administrator's word the switch starts.
	if _, err := call(t, r, "webserver.switch", map[string]any{"to": "apache", "sites": theSite(), "accept_unmanaged": true}); err != nil {
		t.Fatalf("accepted: %v", err)
	}
	h.Env.Jobs.Drain()
}

func TestSwitchingBackToNginxNeedsNoSuchWord(t *testing.T) {
	h, m, _ := switchHost(t)
	nginxSite(t, h, "legacy.conf", "legacy.example")
	if _, err := call(t, m.registryForTest(h), "webserver.switch", map[string]any{"to": "nginx", "sites": theSite()}); err != nil && strings.Contains(err.Error(), "would stop being served") {
		t.Fatalf("Nginx serves every website in its own configuration: %v", err)
	}
	h.Env.Jobs.Drain()
}

func TestTheStatusListsWhatTheSwitchWouldLeaveUnserved(t *testing.T) {
	h, _, _ := switchHost(t)
	nginxSite(t, h, "legacy.conf", "legacy.example")
	st := webserver.Status(context.Background(), h.Env)
	un, ok := st["unmanaged_sites"].([]webserver.UnmanagedSite)
	if !ok || !strings.Contains(domainsOf(un), "legacy.example") {
		t.Fatalf("the status must list the unmanaged website: %#v", st["unmanaged_sites"])
	}
}
