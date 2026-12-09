package sites

import (
	"fmt"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"path/filepath"
	"sort"
	"strings"
	"sync"
	"testing"
	"time"
)

// A real Nginx in front of real local backends: the pool must spread requests, skip a backend that stopped answering without failing any
// request, use a backup only when the others are down, and let a recovered backend back in.

type fakeBackend struct {
	name string
	srv  *httptest.Server
	addr string
	mu   sync.Mutex
	hits int
	conn int // connections Nginx opened to this backend
}

func startBackend(t *testing.T, name string) *fakeBackend {
	t.Helper()
	b := &fakeBackend{name: name}
	h := http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		b.mu.Lock()
		b.hits++
		b.mu.Unlock()
		fmt.Fprint(w, name)
	})
	b.srv = httptest.NewUnstartedServer(h)
	b.srv.Config.ConnState = func(_ net.Conn, st http.ConnState) {
		if st == http.StateNew {
			b.mu.Lock()
			b.conn++
			b.mu.Unlock()
		}
	}
	b.srv.Start()
	b.addr = strings.TrimPrefix(b.srv.URL, "http://")
	t.Cleanup(b.srv.Close)
	return b
}

// stop makes the port refuse connections; start listens on the same port again.
func (b *fakeBackend) stop() { b.srv.Close() }
func (b *fakeBackend) start(t *testing.T) {
	t.Helper()
	l, err := net.Listen("tcp", b.addr)
	if err != nil {
		t.Fatalf("listen again on %s: %v", b.addr, err)
	}
	b.srv = httptest.NewUnstartedServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { fmt.Fprint(w, b.name) }))
	b.srv.Listener.Close()
	b.srv.Listener = l
	b.srv.Start()
}

func freePort(t *testing.T) int {
	t.Helper()
	l, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer l.Close()
	return l.Addr().(*net.TCPAddr).Port
}

// runNginx starts a real Nginx with the website's configuration on a free port and returns the port.
func runNginx(t *testing.T, s Spec) int {
	t.Helper()
	bin, err := exec.LookPath("nginx")
	if err != nil {
		t.Skip("nginx is not installed")
	}
	dir := t.TempDir()
	port := freePort(t)
	if err := s.Normalize("/home/nimvor", dir); err != nil {
		t.Fatal(err)
	}
	site := RenderNginx(s, Layout{LogDir: dir, ACMERoot: dir})
	site = strings.Replace(site, "listen 80;", fmt.Sprintf("listen 127.0.0.1:%d;", port), 1)
	site = strings.Replace(site, "listen [::]:80;", "", 1)
	conf := "daemon off;\npid " + dir + "/n.pid;\nerror_log " + dir + "/e.log;\nevents {}\nhttp {\n access_log off;\n client_body_temp_path " + dir + "/b; proxy_temp_path " + dir + "/p; fastcgi_temp_path " + dir + "/f; uwsgi_temp_path " + dir + "/u; scgi_temp_path " + dir + "/s;\n" +
		RenderProxyMap() + site + "}\n"
	cf := filepath.Join(dir, "n.conf")
	os.WriteFile(cf, []byte(conf), 0o644)
	if out, err := exec.Command(bin, "-t", "-c", cf, "-p", dir).CombinedOutput(); err != nil {
		t.Fatalf("nginx -t: %s\n%s", out, conf)
	}
	cmd := exec.Command(bin, "-c", cf, "-p", dir)
	if err := cmd.Start(); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { cmd.Process.Kill(); cmd.Wait() })
	for i := 0; i < 50; i++ {
		if c, err := net.Dial("tcp", fmt.Sprintf("127.0.0.1:%d", port)); err == nil {
			c.Close()
			return port
		}
		time.Sleep(100 * time.Millisecond)
	}
	b, _ := os.ReadFile(filepath.Join(dir, "e.log"))
	t.Fatalf("nginx did not start: %s", b)
	return 0
}

// askSite asks the website n times and counts which backend answered; status codes other than 200 are counted under "HTTP <code>".
func askSite(t *testing.T, port int, domain string, n int) map[string]int {
	t.Helper()
	got := map[string]int{}
	cl := &http.Client{Timeout: 10 * time.Second}
	for i := 0; i < n; i++ {
		req, _ := http.NewRequest("GET", fmt.Sprintf("http://127.0.0.1:%d/", port), nil)
		req.Host = domain
		req.Close = true // a fresh connection each time, so Nginx decides every time
		resp, err := cl.Do(req)
		if err != nil {
			got["error"]++
			continue
		}
		body, _ := io.ReadAll(resp.Body)
		resp.Body.Close()
		if resp.StatusCode != 200 {
			got[fmt.Sprintf("HTTP %d", resp.StatusCode)]++
			continue
		}
		got[string(body)]++
	}
	return got
}

func summary(m map[string]int) string {
	var k []string
	for name, n := range m {
		k = append(k, fmt.Sprintf("%s=%d", name, n))
	}
	sort.Strings(k)
	return strings.Join(k, " ")
}

func poolOf(method string, backends ...*fakeBackend) Spec {
	var servers []UpstreamServer
	for i, b := range backends {
		servers = append(servers, UpstreamServer{Addr: b.addr, Backup: i == len(backends)-1 && len(backends) > 2})
	}
	return Spec{Domain: "pool.test", User: "pool", Root: "/home/nimvor/pool.test", DocumentRoot: "/home/nimvor/pool.test/public_html", Kind: "proxy", ProxyPass: "http://" + backends[0].addr, Enabled: true,
		Upstream: &UpstreamPool{Servers: servers, Method: method, MaxFails: 1, FailTimeout: 5, Keepalive: 4}}
}

func TestPoolSpreadsFailsOverAndRecovers(t *testing.T) {
	a, b, backup := startBackend(t, "A"), startBackend(t, "B"), startBackend(t, "BACKUP")
	port := runNginx(t, poolOf("round_robin", a, b, backup))

	// 1. Requests are shared by the two normal backends and never reach the backup.
	got := askSite(t, port, "pool.test", 20)
	if got["A"] != 10 || got["B"] != 10 || len(got) != 2 {
		t.Fatalf("round robin over A and B: %s", summary(got))
	}

	// 2. A stops: nothing fails, B answers everything (the first request that meets the dead one is repeated on the next backend).
	a.stop()
	got = askSite(t, port, "pool.test", 20)
	if got["B"] != 20 || len(got) != 1 {
		t.Fatalf("with A down every request must be answered by B: %s", summary(got))
	}

	// 3. B stops as well: the backup takes over.
	b.stop()
	got = askSite(t, port, "pool.test", 10)
	if got["BACKUP"] != 10 || len(got) != 1 {
		t.Fatalf("with A and B down the backup must answer: %s", summary(got))
	}

	// 4. Both come back: after the skip time (FailTimeout 5 s) they take requests again and the backup rests.
	a.start(t)
	b.start(t)
	time.Sleep(6 * time.Second)
	got = askSite(t, port, "pool.test", 20)
	// Nginx's weighted round robin does not alternate strictly right after a recovery: both must take a fair share and the backup none.
	if got["A"] < 6 || got["B"] < 6 || got["BACKUP"] != 0 || got["A"]+got["B"] != 20 {
		t.Fatalf("recovered backends must share the requests again: %s", summary(got))
	}
}

func TestPoolWeightsAndStickyVisitor(t *testing.T) {
	a, b := startBackend(t, "A"), startBackend(t, "B")
	s := poolOf("round_robin", a, b)
	s.Upstream.Servers[0].Weight = 3
	port := runNginx(t, s)
	got := askSite(t, port, "pool.test", 40)
	if got["A"] != 30 || got["B"] != 10 {
		t.Fatalf("weight 3 against 1 over 40 requests must give 30 and 10: %s", summary(got))
	}

	a2, b2 := startBackend(t, "A"), startBackend(t, "B")
	port = runNginx(t, poolOf("ip_hash", a2, b2))
	got = askSite(t, port, "pool.test", 20)
	if len(got) != 1 {
		t.Fatalf("a visitor must stay on one backend: %s", summary(got))
	}
}

// With "keepalive" set, Nginx must reuse its connections to a backend instead of opening one per request.
func TestPoolReusesConnectionsToTheBackends(t *testing.T) {
	a, b := startBackend(t, "A"), startBackend(t, "B")
	port := runNginx(t, poolOf("round_robin", a, b))
	got := askSite(t, port, "pool.test", 40)
	if got["A"]+got["B"] != 40 {
		t.Fatalf("all requests must be answered: %s", summary(got))
	}
	a.mu.Lock()
	b.mu.Lock()
	defer a.mu.Unlock()
	defer b.mu.Unlock()
	if a.conn+b.conn > 8 {
		t.Fatalf("40 requests opened %d connections to the backends; they should be reused (keepalive 4)", a.conn+b.conn)
	}
}
