package webserver

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

func TestNginxStaysActiveUnlessALiveApacheInstanceExistsToo(t *testing.T) {
	h := testhost.New(t)
	p := filepath.Join(h.Base, strings.TrimPrefix(h.Env.Cfg.StateDir, "/"), "webserver.json")
	os.MkdirAll(filepath.Dir(p), 0o755)
	os.WriteFile(p, []byte(`{"active":"apache"}`), 0o600)
	if LoadState(h.Env).Active != "apache" {
		t.Fatal("the saved choice is read")
	}
	if Active(h.Env).ID() != "nginx" {
		t.Error("a saved choice without a live Apache instance must be ignored: Nginx stays active")
	}
	live := filepath.Join(h.Base, strings.TrimPrefix(LiveConf(), "/"))
	os.MkdirAll(filepath.Dir(live), 0o755)
	os.WriteFile(live, []byte("# live"), 0o644)
	if Active(h.Env).ID() != "apache" {
		t.Error("with the choice saved and the live instance written, Apache is active")
	}
	os.Remove(live)
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	if h.Env.Engine().ID() != "nginx" {
		t.Error("Register must leave Nginx as the engine without a live instance")
	}
}

func TestAnUnknownSavedEngineFallsBackToNginx(t *testing.T) {
	h := testhost.New(t)
	p := filepath.Join(h.Base, strings.TrimPrefix(h.Env.Cfg.StateDir, "/"), "webserver.json")
	os.MkdirAll(filepath.Dir(p), 0o755)
	os.WriteFile(p, []byte(`{"active":"lighttpd"}`), 0o600)
	if LoadState(h.Env).Active != "nginx" {
		t.Errorf("%v", LoadState(h.Env))
	}
	os.WriteFile(p, []byte(`not json`), 0o600)
	if LoadState(h.Env).Active != "nginx" {
		t.Error("an unreadable file means the default")
	}
}

func TestTheApacheEngineValidatesBeforeItReloadsAndOnlyReloadsARunningServer(t *testing.T) {
	h := testhost.New(t)
	ctx := context.Background()
	if err := Apache.Reload(ctx, h.Env); err != nil {
		t.Fatal(err)
	}
	if !h.Runner.Called("apache2 -t -f /etc/nimvor-apache-live/httpd.conf") || !h.Runner.Called("systemctl reload -- nimvor-apache.service") {
		t.Error("the live Apache instance must be tested, then reloaded through its own unit")
	}
	if h.Runner.Called("nginx -t") || h.Runner.Called("systemctl reload -- nginx.service") {
		t.Error("the Apache engine must never touch Nginx")
	}
}

func TestAnInvalidApacheConfigurationIsNeverReloaded(t *testing.T) {
	h := testhost.New(t)
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "apache2" && len(args) > 0 && args[0] == "-t" {
			return "AH00526: Syntax error", os.ErrInvalid, true
		}
		return "", nil, false
	}
	if err := Apache.Reload(context.Background(), h.Env); err == nil {
		t.Fatal("a refused configuration must be an error")
	}
	if h.Runner.Called("systemctl reload -- nimvor-apache.service") {
		t.Error("an invalid configuration must never be reloaded")
	}
	if err := Apache.Precheck(context.Background(), h.Env); err == nil || !strings.Contains(err.Error(), "already invalid") {
		t.Errorf("a configuration that is invalid before any change is said so: %v", err)
	}
}
