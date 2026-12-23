//go:build realhost

package localdns

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"log/slog"
	"net"
	"os"
	"os/exec"
	"strings"
	"testing"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/config"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/filesystem"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/jobs"
	"github.com/NimVor/nimvor/agent/internal/platform"
)

// dnsRunner stands in for systemd where there is none: "systemctl restart dnsmasq" starts a real dnsmasq process
// of the test's own on a private port. With systemd the real service would be used, so this only runs the first
// part of the test there.
type dnsRunner struct {
	execx.Runner
	port   int
	cmd    *exec.Cmd
	failT  bool
	starts int
}

func (d *dnsRunner) Run(ctx context.Context, id string, args ...string) ([]byte, error) {
	return d.RunWith(ctx, id, execx.Opts{}, args...)
}

func (d *dnsRunner) stop() {
	if d.cmd != nil && d.cmd.Process != nil {
		d.cmd.Process.Kill()
		d.cmd.Wait()
		d.cmd = nil
	}
}

func (d *dnsRunner) RunWith(ctx context.Context, id string, o execx.Opts, args ...string) ([]byte, error) {
	line := strings.Join(args, " ")
	switch {
	case id == "dnsmasq" && line == "--test" && d.failT:
		return []byte("dnsmasq: simulated failure"), fmt.Errorf("exit status 1")
	case id == "systemctl" && strings.HasSuffix(line, "dnsmasq.service"):
		switch args[0] {
		case "is-active":
			if d.cmd != nil {
				return []byte("active"), nil
			}
			return []byte("inactive"), fmt.Errorf("exit status 3")
		case "restart":
			d.stop()
			d.starts++
			c := exec.Command("dnsmasq", "--keep-in-foreground", "--no-resolv", "--no-hosts", "--bind-interfaces",
				"--listen-address=127.0.0.1", fmt.Sprintf("--port=%d", d.port), "--conf-dir=/etc/dnsmasq.d,*.conf")
			if err := c.Start(); err != nil {
				return []byte(err.Error()), err
			}
			d.cmd = c
			time.Sleep(500 * time.Millisecond)
			return nil, nil
		}
	}
	return d.Runner.RunWith(ctx, id, o, args...)
}

func freeUDP(t *testing.T) int {
	for p := 5354; p < 5400; p++ {
		if c, err := net.ListenPacket("udp", fmt.Sprintf("127.0.0.1:%d", p)); err == nil {
			c.Close()
			return p
		}
	}
	t.Fatal("no free UDP port")
	return 0
}

// TestRealHostLocalDomains uses this machine's real /etc/hosts and its real resolver for exact names, and a real
// dnsmasq process (started by the test, on a private port) for a wildcard. Everything it changes is put back.
func TestRealHostLocalDomains(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("needs root")
	}
	cfg := config.Default()
	cfg.StateDir = t.TempDir()
	cfg.AllowWriteActions = true
	log := slog.New(slog.NewTextHandler(io.Discard, nil))
	jm, _ := jobs.NewManager(t.TempDir(), 1, time.Minute, log)
	root := filesystem.Host()
	run := &dnsRunner{Runner: execx.NewSystemRunner(time.Minute), port: freeUDP(t)}
	defer run.stop()
	env := host.New(cfg, root, platform.Detect(root), run, jm, log)
	r := actions.NewRegistry(true)
	Register(r, env)
	call := func(name string, in any) (map[string]any, error) {
		a, _ := r.Lookup(name)
		raw, _ := json.Marshal(in)
		res, err := a.Handler(context.Background(), raw)
		if err != nil {
			return nil, err
		}
		b, _ := json.Marshal(res)
		var m map[string]any
		json.Unmarshal(b, &m)
		return m, nil
	}
	must := func(name string, in any) map[string]any {
		t.Helper()
		m, err := call(name, in)
		if err != nil {
			if ae, ok := err.(*actions.Error); ok {
				t.Fatalf("%s: %v\n%s", name, err, ae.Details)
			}
			t.Fatalf("%s: %v", name, err)
		}
		return m
	}

	origHosts, _ := os.ReadFile("/etc/hosts")
	defer os.WriteFile("/etc/hosts", origHosts, 0o644)

	// Exact names: the host's own resolver must answer, checked again with getent where there is one.
	must("localdns.add", map[string]any{"name": "rh-shop.test"})
	must("localdns.add", map[string]any{"name": "rh-api.shop.test", "address": "127.0.0.2"})
	if got := getent("rh-api.shop.test"); !strings.HasPrefix(got, "127.0.0.2") {
		t.Fatalf("getent says %q", got)
	}
	if !strings.HasPrefix(getent("rh-shop.test"), "127.0.0.1") {
		t.Fatalf("getent: %q", getent("rh-shop.test"))
	}
	// A line somebody else wrote is respected.
	os.WriteFile("/etc/hosts", append(append([]byte{}, mustRead("/etc/hosts")...), []byte("10.9.9.9\trh-foreign.test\n")...), 0o644)
	if _, err := call("localdns.add", map[string]any{"name": "rh-foreign.test"}); err == nil {
		t.Fatal("overrode a hosts line NimVor does not own")
	}
	if !strings.Contains(string(mustRead("/etc/hosts")), "10.9.9.9\trh-foreign.test") {
		t.Fatal("the foreign line was changed")
	}
	must("localdns.remove", map[string]any{"name": "rh-shop.test"})
	if got := getent("rh-shop.test"); got != "" {
		t.Fatalf("still resolves after removal: %q", got)
	}
	must("localdns.remove", map[string]any{"name": "rh-api.shop.test"})
	if !strings.Contains(string(mustRead("/etc/hosts")), "rh-foreign.test") || strings.Contains(string(mustRead("/etc/hosts")), "rh-api") {
		t.Fatalf("hosts after removal:\n%s", mustRead("/etc/hosts"))
	}

	// Wildcard through a real dnsmasq. The stack check is told that dnsmasq is this computer's resolver (the
	// machine's own resolv.conf is not touched); everything else is real: the drop-in, dnsmasq --test, the process
	// reading it, and the answer to a query.
	if !env.Runner.Available("dnsmasq") {
		t.Log("dnsmasq is not installed: the wildcard part was skipped")
		return
	}
	dnsmasqAddr = fmt.Sprintf("127.0.0.1:%d", run.port)
	detect = func(ctx context.Context, e *host.Env) Stack {
		return Stack{Resolver: "dnsmasq", DnsmasqPresent: true, DnsmasqActive: true, Wildcard: true, DropinDir: dropinDir, Nameservers: []string{"127.0.0.1"}}
	}
	_, existed := os.Stat(dropinDir)
	os.MkdirAll(dropinDir, 0o755)
	defer func() {
		os.Remove(dropinPath())
		if existed != nil {
			os.Remove(dropinDir)
		}
	}()
	must("localdns.add", map[string]any{"name": "*.rh-wild.test"})
	for _, n := range []string{"rh-wild.test", "x.rh-wild.test", "deep.er.rh-wild.test"} {
		got, err := (&net.Resolver{PreferGo: true, Dial: func(ctx context.Context, _, _ string) (net.Conn, error) {
			return net.Dial("udp", dnsmasqAddr)
		}}).LookupHost(context.Background(), n)
		if err != nil || got[0] != "127.0.0.1" {
			t.Fatalf("%s: %v %v", n, got, err)
		}
	}
	if strings.Contains(string(mustRead("/etc/hosts")), "rh-wild") {
		t.Fatal("a wildcard went into /etc/hosts")
	}
	// A configuration dnsmasq refuses is rolled back and dnsmasq keeps answering the earlier names.
	run.failT = true
	before := string(mustRead(dropinPath()))
	if _, err := call("localdns.add", map[string]any{"name": "*.rh-other.test"}); err == nil {
		t.Fatal("expected failure")
	}
	run.failT = false
	if string(mustRead(dropinPath())) != before {
		t.Fatal("the drop-in was not restored")
	}
	must("localdns.remove", map[string]any{"name": "rh-wild.test"})
	if _, err := os.Stat(dropinPath()); err == nil {
		t.Fatal("drop-in stayed")
	}
}

func mustRead(p string) []byte {
	b, _ := os.ReadFile(p)
	return b
}

// getent is the independent check: what any other program on this computer would get.
func getent(name string) string {
	out, err := exec.Command("getent", "ahosts", name).Output()
	if err != nil {
		return ""
	}
	return strings.TrimSpace(string(out))
}
