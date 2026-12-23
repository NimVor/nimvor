//go:build realhost

package deploy

import (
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

// Real git, as a real website account: status of a real checkout (branches, ahead/behind of a local upstream, changed and
// new files, a remote with a token in its URL that must not be shown), switching branches (refused with uncommitted
// changes, allowed when forced), and the checkout left in the state asked for.
func TestRealHostGitOperations(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("needs root")
	}
	if _, err := exec.LookPath("git"); err != nil {
		t.Skip("git is not installed")
	}
	const sites, name, domain = "/srv/nimvor-rt-git", "rtgit", "git.test"
	home := filepath.Join(sites, domain)
	cleanup := func() {
		exec.Command("pkill", "-KILL", "-u", name).Run()
		exec.Command("userdel", "-f", name).Run()
		os.RemoveAll(sites)
	}
	cleanup()
	if out, err := exec.Command("useradd", "--home-dir", home, "--no-create-home", "--shell", "/usr/sbin/nologin", "--user-group", "--uid", "2894", name).CombinedOutput(); err != nil {
		t.Fatalf("useradd: %s", out)
	}
	t.Cleanup(cleanup)
	os.MkdirAll(filepath.Join(home, "app"), 0o750)
	os.Chmod(sites, 0o755)
	exec.Command("chown", "-R", name+":"+name, home).Run()
	os.Chmod(home, 0o710)
	app := filepath.Join(home, "app")
	asUser := func(args ...string) string {
		t.Helper()
		c := exec.Command("runuser", append([]string{"-u", name, "--", "git", "-C", app, "-c", "user.name=T", "-c", "user.email=t@example.org"}, args...)...)
		c.Env = append(os.Environ(), "HOME="+home)
		out, err := c.CombinedOutput()
		if err != nil {
			t.Fatalf("git %v: %v\n%s", args, err, out)
		}
		return strings.TrimSpace(string(out))
	}
	asUser("init", "-q", "-b", "main")
	os.WriteFile(filepath.Join(app, "index.php"), []byte("<?php echo 1;\n"), 0o644)
	exec.Command("chown", "-R", name+":"+name, app).Run()
	asUser("add", ".")
	asUser("commit", "-q", "-m", "First")
	asUser("checkout", "-q", "-b", "feature")
	os.WriteFile(filepath.Join(app, "feature.txt"), []byte("f\n"), 0o644)
	exec.Command("chown", "-R", name+":"+name, app).Run()
	asUser("add", ".")
	asUser("commit", "-q", "-m", "Feature work")
	asUser("checkout", "-q", "main")
	asUser("remote", "add", "origin", "https://ci:tok3n-secret@example.invalid/acme/shop.git")
	asUser("branch", "--set-upstream-to=feature", "main") // a local upstream: main is 1 behind it
	os.WriteFile(filepath.Join(app, "index.php"), []byte("<?php echo 2;\n"), 0o644)
	os.WriteFile(filepath.Join(app, "notes.txt"), []byte("x\n"), 0o644)
	exec.Command("chown", "-R", name+":"+name, app).Run()

	cfg := config.Default()
	cfg.StateDir = t.TempDir()
	cfg.SitesRoot = sites
	cfg.AllowWriteActions = true
	log := slog.New(slog.NewTextHandler(io.Discard, nil))
	jm, _ := jobs.NewManager(t.TempDir(), 1, time.Minute, log)
	root := filesystem.Host()
	env := host.New(cfg, root, platform.Detect(root), execx.NewSystemRunner(5*time.Minute), jm, log)
	ctx := context.Background()
	req := RepoRequest{Domain: domain, User: name, Root: home, Path: "app"}

	st, err := Status(ctx, env, req)
	if err != nil {
		t.Fatal(err)
	}
	if st.Branch != "main" || st.Upstream != "feature" || st.Behind != 1 || st.Ahead != 0 || st.Clean {
		t.Fatalf("%+v", st)
	}
	got := map[string]string{}
	for _, c := range st.Changes {
		got[c.Path] = c.Status
	}
	if got["index.php"] != "M" || got["notes.txt"] != "??" {
		t.Fatalf("changes: %+v", st.Changes)
	}
	for _, r := range st.Remotes {
		if strings.Contains(r, "tok3n") || strings.Contains(r, "ci:") {
			t.Fatalf("token shown: %q", r)
		}
	}
	if len(st.Remotes) == 0 || len(st.Branches) != 2 || len(st.Log) != 1 || st.Log[0].Subject != "First" {
		t.Fatalf("remotes/branches/log: %+v", st)
	}
	// Reading did not touch the files.
	if b, _ := os.ReadFile(filepath.Join(app, "index.php")); string(b) != "<?php echo 2;\n" {
		t.Fatal("status changed a file")
	}

	req.Branch = "feature"
	if _, err := Checkout(ctx, env, req); err == nil {
		t.Fatal("switched with uncommitted changes")
	}
	if got := asUser("rev-parse", "--abbrev-ref", "HEAD"); got != "main" {
		t.Fatalf("the branch changed to %s", got)
	}
	if b, _ := os.ReadFile(filepath.Join(app, "index.php")); string(b) != "<?php echo 2;\n" {
		t.Fatal("changes were lost without being asked")
	}
	// A fast-forward pull of a local upstream is not offered (it fetches origin first, unreachable here): nothing changes.
	if _, err := Pull(ctx, env, RepoRequest{Domain: domain, User: name, Root: home, Path: "app"}); err == nil {
		t.Fatal("pulled with uncommitted changes")
	}
	req.Force = true
	st, err = Checkout(ctx, env, req)
	if err != nil {
		t.Fatal(err)
	}
	if st.Branch != "feature" {
		t.Fatalf("%+v", st)
	}
	if _, err := os.Stat(filepath.Join(app, "feature.txt")); err != nil {
		t.Fatal("the branch's files are not there")
	}
	// Owned by the account throughout.
	if out, _ := exec.Command("stat", "-c", "%U", filepath.Join(app, ".git")).Output(); strings.TrimSpace(string(out)) != name {
		t.Fatalf("owner %q", out)
	}
	// A fetch from an unreachable remote says so plainly and changes nothing.
	if _, err := Fetch(ctx, env, req); err == nil || !strings.Contains(err.Error(), "fetch failed") {
		t.Fatalf("fetch: %v", err)
	}
}
