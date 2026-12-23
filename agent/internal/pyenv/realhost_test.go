//go:build realhost

package pyenv

import (
	"archive/zip"
	"bytes"
	"context"
	"io"
	"log/slog"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/NimVor/nimvor/agent/internal/config"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/filesystem"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/jobs"
	"github.com/NimVor/nimvor/agent/internal/platform"
)

// A website account makes a real virtual environment with the host's Python, installs a package from a requirements file
// (from a local wheel folder, so no network is needed), sees it listed, uses it, removes it and removes the environment.
func TestRealHostPythonEnvironment(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("needs root")
	}
	py, err := exec.LookPath("python3")
	if err != nil {
		t.Skip("python3 is not installed")
	}
	if out, err := exec.Command(py, "-c", "import venv, ensurepip").CombinedOutput(); err != nil {
		t.Skipf("this Python has no venv/ensurepip (install python3-venv): %s", out)
	}
	const sites, name, domain = "/srv/nimvor-rt-py", "rtpyenv", "py.test"
	home := filepath.Join(sites, domain)
	cleanup := func() {
		exec.Command("pkill", "-KILL", "-u", name).Run()
		exec.Command("userdel", "-f", name).Run()
		os.RemoveAll(sites)
	}
	cleanup()
	if out, err := exec.Command("useradd", "--home-dir", home, "--no-create-home", "--shell", "/usr/sbin/nologin", "--user-group", "--uid", "2893", name).CombinedOutput(); err != nil {
		t.Fatalf("useradd: %s", out)
	}
	t.Cleanup(cleanup)
	os.MkdirAll(filepath.Join(home, "app"), 0o750)
	os.Chmod(sites, 0o755)
	exec.Command("chown", "-R", name+":"+name, home).Run()
	os.Chmod(home, 0o710)

	// A wheel built by hand: a module that answers 42.
	wheels := filepath.Join(sites, "wheels")
	os.MkdirAll(wheels, 0o755)
	var zb bytes.Buffer
	zw := zip.NewWriter(&zb)
	add := func(n, c string) {
		w, _ := zw.Create(n)
		io.WriteString(w, c)
	}
	add("nimvortestpkg/__init__.py", "ANSWER = 42\n")
	add("nimvortestpkg-1.0.dist-info/METADATA", "Metadata-Version: 2.1\nName: nimvortestpkg\nVersion: 1.0\n")
	add("nimvortestpkg-1.0.dist-info/WHEEL", "Wheel-Version: 1.0\nGenerator: test\nRoot-Is-Purelib: true\nTag: py3-none-any\n")
	add("nimvortestpkg-1.0.dist-info/RECORD", "")
	zw.Close()
	wheel := filepath.Join(wheels, "nimvortestpkg-1.0-py3-none-any.whl")
	os.WriteFile(wheel, zb.Bytes(), 0o644)
	os.WriteFile(filepath.Join(home, "app/requirements.txt"), []byte("--no-index\n--find-links "+wheels+"\nnimvortestpkg==1.0\n"), 0o640)
	exec.Command("chown", "-R", name+":"+name, home).Run()

	cfg := config.Default()
	cfg.StateDir = t.TempDir()
	cfg.SitesRoot = sites
	cfg.AllowWriteActions = true
	log := slog.New(slog.NewTextHandler(io.Discard, nil))
	jm, _ := jobs.NewManager(t.TempDir(), 1, time.Minute, log)
	root := filesystem.Host()
	env := host.New(cfg, root, platform.Detect(root), execx.NewSystemRunner(10*time.Minute), jm, log)
	site := Site{Domain: domain, User: name, Root: home, Project: "app"}
	ctx := context.Background()
	var logb bytes.Buffer

	e, err := Create(ctx, env, CreateRequest{Site: site}, &logb)
	if err != nil {
		t.Fatalf("create: %v\n%s", err, logb.String())
	}
	if !e.Exists || e.Python == "" || e.Pip == "" {
		t.Fatalf("%+v", e)
	}
	if got := strings.Join(e.Requirements, ","); got != "requirements.txt" {
		t.Fatalf("requirements: %q", got)
	}
	// The environment belongs to the account, not to root.
	if out, _ := exec.Command("stat", "-c", "%U", filepath.Join(home, "app/.venv/bin/python")).Output(); strings.TrimSpace(string(out)) != name {
		t.Fatalf("owner %q", out)
	}
	if _, err := Create(ctx, env, CreateRequest{Site: site}, &logb); err == nil {
		t.Fatal("an existing environment was replaced without being asked")
	}

	logb.Reset()
	e, err = Install(ctx, env, InstallRequest{Site: site, Requirements: "requirements.txt"}, &logb)
	if err != nil {
		t.Fatalf("install: %v\n%s", err, logb.String())
	}
	found := false
	for _, p := range e.Packages {
		if p.Name == "nimvortestpkg" && p.Version == "1.0" {
			found = true
		}
	}
	if !found {
		t.Fatalf("package not listed: %+v\n%s", e.Packages, logb.String())
	}
	// Independent proof: the account itself imports it with the environment's interpreter.
	out, err := exec.Command("runuser", "-u", name, "--", filepath.Join(home, "app/.venv/bin/python"), "-c", "import nimvortestpkg; print(nimvortestpkg.ANSWER)").CombinedOutput()
	if err != nil || strings.TrimSpace(string(out)) != "42" {
		t.Fatalf("import: %v %s", err, out)
	}
	// A name that is an option is refused before anything runs.
	if _, err := Install(ctx, env, InstallRequest{Site: site, Packages: []string{"--index-url=http://127.0.0.1:9/"}}, &logb); err == nil {
		t.Fatal("an option was accepted as a package")
	}

	e, err = Uninstall(ctx, env, UninstallRequest{Site: site, Packages: []string{"nimvortestpkg"}})
	if err != nil {
		t.Fatal(err)
	}
	for _, p := range e.Packages {
		if p.Name == "nimvortestpkg" {
			t.Fatal("still installed")
		}
	}
	if err := Remove(ctx, env, site); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(filepath.Join(home, "app/.venv")); err == nil {
		t.Fatal("environment folder stayed")
	}
	if _, err := os.Stat(filepath.Join(home, "app/requirements.txt")); err != nil {
		t.Fatal("the project's own files were touched")
	}
}
