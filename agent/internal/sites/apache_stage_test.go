package sites

import (
	"context"
	"encoding/json"
	"github.com/NimVor/nimvor/agent/internal/tlsprofile"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/modsec"
	"github.com/NimVor/nimvor/agent/internal/testhost"
	"github.com/NimVor/nimvor/agent/internal/webserver"
)

// stageHost is a host with Apache's program and every module a staged PHP website needs.
func stageHost(t *testing.T) (*testhost.Host, *actions.Registry) {
	t.Helper()
	h := testhost.New(t)
	dir := filepath.Join(h.Base, "usr/lib/apache2/modules")
	if err := os.MkdirAll(dir, 0o755); err != nil {
		t.Fatal(err)
	}
	for _, m := range append(append([]string{}, baseModules...), "proxy", "proxy_fcgi", "proxy_http", "proxy_wstunnel", "ssl", "http2") {
		os.WriteFile(filepath.Join(dir, "mod_"+m+".so"), nil, 0o644)
	}
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	return h, r
}

func call(t *testing.T, r *actions.Registry, name string, params any) (any, error) {
	t.Helper()
	a, err := r.Lookup(name)
	if err != nil {
		t.Fatal(err)
	}
	b, _ := json.Marshal(params)
	return a.Handler(context.Background(), b)
}

func TestStagingListensOnTheLoopbackOnlyNeverOn80Or443(t *testing.T) {
	h, r := stageHost(t)
	s := spec()
	s.HTTPS, s.ForceHTTPS = true, true
	s.CertFile, s.KeyFile = "/etc/letsencrypt/live/new.test/fullchain.pem", "/etc/letsencrypt/live/new.test/privkey.pem"
	for _, f := range []string{s.CertFile, s.KeyFile} {
		os.MkdirAll(filepath.Join(h.Base, filepath.Dir(f)), 0o755)
		os.WriteFile(filepath.Join(h.Base, f), []byte("x"), 0o644)
	}
	if _, err := call(t, r, "webserver.stage_apply", map[string]any{"sites": []Spec{s}}); err != nil {
		t.Fatal(err)
	}
	conf := h.Read("etc/nimvor-apache/httpd.conf")
	for _, want := range []string{"Listen 127.0.0.1:8088", "Listen 127.0.0.1:8445", "LoadModule proxy_fcgi_module", "LoadModule ssl_module", "IncludeOptional /etc/nimvor-apache/sites/*.conf", "<Directory />\n    AllowOverride None\n    Require all denied"} {
		if !strings.Contains(conf, want) {
			t.Errorf("httpd.conf lacks %q:\n%s", want, conf)
		}
	}
	for _, bad := range []string{"Listen 80", "Listen 443", "Listen *", "Listen 0.0.0.0"} {
		if strings.Contains(conf, bad) {
			t.Errorf("the staging instance must never %q:\n%s", bad, conf)
		}
	}
	site := h.Read("etc/nimvor-apache/sites/nimvor-new.test.conf")
	if !strings.Contains(site, "<VirtualHost 127.0.0.1:8088>") || !strings.Contains(site, "<VirtualHost 127.0.0.1:8445>") || strings.Contains(site, ":80>") || strings.Contains(site, ":443>") {
		t.Errorf("the virtual hosts must be on the staging ports:\n%s", site)
	}
	unit := h.Read("etc/systemd/system/nimvor-apache-stage.service")
	if !strings.Contains(unit, "-f /etc/nimvor-apache/httpd.conf -DFOREGROUND") || strings.Contains(unit, "apache2.service") {
		t.Errorf("unit:\n%s", unit)
	}
	if !h.Runner.Called("apache2 -t -f /etc/nimvor-apache/httpd.conf") {
		t.Error("the configuration must be tested before it is kept")
	}
	for _, c := range []string{"systemctl start", "systemctl enable", "systemctl restart -- apache2.service", "systemctl reload -- nginx.service"} {
		if h.Runner.Called(c) {
			t.Errorf("staging must not run %q", c)
		}
	}
}

func TestAnHTTPOnlyStageLoadsNoSSLAndUsesNoSSLDirective(t *testing.T) {
	h, r := stageHost(t)
	if _, err := call(t, r, "webserver.stage_apply", map[string]any{"sites": []Spec{spec()}}); err != nil {
		t.Fatal(err)
	}
	conf := h.Read("etc/nimvor-apache/httpd.conf")
	if strings.Contains(conf, "ssl_module") || strings.Contains(conf, "SSL") || strings.Contains(conf, ":8445") {
		t.Errorf("without HTTPS the instance must not load or configure SSL (Apache rejects SSL directives without the module):\n%s", conf)
	}
}

func TestARefusedConfigurationLeavesNothingBehind(t *testing.T) {
	h, r := stageHost(t)
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "apache2" && len(args) > 0 && args[0] == "-t" {
			return "AH00526: Syntax error", os.ErrInvalid, true
		}
		return "", nil, false
	}
	if _, err := call(t, r, "webserver.stage_apply", map[string]any{"sites": []Spec{spec()}}); err == nil {
		t.Fatal("a configuration Apache refuses must be refused")
	}
	for _, f := range []string{"etc/nimvor-apache/httpd.conf", "etc/nimvor-apache/sites/nimvor-new.test.conf", "etc/systemd/system/nimvor-apache-stage.service"} {
		if h.Exists(f) {
			t.Errorf("%s must have been rolled back", f)
		}
	}
}

func TestAMissingModuleIsNamedAndNothingIsWritten(t *testing.T) {
	h, r := stageHost(t)
	os.Remove(filepath.Join(h.Base, "usr/lib/apache2/modules/mod_proxy_fcgi.so"))
	_, err := call(t, r, "webserver.stage_apply", map[string]any{"sites": []Spec{spec()}})
	if err == nil || !strings.Contains(err.Error(), "proxy_fcgi") {
		t.Fatalf("the missing module must be named: %v", err)
	}
	if h.Exists("etc/nimvor-apache/httpd.conf") {
		t.Error("nothing may be written")
	}
}

func TestRestagingRemovesWebsitesThatAreGoneOrDisabled(t *testing.T) {
	h, r := stageHost(t)
	other := spec()
	other.Domain, other.Aliases, other.User = "other.test", nil, "other"
	if _, err := call(t, r, "webserver.stage_apply", map[string]any{"sites": []Spec{spec(), other}}); err != nil {
		t.Fatal(err)
	}
	if !h.Exists("etc/nimvor-apache/sites/nimvor-other.test.conf") {
		t.Fatal("both websites are staged")
	}
	off := spec()
	off.Enabled = false
	if _, err := call(t, r, "webserver.stage_apply", map[string]any{"sites": []Spec{off}}); err != nil {
		t.Fatal(err)
	}
	if h.Exists("etc/nimvor-apache/sites/nimvor-other.test.conf") || h.Exists("etc/nimvor-apache/sites/nimvor-new.test.conf") {
		t.Error("a website that is gone or disabled must not stay staged")
	}
}

func TestStagingWithoutApacheIsRefusedAndControlNeedsAStagedConfiguration(t *testing.T) {
	h := testhost.New(t)
	h.Runner.Unavailable = map[string]bool{"apache2": true, "httpd": true}
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	if _, err := call(t, r, "webserver.stage_apply", map[string]any{"sites": []Spec{spec()}}); err == nil || !strings.Contains(err.Error(), "not installed") {
		t.Errorf("stage without Apache: %v", err)
	}
	if _, err := call(t, r, "webserver.stage_control", map[string]any{"op": "start"}); err == nil {
		t.Error("starting with nothing staged must be refused")
	}
	if _, err := call(t, r, "webserver.stage_control", map[string]any{"op": "reload; rm -rf /"}); err == nil {
		t.Error("an unknown operation must be refused")
	}
	if h.Runner.Called("systemctl start") {
		t.Error("nothing may be started")
	}
}

func TestInstallingNeverStartsOrEnablesADistributionApacheService(t *testing.T) {
	h := testhost.New(t)
	h.Runner.Unavailable = map[string]bool{"apache2": true, "httpd": true}
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	if !strings.Contains(strings.Join(apachePackages(h.Env), ","), "apache2-bin") {
		t.Errorf("Debian family installs apache2-bin (no service of its own): %v", apachePackages(h.Env))
	}
	for _, p := range apachePackages(h.Env) {
		if p == "apache2" {
			t.Error("the apache2 package starts a service on port 80 when it is installed")
		}
	}
	a, err := r.Lookup("webserver.apache_install")
	if err != nil || !a.Mutating {
		t.Fatal("installing is a changing action")
	}
	st, err := call(t, r, "webserver.stage_status", nil)
	if err != nil {
		t.Fatal(err)
	}
	m := st.(map[string]any)
	if m["apache_installed"] != false || m["staged"] != false || m["running"] != false {
		t.Errorf("status: %v", m)
	}
}

func TestTheProbeComparesStatusCodesAndOnlyEverTalksToTheLoopback(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Host == "moved.test" {
			http.Redirect(w, r, "https://moved.test/", http.StatusMovedPermanently)
			return
		}
		w.WriteHeader(http.StatusOK)
	}))
	defer srv.Close()
	addr := strings.TrimPrefix(srv.URL, "http://")
	if got := probeSite(context.Background(), addr, "site.test"); got.Status != 200 || got.Error != "" {
		t.Errorf("200 expected: %+v", got)
	}
	if got := probeSite(context.Background(), addr, "moved.test"); got.Status != 301 || got.Location != "https://moved.test/" {
		t.Errorf("a redirect must be reported, not followed: %+v", got)
	}
	if got := probeSite(context.Background(), "203.0.113.7:80", "site.test"); got.Error == "" || got.Status != 0 {
		t.Errorf("a non-loopback address must be refused: %+v", got)
	}
	ln, _ := net.Listen("tcp", "127.0.0.1:0")
	dead := ln.Addr().String()
	ln.Close()
	if got := probeSite(context.Background(), dead, "site.test"); got.Error == "" {
		t.Errorf("a closed port is an error, not a status: %+v", got)
	}
}

var _ = execx.Opts{}

func TestThePanelsOwnSiteIsStagedOnItsOwnLoopbackPort(t *testing.T) {
	h, r := stageHost(t)
	panelConf := "# panel\nserver {\n    listen 8443 ssl;\n    server_name _;\n    ssl_certificate /etc/ssl/certs/nimvor-panel.crt;\n    ssl_certificate_key /etc/ssl/private/nimvor-panel.key;\n    client_max_body_size 256m;\n    location / {\n        proxy_pass http://127.0.0.1:8090;\n    }\n}\n"
	dir := filepath.Join(h.Base, strings.TrimPrefix(filepath.Dir(h.Env.M.NginxAvailable), "/"), filepath.Base(h.Env.M.NginxAvailable))
	os.MkdirAll(dir, 0o755)
	os.WriteFile(filepath.Join(dir, "nimvor-panel.conf"), []byte(panelConf), 0o644)
	res, err := call(t, r, "webserver.stage_apply", map[string]any{"sites": []Spec{}})
	if err != nil {
		t.Fatal(err)
	}
	m := res.(map[string]any)
	if m["panel_staged"] != true || m["staged"] != 0 {
		t.Errorf("the panel is staged, and is not counted as a website: %v", m)
	}
	main := h.Read("etc/nimvor-apache/httpd.conf")
	if !strings.Contains(main, "Listen 127.0.0.1:8444") || strings.Contains(main, "Listen 8443") || strings.Contains(main, "Listen 443") {
		t.Errorf("the panel's staging port is on the loopback only:\n%s", main)
	}
	site := h.Read("etc/nimvor-apache/sites/nimvor-panel.conf")
	if !strings.Contains(site, "<VirtualHost 127.0.0.1:8444>") || !strings.Contains(site, "ProxyPass / http://127.0.0.1:8090/") {
		t.Errorf("panel site:\n%s", site)
	}
	st, _ := call(t, r, "webserver.stage_status", nil)
	sm := st.(map[string]any)
	if sm["panel_staged"] != true || len(sm["sites"].([]string)) != 0 {
		t.Errorf("the panel is not listed as a website: %v", sm)
	}
}

func TestPanelProbingRefusesNonLoopbackAndNeedsAStagedPanel(t *testing.T) {
	if got := probeTLS(context.Background(), "203.0.113.7:8443"); got.Error == "" || got.Status != 0 {
		t.Errorf("a non-loopback address must be refused: %+v", got)
	}
}

func TestThePanelsDatabaseToolAndStreamSnippetsAreStagedAndIncluded(t *testing.T) {
	h, r := stageHost(t)
	webserver.RegisterPanelSnippet("dbtools", func(*host.Env) string { return "# dbtools in Apache form\n" })
	webserver.RegisterPanelSnippet("streams", func(*host.Env) string { return "# streams in Apache form\n" })
	defer webserver.RegisterPanelSnippet("dbtools", func(*host.Env) string { return "" })
	defer webserver.RegisterPanelSnippet("streams", func(*host.Env) string { return "" })
	panelConf := "server {\n    listen 8443 ssl;\n    server_name _;\n    ssl_certificate /etc/ssl/certs/p.crt;\n    ssl_certificate_key /etc/ssl/private/p.key;\n    client_max_body_size 256m;\n    include /etc/nginx/nimvor-dbtools.d/*.conf;\n    include /etc/nginx/nimvor-streams.d/*.conf;\n    location / {\n        proxy_pass http://127.0.0.1:8090;\n    }\n}\n"
	dir := filepath.Join(h.Base, strings.TrimPrefix(h.Env.M.NginxAvailable, "/"))
	os.MkdirAll(dir, 0o755)
	os.WriteFile(filepath.Join(dir, "nimvor-panel.conf"), []byte(panelConf), 0o644)
	res, err := call(t, r, "webserver.stage_apply", map[string]any{"sites": []Spec{}})
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(h.Read("etc/nimvor-apache/panel.d/dbtools.conf"), "dbtools in Apache form") || !strings.Contains(h.Read("etc/nimvor-apache/panel.d/streams.conf"), "streams in Apache form") {
		t.Error("both snippets must be staged")
	}
	site := h.Read("etc/nimvor-apache/sites/nimvor-panel.conf")
	if !strings.Contains(site, "IncludeOptional /etc/nimvor-apache/panel.d/*.conf") || strings.Index(site, "IncludeOptional") > strings.Index(site, "ProxyPass / ") {
		t.Errorf("the snippets must be included before the catch-all proxy:\n%s", site)
	}
	var unsupported []string
	for _, f := range res.(map[string]any)["panel_findings"].([]webserver.Finding) {
		if f.Level == "unsupported" {
			unsupported = append(unsupported, f.Feature)
		}
	}
	if len(unsupported) != 0 {
		t.Errorf("with both snippets translated nothing in the panel's site is lost: %v", unsupported)
	}
	// Removing a tool removes its staged snippet again.
	webserver.RegisterPanelSnippet("dbtools", func(*host.Env) string { return "" })
	if _, err := call(t, r, "webserver.stage_apply", map[string]any{"sites": []Spec{}}); err != nil {
		t.Fatal(err)
	}
	if h.Exists("etc/nimvor-apache/panel.d/dbtools.conf") {
		t.Error("a snippet with nothing in it must not stay staged")
	}
}

func TestWebmailAndMailNamesAreStagedAsExtraVirtualHostsAndAreNotCountedAsWebsites(t *testing.T) {
	h, r := stageHost(t)
	webserver.RegisterExtraVhosts("test", func(*host.Env, string, string, string) []webserver.ExtraVhost {
		return []webserver.ExtraVhost{{Name: "webmail", Conf: "<VirtualHost 127.0.0.1:8088>\n    ServerName webmail.test\n</VirtualHost>\n", Modules: []string{"mpm_event"}, Findings: []webserver.Finding{{Feature: "Webmail", Level: "review", Message: "x"}}}}
	})
	defer webserver.RegisterExtraVhosts("test", func(*host.Env, string, string, string) []webserver.ExtraVhost { return nil })
	res, err := call(t, r, "webserver.stage_apply", map[string]any{"sites": []Spec{spec()}})
	if err != nil {
		t.Fatal(err)
	}
	m := res.(map[string]any)
	if m["staged"] != 1 || m["extra_vhosts"] != 1 {
		t.Errorf("one website and one extra virtual host: %v", m)
	}
	if !strings.Contains(h.Read("etc/nimvor-apache/sites/nimvor-ext-webmail.conf"), "ServerName webmail.test") {
		t.Error("the extra virtual host must be staged")
	}
	sites := m["status"].(map[string]any)["sites"].([]string)
	if len(sites) != 1 || sites[0] != "new.test" {
		t.Errorf("an extra virtual host is not listed as a website: %v", sites)
	}
	// It goes away when the service no longer renders it.
	webserver.RegisterExtraVhosts("test", func(*host.Env, string, string, string) []webserver.ExtraVhost { return nil })
	if _, err := call(t, r, "webserver.stage_apply", map[string]any{"sites": []Spec{spec()}}); err != nil {
		t.Fatal(err)
	}
	if h.Exists("etc/nimvor-apache/sites/nimvor-ext-webmail.conf") {
		t.Error("a virtual host that is no longer rendered must not stay staged")
	}
}

func TestTheVisitorAddressSettingIsStagedGloballyAndRemovedWhenItIsOff(t *testing.T) {
	h, r := stageHost(t)
	os.WriteFile(filepath.Join(h.Base, "usr/lib/apache2/modules/mod_remoteip.so"), nil, 0o644)
	p := filepath.Join(h.Base, strings.TrimPrefix(h.Env.Cfg.StateDir, "/"), "realip.json")
	os.MkdirAll(filepath.Dir(p), 0o755)
	os.WriteFile(p, []byte(`{"enabled":true,"ranges":["203.0.113.0/24"]}`), 0o600)
	res, err := call(t, r, "webserver.stage_apply", map[string]any{"sites": []Spec{spec()}})
	if err != nil {
		t.Fatal(err)
	}
	if res.(map[string]any)["realip"] != true {
		t.Errorf("%v", res)
	}
	main := h.Read("etc/nimvor-apache/httpd.conf")
	if !strings.Contains(main, "LoadModule remoteip_module") || !strings.Contains(main, "IncludeOptional /etc/nimvor-apache/realip.conf") {
		t.Errorf("httpd.conf:\n%s", main)
	}
	if !strings.Contains(h.Read("etc/nimvor-apache/realip.conf"), "RemoteIPTrustedProxy 203.0.113.0/24") {
		t.Error("the trusted network must be staged")
	}
	os.WriteFile(p, []byte(`{"enabled":false}`), 0o600)
	if _, err := call(t, r, "webserver.stage_apply", map[string]any{"sites": []Spec{spec()}}); err != nil {
		t.Fatal(err)
	}
	if h.Exists("etc/nimvor-apache/realip.conf") || strings.Contains(h.Read("etc/nimvor-apache/httpd.conf"), "remoteip_module") {
		t.Error("switched off: neither the file nor the module may stay")
	}
}

func TestAWebsiteWithModSecurityIsStagedWithTheSameRulesWhenTheModuleIsInstalled(t *testing.T) {
	h, r := stageHost(t)
	mods := filepath.Join(h.Base, "usr/lib/apache2/modules")
	for _, m := range []string{"security2", "unique_id"} {
		os.WriteFile(filepath.Join(mods, "mod_"+m+".so"), nil, 0o644)
	}
	put := func(p, text string) {
		os.MkdirAll(filepath.Join(h.Base, filepath.Dir(p)), 0o755)
		os.WriteFile(filepath.Join(h.Base, p), []byte(text), 0o644)
	}
	put("/var/lib/nimvor-agent/modsec.json", `{"config":{"enabled":true}}`)
	put("/etc/nginx/nimvor-modsec/main.conf", "SecRuleEngine On\n")
	put(modsec.SitePath(h.Env, "new.test"), modsec.RenderSite(modsec.Site{Mode: modsec.ModeDetect, Disabled: []int{942100}}))
	if _, err := call(t, r, "webserver.stage_apply", map[string]any{"sites": []Spec{spec()}}); err != nil {
		t.Fatal(err)
	}
	site := h.Read("etc/nimvor-apache/sites/nimvor-new.test.conf")
	if !strings.Contains(site, "SecRuleEngine DetectionOnly") || !strings.Contains(site, "SecRuleRemoveById 942100") {
		t.Errorf("the website's switches:\n%s", site)
	}
	if g := h.Read("etc/nimvor-apache/modsec.conf"); !strings.Contains(g, "Include /etc/nginx/nimvor-modsec/main.conf\nSecRuleEngine Off\n") {
		t.Errorf("the rules are loaded once, engine off:\n%s", g)
	}
	conf := h.Read("etc/nimvor-apache/httpd.conf")
	for _, want := range []string{"LoadModule security2_module", "LoadModule unique_id_module", "IncludeOptional /etc/nimvor-apache/modsec.conf"} {
		if !strings.Contains(conf, want) {
			t.Errorf("httpd.conf lacks %q:\n%s", want, conf)
		}
	}
	// Turned off for every website: the global file goes again.
	os.Remove(filepath.Join(h.Base, modsec.SitePath(h.Env, "new.test")))
	if _, err := call(t, r, "webserver.stage_apply", map[string]any{"sites": []Spec{spec()}}); err != nil {
		t.Fatal(err)
	}
	if h.Exists("etc/nimvor-apache/modsec.conf") {
		t.Error("no website uses ModSecurity any more: the global file must be removed")
	}
}

func limitsHost(t *testing.T, modsecMode string) (*testhost.Host, *actions.Registry) {
	t.Helper()
	h, r := stageHost(t)
	mods := filepath.Join(h.Base, "usr/lib/apache2/modules")
	for _, m := range []string{"security2", "unique_id"} {
		os.WriteFile(filepath.Join(mods, "mod_"+m+".so"), nil, 0o644)
	}
	put := func(p, text string) {
		os.MkdirAll(filepath.Join(h.Base, filepath.Dir(p)), 0o755)
		os.WriteFile(filepath.Join(h.Base, p), []byte(text), 0o644)
	}
	put("/var/lib/nimvor-agent/webprotect.json", `{"sites":{"new.test":{"limits":[{"name":"login","match":"prefix","path":"/login","rate":5,"unit":"m","burst":1,"enabled":true}]}}}`)
	if modsecMode != "" {
		put("/var/lib/nimvor-agent/modsec.json", `{"config":{"enabled":true}}`)
		put("/etc/nginx/nimvor-modsec/main.conf", "SecRuleEngine On\n")
		put(modsec.SitePath(h.Env, "new.test"), modsec.RenderSite(modsec.Site{Mode: modsecMode}))
	}
	return h, r
}

func TestAWebsiteWithOnlyTrafficLimitsRunsTheEngineWithNoOtherRule(t *testing.T) {
	h, r := limitsHost(t, "")
	if _, err := call(t, r, "webserver.stage_apply", map[string]any{"sites": []Spec{spec()}}); err != nil {
		t.Fatal(err)
	}
	site := h.Read("etc/nimvor-apache/sites/nimvor-new.test.conf")
	for _, want := range []string{"SecRuleEngine On\n", "SecRuleRemoveById 200000-200003 10000-99999 900000-999999", `id:700000,phase:1,pass,nolog,skipAfter:NVL_END_700000`, `@gt 60`} {
		if !strings.Contains(site, want) {
			t.Errorf("site lacks %q:\n%s", want, site)
		}
	}
	g := h.Read("etc/nimvor-apache/modsec.conf")
	if !strings.Contains(g, "SecDataDir /var/lib/nimvor-apache/modsec-data\nSecRuleEngine Off\n") || strings.Contains(g, "Include") {
		t.Errorf("the global part is the engine and its counter folder only:\n%s", g)
	}
	if st, err := os.Stat(filepath.Join(h.Base, "var/lib/nimvor-apache/modsec-data")); err != nil || !st.IsDir() {
		t.Error("the counter folder must exist")
	}
}

func TestLimitsRunAlongsideBlockingModSecurityInTheSameEngine(t *testing.T) {
	h, r := limitsHost(t, modsec.ModeOn)
	if _, err := call(t, r, "webserver.stage_apply", map[string]any{"sites": []Spec{spec()}}); err != nil {
		t.Fatal(err)
	}
	site := h.Read("etc/nimvor-apache/sites/nimvor-new.test.conf")
	if !strings.Contains(site, "SecRuleEngine On") || strings.Contains(site, "SecRuleRemoveById 200000-200003") || !strings.Contains(site, "id:700004") {
		t.Errorf("the website's own ModSecurity stays, the limits are added:\n%s", site)
	}
	if !strings.Contains(h.Read("etc/nimvor-apache/modsec.conf"), "Include /etc/nginx/nimvor-modsec/main.conf") {
		t.Error("the rules are still loaded")
	}
}

func TestLimitsCannotRefuseAnythingWhileModSecurityOnlyDetects(t *testing.T) {
	h, r := limitsHost(t, modsec.ModeDetect)
	res, err := call(t, r, "webserver.stage_apply", map[string]any{"sites": []Spec{spec()}})
	if err != nil {
		t.Fatal(err)
	}
	site := h.Read("etc/nimvor-apache/sites/nimvor-new.test.conf")
	if strings.Contains(site, "id:700004") || !strings.Contains(site, "SecRuleEngine DetectionOnly") {
		t.Errorf("no limit rule may be written where it could not refuse:\n%s", site)
	}
	b, _ := json.Marshal(res)
	if !strings.Contains(string(b), "ModSecurity only detects on this website") {
		t.Errorf("the lost limit must be said: %s", b)
	}
}

func TestACountryRestrictionIsStagedWithItsNetworksFileAndTheFileGoesWhenItDoes(t *testing.T) {
	h, r := limitsHost(t, "")
	state := filepath.Join(h.Base, "var/lib/nimvor-agent/webprotect.json")
	os.WriteFile(state, []byte(`{"geo":{"NL":["203.0.113.0/24"]},"sites":{"new.test":{"countries":{"mode":"deny","codes":["NL"]}}}}`), 0o600)
	if _, err := call(t, r, "webserver.stage_apply", map[string]any{"sites": []Spec{spec()}}); err != nil {
		t.Fatal(err)
	}
	site := h.Read("etc/nimvor-apache/sites/nimvor-new.test.conf")
	if !strings.Contains(site, "SecRuleEngine On") || !strings.Contains(site, "@ipMatchFromFile /etc/nimvor-apache/countries/") {
		t.Fatalf("the restriction's rules:\n%s", site)
	}
	files, _ := filepath.Glob(filepath.Join(h.Base, "etc/nimvor-apache/countries/*.txt"))
	if len(files) != 1 {
		t.Fatalf("one networks file: %v", files)
	}
	if b, _ := os.ReadFile(files[0]); string(b) != "203.0.113.0/24\n" {
		t.Errorf("networks:\n%s", b)
	}
	// The restriction is removed: the file must not stay behind.
	os.WriteFile(state, []byte(`{"sites":{}}`), 0o600)
	if _, err := call(t, r, "webserver.stage_apply", map[string]any{"sites": []Spec{spec()}}); err != nil {
		t.Fatal(err)
	}
	if left, _ := filepath.Glob(filepath.Join(h.Base, "etc/nimvor-apache/countries/*.txt")); len(left) != 0 {
		t.Errorf("a networks file of a restriction that is gone must be removed: %v", left)
	}
}

// ModSecurity keeps the traffic limits' counters in SecDataDir, and the Apache units run with ProtectSystem=full: a counter folder
// under /etc, /usr or /boot cannot be written, so nothing is stored and no limit ever answers (found on a real server).
func TestTheCounterFolderIsWritableUnderTheUnitsSandbox(t *testing.T) {
	if !strings.Contains(stageUnitText("apache2"), "ProtectSystem=full") {
		t.Skip("the unit no longer makes /etc read-only")
	}
	for _, instance := range []string{StageDir, "/etc/nimvor-apache-live"} {
		dir := modsecDataPath(instance)
		for _, ro := range []string{"/etc/", "/usr/", "/boot/"} {
			if strings.HasPrefix(dir, ro) {
				t.Errorf("%s keeps ModSecurity's counters in %s, which the unit makes read-only", instance, dir)
			}
		}
		if filepath.Base(dir) != "modsec-data" || !strings.HasPrefix(dir, "/var/lib/") {
			t.Errorf("unexpected counter folder %s", dir)
		}
	}
}

func TestAnInvalidApacheConfigurationIsNeverReloaded(t *testing.T) {
	u := stageUnitText("apache2")
	test := strings.Index(u, "ExecReload=/usr/sbin/apache2 -f /etc/nimvor-apache/httpd.conf -t")
	kill := strings.Index(u, "ExecReload=/bin/kill -USR1")
	if test < 0 || kill < 0 || test > kill {
		t.Errorf("the unit must test the configuration before it signals Apache:\n%s", u)
	}
}

func TestTheServerWideTLSProfileIsWrittenAsApacheDirectives(t *testing.T) {
	intermediate := apacheTLSLines(tlsprofile.Profile{Protocols: "tls12", Ciphers: "intermediate", SessionTickets: true})
	for _, want := range []string{"SSLProtocol -all +TLSv1.2 +TLSv1.3", "SSLCipherSuite ECDHE-ECDSA-AES128-GCM-SHA256:", "SSLHonorCipherOrder off"} {
		if !strings.Contains(intermediate, want) {
			t.Errorf("lacks %q:\n%s", want, intermediate)
		}
	}
	if strings.Contains(intermediate, "SSLSessionTickets") {
		t.Error("tickets are on: no directive needed")
	}
	strict := apacheTLSLines(tlsprofile.Profile{Protocols: "tls13", Ciphers: "intermediate", SessionTickets: false})
	if !strings.Contains(strict, "SSLProtocol -all +TLSv1.3\n") || strings.Contains(strict, "TLSv1.2") || strings.Contains(strict, "SSLCipherSuite") || !strings.Contains(strict, "SSLSessionTickets off") {
		t.Errorf("tls13 profile:\n%s", strict)
	}
	if def := apacheTLSLines(tlsprofile.Legacy); strings.Contains(def, "SSLCipherSuite") {
		t.Errorf("the default list is Apache's own:\n%s", def)
	}
}

// mod_cache keeps its lock folder in the private Apache's own run folder: its default (/tmp/mod_cache-lock) belongs to whoever made it first,
// and when that is another account the page cache silently stores nothing (found with a real Apache).
func TestThePrivateApacheKeepsTheCacheLockInItsOwnRunFolder(t *testing.T) {
	h, _ := stageHost(t)
	os.WriteFile(filepath.Join(h.Base, "usr/lib/apache2/modules/mod_cache.so"), nil, 0o644)
	os.WriteFile(filepath.Join(h.Base, "usr/lib/apache2/modules/mod_cache_disk.so"), nil, 0o644)
	with, err := instanceConf(h.Env, context.Background(), "apache2", []string{"cache", "cache_disk"}, false, "/etc/nimvor-apache", "/run/nimvor-apache", "/var/log/nimvor-apache", []string{"127.0.0.1:8088"})
	if err != nil || !strings.Contains(with, "CacheLockPath /run/nimvor-apache/cache-lock\n") {
		t.Fatalf("with the cache module: %v\n%s", err, with)
	}
	without, err := instanceConf(h.Env, context.Background(), "apache2", nil, false, "/etc/nimvor-apache", "/run/nimvor-apache", "/var/log/nimvor-apache", []string{"127.0.0.1:8088"})
	if err != nil || strings.Contains(without, "CacheLockPath") {
		t.Fatalf("without it: %v\n%s", err, without)
	}
}
