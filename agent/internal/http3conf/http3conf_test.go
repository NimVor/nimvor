package http3conf

import (
	"context"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/testhost"
	"github.com/NimVor/nimvor/agent/internal/tlsprofile"
)

// nginxIs makes the fake host's Nginx report a version and its configure arguments.
func nginxIs(h *testhost.Host, version, configure string) {
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id != "nginx" || len(args) != 1 {
			return "", nil, false
		}
		switch args[0] {
		case "-v":
			return "nginx version: nginx/" + version, nil, true
		case "-V":
			return "nginx version: nginx/" + version + "\nbuilt with OpenSSL 3.5.0\nconfigure arguments: " + configure, nil, true
		}
		return "", nil, false
	}
}

func call(t *testing.T, r *actions.Registry, name, params string) (map[string]any, error) {
	t.Helper()
	a, err := r.Lookup(name)
	if err != nil {
		t.Fatal(err)
	}
	res, err := a.Handler(context.Background(), json.RawMessage(params))
	if err != nil {
		return nil, err
	}
	b, _ := json.Marshal(res)
	var m map[string]any
	json.Unmarshal(b, &m)
	return m, nil
}

func setup(t *testing.T) (*testhost.Host, *actions.Registry, string) {
	h := testhost.New(t)
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	os.MkdirAll(filepath.Join(h.Base, h.Env.M.NginxAvailable), 0o755)
	os.MkdirAll(filepath.Join(h.Base, h.Env.M.NginxEnabled), 0o755)
	vh := filepath.Join(h.Base, h.Env.M.NginxAvailable, "nimvor-shop.test.conf")
	os.WriteFile(vh, []byte("server {\n    listen 443 ssl;\n    server_name shop.test;\n"+tlsprofile.Include(h.Env)+"    add_header X-A 1;\n}\n"), 0o644)
	return h, r, vh
}

func TestItNeedsAnNginxThatHasHTTP3AndSaysWhatIsMissing(t *testing.T) {
	h, r, _ := setup(t)
	nginxIs(h, "1.24.0", "--with-http_ssl_module")
	if _, err := call(t, r, "webserver.http3_set", `{"enabled":true}`); err == nil || !strings.Contains(err.Error(), "older than 1.25.1") {
		t.Fatalf("an old nginx: %v", err)
	}
	nginxIs(h, "1.26.1", "--with-http_ssl_module --with-http_v2_module")
	if _, err := call(t, r, "webserver.http3_set", `{"enabled":true}`); err == nil || !strings.Contains(err.Error(), "--with-http_v3_module") {
		t.Fatalf("a build without the module: %v", err)
	}
	if h.Exists(strings.TrimPrefix(Path(h.Env), h.Base)) && strings.Contains(h.Read(strings.TrimPrefix(Path(h.Env), h.Base)), "quic") {
		t.Error("the snippet was written for an Nginx that cannot use it")
	}
	st, _ := call(t, r, "webserver.http3", `{}`)
	if st["supported"] != false || st["enabled"] != false || !strings.Contains(st["reason"].(string), "HTTP/3 module") {
		t.Errorf("status: %v", st)
	}
}

func TestTurningItOnWritesTheSnippetTheDefaultServerAndTheIncludesAndOffUndoesThem(t *testing.T) {
	h, r, vh := setup(t)
	nginxIs(h, "1.26.1", "--with-http_ssl_module --with-http_v3_module")
	snippet := strings.TrimPrefix(Path(h.Env), h.Base)

	out, err := call(t, r, "webserver.http3_set", `{"enabled":true}`)
	if err != nil {
		t.Fatal(err)
	}
	if out["enabled"] != true || out["migrated_websites"].(float64) != 1 || out["websites_with_http3"].(float64) != 1 {
		t.Errorf("result: %v", out)
	}
	sn := h.Read(snippet)
	for _, want := range []string{"listen 443 quic;", "http3 on;", "quic_retry on;", `add_header Alt-Svc 'h3=":443"; ma=86400' always;`} {
		if !strings.Contains(sn, want) {
			t.Errorf("snippet lacks %q:\n%s", want, sn)
		}
	}
	site, _ := os.ReadFile(vh)
	tls := tlsprofile.Include(h.Env)
	if !strings.Contains(string(site), tls+Include(h.Env)) || strings.Count(string(site), Include(h.Env)) != 1 {
		t.Errorf("the website must include the snippet once, right after the TLS profile:\n%s", site)
	}
	def := h.Read(strings.TrimPrefix(defaultServerFile(h.Env), h.Base))
	if !strings.Contains(def, "listen 443 quic reuseport default_server;") || !strings.Contains(def, "ssl_reject_handshake on;") {
		t.Errorf("default server:\n%s", def)
	}
	if !h.Exists(strings.TrimPrefix(defaultServerLink(h.Env), h.Base)) {
		t.Error("the default server is not enabled")
	}
	if !Enabled(h.Env) {
		t.Error("the choice was not remembered")
	}

	// Again: nothing is added twice.
	if out, _ = call(t, r, "webserver.http3_set", `{"enabled":true}`); out["migrated_websites"].(float64) != 0 {
		t.Errorf("a second run migrated %v websites", out["migrated_websites"])
	}
	if b, _ := os.ReadFile(vh); strings.Count(string(b), Include(h.Env)) != 1 {
		t.Error("the include was added twice")
	}

	// Off: the snippet is empty (the websites keep their include), the default server is gone.
	if out, err = call(t, r, "webserver.http3_set", `{"enabled":false}`); err != nil || out["enabled"] != false {
		t.Fatalf("off: %v %v", out, err)
	}
	if sn = h.Read(snippet); strings.Contains(sn, "quic") || strings.Contains(sn, "Alt-Svc") {
		t.Errorf("the snippet still serves HTTP/3:\n%s", sn)
	}
	if h.Exists(strings.TrimPrefix(defaultServerFile(h.Env), h.Base)) || h.Exists(strings.TrimPrefix(defaultServerLink(h.Env), h.Base)) {
		t.Error("the default server was kept")
	}
	if Enabled(h.Env) {
		t.Error("still remembered as on")
	}
}

func TestAFailedNginxCheckPutsEverythingBack(t *testing.T) {
	h, r, vh := setup(t)
	nginxIs(h, "1.26.1", "--with-http_v3_module")
	before, _ := os.ReadFile(vh)
	h.Fail["nginx -t"] = "nginx: [emerg] unknown directive \"quic_retry\""
	if _, err := call(t, r, "webserver.http3_set", `{"enabled":true}`); err == nil {
		t.Fatal("a rejected configuration was accepted")
	}
	after, _ := os.ReadFile(vh)
	if string(after) != string(before) {
		t.Errorf("the website changed:\n%s", after)
	}
	if Enabled(h.Env) || h.Exists(strings.TrimPrefix(defaultServerFile(h.Env), h.Base)) {
		t.Error("state or default server left behind after the rollback")
	}
}

func TestApacheCannotServeHTTP3(t *testing.T) {
	h, r, _ := setup(t)
	nginxIs(h, "1.26.1", "--with-http_v3_module")
	h.Env.Web = apacheStub{}
	if _, err := call(t, r, "webserver.http3_set", `{"enabled":true}`); err == nil || !strings.Contains(err.Error(), "Apache") {
		t.Fatalf("got %v", err)
	}
	st, _ := call(t, r, "webserver.http3", `{}`)
	if st["supported"] != false {
		t.Errorf("status: %v", st)
	}
}

func TestAnExistingWebsiteWithoutTheTLSIncludeIsLeftAlone(t *testing.T) {
	tls := "    include /etc/nginx/nimvor-tls.conf;\n"
	conf := "server {\n    listen 443 ssl;\n    ssl_protocols TLSv1.2;\n}\n"
	if got, changed := addInclude(conf, tls, "    include /etc/nginx/nimvor-http3.conf;\n"); changed || got != conf {
		t.Errorf("a legacy website was edited:\n%s", got)
	}
}

type apacheStub struct{}

func (apacheStub) ID() string                               { return "apache" }
func (apacheStub) Unit(*hostEnv) string                     { return "x" }
func (apacheStub) Test(context.Context, *hostEnv) error     { return nil }
func (apacheStub) Precheck(context.Context, *hostEnv) error { return nil }
func (apacheStub) Reload(context.Context, *hostEnv) error   { return nil }

type hostEnv = host.Env

// With SELinux on, the web server is allowed UDP 443 before Nginx is asked to listen on it.
func TestSELinuxIsToldAboutUDP443WhenItIsOn(t *testing.T) {
	h, r, _ := setup(t)
	nginxIs(h, "1.26.1", "--with-http_v3_module")
	prev := h.Respond
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "getenforce" {
			return "Enforcing", nil, true
		}
		return prev(id, args)
	}
	if _, err := call(t, r, "webserver.http3_set", `{"enabled":true}`); err != nil {
		t.Fatal(err)
	}
	if !h.Runner.Called("semanage port -a -t http_port_t -p udp 443") {
		t.Errorf("SELinux was not told; calls: %v", h.Runner.Calls)
	}
}
