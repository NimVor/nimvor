//go:build realhost

package containers

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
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
	answering := func() string {
		for _, e := range []string{"docker", "podman"} {
			if _, err := exec.LookPath(e); err == nil && exec.Command(e, "info").Run() == nil {
				return e
			}
		}
		return ""
	}
	engine := answering()
	// On the RHEL family both runtimes are installed by the agent and checked in turn: Podman, which the system ships,
	// and then Docker from Docker's repository beside it, which is what applications need there.
	rpm := platform.Detect(filesystem.Host()).PackageManager() == "dnf"
	// The VM matrix starts without a runtime, so the agent's own installer is what gets checked there.
	install := engine == "" && os.Getenv("CI") != ""
	if engine == "" && !install {
		t.Skip("no container runtime answers here")
	}
	root := filesystem.Host()
	log := slog.New(slog.NewTextHandler(io.Discard, nil))
	jm, _ := jobs.NewManager(t.TempDir(), 1, time.Minute*10, log)
	cfg := config.Default()
	cfg.StateDir = t.TempDir()
	env := host.New(cfg, root, platform.Detect(root), execx.NewSystemRunner(120*time.Second), jm, log)
	r := actions.NewRegistry(true)
	Register(r, env)
	ctx := context.Background()
	installEngine := func(t *testing.T, engine string) {
		t.Helper()
		a, err := r.Lookup("container_runtime.install")
		if err != nil {
			t.Fatal(err)
		}
		res, err := a.Handler(ctx, json.RawMessage(`{"engine":"`+engine+`"}`))
		if err != nil {
			t.Fatalf("container_runtime.install: %v", err)
		}
		started, _ := res.(map[string]any)
		env.Jobs.Drain()
		id, _ := started["job_id"].(string)
		if j, _ := env.Jobs.Get(id); j.Error != "" {
			out, _, _ := env.Jobs.Log(id, 0)
			t.Log(out)
			t.Fatalf("installing %s: %s", engine, j.Error)
		}
		if out, err := exec.Command(engine, "info").CombinedOutput(); err != nil {
			t.Fatalf("after installing %s, it does not answer: %s", engine, out)
		}
		if engine == "docker" {
			out, err := exec.Command("docker", "compose", "version").CombinedOutput()
			t.Logf("docker compose version: %s", strings.TrimSpace(string(out)))
			if err != nil {
				t.Fatalf("Compose is missing after the installation: %v", err)
			}
		}
	}
	engines := []string{engine}
	if install {
		engines = []string{"docker"}
		if rpm {
			engines = []string{"podman", "docker"}
		}
	}
	for _, id := range engines {
		engine = id
		t.Run(id, func(t *testing.T) {
			if install {
				installEngine(t, id)
			}
			checkRuntime(t, id, env, r, jm)
		})
	}
}

// checkRuntime drives one installed runtime through the agent's actions.
func checkRuntime(t *testing.T, engine string, env *host.Env, r *actions.Registry, jm *jobs.Manager) {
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
			var ae *actions.Error
			if errors.As(err, &ae) {
				out, _ := exec.Command(engine, "ps", "-a").CombinedOutput()
				t.Fatalf("%s: %v\ndetails: %s\n%s", name, err, ae.Details, out)
			}
			t.Fatalf("%s: %v", name, err)
		}
		b, _ := json.Marshal(res)
		var m map[string]any
		_ = json.Unmarshal(b, &m)
		return m
	}
	t.Logf("container runtime under test: %s", engine)
	// What the panel is told about deploying applications must match what this Compose can do.
	if engine == "docker" {
		help, _ := exec.Command("docker", "compose", "config", "--help").CombinedOutput()
		st, _ := json.Marshal(call("container_runtime.status", map[string]any{"engine": "docker"}))
		if want := strings.Contains(string(help), "--no-env-resolution"); strings.Contains(string(st), `"compose_checks":true`) != want {
			t.Fatalf("compose_checks should be %v: %s", want, st)
		}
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
	// Restarting starts a new monitor; both it and the first must outlive the command that made them.
	call("container.restart", map[string]any{"engine": engine, "name": name})
	call("container.stop", map[string]any{"engine": engine, "name": name})
	call("container.remove", map[string]any{"engine": engine, "name": name})
	if out, _ := exec.Command(engine, "ps", "-a", "--filter", "name="+name, "--format", "{{.Names}}").Output(); strings.TrimSpace(string(out)) != "" {
		t.Fatalf("still there: %s", out)
	}

	// A volume's files go into a backup and come back into a new volume.
	const vol, copyVol, writer = "nimvor-rh-vol", "nimvor-rh-vol-copy", "nimvor-rh-writer"
	t.Cleanup(func() {
		_ = exec.Command(engine, "rm", "-f", writer).Run()
		_ = exec.Command(engine, "volume", "rm", vol).Run()
		_ = exec.Command(engine, "volume", "rm", copyVol).Run()
	})
	finished := func(started map[string]any) {
		t.Helper()
		env.Jobs.Drain()
		id, _ := started["job_id"].(string)
		if j, _ := env.Jobs.Get(id); j.Error != "" {
			out, _, _ := env.Jobs.Log(id, 0)
			t.Fatalf("job: %s\n%s", j.Error, out)
		}
	}
	const image = "docker.io/library/busybox:1.36"
	call("volume.create", map[string]any{"engine": engine, "name": vol})
	call("container.create", map[string]any{"engine": engine, "name": writer, "image": image, "owner": "1", "start": true,
		"mounts": []map[string]any{{"source": vol, "target": "/data"}}, "command": []string{"sh", "-c", "echo kept-by-backup > /data/note; sleep 300"}})
	env.Jobs.Drain()
	time.Sleep(2 * time.Second)
	call("container.stop", map[string]any{"engine": engine, "name": writer})
	finished(call("volume.backup", map[string]any{"engine": engine, "name": vol}))
	list, _ := call("volume.backups", map[string]any{})["backups"].([]any)
	file := ""
	for _, b := range list {
		if m, _ := b.(map[string]any); m["volume"] == vol {
			file, _ = m["file"].(string)
		}
	}
	if file == "" {
		t.Fatalf("no backup of %s: %v", vol, list)
	}
	t.Cleanup(func() {
		raw, _ := json.Marshal(map[string]any{"file": file})
		if a, err := r.Lookup("volume.backup_remove"); err == nil {
			_, _ = a.Handler(ctx, raw)
		}
	})
	finished(call("volume.restore", map[string]any{"engine": engine, "file": file, "volume": copyVol, "image": image}))
	out, err := exec.Command(engine, "run", "--rm", "-v", copyVol+":/data", image, "cat", "/data/note").Output()
	if err != nil || strings.TrimSpace(string(out)) != "kept-by-backup" {
		t.Fatalf("restored file: %q %v", out, err)
	}

	// Images are listed, and a private network can be joined, left and removed.
	images, _ := call("image.list", map[string]any{"engine": engine})["images"].([]any)
	if b, _ := json.Marshal(images); !strings.Contains(string(b), "busybox:1.36") {
		t.Fatalf("image list: %s", b)
	}
	const network = "nimvor-rh-net"
	t.Cleanup(func() { _ = exec.Command(engine, "network", "rm", "-f", network).Run() })
	call("network.create", map[string]any{"engine": engine, "name": network, "internal": true})
	call("network.connect", map[string]any{"engine": engine, "name": network, "container": writer})
	call("network.disconnect", map[string]any{"engine": engine, "name": network, "container": writer})
	call("network.remove", map[string]any{"engine": engine, "name": network})

	// Compose applications are Docker's; Debian 12 has no Compose 2.
	if engine == "docker" && exec.Command("docker", "compose", "version").Run() == nil {
		const app = "nimvor-rh-app"
		t.Cleanup(func() { _ = exec.Command("docker", "compose", "-p", app, "down", "-v").Run() })
		yaml := "services:\n  web:\n    image: " + image + "\n    command: [\"sleep\", \"300\"]\n    volumes:\n      - data:/data\nvolumes:\n  data: {}\n"
		// A Compose without the option NimVor checks files with (Debian 13's) must say so and deploy nothing.
		help, _ := exec.Command("docker", "compose", "config", "--help").CombinedOutput()
		if !strings.Contains(string(help), "--no-env-resolution") {
			check, _ := json.Marshal(call("compose.validate", map[string]any{"name": app, "yaml": yaml, "owner": "1"}))
			if !strings.Contains(string(check), "too old") {
				t.Fatalf("an unsupported Compose was not named as such: %s", check)
			}
			return
		}
		finished(call("compose.deploy", map[string]any{"name": app, "yaml": yaml, "owner": "1"}))
		st, _ := json.Marshal(call("compose.status", map[string]any{"name": app}))
		if !strings.Contains(string(st), `"state":"running"`) {
			t.Fatalf("compose status: %s", st)
		}
		// The application's volume, which Compose made, is backed up and restored in place.
		const data = app + "_data"
		note := func(script string) string {
			t.Helper()
			out, err := exec.Command("docker", "exec", app+"-web-1", "sh", "-c", script).CombinedOutput()
			if err != nil {
				t.Fatalf("%s: %v %s", script, err, out)
			}
			return strings.TrimSpace(string(out))
		}
		note("echo kept > /data/note")
		if vols, _ := json.Marshal(call("volume.list", map[string]any{"engine": engine})); !strings.Contains(string(vols), data) {
			t.Fatalf("the application's volume is not listed: %s", vols)
		}
		finished(call("volume.backup", map[string]any{"engine": engine, "name": data}))
		note("echo changed > /data/note")
		backups, _ := call("volume.backups", map[string]any{})["backups"].([]any)
		saved := ""
		for _, b := range backups {
			if m, _ := b.(map[string]any); m["volume"] == data {
				saved, _ = m["file"].(string)
			}
		}
		t.Cleanup(func() {
			raw, _ := json.Marshal(map[string]any{"file": saved})
			if a, err := r.Lookup("volume.backup_remove"); err == nil {
				_, _ = a.Handler(ctx, raw)
			}
		})
		finished(call("compose.stop", map[string]any{"name": app}))
		finished(call("volume.restore", map[string]any{"engine": engine, "file": saved, "volume": data, "overwrite": true, "image": image}))
		finished(call("compose.start", map[string]any{"name": app}))
		if got := note("cat /data/note"); got != "kept" {
			t.Fatalf("restored into the application's volume: %q", got)
		}
		finished(call("compose.remove", map[string]any{"name": app, "volumes": true}))

		// A tenant application: limited, its port closed to every account but root and the web server.
		const shop = "nimvor-rh-tenant"
		// The installer reads a left-over /etc/nimvor as an unfinished installation, and it runs after these tests.
		_, statErr := os.Stat("/etc/nimvor")
		hadEtc := statErr == nil
		t.Cleanup(func() {
			_ = os.Remove(execx.NftTenantFile)
			_ = os.RemoveAll(appBackupDir(env, shop))
			if !hadEtc {
				_ = os.Remove("/etc/nimvor")
			}
		})
		t.Cleanup(func() {
			_ = exec.Command("docker", "compose", "-p", shop, "down", "-v").Run()
			_ = exec.Command("nft", "delete", "table", "inet", "nimvor_tenants").Run()
		})
		port := FreePorts(1)[0]
		site := fmt.Sprintf("services:\n  web:\n    image: %s\n    command: [\"httpd\", \"-f\", \"-p\", \"8080\", \"-h\", \"/tmp\"]\n    ports:\n      - \"127.0.0.1:%d:8080\"\n", image, port)
		finished(call("compose.deploy", map[string]any{"name": shop, "yaml": site, "owner": "7", "tenant": map[string]int{"cpu_percent": 50, "memory_mb": 128}}))
		limits, _ := exec.Command("docker", "inspect", "--format", "{{.HostConfig.Memory}} {{.HostConfig.NanoCpus}} {{.HostConfig.PidsLimit}} {{.HostConfig.SecurityOpt}}", shop+"-web-1").Output()
		if got := strings.TrimSpace(string(limits)); got != "134217728 500000000 512 [no-new-privileges:true]" {
			t.Fatalf("limits: %s", got)
		}
		answer := func(uid string) string {
			out, _ := exec.Command("setpriv", "--reuid="+uid, "--regid=65534", "--clear-groups", "curl", "-s", "-o", "/dev/null", "-w", "%{http_code}", "--max-time", "5", fmt.Sprintf("http://127.0.0.1:%d/", port)).Output()
			return string(out)
		}
		if got := answer("0"); got == "000" || got == "" {
			t.Fatalf("root cannot reach the application: %q", got)
		}
		if got := answer("65534"); got != "000" {
			t.Fatalf("another account reached a tenant's port: %q", got)
		}
		if _, err := func() (any, error) {
			a, _ := r.Lookup("compose.logs")
			raw, _ := json.Marshal(map[string]any{"name": shop, "tenant_owner": "8"})
			return a.Handler(ctx, raw)
		}(); err == nil {
			t.Fatal("another account read the log")
		}
		// Its volume is measured, and a redeploy that changes one value keeps the others, the owner and the limits.
		stateful := fmt.Sprintf("services:\n  web:\n    image: %s\n    command: [\"sh\", \"-c\", \"head -c 3000000 /dev/zero > /data/blob; exec httpd -f -p 8080 -h /tmp\"]\n    environment:\n      SITE: ${SITE}\n      PASS: ${PASS}\n    ports:\n      - \"127.0.0.1:%d:8080\"\n    volumes:\n      - data:/data\nvolumes:\n  data: {}\n", image, port)
		finished(call("compose.deploy", map[string]any{"name": shop, "yaml": stateful, "env": "SITE=http://localhost\nPASS=kept-value-123\n", "owner": "7", "tenant": map[string]int{"cpu_percent": 50, "memory_mb": 128}}))
		used, _ := json.Marshal(call("compose.storage", map[string]any{"name": shop, "tenant_owner": "7"}))
		if string(used) != `{"complete":true,"total_mb":2.9,"volumes":[{"name":"data","size_known":true,"size_mb":2.9}]}` {
			t.Fatalf("storage: %s", used)
		}
		st2, _ := json.Marshal(call("compose.stats", map[string]any{"name": shop, "tenant_owner": "7"}))
		var seen struct {
			Apps []AppStat `json:"apps"`
		}
		if json.Unmarshal(st2, &seen) != nil || len(seen.Apps) != 1 || len(seen.Apps[0].Services) != 1 {
			t.Fatalf("stats: %s", st2)
		}
		if w := seen.Apps[0].Services[0]; w.Service != "web" || w.State != "running" || w.MemBytes <= 0 || w.MemLimit != 134217728 || w.StartedAt == "" {
			t.Fatalf("stats: %s", st2)
		}
		finished(call("compose.deploy", map[string]any{"name": shop, "yaml": stateful, "env": "SITE=https://shop.example.test\nPASS=*****\n", "owner": "7"}))
		after, _ := exec.Command("docker", "inspect", "--format", "{{.HostConfig.Memory}} {{.Config.Env}}", shop+"-web-1").Output()
		for _, want := range []string{"134217728 ", "SITE=https://shop.example.test", "PASS=kept-value-123"} {
			if !strings.Contains(string(after), want) {
				t.Fatalf("after the redeploy, no %q: %s", want, after)
			}
		}
		// New limits on a running application reach its containers, and the settings stay.
		for _, mb := range []int{256, 128} {
			finished(call("compose.deploy", map[string]any{"name": shop, "yaml": stateful, "env": "SITE=*****\nPASS=*****\n", "owner": "7", "tenant": map[string]int{"cpu_percent": 100, "memory_mb": mb}}))
			got, _ := exec.Command("docker", "inspect", "--format", "{{.HostConfig.Memory}} {{.HostConfig.NanoCpus}} {{.Config.Env}}", shop+"-web-1").Output()
			if want := fmt.Sprintf("%d 1000000000 ", mb<<20); !strings.HasPrefix(string(got), want) || !strings.Contains(string(got), "PASS=kept-value-123") {
				t.Fatalf("after resizing to %d MB: %s", mb, got)
			}
		}
		// Backup, restore and a failing update: the files come back with their owners and modes.
		inside := func(script string) string {
			t.Helper()
			var out []byte
			var err error
			for range 20 {
				if out, err = exec.Command("docker", "exec", shop+"-web-1", "sh", "-c", script).CombinedOutput(); err == nil {
					break
				}
				time.Sleep(500 * time.Millisecond)
			}
			if err != nil {
				t.Fatalf("%s: %v %s", script, err, out)
			}
			return strings.TrimSpace(string(out))
		}
		state := func() string {
			return inside("cat /data/word; stat -c '%u:%g %a %n' /data /data/sub /data/sub/own")
		}
		inside("echo first > /data/word; mkdir -p /data/sub; echo x > /data/sub/own; chown -R 999:998 /data/sub; chmod 700 /data/sub; chmod 600 /data/sub/own; chown 997:996 /data; chmod 750 /data")
		want := state()
		caps := []map[string]any{{"mb": 100, "owners": []string{"7"}}}
		finished(call("compose.backup", map[string]any{"name": shop, "tenant_owner": "7", "kind": "manual", "caps": caps}))
		list := func() []any {
			return call("compose.backups", map[string]any{"name": shop, "tenant_owner": "7"})["backups"].([]any)
		}
		if len(list()) != 1 {
			t.Fatalf("backups: %v", list())
		}
		file := list()[0].(map[string]any)["file"].(string)
		inside("echo second > /data/word; rm -r /data/sub; echo new > /data/added")
		finished(call("compose.restore", map[string]any{"name": shop, "tenant_owner": "7", "file": file}))
		if got := state(); got != want {
			t.Fatalf("restored:\n%s\nwanted:\n%s", got, want)
		}
		if got := inside("ls /data"); strings.Contains(got, "added") {
			t.Fatalf("files newer than the backup stayed: %s", got)
		}
		// An update whose container changes the data and then dies is undone, data included.
		bad := strings.Replace(stateful, "exec httpd -f -p 8080 -h /tmp", "echo migrated > /data/word; exit 1", 1)
		a, _ := r.Lookup("compose.upgrade")
		raw, _ := json.Marshal(map[string]any{"name": shop, "tenant_owner": "7", "yaml": bad})
		res, err := a.Handler(ctx, raw)
		if err != nil {
			t.Fatal(err)
		}
		jid := res.(map[string]any)["job_id"].(string)
		for {
			j, _ := jm.Get(jid)
			if j.Status == jobs.Failed || j.Status == jobs.Succeeded {
				if j.Status != jobs.Failed || !strings.Contains(j.Error, "as before") {
					log, _, _ := jm.Log(jid, 0)
					t.Fatalf("upgrade: %s %s\n%s", j.Status, j.Error, log)
				}
				break
			}
			time.Sleep(time.Second)
		}
		if got := state(); got != want {
			t.Fatalf("after the failed update:\n%s\nwanted:\n%s", got, want)
		}
		if n := len(list()); n != 3 { // manual, pre-restore, pre-update
			t.Fatalf("backups: %v", list())
		}
		// A copy off the application, then the application lost: it comes back from the copy alone.
		store := []map[string]any{{"id": "1", "name": "disk", "keep": 3, "remote": map[string]any{"type": "local", "path": "/backup/nv-realhost-" + shop}}}
		if err := os.MkdirAll("/backup/nv-realhost-"+shop, 0o700); err != nil {
			t.Fatal(err)
		}
		defer os.RemoveAll("/backup/nv-realhost-" + shop)
		finished(call("compose.backup_push", map[string]any{"name": shop, "tenant_owner": "7", "file": file, "targets": store}))
		finished(call("compose.remove", map[string]any{"name": shop, "volumes": true, "tenant_owner": "7"}))
		finished(call("compose.recover", map[string]any{"name": shop, "file": file, "owner": "9", "limits": map[string]int{"cpu_percent": 50, "memory_mb": 128}, "targets": store}))
		if got := state(); got != want {
			t.Fatalf("recovered:\n%s\nwanted:\n%s", got, want)
		}
		if got := answer("0"); got == "000" || got == "" {
			t.Fatalf("the recovered application does not answer: %q", got)
		}
		if got := answer("65534"); got != "000" {
			t.Fatalf("the recovered application's port is open to others: %q", got)
		}
		finished(call("compose.remove", map[string]any{"name": shop, "volumes": true, "tenant_owner": "9"}))
		if left := ListAppBackups(env, shop, ""); len(left) != 0 {
			t.Fatalf("backups of a removed application stayed: %v", left)
		}
		if out, _ := exec.Command("docker", "volume", "ls", "-q", "--filter", "name="+shop).Output(); strings.TrimSpace(string(out)) != "" {
			t.Fatalf("volumes left: %s", out)
		}
		if out, _ := exec.Command("docker", "ps", "-a", "--filter", "label=com.docker.compose.project="+app, "-q").Output(); strings.TrimSpace(string(out)) != "" {
			t.Fatalf("compose left containers: %s", out)
		}
	}
}
