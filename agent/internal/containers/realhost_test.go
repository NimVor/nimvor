//go:build realhost

package containers

import (
	"context"
	"encoding/json"
	"io"
	"log/slog"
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

// A real Docker (or Podman) daemon: a container is created through the agent's own actions with the real runner,
// measured, its log read with a period, recreated and removed. Skipped where no runtime answers, so the test
// machines that have one (the VM matrix installs it first) are the ones that check it.
func TestRealHostContainerLifecycle(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("needs root")
	}
	engine := ""
	for _, e := range []string{"docker", "podman"} {
		if _, err := exec.LookPath(e); err == nil && exec.Command(e, "info").Run() == nil {
			engine = e
			break
		}
	}
	if engine == "" {
		t.Skip("no container runtime answers here")
	}
	t.Logf("container runtime under test: %s", engine)
	root := filesystem.Host()
	log := slog.New(slog.NewTextHandler(io.Discard, nil))
	jm, _ := jobs.NewManager(t.TempDir(), 1, time.Minute, log)
	cfg := config.Default()
	cfg.StateDir = t.TempDir()
	env := host.New(cfg, root, platform.Detect(root), execx.NewSystemRunner(120*time.Second), jm, log)
	r := actions.NewRegistry(true)
	Register(r, env)
	ctx := context.Background()
	call := func(name string, in map[string]any) map[string]any {
		t.Helper()
		raw, _ := json.Marshal(in)
		a, err := r.Lookup(name)
		if err != nil {
			t.Fatalf("no action %s", name)
		}
		res, err := a.Handler(ctx, raw)
		if err != nil {
			t.Fatalf("%s: %v", name, err)
		}
		b, _ := json.Marshal(res)
		var m map[string]any
		_ = json.Unmarshal(b, &m)
		return m
	}
	const name = "nimvor-rh-test"
	t.Cleanup(func() {
		_ = exec.Command(engine, "rm", "-f", name).Run()
		_ = exec.Command(engine, "rm", "-f", name+"-old").Run()
	})

	call("container.create", map[string]any{"engine": engine, "name": name, "image": "docker.io/library/busybox:1.36", "owner": "1", "start": true,
		"command": []string{"sh", "-c", "echo hello-from-test; sleep 300"}})
	env.Jobs.Drain()

	if st := call("container.inspect", map[string]any{"engine": engine, "name": name}); st["running"] != true {
		t.Fatalf("not running: %v", st)
	}
	stats := call("container.stats", map[string]any{"engine": engine})
	if l, _ := stats["stats"].([]any); len(l) != 1 {
		t.Fatalf("one running NimVor container expected: %v", stats)
	}
	if ov := call("container.overview", map[string]any{"engine": engine}); ov["running"] != float64(1) {
		t.Fatalf("overview: %v", ov)
	}
	var logs map[string]any
	for i := 0; i < 20; i++ {
		logs = call("container.logs", map[string]any{"engine": engine, "name": name, "tail": 50, "since": "10m"})
		if strings.Contains(logs["log"].(string), "hello-from-test") {
			break
		}
		time.Sleep(500 * time.Millisecond)
	}
	if !strings.Contains(logs["log"].(string), "hello-from-test") {
		t.Fatalf("log: %v", logs)
	}
	call("container.stop", map[string]any{"engine": engine, "name": name})
	call("container.remove", map[string]any{"engine": engine, "name": name})
	if out, _ := exec.Command(engine, "ps", "-a", "--filter", "name="+name, "--format", "{{.Names}}").Output(); strings.TrimSpace(string(out)) != "" {
		t.Fatalf("still there: %s", out)
	}
}
