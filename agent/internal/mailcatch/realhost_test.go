//go:build realhost

package mailcatch

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"log/slog"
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
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/jobs"
	"github.com/NimVor/nimvor/agent/internal/platform"
)

// TestRealHostPHPMailReachesTheInbox runs a real PHP's mail() with the sendmail_path a website in capture mode gets,
// using the real agent binary as the sendmail command, against the real inbox on a real loopback port.
func TestRealHostPHPMailReachesTheInbox(t *testing.T) {
	if _, err := exec.LookPath("php"); err != nil {
		t.Skip("php is not installed")
	}
	bin := os.Getenv("NIMVOR_AGENT_BIN")
	if bin == "" {
		bin = filepath.Join(t.TempDir(), "nimvor-agent")
		if out, err := exec.Command("go", "build", "-o", bin, "../../cmd/nimvor-agent").CombinedOutput(); err != nil {
			t.Skipf("cannot build the agent here: %v\n%s", err, out)
		}
	}
	cfg := config.Default()
	cfg.StateDir = t.TempDir()
	cfg.AllowWriteActions = true
	log := slog.New(slog.NewTextHandler(io.Discard, nil))
	jm, _ := jobs.NewManager(t.TempDir(), 1, time.Minute, log)
	root := filesystem.Host()
	env := host.New(cfg, root, platform.Detect(root), execx.NewSystemRunner(time.Minute), jm, log)
	r := actions.NewRegistry(true)
	Register(r, env)
	defer theSink(env).Apply(Config{})
	port := freePort(t)
	a, _ := r.Lookup("mailcatch.configure")
	raw, _ := json.Marshal(map[string]any{"enabled": true, "port": port})
	if _, err := a.Handler(context.Background(), raw); err != nil {
		t.Fatal(err)
	}
	php := fmt.Sprintf(`var_dump(mail("dev@example.org", "Wélcome ✓", "Hello\n.\nfrom PHP", "From: shop@shop.test\r\nContent-Type: text/plain; charset=utf-8"));`)
	cmd := exec.Command("php", "-d", fmt.Sprintf("sendmail_path=%s sendmail --smtp 127.0.0.1:%d -t -i", bin, port), "-r", php)
	out, err := cmd.CombinedOutput()
	if err != nil || !strings.Contains(string(out), "bool(true)") {
		t.Fatalf("php: %v %s", err, out)
	}
	l, _ := r.Lookup("mailcatch.list")
	res, err := l.Handler(context.Background(), json.RawMessage(`{}`))
	if err != nil {
		t.Fatal(err)
	}
	b, _ := json.Marshal(res)
	if !strings.Contains(string(b), `"total":1`) || !strings.Contains(string(b), "shop@shop.test") {
		t.Fatalf("%s", b)
	}
}
