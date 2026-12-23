package deploy

import (
	"context"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

type gfx struct {
	t     *testing.T
	h     *testhost.Host
	r     *actions.Registry
	calls []string
	dirty string
}

func gsetup(t *testing.T) *gfx {
	h := testhost.New(t)
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	f := &gfx{t: t, h: h, r: r}
	site := filepath.Join(h.Base, "var/www/example.com")
	os.MkdirAll(filepath.Join(site, "app/.git"), 0o755)
	h.Env.Cfg.SitesRoot = "/var/www"
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id != "git" {
			return "", nil, false
		}
		line := strings.Join(args, " ")
		f.calls = append(f.calls, line)
		switch {
		case strings.Contains(line, "status --porcelain=v1 --branch"):
			return "## main...origin/main [ahead 2, behind 3]\n M index.php\n?? new file.txt\nA  added.go\n", nil, true
		case strings.Contains(line, "status --porcelain=v1 --untracked-files=no"):
			return f.dirty, nil, true
		case strings.Contains(line, "remote -v"):
			return "origin\thttps://ci-user:s3cret-token@github.com/acme/shop.git (fetch)\norigin\thttps://ci-user:s3cret-token@github.com/acme/shop.git (push)\n", nil, true
		case strings.Contains(line, "for-each-ref"):
			return "*\trefs/heads/main\tabc1234\t2026-09-01T10:00:00+00:00\tFix checkout\n \trefs/heads/feature\tdef5678\t2026-08-30T10:00:00+00:00\tWork in progress\n \trefs/remotes/origin/HEAD\tabc1234\t2026-09-01T10:00:00+00:00\tFix checkout\n \trefs/remotes/origin/main\tabc1234\t2026-09-01T10:00:00+00:00\tFix checkout\n \trefs/remotes/origin/release\t9999999\t2026-08-01T10:00:00+00:00\tRelease 1\n", nil, true
		case strings.Contains(line, "log -n 15"):
			return "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\tAnn\t2026-09-01T10:00:00+00:00\tFix checkout\n", nil, true
		case strings.Contains(line, "rev-parse --verify --quiet refs/heads/feature"):
			return "def5678", nil, true
		case strings.Contains(line, "rev-parse --verify --quiet refs/remotes/origin/release"):
			return "9999999", nil, true
		case strings.Contains(line, "rev-parse"):
			return "", errExit, true
		}
		return "", nil, true
	}
	return f
}

var errExit = os.ErrNotExist

func (f *gfx) call(name string, in any) (map[string]any, error) {
	a, err := f.r.Lookup(name)
	if err != nil {
		f.t.Fatalf("no action %s", name)
	}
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

func (f *gfx) req(extra map[string]any) map[string]any {
	m := map[string]any{"domain": "example.com", "user": "example", "root": "/var/www/example.com", "path": "app"}
	for k, v := range extra {
		m[k] = v
	}
	return m
}

func (f *gfx) ran(sub string) bool {
	for _, c := range f.calls {
		if strings.Contains(c, sub) {
			return true
		}
	}
	return false
}

func TestStatusParsesBranchChangesAndHidesCredentials(t *testing.T) {
	f := gsetup(t)
	m, err := f.call("git.status", f.req(nil))
	if err != nil {
		t.Fatal(err)
	}
	if m["branch"] != "main" || m["upstream"] != "origin/main" || m["ahead"].(float64) != 2 || m["behind"].(float64) != 3 || m["clean"] != false {
		t.Fatalf("%v", m)
	}
	ch := m["changes"].([]any)
	if len(ch) != 3 || ch[1].(map[string]any)["path"] != "new file.txt" || ch[1].(map[string]any)["status"] != "??" {
		t.Fatalf("%v", ch)
	}
	for _, r := range m["remotes"].([]any) {
		if strings.Contains(r.(string), "s3cret") || strings.Contains(r.(string), "ci-user") {
			t.Fatalf("credentials shown: %v", r)
		}
	}
	bs := m["branches"].([]any)
	if len(bs) != 4 {
		t.Fatalf("origin/HEAD should be left out: %v", bs)
	}
	if !bs[0].(map[string]any)["current"].(bool) || !bs[3].(map[string]any)["remote"].(bool) {
		t.Fatalf("%v", bs)
	}
	// Reading never writes: every git call is a read, with hooks and the file system monitor off.
	for _, c := range f.calls {
		for _, bad := range []string{"checkout", "merge", "fetch", "reset", "commit"} {
			if strings.Contains(c, " "+bad+" ") || strings.HasSuffix(c, " "+bad) {
				t.Fatalf("status ran %q", c)
			}
		}
		if !strings.Contains(c, "core.hooksPath=/dev/null") || !strings.Contains(c, "core.fsmonitor=false") {
			t.Fatalf("unsafe configuration: %q", c)
		}
	}
}

func TestCheckoutRefusesDirtyFilesUnlessForcedAndOnlyKnownBranches(t *testing.T) {
	f := gsetup(t)
	f.dirty = " M index.php"
	if _, err := f.call("git.checkout", f.req(map[string]any{"branch": "feature"})); err == nil {
		t.Fatal("switched with uncommitted changes")
	}
	if f.ran("checkout") {
		t.Fatal("git checkout ran")
	}
	if _, err := f.call("git.checkout", f.req(map[string]any{"branch": "feature", "force": true})); err != nil {
		t.Fatal(err)
	}
	if !f.ran("checkout --force feature --") {
		t.Fatalf("%v", f.calls)
	}
	f.dirty = ""
	f.calls = nil
	if _, err := f.call("git.checkout", f.req(map[string]any{"branch": "release"})); err != nil {
		t.Fatal(err)
	}
	if !f.ran("checkout -B release --track origin/release --") {
		t.Fatalf("remote branch: %v", f.calls)
	}
	if _, err := f.call("git.checkout", f.req(map[string]any{"branch": "nope"})); err == nil {
		t.Fatal("an unknown branch was accepted")
	}
	for _, bad := range []string{"-f", "--orphan", "a..b", "x y", "../x", "$(id)"} {
		if _, err := f.call("git.checkout", f.req(map[string]any{"branch": bad})); err == nil {
			t.Errorf("%q accepted", bad)
		}
	}
}

func TestPullIsFastForwardOnlyAndRefusesDirtyFiles(t *testing.T) {
	f := gsetup(t)
	f.dirty = " M a"
	if _, err := f.call("git.pull", f.req(nil)); err == nil || f.ran("merge") || f.ran("fetch") {
		t.Fatalf("pulled with changes: %v", f.calls)
	}
	f.dirty = ""
	f.calls = nil
	if _, err := f.call("git.pull", f.req(nil)); err != nil {
		t.Fatal(err)
	}
	if !f.ran("merge --ff-only @{upstream}") || f.ran("rebase") || f.ran("reset") || f.ran("pull") {
		t.Fatalf("%v", f.calls)
	}
}

func TestPathsAreConfinedAndAMissingCheckoutIsExplained(t *testing.T) {
	f := gsetup(t)
	for _, bad := range []map[string]any{{"path": "../other/app"}, {"path": "/etc"}, {"path": ""}, {"path": "."}, {"root": "/etc"}, {"user": "root"}, {"domain": "bad domain"}} {
		if _, err := f.call("git.status", f.req(bad)); err == nil {
			t.Errorf("%v accepted", bad)
		}
	}
	if _, err := f.call("git.status", f.req(map[string]any{"path": "other"})); err == nil || !strings.Contains(err.Error(), "not a Git checkout") {
		t.Fatalf("%v", err)
	}
}

func TestHideCredentials(t *testing.T) {
	for in, want := range map[string]string{
		"origin\thttps://user:tok@host/x.git (fetch)": "origin\thttps://host/x.git (fetch)",
		"origin\tgit@github.com:a/b.git (fetch)":      "origin\tgit@github.com:a/b.git (fetch)",
		"https://tok@host/x":                          "https://host/x",
	} {
		if got := hideCredentials(in); got != want {
			t.Errorf("%q → %q, want %q", in, got, want)
		}
	}
}
