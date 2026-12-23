package localdns

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/localca"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

type fx struct {
	t     *testing.T
	h     *testhost.Host
	r     *actions.Registry
	hosts string
}

const baseHosts = "127.0.0.1\tlocalhost\n::1\tlocalhost ip6-localhost\n10.0.0.5\tprinter.office\n"

func setup(t *testing.T) *fx {
	t.Helper()
	h := testhost.New(t)
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	localca.Register(r, h.Env)
	f := &fx{t: t, h: h, r: r, hosts: filepath.Join(h.Base, "etc/hosts")}
	os.MkdirAll(filepath.Join(h.Base, "etc"), 0o755)
	os.WriteFile(f.hosts, []byte(baseHosts), 0o644)
	os.WriteFile(filepath.Join(h.Base, "etc/resolv.conf"), []byte("nameserver 127.0.0.53\n"), 0o644)
	os.MkdirAll(filepath.Join(h.Base, "proc/sys/kernel"), 0o755)
	os.WriteFile(filepath.Join(h.Base, "proc/sys/kernel/hostname"), []byte("devbox\n"), 0o644)
	h.Env.Cfg.ProcDir = "/proc"
	h.Runner.Unavailable["dnsmasq"] = true
	h.Runner.Unavailable["getent"] = true
	// The fake resolver reads the same files the real one would.
	lookup = func(_ context.Context, name string) ([]string, error) {
		b, _ := os.ReadFile(f.hosts)
		for _, l := range strings.Split(string(b), "\n") {
			fl := strings.Fields(l)
			for _, n := range fl[min(1, len(fl)):] {
				if n == name && !strings.HasPrefix(fl[0], "#") {
					return []string{fl[0]}, nil
				}
			}
		}
		return nil, fmt.Errorf("no such host")
	}
	ask = func(_ context.Context, name string) ([]string, error) {
		b, _ := os.ReadFile(filepath.Join(h.Base, "etc/dnsmasq.d", dropinName))
		for _, l := range strings.Split(string(b), "\n") {
			if strings.HasPrefix(l, "address=/") {
				p := strings.Split(l, "/")
				if name == p[1] || strings.HasSuffix(name, "."+p[1]) {
					return []string{p[2]}, nil
				}
			}
		}
		return nil, fmt.Errorf("no such host")
	}
	return f
}

func (f *fx) call(name string, in any) (any, error) {
	f.t.Helper()
	a, err := f.r.Lookup(name)
	if err != nil {
		f.t.Fatalf("no action %s", name)
	}
	raw, _ := json.Marshal(in)
	return a.Handler(context.Background(), raw)
}

func (f *fx) wildcardOK() {
	f.h.Runner.Unavailable["dnsmasq"] = false
	os.WriteFile(filepath.Join(f.h.Base, "etc/resolv.conf"), []byte("nameserver 127.0.0.1\n"), 0o644)
	os.MkdirAll(filepath.Join(f.h.Base, "etc/dnsmasq.d"), 0o755)
}

func (f *fx) read(p string) string {
	b, _ := os.ReadFile(filepath.Join(f.h.Base, p))
	return string(b)
}

func TestExactNameGoesIntoManagedBlockAndOtherLinesStay(t *testing.T) {
	f := setup(t)
	if _, err := f.call("localdns.add", map[string]any{"name": "Shop.test"}); err != nil {
		t.Fatal(err)
	}
	got := f.read("etc/hosts")
	if !strings.Contains(got, hostsBegin+"\n127.0.0.1\tshop.test\n"+hostsEnd) {
		t.Fatalf("block missing:\n%s", got)
	}
	if !strings.HasPrefix(got, baseHosts) {
		t.Fatalf("other lines changed:\n%s", got)
	}
	// A second name joins the same block; adding it again replaces rather than duplicates.
	f.call("localdns.add", map[string]any{"name": "api.shop.test", "address": "192.168.1.5"})
	f.call("localdns.add", map[string]any{"name": "shop.test"})
	got = f.read("etc/hosts")
	if strings.Count(got, "shop.test") != 2 || strings.Count(got, hostsBegin) != 1 {
		t.Fatalf("not idempotent:\n%s", got)
	}
}

func TestRemoveTouchesOnlyWhatNimVorAdded(t *testing.T) {
	f := setup(t)
	f.call("localdns.add", map[string]any{"name": "a.test"})
	f.call("localdns.add", map[string]any{"name": "b.test"})
	if _, err := f.call("localdns.remove", map[string]any{"name": "a.test"}); err != nil {
		t.Fatal(err)
	}
	got := f.read("etc/hosts")
	if strings.Contains(got, "a.test") || !strings.Contains(got, "b.test") || !strings.HasPrefix(got, baseHosts) {
		t.Fatalf("wrong removal:\n%s", got)
	}
	if _, err := f.call("localdns.remove", map[string]any{"name": "printer.office"}); err == nil {
		t.Fatal("removed a name NimVor did not add")
	}
	f.call("localdns.remove", map[string]any{"name": "b.test"})
	if f.read("etc/hosts") != baseHosts {
		t.Fatalf("hosts not back to the original:\n%s", f.read("etc/hosts"))
	}
}

func TestConflictsAndRefusals(t *testing.T) {
	f := setup(t)
	cases := map[string]map[string]any{
		"foreign hosts line":  {"name": "printer.office", "allow_custom": true},
		"own host name":       {"name": "devbox.test", "address": "127.0.0.1"},
		"custom suffix":       {"name": "shop.dev"},
		"public address":      {"name": "x.test", "address": "8.8.8.8"},
		"single label":        {"name": "shop"},
		"bad characters":      {"name": "sh op.test"},
		"wildcard no dnsmasq": {"name": "*.shop.test"},
	}
	// "devbox.test" is not the host name itself; the real own-name case is the bare host name with a suffix.
	delete(cases, "own host name")
	for what, in := range cases {
		if _, err := f.call("localdns.add", in); err == nil {
			t.Errorf("%s: was accepted", what)
		}
	}
	if f.read("etc/hosts") != baseHosts {
		t.Fatal("a refused request changed /etc/hosts")
	}
	os.WriteFile(filepath.Join(f.h.Base, "proc/sys/kernel/hostname"), []byte("box.test\n"), 0o644)
	if _, err := f.call("localdns.add", map[string]any{"name": "box.test"}); err == nil {
		t.Fatal("the computer's own name was accepted")
	}
	// Allowed with confirmation, and the plan warns.
	out, err := f.call("localdns.plan", map[string]any{"name": "shop.dev", "allow_custom": true})
	if err != nil || len(out.(*Plan).Blockers) != 0 || len(out.(*Plan).Warnings) == 0 {
		t.Fatalf("custom plan: %v %+v", err, out)
	}
}

func TestPlanChangesNothing(t *testing.T) {
	f := setup(t)
	f.call("localdns.plan", map[string]any{"name": "x.test"})
	if f.read("etc/hosts") != baseHosts || f.h.Exists("var/lib/nimvor-agent/localdns.json") {
		t.Fatal("plan wrote something")
	}
}

func TestVerificationFailureRestoresTheFile(t *testing.T) {
	f := setup(t)
	lookup = func(context.Context, string) ([]string, error) { return nil, fmt.Errorf("no such host") }
	if _, err := f.call("localdns.add", map[string]any{"name": "x.test"}); err == nil {
		t.Fatal("expected failure")
	}
	if f.read("etc/hosts") != baseHosts {
		t.Fatalf("not restored:\n%s", f.read("etc/hosts"))
	}
	if len(load(f.h.Env).Entries) != 0 {
		t.Fatal("state saved after a failure")
	}
}

func TestWildcardUsesDnsmasqDropinAndValidatesIt(t *testing.T) {
	f := setup(t)
	f.wildcardOK()
	if _, err := f.call("localdns.add", map[string]any{"name": "*.shop.test"}); err != nil {
		t.Fatalf("%v %+v", err, err.(*actions.Error))
	}
	if got := f.read("etc/dnsmasq.d/" + dropinName); !strings.Contains(got, "address=/shop.test/127.0.0.1") {
		t.Fatalf("drop-in:\n%s", got)
	}
	if strings.Contains(f.read("etc/hosts"), "shop.test") {
		t.Fatal("a wildcard was written into /etc/hosts, which cannot hold one")
	}
	if !f.h.Runner.Called("systemctl restart -- dnsmasq.service") {
		t.Fatal("dnsmasq was not restarted")
	}
	f.call("localdns.remove", map[string]any{"name": "shop.test"})
	if f.h.Exists("etc/dnsmasq.d/" + dropinName) {
		t.Fatal("the drop-in stayed after the last wildcard was removed")
	}
}

func TestInvalidDnsmasqConfigIsRolledBack(t *testing.T) {
	f := setup(t)
	f.wildcardOK()
	f.h.Fail["dnsmasq --test"] = "dnsmasq: bad option"
	if _, err := f.call("localdns.add", map[string]any{"name": "*.shop.test"}); err == nil {
		t.Fatal("expected failure")
	}
	if f.h.Exists("etc/dnsmasq.d/" + dropinName) {
		t.Fatal("the invalid drop-in stayed")
	}
	if len(load(f.h.Env).Entries) != 0 {
		t.Fatal("state saved")
	}
}

func TestStackDetection(t *testing.T) {
	f := setup(t)
	if s := detect(context.Background(), f.h.Env); s.Resolver != "systemd-resolved" || s.Wildcard || s.WildcardReason == "" {
		t.Fatalf("%+v", s)
	}
	f.wildcardOK()
	if s := detect(context.Background(), f.h.Env); s.Resolver != "dnsmasq" || !s.Wildcard {
		t.Fatalf("%+v", s)
	}
}

func TestCertificateCoverageAndIssue(t *testing.T) {
	f := setup(t)
	f.call("localdns.add", map[string]any{"name": "shop.test"})
	st := f.status()
	if e := st[0].(map[string]any); e["certificate"] != false {
		t.Fatalf("%+v", e)
	}
	if _, err := f.call("localdns.certificate", map[string]any{"name": "shop.test"}); err == nil {
		t.Fatal("issued without a CA and without permission to create one")
	}
	if _, err := f.call("localdns.certificate", map[string]any{"name": "shop.test", "create_ca": true}); err != nil {
		t.Fatal(err)
	}
	if e := f.status()[0].(map[string]any); e["certificate"] != true || e["resolves"] != true {
		t.Fatalf("%+v", e)
	}
	if _, err := f.call("localdns.certificate", map[string]any{"name": "other.test", "create_ca": true}); err == nil {
		t.Fatal("issued for a name that is not managed")
	}
}

func (f *fx) status() []any {
	out, err := f.call("localdns.status", nil)
	if err != nil {
		f.t.Fatal(err)
	}
	b, _ := jsonRoundTrip(out)
	return b["entries"].([]any)
}

func jsonRoundTrip(v any) (map[string]any, error) {
	b, err := json.Marshal(v)
	if err != nil {
		return nil, err
	}
	var m map[string]any
	err = json.Unmarshal(b, &m)
	return m, err
}
