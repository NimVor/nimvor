package sites

import (
	"context"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/NimVor/nimvor/agent/internal/testhost"
)

func poolSpec() Spec {
	return Spec{Domain: "app.test", User: "app", Root: "/home/nimvor/app.test", DocumentRoot: "/home/nimvor/app.test/public_html", Kind: "proxy", ProxyPass: "http://127.0.0.1:3001/api", Enabled: true,
		Upstream: &UpstreamPool{Servers: []UpstreamServer{{Addr: "127.0.0.1:3001", Weight: 2}, {Addr: "127.0.0.1:3002"}, {Addr: "127.0.0.1:3003", Backup: true}}, Method: "least_conn", MaxFails: 2, FailTimeout: 20, Keepalive: 8}}
}

func TestAPoolIsCheckedAndDefaulted(t *testing.T) {
	s := poolSpec()
	if err := s.Normalize("/home/nimvor", t.TempDir()); err != nil {
		t.Fatal(err)
	}
	bad := map[string]func(*Spec){
		"a non-local backend":      func(s *Spec) { s.Upstream.Servers[0].Addr = "203.0.113.5:3000" },
		"a host name":              func(s *Spec) { s.Upstream.Servers[0].Addr = "evil.example:3000" },
		"a duplicate":              func(s *Spec) { s.Upstream.Servers[1].Addr = "127.0.0.1:3001" },
		"only backups":             func(s *Spec) { s.Upstream.Servers = []UpstreamServer{{Addr: "127.0.0.1:3001", Backup: true}} },
		"no backends":              func(s *Spec) { s.Upstream.Servers = nil },
		"an unknown method":        func(s *Spec) { s.Upstream.Method = "random_two" },
		"ip_hash with a backup":    func(s *Spec) { s.Upstream.Method = "ip_hash" },
		"a weight of 0 is default": nil,
		"a silly weight":           func(s *Spec) { s.Upstream.Servers[0].Weight = 1000 },
		"max_fails":                func(s *Spec) { s.Upstream.MaxFails = 99 },
		"fail_timeout":             func(s *Spec) { s.Upstream.FailTimeout = 1 },
		"a health path with space": func(s *Spec) { s.Upstream.HealthPath = "/a b" },
	}
	for name, mutate := range bad {
		if mutate == nil {
			continue
		}
		x := poolSpec()
		mutate(&x)
		if err := x.Normalize("/home/nimvor", t.TempDir()); err == nil {
			t.Errorf("accepted %s", name)
		}
	}
	d := poolSpec()
	d.Upstream = &UpstreamPool{Servers: []UpstreamServer{{Addr: "127.0.0.1:3001"}, {Addr: "[::1]:3002"}}}
	if err := d.Normalize("/home/nimvor", t.TempDir()); err != nil {
		t.Fatal(err)
	}
	if u := d.Upstream; u.Method != "round_robin" || u.MaxFails != 3 || u.FailTimeout != 30 || u.Servers[0].Weight != 1 {
		t.Errorf("defaults: %+v", u)
	}
	php := spec()
	php.Upstream = poolSpec().Upstream
	php.Normalize("/home/nimvor", t.TempDir())
	if php.Upstream != nil {
		t.Error("a PHP website kept a pool")
	}
}

// A website served from "/" whose application lives under a path (a Tomcat context) must keep its paths and its session cookie.
func TestAPathTargetKeepsPathsAndCookies(t *testing.T) {
	s := poolSpec()
	s.Upstream = nil
	s.ProxyPass = "http://127.0.0.1:8080/shop"
	s.Normalize("/home/nimvor", t.TempDir())
	conf := RenderNginx(s, Layout{})
	for _, want := range []string{"proxy_pass http://127.0.0.1:8080/shop/;", "proxy_cookie_path /shop/ /;", "proxy_cookie_path /shop /;"} {
		if !strings.Contains(conf, want) {
			t.Errorf("lacks %q:\n%s", want, conf)
		}
	}
	root := poolSpec()
	root.Upstream = nil
	root.ProxyPass = "http://127.0.0.1:8080"
	if c := RenderNginx(root, Layout{}); strings.Contains(c, "proxy_cookie_path") {
		t.Errorf("a target without a path needs no cookie rewrite:\n%s", c)
	}
	p := preview(t, testhost.New(t), s)
	if !strings.Contains(p.Conf, "ProxyPassReverseCookiePath /shop /") {
		t.Errorf("Apache lacks the cookie rewrite:\n%s", p.Conf)
	}
}

func TestNginxBalancesOverThePoolAndRetriesOnTheNextBackend(t *testing.T) {
	s := poolSpec()
	s.Normalize("/home/nimvor", t.TempDir())
	conf := RenderNginx(s, Layout{})
	for _, want := range []string{
		"upstream " + upstreamName("app.test") + " {", "    least_conn;", "server 127.0.0.1:3001 weight=2 max_fails=2 fail_timeout=20s;", "server 127.0.0.1:3003 weight=1 max_fails=2 fail_timeout=20s backup;", "keepalive 8;",
		"proxy_pass http://" + upstreamName("app.test") + "/api/;", "proxy_next_upstream error timeout http_502 http_503 http_504;", "proxy_next_upstream_tries 3;",
	} {
		if !strings.Contains(conf, want) {
			t.Errorf("lacks %q:\n%s", want, conf)
		}
	}
	one := poolSpec()
	one.Upstream = nil
	if c := RenderNginx(one, Layout{}); strings.Contains(c, "upstream ") || !strings.Contains(c, "proxy_pass http://127.0.0.1:3001/api/;") {
		t.Errorf("a website without a pool must be rendered as before:\n%s", c)
	}
	single := poolSpec()
	single.Upstream = &UpstreamPool{Servers: []UpstreamServer{{Addr: "127.0.0.1:3001"}}}
	single.Normalize("/home/nimvor", t.TempDir())
	if c := RenderNginx(single, Layout{}); strings.Contains(c, "upstream ") {
		t.Error("a pool of one is just the website's target")
	}
}

// The generated file must be one a real Nginx accepts.
func TestNginxAcceptsThePoolConfiguration(t *testing.T) {
	bin, err := exec.LookPath("nginx")
	if err != nil {
		t.Skip("nginx is not installed")
	}
	dir := t.TempDir()
	s := poolSpec()
	s.Normalize("/home/nimvor", dir)
	conf := "pid " + dir + "/n.pid;\nerror_log " + dir + "/e.log;\nevents {}\nhttp {\n access_log off;\n client_body_temp_path " + dir + "/b; proxy_temp_path " + dir + "/p; fastcgi_temp_path " + dir + "/f; uwsgi_temp_path " + dir + "/u; scgi_temp_path " + dir + "/s;\n" +
		RenderProxyMap() + RenderNginx(s, Layout{LogDir: dir, ACMERoot: dir}) + "}\n"
	os.WriteFile(filepath.Join(dir, "n.conf"), []byte(conf), 0o644)
	out, err := exec.Command(bin, "-t", "-c", filepath.Join(dir, "n.conf"), "-p", dir).CombinedOutput()
	if err != nil {
		// The generated site listens on port 80, which only root may bind; the configuration itself was read ("syntax is ok").
		if os.Geteuid() != 0 && strings.Contains(string(out), "syntax is ok") && strings.Contains(string(out), "Permission denied") {
			t.Skip("syntax is ok; binding port 80 needs root")
		}
		t.Fatalf("nginx -t: %s\n%s", out, conf)
	}
}

func TestApacheBalancesThePoolAndSaysWhatDiffers(t *testing.T) {
	h := testhost.New(t)
	s := poolSpec()
	p := preview(t, h, s)
	for _, want := range []string{`<Proxy "balancer://` + upstreamName("app.test") + `">`, `BalancerMember "http://127.0.0.1:3001" loadfactor=2 retry=20`, `BalancerMember "http://127.0.0.1:3003" loadfactor=1 retry=20 status=+H`, "ProxySet lbmethod=bybusyness", "ProxyPass / balancer://" + upstreamName("app.test") + "/api/"} {
		if !strings.Contains(p.Conf, want) {
			t.Errorf("lacks %q:\n%s", want, p.Conf)
		}
	}
	for _, mod := range []string{"proxy_balancer", "lbmethod_bybusyness", "slotmem_shm"} {
		found := false
		for _, m := range p.Modules {
			found = found || m == mod
		}
		if !found {
			t.Errorf("module %s missing: %v", mod, p.Modules)
		}
	}
	if !strings.Contains(strings.Join(findings(p, "review"), ","), "Upstream pool") {
		t.Errorf("findings: %+v", p.Findings)
	}
	s.Upstream.Method = "ip_hash"
	s.Upstream.Servers[2].Backup = false
	if q := preview(t, h, s); !strings.Contains(strings.Join(findings(q, "changed"), ","), "Upstream pool") || !strings.Contains(q.Conf, "lbmethod=byrequests") {
		t.Errorf("ip_hash must be said to change: %+v", q.Findings)
	}
}

// ...and a real Apache accepts the balancer.
func TestApacheAcceptsThePoolConfiguration(t *testing.T) {
	bin, err := exec.LookPath("apache2")
	if err != nil {
		t.Skip("apache2 is not installed")
	}
	mods := "/usr/lib/apache2/modules"
	if _, err := os.Stat(filepath.Join(mods, "mod_proxy_balancer.so")); err != nil {
		t.Skip("mod_proxy_balancer is not installed")
	}
	h := testhost.New(t)
	s := poolSpec()
	p := preview(t, h, s)
	dir := t.TempDir()
	os.MkdirAll(filepath.Join(dir, "run"), 0o755)
	var c strings.Builder
	c.WriteString("ServerRoot " + dir + "\nServerName localhost\nPidFile " + dir + "/run/a.pid\nDefaultRuntimeDir " + dir + "/run\nMutex file:" + dir + "/run default\nErrorLog " + dir + "/e.log\nListen 127.0.0.1:18095\nTypesConfig /etc/mime.types\n")
	for _, m := range []string{"authz_core", "dir", "mime", "proxy", "proxy_http", "proxy_balancer", "slotmem_shm", "lbmethod_bybusyness", "lbmethod_byrequests", "headers", "rewrite", "alias", "setenvif", "expires", "proxy_wstunnel"} {
		if m == "mpm_event" {
			continue
		}
		c.WriteString("LoadModule " + m + "_module " + mods + "/mod_" + m + ".so\n")
	}
	c.WriteString("LoadModule mpm_event_module " + mods + "/mod_mpm_event.so\n")
	conf := strings.ReplaceAll(p.Conf, "/home/nimvor/app.test/logs", dir)
	conf = strings.ReplaceAll(conf, "/home/nimvor/app.test/public_html", dir)
	c.WriteString(conf)
	file := filepath.Join(dir, "httpd.conf")
	os.WriteFile(file, []byte(c.String()), 0o644)
	if out, err := exec.Command(bin, "-t", "-f", file).CombinedOutput(); err != nil || !strings.Contains(string(out), "Syntax OK") {
		t.Fatalf("apache2 -t: %v %s\n%s", err, out, c.String())
	}
}

func TestTheOnDemandCheckSeesWhichBackendsAnswer(t *testing.T) {
	good := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/health" {
			w.WriteHeader(200)
			return
		}
		w.WriteHeader(404)
	}))
	defer good.Close()
	sick := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { w.WriteHeader(500) }))
	defer sick.Close()
	dead, _ := net.Listen("tcp", "127.0.0.1:0")
	deadAddr := dead.Addr().String()
	dead.Close()
	r := checkUpstreams(context.Background(), []string{good.Listener.Addr().String(), sick.Listener.Addr().String(), deadAddr}, "/health")
	if !r[0].Up || r[0].Status != 200 {
		t.Errorf("a healthy backend: %+v", r[0])
	}
	if r[1].Up || r[1].Status != 500 || !strings.Contains(r[1].Error, "answered 500") {
		t.Errorf("a backend that answers 500: %+v", r[1])
	}
	if r[2].Up || !strings.Contains(r[2].Error, "nothing is listening") {
		t.Errorf("a dead backend: %+v", r[2])
	}
	// Without a path only the connection counts: even the sick backend accepts one.
	if r = checkUpstreams(context.Background(), []string{sick.Listener.Addr().String()}, ""); !r[0].Up {
		t.Errorf("connection only: %+v", r[0])
	}
}

func TestAnHTTPSLoopbackTargetIsAcceptedRenderedAndNeverCombinedWithAPool(t *testing.T) {
	mk := func(target string) Spec {
		s := poolSpec()
		s.Upstream = nil
		s.ProxyPass = target
		return s
	}
	for _, ok := range []string{"https://127.0.0.1:8443", "https://localhost:9443/app", "http://127.0.0.1:3000"} {
		s := mk(ok)
		if err := s.Normalize("/home/nimvor", t.TempDir()); err != nil {
			t.Errorf("%s refused: %v", ok, err)
		}
	}
	for _, bad := range []string{"https://203.0.113.5:443", "https://evil.example:443", "https://127.0.0.1", "ftp://127.0.0.1:21", "https://127.0.0.1:8443;id", "https://127.0.0.1:8443/a b"} {
		s := mk(bad)
		if err := s.Normalize("/home/nimvor", t.TempDir()); err == nil {
			t.Errorf("%s accepted", bad)
		}
	}
	s := mk("https://127.0.0.1:8443/app")
	s.Normalize("/home/nimvor", t.TempDir())
	conf := RenderNginx(s, Layout{})
	for _, want := range []string{"proxy_pass https://127.0.0.1:8443/app/;", "proxy_ssl_verify off;", "proxy_ssl_server_name on;", "proxy_set_header Upgrade $http_upgrade;", "proxy_cookie_path /app/ /;"} {
		if !strings.Contains(conf, want) {
			t.Errorf("lacks %q:\n%s", want, conf)
		}
	}
	if plain := mk("http://127.0.0.1:3000"); strings.Contains(RenderNginx(plain, Layout{}), "proxy_ssl") {
		t.Error("a plain http target got TLS settings")
	}
	pool := poolSpec()
	pool.ProxyPass = "https://127.0.0.1:8443"
	if err := pool.Normalize("/home/nimvor", t.TempDir()); err == nil {
		t.Error("an https target with a pool was accepted")
	}
}

func TestApacheGetsTheSameHTTPSTargetWithWebSocketsOverTLS(t *testing.T) {
	h := testhost.New(t)
	s := Spec{Domain: "app.test", User: "app", Kind: "proxy", ProxyPass: "https://127.0.0.1:8443", Enabled: true}
	p := preview(t, h, s)
	for _, want := range []string{"SSLProxyEngine on", "SSLProxyVerify none", "SSLProxyCheckPeerName off", "ProxyPass / https://127.0.0.1:8443/", "RewriteRule ^/?(.*) wss://127.0.0.1:8443/$1 [P,L]"} {
		if !strings.Contains(p.Conf, want) {
			t.Errorf("lacks %q:\n%s", want, p.Conf)
		}
	}
	plain := preview(t, h, Spec{Domain: "app.test", User: "app", Kind: "proxy", ProxyPass: "http://127.0.0.1:8080", Enabled: true})
	if strings.Contains(plain.Conf, "SSLProxy") {
		t.Error("a plain http target got SSLProxy settings")
	}
}

func TestNginxAcceptsAnHTTPSTargetAndReachesAnHTTPSBackendWithASelfSignedCertificate(t *testing.T) {
	bin, err := exec.LookPath("nginx")
	if err != nil {
		t.Skip("nginx is not installed")
	}
	backend := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Write([]byte("hello over tls from " + r.URL.Path))
	}))
	defer backend.Close()
	dir := t.TempDir()
	s := poolSpec()
	s.Upstream = nil
	s.ProxyPass = strings.Replace(backend.URL, "127.0.0.1", "127.0.0.1", 1)
	s.Normalize("/home/nimvor", dir)
	front, _ := net.Listen("tcp", "127.0.0.1:0")
	port := front.Addr().(*net.TCPAddr).Port
	front.Close()
	site := strings.Replace(RenderNginx(s, Layout{LogDir: dir, ACMERoot: dir}), "listen 80;", "listen 127.0.0.1:"+itoa(port)+";", 1)
	if !strings.Contains(site, itoa(port)) {
		t.Skip("the generated site does not listen on a plain 'listen 80;' line in this layout")
	}
	conf := "pid " + dir + "/n.pid;\nerror_log " + dir + "/e.log;\nevents {}\nhttp {\n access_log off;\n client_body_temp_path " + dir + "/b; proxy_temp_path " + dir + "/p; fastcgi_temp_path " + dir + "/f; uwsgi_temp_path " + dir + "/u; scgi_temp_path " + dir + "/s;\n" + RenderProxyMap() + site + "}\n"
	os.WriteFile(filepath.Join(dir, "n.conf"), []byte(conf), 0o644)
	if out, err := exec.Command(bin, "-t", "-c", filepath.Join(dir, "n.conf"), "-p", dir).CombinedOutput(); err != nil {
		if os.Geteuid() != 0 && strings.Contains(string(out), "Permission denied") {
			t.Skip("needs root")
		}
		t.Fatalf("nginx -t: %s\n%s", out, conf)
	}
	cmd := exec.Command(bin, "-c", filepath.Join(dir, "n.conf"), "-p", dir)
	if err := cmd.Start(); err != nil {
		t.Skip(err)
	}
	defer func() { cmd.Process.Kill(); cmd.Wait() }()
	var body string
	for i := 0; i < 50; i++ {
		req, _ := http.NewRequest("GET", "http://127.0.0.1:"+itoa(port)+"/x", nil)
		req.Host = "app.test"
		if resp, err := http.DefaultClient.Do(req); err == nil {
			b := make([]byte, 200)
			n, _ := resp.Body.Read(b)
			resp.Body.Close()
			body = string(b[:n])
			break
		}
		time.Sleep(100 * time.Millisecond)
	}
	if !strings.Contains(body, "hello over tls from /x") {
		t.Fatalf("answer: %q\n%s", body, conf)
	}
}

func itoa(n int) string { return strconv.Itoa(n) }
