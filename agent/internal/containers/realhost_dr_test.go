//go:build realhost

package containers

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"log/slog"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/backup"
	"github.com/NimVor/nimvor/agent/internal/config"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/filesystem"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/jobs"
	"github.com/NimVor/nimvor/agent/internal/platform"
)

// Disaster recovery: an application is backed up to storage away from the server, then everything the server held of it
// is destroyed (containers, volumes, files, the agent's state and its backup key). A second agent with an empty state
// folder, given only the exported key and the storage, brings it back.
//
// NIMVOR_DR_REMOTE is a JSON storage (S3 or SFTP) to check against a real service; without it a folder is used.
// Checked so with versitygw (S3) and OpenSSH (SFTP) in containers on the same machine.
func TestRealHostDisasterRecovery(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("needs root")
	}
	help, _ := exec.Command("docker", "compose", "config", "--help").CombinedOutput()
	if !strings.Contains(string(help), "--no-env-resolution") {
		t.Log("no Docker Compose new enough for hosted applications here: nothing to recover")
		return
	}
	const app, image = "nimvor-rh-dr", "docker.io/library/busybox:1.36"
	remote := map[string]any{"type": "local", "path": "/backup/" + app}
	if raw := os.Getenv("NIMVOR_DR_REMOTE"); raw != "" {
		remote = nil
		if err := json.Unmarshal([]byte(raw), &remote); err != nil {
			t.Fatalf("NIMVOR_DR_REMOTE: %v", err)
		}
	}
	targets := []map[string]any{{"id": "1", "name": "away", "keep": 3, "remote": remote}}
	ctx := context.Background()
	root := filesystem.Host()

	// Each server has its own agent state, and so its own backup key.
	server := func() (*host.Env, func(string, map[string]any) map[string]any) {
		log := slog.New(slog.NewTextHandler(io.Discard, nil))
		jm, _ := jobs.NewManager(t.TempDir(), 1, time.Minute*10, log)
		cfg := config.Default()
		cfg.StateDir = t.TempDir()
		env := host.New(cfg, root, platform.Detect(root), execx.NewSystemRunner(300*time.Second), jm, log)
		r := actions.NewRegistry(true)
		Register(r, env)
		return env, func(name string, in map[string]any) map[string]any {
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
			if id, ok := m["job_id"].(string); ok {
				env.Jobs.Drain()
				if j, _ := env.Jobs.Get(id); j.Error != "" {
					out, _, _ := env.Jobs.Log(id, 0)
					t.Fatalf("%s: %s\n%s", name, j.Error, out)
				}
			}
			return m
		}
	}
	first, one := server()
	_, statErr := os.Stat("/etc/nimvor")
	hadEtc := statErr == nil
	lose := func(env *host.Env) {
		_ = exec.Command("docker", "compose", "-p", app, "down", "-v").Run()
		dir, _ := env.Root.Path(execx.ComposeDir + "/" + app)
		_ = os.RemoveAll(dir)
		_ = os.RemoveAll(appBackupDir(env, app))
		_ = os.RemoveAll(env.Cfg.StateDir)
	}
	if err := os.MkdirAll("/backup/"+app, 0o700); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		lose(first)
		_ = exec.Command("nft", "delete", "table", "inet", "nimvor_tenants").Run()
		_ = os.Remove(execx.NftTenantFile)
		_ = os.RemoveAll("/backup/" + app)
		if !hadEtc {
			_ = os.Remove("/etc/nimvor")
		}
	})

	port := FreePorts(1)[0]
	yaml := fmt.Sprintf("services:\n  web:\n    image: %s\n    command: [\"httpd\", \"-f\", \"-p\", \"8080\", \"-h\", \"/data\"]\n    environment:\n      SECRET: ${SECRET}\n    ports:\n      - \"127.0.0.1:%d:8080\"\n    volumes:\n      - data:/data\nvolumes:\n  data: {}\n", image, port)
	one("compose.deploy", map[string]any{"name": app, "yaml": yaml, "env": "SECRET=only-in-the-backup-7\n", "owner": "7", "tenant": map[string]int{"cpu_percent": 50, "memory_mb": 128}})
	// A file large enough that a storage that cuts uploads short is noticed.
	// NIMVOR_DR_MB makes it large enough for an S3 upload in parts (over 64 MB).
	mb, _ := strconv.Atoi(os.Getenv("NIMVOR_DR_MB"))
	mb = max(mb, 20)
	script := "head -c " + strconv.Itoa(mb*1000000) + " /dev/urandom > /data/big; sha256sum /data/big | cut -d' ' -f1 > /data/big.sum; echo page-from-the-first-server > /data/index.html; chown 999:998 /data/big"
	if out, err := exec.Command("docker", "exec", app+"-web-1", "sh", "-c", script).CombinedOutput(); err != nil {
		t.Fatalf("%v %s", err, out)
	}
	inside := func(cmd string) string {
		t.Helper()
		var out []byte
		var err error
		for range 20 {
			if out, err = exec.Command("docker", "exec", app+"-web-1", "sh", "-c", cmd).CombinedOutput(); err == nil {
				return strings.TrimSpace(string(out))
			}
			time.Sleep(500 * time.Millisecond)
		}
		t.Fatalf("%s: %v %s", cmd, err, out)
		return ""
	}
	want := inside("cat /data/big.sum; stat -c '%u:%g' /data/big")
	one("compose.backup", map[string]any{"name": app, "tenant_owner": "7", "kind": "manual", "caps": []map[string]any{{"mb": 500, "owners": []string{"7"}}}})
	list := one("compose.backups", map[string]any{"name": app, "tenant_owner": "7"})["backups"].([]any)
	file := list[0].(map[string]any)["file"].(string)
	one("compose.backup_push", map[string]any{"name": app, "tenant_owner": "7", "file": file, "targets": targets})

	key, err := backup.ServerKey(first)
	if err != nil {
		t.Fatal(err)
	}
	const passphrase = "a passphrase written down off the server"
	exported, err := backup.ExportKey(key, passphrase)
	if err != nil {
		t.Fatal(err)
	}
	doc, _ := json.Marshal(exported)

	// The server is lost.
	lose(first)
	if out, _ := exec.Command("docker", "volume", "ls", "-q", "--filter", "name="+app).Output(); strings.TrimSpace(string(out)) != "" {
		t.Fatalf("volumes left: %s", out)
	}

	second, two := server()
	t.Cleanup(func() { lose(second) })
	// Without the key the copies cannot be read.
	if seen := two("compose.remote_backups", map[string]any{"targets": targets}); strings.Contains(fmt.Sprint(seen), app) {
		t.Fatalf("a server without the key read the copies: %v", seen)
	}
	unwrapped, err := backup.UnwrapKey(doc, passphrase)
	if err != nil {
		t.Fatal(err)
	}
	// Listing made this server a key of its own; the exported one replaces it.
	_ = os.Remove(filepath.Join(second.Cfg.StateDir, "backup.key"))
	if _, err := backup.InstallKey(filepath.Join(second.Cfg.StateDir, "backup.key"), unwrapped); err != nil {
		t.Fatal(err)
	}
	if seen := two("compose.remote_backups", map[string]any{"targets": targets}); !strings.Contains(fmt.Sprint(seen), app) {
		t.Fatalf("the copy is not found: %v", seen)
	}
	two("compose.recover", map[string]any{"name": app, "file": file, "owner": "9", "limits": map[string]int{"cpu_percent": 50, "memory_mb": 128}, "targets": targets})

	if got := inside("cat /data/big.sum; stat -c '%u:%g' /data/big"); got != want {
		t.Fatalf("recovered %q, wanted %q", got, want)
	}
	if got := inside("sha256sum /data/big | cut -d' ' -f1"); !strings.HasPrefix(want, got) {
		t.Fatalf("the file's content changed: %s", got)
	}
	env, _ := exec.Command("docker", "inspect", "--format", "{{.Config.Env}} {{.HostConfig.Memory}}", app+"-web-1").Output()
	if !strings.Contains(string(env), "SECRET=only-in-the-backup-7") || !strings.Contains(string(env), "134217728") {
		t.Fatalf("settings or limits: %s", env)
	}
	page, _ := exec.Command("curl", "-s", "--max-time", "5", fmt.Sprintf("http://127.0.0.1:%d/index.html", port)).Output()
	if strings.TrimSpace(string(page)) != "page-from-the-first-server" {
		t.Fatalf("the recovered application answers %q", page)
	}
}
