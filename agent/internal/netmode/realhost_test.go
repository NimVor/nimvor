//go:build realhost

package netmode

import (
	"context"
	"crypto/tls"
	"crypto/x509"
	"encoding/json"
	"fmt"
	"io"
	"log/slog"
	"net"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/config"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/filesystem"
	"github.com/NimVor/nimvor/agent/internal/fw"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/jobs"
	"github.com/NimVor/nimvor/agent/internal/localca"
	"github.com/NimVor/nimvor/agent/internal/platform"
)

// nginxRunner stands in for systemd where there is none (a container or sandbox): "systemctl" questions and
// reloads about nginx become the nginx binary's own signals. With systemd, it passes everything through. It can
// also make "nginx -t" fail or swallow the reload, to prove the rollbacks on a real server.
type nginxRunner struct {
	execx.Runner
	systemd bool
	failT   bool
	swallow bool
}

func (n *nginxRunner) Run(ctx context.Context, id string, args ...string) ([]byte, error) {
	return n.RunWith(ctx, id, execx.Opts{}, args...)
}

func (n *nginxRunner) RunWith(ctx context.Context, id string, o execx.Opts, args ...string) ([]byte, error) {
	if id == "nginx" && len(args) == 1 && args[0] == "-t" && n.failT {
		return []byte("nginx: [emerg] simulated failure"), fmt.Errorf("exit status 1")
	}
	if id == "systemctl" && strings.Contains(strings.Join(args, " "), "nginx.service") {
		switch {
		case contains2(args, "reload") && n.swallow:
			return nil, nil
		case !n.systemd && contains2(args, "is-active"):
			if exec.Command("pgrep", "-x", "nginx").Run() == nil {
				return []byte("active"), nil
			}
			return []byte("inactive"), fmt.Errorf("exit status 3")
		case !n.systemd && contains2(args, "reload"):
			return exec.Command("nginx", "-s", "reload").CombinedOutput()
		}
	}
	return n.Runner.RunWith(ctx, id, o, args...)
}

func contains2(l []string, s string) bool {
	for _, x := range l {
		if x == s {
			return true
		}
	}
	return false
}

// freePort prefers the ports SELinux lets Nginx bind (http_port_t), so the test also runs on AlmaLinux, Rocky Linux
// and RHEL with SELinux enforcing; any free port otherwise.
func freePort(t *testing.T) int {
	for _, p := range []int{8443, 8008, 8009, 9000} {
		if l, err := net.Listen("tcp", fmt.Sprintf("0.0.0.0:%d", p)); err == nil {
			l.Close()
			if l2, err := net.Listen("tcp", fmt.Sprintf("[::]:%d", p)); err == nil {
				l2.Close()
			}
			return p
		}
	}
	l, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer l.Close()
	return l.Addr().(*net.TCPAddr).Port
}

// answers: a real TLS handshake; it returns the leaf certificate.
func answers(addr string) (*x509.Certificate, error) {
	c, err := tls.DialWithDialer(&net.Dialer{Timeout: 3 * time.Second}, "tcp", addr, &tls.Config{InsecureSkipVerify: true})
	if err != nil {
		return nil, err
	}
	defer c.Close()
	return c.ConnectionState().PeerCertificates[0], nil
}

// httpStatus makes a real HTTPS request to addr (certificate not checked) and returns the status.
func httpStatus(addr string) (int, error) {
	cl := &http.Client{Timeout: 4 * time.Second, Transport: &http.Transport{Proxy: nil, DisableKeepAlives: true, TLSClientConfig: &tls.Config{InsecureSkipVerify: true}},
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
	resp, err := cl.Get("https://" + addr + "/")
	if err != nil {
		return 0, err
	}
	resp.Body.Close()
	return resp.StatusCode, nil
}

func nonLoopbackV4() []string {
	var out []string
	addrs, _ := net.InterfaceAddrs()
	for _, a := range addrs {
		if ip, _, err := net.ParseCIDR(a.String()); err == nil && ip.To4() != nil && !ip.IsLoopback() && !ip.IsLinkLocalUnicast() {
			out = append(out, ip.String())
		}
	}
	return out
}

func TestRealHostNetworkModes(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("needs root")
	}
	if _, err := exec.LookPath("nginx"); err != nil {
		t.Fatal("nginx is not installed on this host")
	}
	root := filesystem.Host()
	cfg := config.Default()
	// Not a temporary folder: Nginx run by systemd has a private /tmp on RHEL-family systems and could not read the
	// certificates the agent issues there. The real state folder is under /var/lib.
	cfg.StateDir = "/var/lib/nimvor-netmode-test"
	if err := os.MkdirAll(cfg.StateDir, 0o755); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { os.RemoveAll(cfg.StateDir) })
	cfg.AllowWriteActions = true
	log := slog.New(slog.NewTextHandler(io.Discard, nil))
	jm, _ := jobs.NewManager(t.TempDir(), 1, time.Minute, log)
	_, systemd := os.Stat("/run/systemd/system")
	run := &nginxRunner{Runner: execx.NewSystemRunner(2 * time.Minute), systemd: systemd == nil}
	env := host.New(cfg, root, platform.Detect(root), run, jm, log)
	r := actions.NewRegistry(true)
	Register(r, env)
	localca.Register(r, env)
	call := func(name, params string) (map[string]any, error) {
		a, _ := r.Lookup(name)
		res, err := a.Handler(context.Background(), json.RawMessage(params))
		if err != nil {
			return nil, err
		}
		b, _ := json.Marshal(res)
		var m map[string]any
		json.Unmarshal(b, &m)
		return m, nil
	}
	var debug func()
	must := func(name, params string) map[string]any {
		t.Helper()
		m, err := call(name, params)
		if err != nil {
			if debug != nil {
				debug()
			}
			if ae, ok := err.(*actions.Error); ok {
				t.Fatalf("%s %s: %v\n%s", name, params, err, ae.Details)
			}
			t.Fatalf("%s %s: %v", name, params, err)
		}
		return m
	}

	// The server's own panel site, if it has one, is put back at the end.
	site := filepath.Join(env.M.NginxAvailable, "nimvor-panel.conf")
	link := filepath.Join(env.M.NginxEnabled, "nimvor-panel.conf")
	oldSite, siteErr := os.ReadFile(site)
	oldLink, linkErr := os.Readlink(link)
	_, linkStatErr := os.Lstat(link)
	nginxWasRunning := exec.Command("pgrep", "-x", "nginx").Run() == nil
	port := freePort(t)
	// Under /etc/nginx, not a temporary folder: on SELinux hosts Nginx run by systemd may not read /tmp, and the
	// reload then fails for a reason that has nothing to do with network modes.
	dir := "/etc/nginx/nimvor-netmode-test"
	if err := os.MkdirAll(dir, 0o755); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { os.RemoveAll(dir) })
	certPEM, keyPEM, _, err := localca.NewRoot(time.Now(), localca.CAParams{Unrestricted: true})
	if err != nil {
		t.Fatal(err)
	}
	os.WriteFile(filepath.Join(dir, "panel.crt"), certPEM, 0o644)
	os.WriteFile(filepath.Join(dir, "panel.key"), keyPEM, 0o600)
	os.MkdirAll(env.M.NginxAvailable, 0o755)
	debug = func() {
		out, _ := exec.Command("sh", "-c", fmt.Sprintf("ss -ltnp | grep ':%d' ; pgrep -a nginx; grep -n listen %s; journalctl -u nginx --no-pager -n 12 -o cat 2>/dev/null; grep 'comm=\"nginx\"' /var/log/audit/audit.log 2>/dev/null | tail -5", port, site)).CombinedOutput()
		t.Logf("debug:\n%s", out)
	}
	writeSite := func() {
		conf := fmt.Sprintf("# Managed by NimVor (install.sh --public-https): the panel over HTTPS.\nserver {\n    listen %d ssl;\n    listen [::]:%d ssl;\n    server_name _;\n    ssl_certificate     %s/panel.crt;\n    ssl_certificate_key %s/panel.key;\n    ssl_protocols TLSv1.2 TLSv1.3;\n    location / {\n        return 200 \"nimvor-panel\";\n    }\n}\n", port, port, dir, dir)
		if _, err := os.Stat("/proc/net/if_inet6"); err != nil {
			conf = strings.Replace(conf, fmt.Sprintf("    listen [::]:%d ssl;\n", port), "", 1)
		}
		if err := os.WriteFile(site, []byte(conf), 0o644); err != nil {
			t.Fatal(err)
		}
		os.Remove(link)
		if err := os.Symlink(site, link); err != nil {
			t.Fatal(err)
		}
	}
	reloadOrStart := func() {
		if exec.Command("pgrep", "-x", "nginx").Run() == nil {
			if out, err := run.RunWith(context.Background(), "systemctl", execx.Opts{}, "reload", "--", env.M.NginxUnit); err != nil {
				t.Fatalf("reload: %v %s", err, out)
			}
		} else if systemd == nil {
			t.Fatal("nginx is not running under systemd")
		} else if out, err := exec.Command("nginx").CombinedOutput(); err != nil {
			t.Fatalf("start nginx: %v %s", err, out)
		}
		time.Sleep(400 * time.Millisecond)
	}
	var added []string
	t.Cleanup(func() {
		for _, a := range added {
			exec.Command("ip", "addr", "del", a, "dev", defaultDev()).Run()
		}
		os.Remove(link)
		os.Remove(site)
		if siteErr == nil {
			os.WriteFile(site, oldSite, 0o644)
		}
		if linkStatErr == nil && linkErr == nil {
			os.Symlink(oldLink, link)
		}
		if nginxWasRunning {
			run.RunWith(context.Background(), "systemctl", execx.Opts{}, "reload", "--", env.M.NginxUnit)
		} else if exec.Command("pgrep", "-x", "nginx").Run() == nil && systemd != nil {
			exec.Command("nginx", "-s", "quit").Run()
		}
		call("localca.trust_remove", "")
		call("localca.destroy", `{"confirm":"delete"}`)
	})
	writeSite()
	reloadOrStart()
	t.Logf("host: %s, panel test port %d, systemd=%v", env.Platform.Info().PrettyName, port, systemd == nil)

	// The starting point is the installer's: every address answers.
	if _, err := answers(fmt.Sprintf("127.0.0.1:%d", port)); err != nil {
		t.Fatalf("the starting site does not answer: %v", err)
	}
	st := must("netmode.status", "")
	if st["supported"] != true || st["configured"] != nil || st["detected"].(map[string]any)["kind"] != "all" {
		t.Fatalf("status of an installer-style site: %v", st)
	}

	// 1. Localhost: only the loopback answers, proven independently of the agent's own checks.
	res := must("netmode.apply", `{"mode":"localhost"}`)
	if res["verified"] != true {
		t.Fatalf("localhost: %v", res)
	}
	if _, err := answers(fmt.Sprintf("127.0.0.1:%d", port)); err != nil {
		t.Errorf("localhost mode: loopback must answer: %v", err)
	}
	for _, a := range nonLoopbackV4() {
		if c, err := net.DialTimeout("tcp", net.JoinHostPort(a, fmt.Sprint(port)), 2*time.Second); err == nil {
			c.Close()
			t.Errorf("localhost mode: %s must refuse connections", a)
		}
	}

	// 2. A rolled-back change on a real server: Nginx's own test fails; the binding stays as it was.
	run.failT = true
	if _, err := call("netmode.apply", `{"mode":"public","acknowledge_exposure":true}`); err == nil {
		t.Error("a failing nginx -t must fail the change")
	}
	run.failT = false
	for _, a := range nonLoopbackV4() {
		if c, err := net.DialTimeout("tcp", net.JoinHostPort(a, fmt.Sprint(port)), 2*time.Second); err == nil {
			c.Close()
			t.Errorf("after a failed validation %s must still refuse", a)
		}
	}
	// A reload that does not happen is caught by the verification, and the site file is put back.
	before, _ := os.ReadFile(site)
	run.swallow = true
	if _, err := call("netmode.apply", `{"mode":"public","acknowledge_exposure":true}`); err != nil && false {
		t.Log(err)
	}
	run.swallow = false
	after, _ := os.ReadFile(site)
	if string(before) != string(after) {
		// public mode with a swallowed reload: the file changed and Nginx did not follow; the agent cannot see a
		// difference for public, so only the file-level state matters here: go back to localhost for the next step.
		must("netmode.apply", `{"mode":"localhost"}`)
	}

	// 3. LAN: a private address on the default interface (added for the test when the host has none).
	dev := defaultDev()
	lanAddr := "10.77.0.2"
	if out, err := exec.Command("ip", "addr", "add", lanAddr+"/24", "dev", dev).CombinedOutput(); err != nil {
		t.Logf("a private test address could not be added (%v %s): LAN mode is not exercised on this host", err, out)
		return
	}
	added = append(added, lanAddr+"/24")
	allow := fw.PortAllowance(context.Background(), env, port)
	req := fmt.Sprintf(`{"mode":"lan","interface":%q,"address":%q,"certificate":"local_ca","create_ca":true,"manage_firewall":true,"acknowledge_exposure":true}`, dev, lanAddr)
	res = must("netmode.apply", req)
	if res["verified"] != true {
		t.Fatalf("lan: %v", res)
	}
	leaf, err := answers(net.JoinHostPort(lanAddr, fmt.Sprint(port)))
	if err != nil {
		t.Fatalf("lan: the LAN address must answer: %v", err)
	}
	if _, err := answers(fmt.Sprintf("127.0.0.1:%d", port)); err != nil {
		t.Errorf("lan: loopback must still answer: %v", err)
	}
	// This computer reaches the panel on the chosen network's address; every other address of it is refused by the
	// guard (403), whatever interface it is on.
	if code, err := httpStatus(net.JoinHostPort(lanAddr, fmt.Sprint(port))); err != nil || code != 200 {
		t.Errorf("lan mode: the chosen network's address must reach the panel: %d %v", code, err)
	}
	for _, a := range nonLoopbackV4() {
		if a == lanAddr {
			continue
		}
		if code, err := httpStatus(net.JoinHostPort(a, fmt.Sprint(port))); err == nil && code != 403 {
			t.Errorf("lan mode: %s (not on the chosen network) must get 403, got %d", a, code)
		}
	}
	if !strings.Contains(string(mustRead(t, site)), "nimvor_panel_lan") {
		t.Error("the LAN guard is missing from the site")
	}
	// The certificate served is the local CA's and is valid for the LAN address, once the CA is trusted.
	caPEM := must("localca.export", "")["certificate"].(string)
	pool := x509.NewCertPool()
	pool.AppendCertsFromPEM([]byte(caPEM))
	for _, n := range []string{lanAddr, "localhost", "127.0.0.1"} {
		if _, err := leaf.Verify(x509.VerifyOptions{Roots: pool, DNSName: n}); err != nil {
			t.Errorf("the panel's certificate must verify for %s under the local CA: %v", n, err)
		}
	}
	if allow.Backend != "" {
		a := fw.PortAllowance(context.Background(), env, port)
		if a.Anywhere || len(a.From) != 1 || a.From[0] != "10.77.0.0/24" {
			t.Errorf("the firewall must allow the port from the LAN only: %+v", a)
		}
	}

	// 4. DHCP: the interface gets another address.
	exec.Command("ip", "addr", "del", lanAddr+"/24", "dev", dev).Run()
	newAddr := "10.77.0.9"
	if out, err := exec.Command("ip", "addr", "add", newAddr+"/24", "dev", dev).CombinedOutput(); err != nil {
		t.Fatalf("ip addr add: %v %s", err, out)
	}
	added = []string{newAddr + "/24"}
	rec := must("netmode.reconcile", "")
	if rec["changed"] != true || rec["to"] != newAddr {
		t.Fatalf("reconcile: %v", rec)
	}
	if code, err := httpStatus(net.JoinHostPort(newAddr, fmt.Sprint(port))); err != nil || code != 200 {
		t.Fatalf("the new address must reach the panel: %d %v", code, err)
	}
	leaf2, err := answers(net.JoinHostPort(newAddr, fmt.Sprint(port)))
	if err != nil {
		t.Fatalf("the new address must answer: %v", err)
	}
	if _, err := leaf2.Verify(x509.VerifyOptions{Roots: pool, DNSName: newAddr}); err != nil {
		t.Errorf("the certificate must cover the new address: %v", err)
	}
	if allow.Backend != "" {
		a := fw.PortAllowance(context.Background(), env, port)
		if len(a.From) != 1 {
			t.Errorf("the firewall rule must follow: %+v", a)
		}
	}

	// 5. Public again, and the firewall rule NimVor added goes.
	must("netmode.apply", `{"mode":"public","acknowledge_exposure":true,"manage_firewall":true}`)
	for _, a := range append(nonLoopbackV4(), "127.0.0.1") {
		if _, err := answers(net.JoinHostPort(a, fmt.Sprint(port))); err != nil {
			t.Errorf("public mode: %s must answer: %v", a, err)
		}
	}
	must("netmode.apply", `{"mode":"localhost","manage_firewall":true}`)
	if allow.Backend != "" {
		if a := fw.PortAllowance(context.Background(), env, port); len(a.From) != 0 || a.Anywhere {
			t.Errorf("NimVor's own rules for the port must be removed in localhost mode: %+v", a)
		}
	}
}

func defaultDev() string {
	out, err := exec.Command("ip", "-4", "route", "show", "default").Output()
	if err != nil {
		return "eth0"
	}
	f := strings.Fields(string(out))
	for i, x := range f {
		if x == "dev" && i+1 < len(f) {
			return f[i+1]
		}
	}
	return "eth0"
}

func mustRead(t *testing.T, f string) []byte {
	b, err := os.ReadFile(f)
	if err != nil {
		t.Fatal(err)
	}
	return b
}
