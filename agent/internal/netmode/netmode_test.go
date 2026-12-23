package netmode

import (
	"context"
	"encoding/json"
	"fmt"
	"net"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"testing"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/localca"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

const panelConf = `# Managed by NimVor (install.sh --public-https): the panel over HTTPS.
server {
    listen 8443 ssl;
    listen [::]:8443 ssl;
    server_name _;
    ssl_certificate     /etc/ssl/nimvor/panel.crt;
    ssl_certificate_key /etc/ssl/nimvor/panel.key;
    ssl_protocols TLSv1.2 TLSv1.3;
    error_page 497 =301 https://$http_host$request_uri;
    client_max_body_size 256m;
    include /etc/nginx/nimvor-dbtools.d/*.conf;
    location = /terminal/ws {
        proxy_pass http://127.0.0.1:8099;
    }
    location / {
        proxy_pass http://127.0.0.1:8090;
        proxy_set_header Host $http_host;
    }
}
`

type ifc struct {
	name, addr string
	prefix     int
}

type fx struct {
	t         *testing.T
	h         *testhost.Host
	r         *actions.Registry
	site      string
	panelDER  []byte
	addrs     []ifc
	listeners string
	ufw       string
	// nginxBug makes the fake Nginx also listen on this address whatever the file says.
	nginxBug string
	// guardBroken makes the fake Nginx ignore the LAN guard.
	guardBroken bool
	// live is what the fake Nginx really listens on: it follows the site file only on a reload, and, like the real
	// Nginx, keeps the old binding when the new one conflicts with it (all addresses <-> one address).
	live []Listen
}

func setup(t *testing.T) *fx {
	t.Helper()
	h := testhost.New(t)
	r := actions.NewRegistry(true)
	f := &fx{t: t, h: h, r: r, ufw: "Status: inactive\n",
		addrs: []ifc{{"eth0", "192.168.1.10", 24}, {"docker0", "172.17.0.1", 16}, {"lo", "127.0.0.1", 8}}}
	Register(r, h.Env)
	localca.Register(r, h.Env)
	defer func() { f.reload() }()
	f.site = filepath.Join(h.Base, h.Env.M.NginxAvailable, "nimvor-panel.conf")
	os.MkdirAll(filepath.Dir(f.site), 0o755)
	os.WriteFile(f.site, []byte(panelConf), 0o644)
	pemb, _, cert, err := localca.NewRoot(time.Now(), localca.CAParams{Unrestricted: true})
	if err != nil {
		t.Fatal(err)
	}
	f.panelDER = cert.Raw
	os.MkdirAll(filepath.Join(h.Base, "etc/ssl/nimvor"), 0o755)
	os.WriteFile(filepath.Join(h.Base, "etc/ssl/nimvor/panel.crt"), pemb, 0o644)
	os.WriteFile(filepath.Join(h.Base, "etc/ssl/nimvor/panel.key"), []byte("key"), 0o600)
	os.MkdirAll(filepath.Join(h.Base, "proc/sys/kernel"), 0o755)
	os.MkdirAll(filepath.Join(h.Base, "proc/net"), 0o755)
	os.WriteFile(filepath.Join(h.Base, "proc/sys/kernel/hostname"), []byte("devbox\n"), 0o644)
	os.WriteFile(filepath.Join(h.Base, "proc/net/if_inet6"), []byte("00000000000000000000000000000001 01 80 10 80 lo\n"), 0o644)
	h.Env.Cfg.ProcDir = "/proc"
	h.Respond = func(id string, args []string) (string, error, bool) {
		key := id + " " + strings.Join(args, " ")
		switch {
		case key == "ip -j addr show":
			var parts []string
			by := map[string][]ifc{}
			var order []string
			for _, a := range f.addrs {
				if _, ok := by[a.name]; !ok {
					order = append(order, a.name)
				}
				by[a.name] = append(by[a.name], a)
			}
			for _, n := range order {
				var infos []string
				for _, a := range by[n] {
					scope := "global"
					if a.name == "lo" {
						scope = "host"
					}
					infos = append(infos, fmt.Sprintf(`{"family":"inet","local":"%s","prefixlen":%d,"scope":"%s"}`, a.addr, a.prefix, scope))
				}
				parts = append(parts, fmt.Sprintf(`{"ifname":"%s","addr_info":[%s]}`, n, strings.Join(infos, ",")))
			}
			return "[" + strings.Join(parts, ",") + "]", nil, true
		case key == "ip -j -4 route show default":
			return `[{"dev":"eth0","metric":100}]`, nil, true
		case key == "ss -ltnpH":
			return f.listeners, nil, true
		case key == "systemctl reload -- nginx.service":
			f.reload()
			return "", nil, false
		case key == "ufw status":
			return f.ufw, nil, true
		}
		return "", nil, false
	}
	// The fake Nginx: it answers where it really listens (see reload) and applies the site's LAN guard.
	fetch = func(ctx context.Context, addr string) (int, []byte, error) {
		if !f.bound(addr) {
			return 0, nil, fmt.Errorf("connection refused")
		}
		conf, _ := os.ReadFile(f.site)
		der := f.panelDER
		if m := certDirectiveRe.FindStringSubmatch(string(conf)); m != nil {
			if b, err := os.ReadFile(filepath.Join(h.Base, strings.TrimSpace(m[1]))); err == nil {
				if c, err := localca.ParseCertPEM(b); err == nil {
					der = c.Raw
				}
			}
		}
		if sub := lanSubnetOf(string(conf)); sub != "" && !f.guardBroken {
			host, _, _ := net.SplitHostPort(addr)
			_, n, _ := net.ParseCIDR(sub)
			if ip := net.ParseIP(host); !ip.IsLoopback() && !n.Contains(ip) {
				return 403, der, nil // the client is this computer, connecting to one of its own addresses
			}
		}
		return 200, der, nil
	}
	reachable = func(ctx context.Context, addr string) bool { return f.bound(addr) }
	settleTime, settleStep = 30*time.Millisecond, 5*time.Millisecond
	t.Cleanup(func() {
		fetch, reachable = realFetch, realReachable
		settleTime, settleStep = 6*time.Second, 200*time.Millisecond
	})
	return f
}

var realFetch, realReachable = fetch, reachable

func (f *fx) bound(addr string) bool {
	host, port, _ := net.SplitHostPort(addr)
	if f.nginxBug != "" && host == f.nginxBug {
		return true
	}
	for _, l := range f.live {
		if fmt.Sprint(l.Port) != port {
			continue
		}
		if l.Address == "" && !l.IPv6 && net.ParseIP(host).To4() != nil {
			return true
		}
		if l.Address == host {
			return true
		}
	}
	return false
}

func (f *fx) call(name, params string) (map[string]any, error) {
	f.t.Helper()
	a, err := f.r.Lookup(name)
	if err != nil {
		f.t.Fatalf("no action %s", name)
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

func (f *fx) must(name, params string) map[string]any {
	f.t.Helper()
	m, err := f.call(name, params)
	if err != nil {
		f.t.Fatalf("%s: %v", name, err)
	}
	return m
}

func (f *fx) conf() string { b, _ := os.ReadFile(f.site); return string(b) }

func (f *fx) calls(prefix string) []string {
	var out []string
	for _, c := range f.h.Runner.Calls {
		if strings.HasPrefix(c, prefix) {
			out = append(out, c)
		}
	}
	return out
}

func listenLines(conf string) []string {
	var out []string
	for _, l := range strings.Split(conf, "\n") {
		if strings.Contains(l, "listen ") {
			out = append(out, strings.TrimSpace(l))
		}
	}
	return out
}

func TestLegacyInstallIsLeftAloneUntilAMODEIsChosen(t *testing.T) {
	f := setup(t)
	st := f.must("netmode.status", "")
	if st["supported"] != true || st["configured"] != nil {
		t.Fatalf("status: %v", st)
	}
	if d := st["detected"].(map[string]any); d["kind"] != "all" || d["port"] != float64(8443) {
		t.Errorf("detected: %v", d)
	}
	if st["note"] == nil || !strings.Contains(st["note"].(string), "changes nothing") {
		t.Errorf("a legacy install must say it is left alone: %v", st["note"])
	}
	if _, err := os.Stat(filepath.Join(f.h.Base, f.h.Env.Cfg.StateDir, "netmode.json")); err == nil {
		t.Error("reading the status must not create a state file")
	}
	// Reconcile does nothing without a mode.
	r := f.must("netmode.reconcile", "")
	if r["changed"] != false {
		t.Errorf("reconcile: %v", r)
	}
	if f.conf() != panelConf {
		t.Error("the panel's site changed")
	}
}

func TestPlanChangesNothing(t *testing.T) {
	f := setup(t)
	p := f.must("netmode.plan", `{"mode":"localhost"}`)
	if l := p["listen"].([]any); len(l) != 2 || l[0] != "127.0.0.1:8443" || l[1] != "[::1]:8443" {
		t.Errorf("listen: %v", l)
	}
	if p["needs_acknowledgement"] != false {
		t.Error("localhost needs no acknowledgement")
	}
	if f.conf() != panelConf || len(f.calls("nginx")) != 0 {
		t.Error("a plan must change nothing and run nothing")
	}
	lan := f.must("netmode.plan", `{"mode":"lan","interface":"eth0"}`)
	if lan["needs_acknowledgement"] != true || len(lan["blockers"].([]any)) != 0 {
		t.Errorf("lan plan: %v", lan)
	}
	if u := lan["urls"].([]any); u[0] != "https://192.168.1.10:8443" {
		t.Errorf("urls: %v", u)
	}
}

func TestLocalhostBindsLoopbackOnlyAndKeepsTheRestOfTheSite(t *testing.T) {
	f := setup(t)
	res := f.must("netmode.apply", `{"mode":"localhost"}`)
	if res["verified"] != true || res["changed"] != true {
		t.Fatalf("apply: %v", res)
	}
	got := listenLines(f.conf())
	if len(got) != 2 || got[0] != "listen 127.0.0.1:8443 ssl;" || got[1] != "listen [::1]:8443 ssl;" {
		t.Errorf("listens: %v", got)
	}
	// Everything but the listen lines is byte-for-byte what it was.
	strip := regexp.MustCompile(`(?m)^\s*listen .*\n`)
	if strip.ReplaceAllString(f.conf(), "") != strip.ReplaceAllString(panelConf, "") {
		t.Error("the rest of the site was changed")
	}
	if len(f.calls("nginx -t")) == 0 {
		t.Error("the configuration was not validated")
	}
	// The LAN address does not answer; loopback does.
	if f.bound("192.168.1.10:8443") || !f.bound("127.0.0.1:8443") {
		t.Error("binding wrong")
	}
	checks := res["checks"].([]any)
	var refused int
	for _, c := range checks {
		if c.(map[string]any)["expect"] == "refuses" {
			refused++
		}
	}
	if refused < 2 { // the LAN address and the docker bridge address
		t.Errorf("localhost must be proven to refuse the LAN and the other addresses, got %d refusals: %v", refused, checks)
	}
	st := f.must("netmode.status", "")
	if st["configured"].(map[string]any)["mode"] != "localhost" || st["drift"] != nil {
		t.Errorf("status after: %v", st)
	}
}

func TestLANNeedsAcknowledgementAndAnInterface(t *testing.T) {
	f := setup(t)
	if _, err := f.call("netmode.apply", `{"mode":"lan","interface":"eth0"}`); err == nil {
		t.Fatal("LAN without acknowledgement must be refused")
	}
	if f.conf() != panelConf {
		t.Fatal("a refused change must leave the site alone")
	}
	if _, err := f.call("netmode.apply", `{"mode":"lan","acknowledge_exposure":true}`); err == nil {
		t.Fatal("LAN without an interface must be refused")
	}
	if _, err := f.call("netmode.apply", `{"mode":"lan","interface":"docker0","acknowledge_exposure":true}`); err == nil {
		t.Fatal("a virtual interface is not offered")
	}
	if _, err := f.call("netmode.apply", `{"mode":"lan","interface":"eth0","address":"10.9.9.9","acknowledge_exposure":true}`); err == nil {
		t.Fatal("an address the interface does not have must be refused")
	}
}

func TestLANBindsOneAddressAndAddsALANOnlyFirewallRule(t *testing.T) {
	f := setup(t)
	f.ufw = "Status: active\n"
	res := f.must("netmode.apply", `{"mode":"lan","interface":"eth0","manage_firewall":true,"acknowledge_exposure":true}`)
	if res["verified"] != true {
		t.Fatalf("apply: %v", res)
	}
	got := listenLines(f.conf())
	if len(got) != 2 || got[0] != "listen 8443 ssl;" {
		t.Errorf("LAN mode binds like public mode (so a vanished address can never make Nginx invalid): %v", got)
	}
	conf := f.conf()
	for _, want := range []string{"# nimvor-netmode: lan 192.168.1.0/24", "geo $nimvor_panel_lan {", "127.0.0.0/8 1;", "192.168.1.0/24 1;", "if ($nimvor_panel_lan = 0) { return 403; }"} {
		if !strings.Contains(conf, want) {
			t.Errorf("the LAN guard misses %q:\n%s", want, conf)
		}
	}
	if strings.Index(conf, "if ($nimvor_panel_lan") > strings.Index(conf, "location") {
		t.Error("the guard must come before any location: a location that only returns would bypass it")
	}
	rules := f.calls("ufw allow")
	if len(rules) != 1 || !strings.Contains(rules[0], "from 192.168.1.0/24 to any port 8443 proto tcp") {
		t.Errorf("the firewall rule must be for the LAN only: %v", rules)
	}
	for _, c := range f.h.Runner.Calls {
		if strings.HasPrefix(c, "ufw allow 8443") {
			t.Errorf("an open-to-anyone rule was added: %s", c)
		}
	}
	// Another interface's address is refused by the guard.
	if st, _, _ := fetch(context.Background(), "172.17.0.1:8443"); st != 403 {
		t.Errorf("the docker address must get 403, got %d", st)
	}
	if st, _, _ := fetch(context.Background(), "192.168.1.10:8443"); st != 200 {
		t.Errorf("the LAN address must reach the panel, got %d", st)
	}
	st := f.must("netmode.status", "")["configured"].(map[string]any)
	if st["mode"] != "lan" || st["address"] != "192.168.1.10" || len(st["firewall"].([]any)) != 1 {
		t.Errorf("state: %v", st)
	}
}

func TestPublicIsTheInstallersBinding(t *testing.T) {
	f := setup(t)
	f.must("netmode.apply", `{"mode":"lan","interface":"eth0","acknowledge_exposure":true}`)
	if _, err := f.call("netmode.apply", `{"mode":"public"}`); err == nil {
		t.Fatal("public needs the acknowledgement")
	}
	f.must("netmode.apply", `{"mode":"public","acknowledge_exposure":true}`)
	got := listenLines(f.conf())
	if len(got) != 2 || got[0] != "listen 8443 ssl;" || got[1] != "listen [::]:8443 ssl;" {
		t.Errorf("public must be what the installer wrote: %v", got)
	}
	if f.conf() != panelConf {
		t.Errorf("public mode must reproduce the installer's site exactly:\n%s", f.conf())
	}
}

func TestVerificationFailureRestoresEverything(t *testing.T) {
	f := setup(t)
	f.ufw = "Status: active\n"
	// A fake Nginx that also answers on the LAN address although only loopback was asked: the binding did not
	// take effect.
	f.nginxBug = "192.168.1.10"
	_, err := f.call("netmode.apply", `{"mode":"localhost","manage_firewall":true}`)
	if err == nil {
		t.Fatal("verification must fail")
	}
	if f.conf() != panelConf {
		t.Errorf("the previous site must be restored:\n%s", f.conf())
	}
	if _, e := os.Stat(filepath.Join(f.h.Base, f.h.Env.Cfg.StateDir, "netmode.json")); e == nil {
		t.Error("the state must not be kept")
	}
	if len(f.calls("systemctl reload")) < 2 {
		t.Errorf("Nginx must be reloaded again with the old configuration: %v", f.calls("systemctl"))
	}
}

func TestVerificationFailureRemovesTheFirewallRuleItAdded(t *testing.T) {
	f := setup(t)
	f.ufw = "Status: active\n"
	f.guardBroken = true // the guard does not work: another interface's address would get the panel
	if _, err := f.call("netmode.apply", `{"mode":"lan","interface":"eth0","manage_firewall":true,"acknowledge_exposure":true}`); err == nil {
		t.Fatal("verification must fail")
	}
	if len(f.calls("ufw allow from")) != 1 || len(f.calls("ufw delete allow from 192.168.1.0/24")) != 1 {
		t.Errorf("the rule added must be removed again: %v", f.calls("ufw"))
	}
	if f.conf() != panelConf {
		t.Error("the site must be restored")
	}
}

func TestInvalidConfigurationNeverReachesNginxOrTheFirewall(t *testing.T) {
	f := setup(t)
	f.ufw = "Status: active\n"
	f.h.Fail["nginx -t"] = "nginx: [emerg] bad"
	if _, err := f.call("netmode.apply", `{"mode":"lan","interface":"eth0","manage_firewall":true,"acknowledge_exposure":true}`); err == nil {
		t.Fatal("must fail")
	}
	if f.conf() != panelConf {
		t.Error("the site must be as before")
	}
	if len(f.calls("ufw allow")) != 0 || len(f.calls("systemctl reload")) != 0 {
		t.Errorf("nothing may be applied after a failed validation: %v", f.h.Runner.Calls)
	}
}

func TestPortInUseBlocksTheChange(t *testing.T) {
	f := setup(t)
	f.listeners = "LISTEN 0 511 0.0.0.0:9000 0.0.0.0:* users:((\"php-fpm\",pid=77,fd=6))\n"
	if _, err := f.call("netmode.apply", `{"mode":"localhost","port":9000}`); err == nil || !strings.Contains(err.Error(), "php-fpm") {
		t.Fatalf("a port held by another program must block: %v", err)
	}
	// The panel's own Nginx on its own port is not a conflict.
	f.listeners = "LISTEN 0 511 0.0.0.0:8443 0.0.0.0:* users:((\"nginx\",pid=1,fd=6))\n"
	f.must("netmode.apply", `{"mode":"localhost"}`)
	if _, err := f.call("netmode.plan", `{"mode":"localhost","port":443}`); err == nil {
		t.Error("ports below 1024, 80 and 443 among them, belong to the websites and the system")
	}
}

func TestDHCPAddressChangeIsFollowed(t *testing.T) {
	f := setup(t)
	f.ufw = "Status: active\n"
	f.must("netmode.apply", `{"mode":"lan","interface":"eth0","manage_firewall":true,"acknowledge_exposure":true}`)
	if r := f.must("netmode.reconcile", ""); r["changed"] != false || !strings.Contains(r["reason"].(string), "unchanged") {
		t.Errorf("unchanged address: %v", r)
	}
	// The router hands out a new address, in another network.
	f.addrs[0] = ifc{"eth0", "10.20.30.44", 24}
	r := f.must("netmode.reconcile", "")
	if r["changed"] != true || r["to"] != "10.20.30.44" {
		t.Fatalf("reconcile: %v", r)
	}
	if !strings.Contains(f.conf(), "10.20.30.0/24 1;") || strings.Contains(f.conf(), "192.168.1.0/24") {
		t.Errorf("the guard must follow the new network:\n%s", f.conf())
	}
	if st, _, _ := fetch(context.Background(), "192.168.1.10:8443"); st != 403 {
		t.Errorf("the old network must be refused, got %d", st)
	}
	if len(f.calls("ufw allow from 10.20.30.0/24")) != 1 || len(f.calls("ufw delete allow from 192.168.1.0/24")) != 1 {
		t.Errorf("the firewall rule must follow the network: %v", f.calls("ufw"))
	}
	// The interface loses its address: nothing is changed.
	f.addrs[0] = ifc{"eth0", "169.254.1.1", 16}
	r = f.must("netmode.reconcile", "")
	if r["changed"] != false || r["waiting"] != true {
		t.Errorf("interface without address: %v", r)
	}
	// The interface disappears.
	f.addrs = f.addrs[1:]
	if r = f.must("netmode.reconcile", ""); r["changed"] != false || r["waiting"] != true {
		t.Errorf("interface gone: %v", r)
	}
}

func TestOtherModesAreNotReconciled(t *testing.T) {
	f := setup(t)
	f.must("netmode.apply", `{"mode":"localhost"}`)
	before := f.conf()
	f.addrs[0] = ifc{"eth0", "10.0.0.9", 24}
	if r := f.must("netmode.reconcile", ""); r["changed"] != false {
		t.Errorf("localhost must not follow addresses: %v", r)
	}
	if f.conf() != before {
		t.Error("changed")
	}
}

func TestApacheOrMissingSiteIsRefusedWithAnExplanation(t *testing.T) {
	f := setup(t)
	os.Remove(f.site)
	st := f.must("netmode.status", "")
	if st["supported"] != false || !strings.Contains(st["reason"].(string), "--public-https") {
		t.Errorf("status without a site: %v", st)
	}
	if _, err := f.call("netmode.apply", `{"mode":"localhost"}`); err == nil {
		t.Error("apply without a site must be refused")
	}
}

func TestCertificateIsKeptUnlessAskedOtherwise(t *testing.T) {
	f := setup(t)
	f.must("netmode.apply", `{"mode":"localhost"}`)
	if !strings.Contains(f.conf(), "/etc/ssl/nimvor/panel.crt") {
		t.Error("the panel's certificate must stay")
	}
	p := f.must("netmode.plan", `{"mode":"localhost"}`)
	var warned bool
	for _, w := range p["warnings"].([]any) {
		if strings.Contains(w.(string), "does not cover localhost") {
			warned = true
		}
	}
	if !warned {
		t.Errorf("a certificate that does not cover the address must be flagged: %v", p["warnings"])
	}
}

func TestLocalCACertificateIsUsedForThePanel(t *testing.T) {
	f := setup(t)
	if _, err := f.call("netmode.apply", `{"mode":"localhost","certificate":"local_ca"}`); err == nil || !strings.Contains(err.Error(), "local CA") {
		t.Fatalf("without a CA and without permission to create one: %v", err)
	}
	if f.conf() != panelConf {
		t.Fatal("nothing may change")
	}
	res := f.must("netmode.apply", `{"mode":"lan","interface":"eth0","certificate":"local_ca","create_ca":true,"acknowledge_exposure":true}`)
	if res["verified"] != true {
		t.Fatalf("apply: %v", res)
	}
	m := certDirectiveRe.FindStringSubmatch(f.conf())
	if m == nil || strings.Contains(m[1], "/etc/ssl/nimvor") {
		t.Fatalf("the site must use the local CA's certificate: %v", m)
	}
	b, err := os.ReadFile(filepath.Join(f.h.Base, strings.TrimSpace(m[1])))
	if err != nil {
		t.Fatal(err)
	}
	c, _ := localca.ParseCertPEM(b)
	for _, n := range []string{"localhost", "127.0.0.1", "::1", "192.168.1.10", "devbox.local"} {
		if c.VerifyHostname(n) != nil {
			t.Errorf("the certificate must cover %s", n)
		}
	}
	// The CA's private key is not in the panel's site or the state.
	keyLine := keyDirectiveRe.FindStringSubmatch(f.conf())
	if keyLine == nil || strings.Contains(keyLine[1], "ca.key") {
		t.Errorf("key line: %v", keyLine)
	}
	// The address changes: a certificate for the new address replaces the old one.
	f.addrs[0] = ifc{"eth0", "192.168.1.77", 24}
	f.must("netmode.reconcile", "")
	m2 := certDirectiveRe.FindStringSubmatch(f.conf())
	if m2[1] == m[1] {
		t.Error("a new address needs a certificate that covers it")
	}
	b2, _ := os.ReadFile(filepath.Join(f.h.Base, strings.TrimSpace(m2[1])))
	c2, _ := localca.ParseCertPEM(b2)
	if c2.VerifyHostname("192.168.1.77") != nil {
		t.Error("the new certificate must cover the new address")
	}
	if _, err := os.Stat(filepath.Join(f.h.Base, strings.TrimSpace(m[1]))); err == nil {
		t.Error("the superseded certificate should be deleted once the new one works")
	}
	// Public mode never uses the local CA.
	if _, err := f.call("netmode.apply", `{"mode":"public","certificate":"local_ca","acknowledge_exposure":true}`); err == nil {
		t.Error("the local CA must not be used for a public server")
	}
}

func TestListenParsingAndRewriting(t *testing.T) {
	cases := map[string]string{
		"listen 8443 ssl;":                "all",
		"listen [::]:8443 ssl http2;":     "all",
		"listen 127.0.0.1:8443 ssl;":      "localhost",
		"listen [::1]:8443 ssl;":          "localhost",
		"listen 192.168.4.2:8443 ssl;":    "lan",
		"listen 203.0.113.9:8443 ssl;":    "address",
		"listen 0.0.0.0:8443 ssl;  # all": "all",
	}
	for line, kind := range cases {
		ls, _, err := parseListens("server {\n    " + line + "\n}\n")
		if err != nil {
			t.Fatalf("%s: %v", line, err)
		}
		if got := classify(ls).Kind; got != kind {
			t.Errorf("%s: %s, want %s", line, got, kind)
		}
	}
	// Plain-HTTP listen lines of the same file are not the panel's HTTPS binding.
	conf := "server {\n    listen 80;\n    listen 8443 ssl;\n}\n"
	out, err := rewriteListens(conf, []Listen{{Address: "127.0.0.1", Port: 8443}})
	if err != nil || out != "server {\n    listen 80;\n    listen 127.0.0.1:8443 ssl;\n}\n" {
		t.Errorf("rewrite: %q %v", out, err)
	}
	if _, _, err := parseListens("server {\n    listen 80;\n}\n"); err == nil {
		t.Error("a site without an HTTPS listen line must be refused")
	}
	if _, _, err := parseListens("server {\n    listen bogus ssl;\n}\n"); err == nil {
		t.Error("an unreadable listen line must be refused")
	}
}

func TestInterfaceClassification(t *testing.T) {
	f := setup(t)
	f.addrs = []ifc{{"eth0", "203.0.113.5", 24}, {"wlan0", "192.168.0.8", 24}, {"tailscale0", "100.100.1.1", 32}, {"veth12", "172.18.0.1", 16}, {"br-abc", "172.19.0.1", 16}, {"lo", "127.0.0.1", 8}, {"eth1", "169.254.9.9", 16}, {"eth2", "100.64.2.3", 10}}
	st := f.must("netmode.status", "")
	var names []string
	byName := map[string]map[string]any{}
	for _, i := range st["interfaces"].([]any) {
		m := i.(map[string]any)
		names = append(names, m["name"].(string))
		byName[m["name"].(string)] = m
	}
	if strings.Join(names, " ") != "eth0 wlan0 eth2" {
		t.Errorf("interfaces: %v (virtual and link-local ones are left out)", names)
	}
	if byName["eth0"]["eligible"] != false || byName["wlan0"]["eligible"] != true || byName["eth2"]["eligible"] != false {
		t.Errorf("eligibility: %v", byName)
	}
	if byName["eth2"]["addresses"].([]any)[0].(map[string]any)["class"] != "shared" {
		t.Error("100.64.0.0/10 is shared address space, not a private LAN")
	}
	if byName["eth0"]["default"] != true {
		t.Error("eth0 carries the default route")
	}
}

func TestMDNSIsReportedNeverInstalled(t *testing.T) {
	f := setup(t)
	p := f.must("netmode.plan", `{"mode":"lan","interface":"eth0"}`)
	var told bool
	for _, w := range p["warnings"].([]any) {
		if strings.Contains(w.(string), "Avahi") {
			told = true
		}
	}
	if !told {
		t.Error("LAN mode must say when Avahi is missing")
	}
	for _, c := range f.h.Runner.Calls {
		if strings.Contains(c, "avahi") && !strings.Contains(c, "is-active") {
			t.Errorf("NimVor must not touch Avahi: %s", c)
		}
	}
}

// reload models Nginx: the new configuration's sockets are opened before the old ones are closed.
func (f *fx) reload() {
	conf, _ := os.ReadFile(f.site)
	ls, _, err := parseListens(string(conf))
	if err != nil {
		ls = nil // a site without an HTTPS listen line: nothing listens for the panel
	}
	for _, n := range ls {
		for _, o := range f.live {
			if conflicts(o, n) {
				return // bind() fails: Nginx keeps the old configuration
			}
		}
	}
	f.live = ls
}

func TestChangingBetweenAllAndOneAddressGivesThePortUpFirst(t *testing.T) {
	f := setup(t)
	res := f.must("netmode.apply", `{"mode":"localhost"}`)
	if len(f.calls("systemctl reload")) < 2 {
		t.Errorf("the port must be released by one reload and bound again by a second: %v", f.calls("systemctl reload"))
	}
	var told bool
	for _, n := range res["notes"].([]any) {
		if strings.Contains(n.(string), "released") {
			told = true
		}
	}
	if !told {
		t.Error("the administrator must be told the panel was briefly unreachable")
	}
	// Loopback only -> LAN (every address, guarded) widens the binding: released first.
	before := len(f.calls("systemctl reload"))
	f.must("netmode.apply", `{"mode":"lan","interface":"eth0","acknowledge_exposure":true}`)
	if got := len(f.calls("systemctl reload")) - before; got < 2 {
		t.Errorf("widening must release first, got %d reloads", got)
	}
	// LAN -> public only drops the guard: the binding is the same, one reload.
	before = len(f.calls("systemctl reload"))
	f.must("netmode.apply", `{"mode":"public","acknowledge_exposure":true}`)
	if got := len(f.calls("systemctl reload")) - before; got != 1 {
		t.Errorf("dropping the guard needs a single reload, got %d", got)
	}
	if strings.Contains(f.conf(), "nimvor-netmode") {
		t.Errorf("public mode must leave no guard behind:\n%s", f.conf())
	}
	// And back to loopback only: narrowing releases too.
	before = len(f.calls("systemctl reload"))
	f.must("netmode.apply", `{"mode":"localhost"}`)
	if got := len(f.calls("systemctl reload")) - before; got < 2 {
		t.Errorf("narrowing must release first, got %d reloads", got)
	}
}

func TestFailedReleaseRestoresTheSite(t *testing.T) {
	f := setup(t)
	f.h.Fail["systemctl reload"] = "reload failed"
	if _, err := f.call("netmode.apply", `{"mode":"localhost"}`); err == nil {
		t.Fatal("must fail")
	}
	if f.conf() != panelConf {
		t.Errorf("the site must be as before:\n%s", f.conf())
	}
}

func TestConflictRule(t *testing.T) {
	all := Listen{Port: 8443}
	one := Listen{Address: "127.0.0.1", Port: 8443}
	if !conflicts(all, one) || !conflicts(one, all) {
		t.Error("all addresses vs one address conflict")
	}
	if conflicts(one, Listen{Address: "10.0.0.1", Port: 8443}) || conflicts(all, all) || conflicts(all, Listen{Address: "127.0.0.1", Port: 9000}) {
		t.Error("these do not conflict")
	}
	if conflicts(all, Listen{Address: "::1", IPv6: true, Port: 8443}) {
		t.Error("IPv4 and IPv6 are separate")
	}
	if !conflicts(Listen{IPv6: true, Port: 8443}, Listen{Address: "::1", IPv6: true, Port: 8443}) {
		t.Error("every IPv6 address vs ::1 conflict")
	}
}

func TestKeepingTheCertificateAfterTheLocalCAOneDoesNotDeleteIt(t *testing.T) {
	f := setup(t)
	f.must("netmode.apply", `{"mode":"localhost","certificate":"local_ca","create_ca":true}`)
	m := certDirectiveRe.FindStringSubmatch(f.conf())
	leafFile := filepath.Join(f.h.Base, strings.TrimSpace(m[1]))
	f.must("netmode.apply", `{"mode":"lan","interface":"eth0","acknowledge_exposure":true}`)
	if _, err := os.Stat(leafFile); err != nil {
		t.Fatalf("the certificate the site still uses must not be deleted: %v", err)
	}
	if !strings.Contains(f.conf(), strings.TrimSpace(m[1])) {
		t.Error("the site must still use it")
	}
}

func TestInstallProfileRecordedByTheInstallerIsReported(t *testing.T) {
	f := setup(t)
	if m := f.must("netmode.status", `{}`); m["install_profile"] != nil {
		t.Fatalf("a profile was reported without a record: %v", m["install_profile"])
	}
	os.MkdirAll(filepath.Join(f.h.Base, "etc/nimvor"), 0o755)
	os.WriteFile(filepath.Join(f.h.Base, "etc/nimvor/install-profile"), []byte("profile=lan-server\nbind=lan\nsubnet=192.168.1.0/24\ninstalled=2026-09-01T12:00:00Z\nevil=x\n"), 0o644)
	m := f.must("netmode.status", `{}`)
	ip, _ := m["install_profile"].(map[string]any)
	if ip["profile"] != "lan-server" || ip["subnet"] != "192.168.1.0/24" || ip["evil"] != nil {
		t.Fatalf("%v", m["install_profile"])
	}
}

// An agent in a sandbox may be shown no program name for a listening socket: the panel's own port is still the panel's own.
func TestPanelPortWithUnknownProcessIsNotAConflictButAnotherPortIs(t *testing.T) {
	f := setup(t)
	f.listeners = "LISTEN 0 511 0.0.0.0:8443 0.0.0.0:*\nLISTEN 0 128 127.0.0.1:9000 0.0.0.0:*\n"
	p := f.must("netmode.plan", `{"mode":"localhost"}`)
	if b := p["blockers"].([]any); len(b) != 0 {
		t.Fatalf("the panel's own port was reported as in use: %v", b)
	}
	p = f.must("netmode.plan", `{"mode":"localhost","port":9000}`)
	if b := p["blockers"].([]any); len(b) == 0 {
		t.Fatal("a port held by an unknown program was not reported")
	}
}
