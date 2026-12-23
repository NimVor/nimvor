package host_test

import (
	"context"
	"errors"
	"io/fs"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

type fakeEngine struct {
	calls   []string
	testErr error
}

func (f *fakeEngine) ID() string            { return "fake" }
func (f *fakeEngine) Unit(*host.Env) string { return "fake.service" }
func (f *fakeEngine) Precheck(context.Context, *host.Env) error {
	f.calls = append(f.calls, "precheck")
	return nil
}
func (f *fakeEngine) Test(context.Context, *host.Env) error {
	f.calls = append(f.calls, "test")
	return f.testErr
}
func (f *fakeEngine) Reload(context.Context, *host.Env) error {
	f.calls = append(f.calls, "reload")
	return nil
}

func TestNginxIsTheDefaultEngineAndDelegatesUnchanged(t *testing.T) {
	h := testhost.New(t)
	if h.Env.Engine().ID() != "nginx" || h.Env.WebUnit() != h.Env.M.NginxUnit {
		t.Fatalf("Nginx must be the default engine: %s %s", h.Env.Engine().ID(), h.Env.WebUnit())
	}
	if err := h.Env.WebTest(context.Background()); err != nil {
		t.Fatal(err)
	}
	if err := h.Env.WebReload(context.Background()); err != nil {
		t.Fatal(err)
	}
	if !h.Runner.Called("nginx -t") || !h.Runner.Called("systemctl reload -- nginx.service") {
		t.Error("the Nginx engine must run exactly what the Nginx methods ran before")
	}
}

func TestAnotherEngineReceivesTheCallsInsteadOfNginx(t *testing.T) {
	h := testhost.New(t)
	f := &fakeEngine{}
	h.Env.Web = f
	ctx := context.Background()
	_ = h.Env.WebPrecheck(ctx)
	_ = h.Env.WebTest(ctx)
	_ = h.Env.WebReload(ctx)
	if strings.Join(f.calls, ",") != "precheck,test,reload" || h.Env.WebUnit() != "fake.service" {
		t.Errorf("calls %v unit %s", f.calls, h.Env.WebUnit())
	}
	if h.Runner.Called("nginx -t") {
		t.Error("with another engine active nothing may run nginx -t")
	}
	f.testErr = errors.New("invalid")
	if err := h.Env.WebTest(ctx); err == nil {
		t.Error("the engine's refusal must reach the caller")
	}
}

// nginxBound are the packages that write Nginx-syntax files (or manage Nginx itself) and so still call the Nginx methods by
// name. This list may only shrink: code that merely has to validate or reload the web server must use WebTest, WebReload and
// WebPrecheck, so that it keeps working when another engine is active. Adding a package here means it needs an Apache
// translation before the web server can be switched.
var nginxBound = map[string]string{
	"adopt":      "adopts websites from existing Nginx configuration",
	"backup":     "restores Nginx configuration",
	"dbtools":    "writes the phpMyAdmin/Adminer Nginx vhosts",
	"host":       "the Nginx engine itself",
	"http3conf":  "HTTP/3 is Nginx-only by design: the actions refuse while Apache runs and the capability matrix says Apache has none",
	"mailmgr":    "writes the webmail and mail host-name Nginx vhosts",
	"modsec":     "ModSecurity for Nginx",
	"netmode":    "rewrites the panel's Nginx listen lines; refuses while Apache is the active engine",
	"nginxmgr":   "Nginx tuning",
	"realip":     "Nginx real-IP settings",
	"services":   "starts, stops and restarts the Nginx unit by name",
	"sites":      "the website vhosts and the timing log are still written in Nginx syntax",
	"sslmgr":     "writes the panel and mail host-name Nginx vhosts",
	"streammgr":  "the stream proxy snippet of the panel's Nginx vhost",
	"webprotect": "password, hotlink and rate-limit rules in Nginx syntax",
	"webserver":  "reports on Nginx's own configuration test",
}

func TestOnlyKnownNginxBoundPackagesCallTheNginxMethods(t *testing.T) {
	root := ".."
	found := map[string]bool{}
	filepath.WalkDir(root, func(p string, d fs.DirEntry, err error) error {
		if err != nil || d.IsDir() || !strings.HasSuffix(p, ".go") || strings.HasSuffix(p, "_test.go") {
			return nil
		}
		b, _ := os.ReadFile(p)
		s := string(b)
		if strings.Contains(s, ".NginxTest(") || strings.Contains(s, ".ReloadNginx(") || strings.Contains(s, ".PrecheckNginx(") {
			rel, _ := filepath.Rel(root, p)
			found[strings.SplitN(filepath.ToSlash(rel), "/", 2)[0]] = true
		}
		return nil
	})
	var unexpected []string
	for pkg := range found {
		if _, ok := nginxBound[pkg]; !ok {
			unexpected = append(unexpected, pkg)
		}
	}
	sort.Strings(unexpected)
	if len(unexpected) > 0 {
		t.Errorf("these packages call the Nginx methods directly; use WebTest/WebReload/WebPrecheck, or add them to nginxBound with the reason: %v", unexpected)
	}
	for pkg := range nginxBound {
		if !found[pkg] && pkg != "host" {
			t.Logf("%s no longer calls the Nginx methods: remove it from nginxBound", pkg)
		}
	}
}
