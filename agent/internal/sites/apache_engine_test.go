package sites

import (
	"context"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/testhost"
	"github.com/NimVor/nimvor/agent/internal/webserver"
)

// apacheHost is a host whose active web engine is Apache, with the modules a PHP website needs on disk.
func apacheHost(t *testing.T) (*testhost.Host, *Manager) {
	t.Helper()
	h := testhost.New(t)
	h.Env.Web = webserver.Apache
	os.MkdirAll(filepath.Join(h.Base, "etc/nimvor-apache-live/sites"), 0o755)
	dir := filepath.Join(h.Base, "usr/lib/apache2/modules")
	os.MkdirAll(dir, 0o755)
	os.MkdirAll(filepath.Join(h.Base, "etc/nimvor-apache-live"), 0o755)
	for _, m := range []string{"proxy", "proxy_fcgi", "setenvif", "rewrite", "headers", "alias"} {
		os.WriteFile(filepath.Join(dir, "mod_"+m+".so"), nil, 0o644)
	}
	Register(actions.NewRegistry(true), h.Env) // the write policy of the live instance
	h.Env.Web = webserver.Apache
	return h, &Manager{Env: h.Env}
}

func TestWithApacheActiveAWebsiteIsWrittenAsAnApacheVirtualHostAndNginxIsNotTouched(t *testing.T) {
	h, m := apacheHost(t)
	if _, err := m.Apply(context.Background(), spec()); err != nil {
		t.Fatal(err)
	}
	conf := h.Read("etc/nimvor-apache-live/sites/nimvor-new.test.conf")
	for _, want := range []string{"<VirtualHost *:80>", "ServerName new.test", "SetHandler \"proxy:unix:"} {
		if !strings.Contains(conf, want) {
			t.Errorf("virtual host lacks %q:\n%s", want, conf)
		}
	}
	if h.Exists("etc/nginx/sites-available/nimvor-new.test.conf") || h.Exists("etc/nginx/sites-enabled/nimvor-new.test.conf") {
		t.Error("no Nginx file may be written while Apache is active")
	}
	if !h.Exists("etc/php/8.3/fpm/pool.d/nimvor-new.test.conf") {
		t.Error("the PHP-FPM pool is the same for every engine")
	}
	for _, c := range []string{"apache2 -t -f /etc/nimvor-apache-live/httpd.conf", "systemctl reload -- nimvor-apache.service"} {
		if !h.Runner.Called(c) {
			t.Errorf("expected %q", c)
		}
	}
	for _, c := range []string{"nginx -t", "systemctl reload -- nginx.service"} {
		if h.Runner.Called(c) {
			t.Errorf("Nginx must not be run: %q", c)
		}
	}
}

func TestAnApacheConfigurationThatIsRefusedIsRolledBack(t *testing.T) {
	h, m := apacheHost(t)
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "apache2" && len(args) > 0 && args[0] == "-t" {
			return "AH00526: Syntax error", os.ErrInvalid, true
		}
		return "", nil, false
	}
	if _, err := m.Apply(context.Background(), spec()); err == nil {
		t.Fatal("a configuration Apache refuses must be refused")
	}
	for _, f := range []string{"etc/nimvor-apache-live/sites/nimvor-new.test.conf"} {
		if h.Exists(f) {
			t.Errorf("%s must have been rolled back", f)
		}
	}
	if h.Runner.Called("systemctl reload -- nimvor-apache.service") {
		t.Error("a refused configuration must never be reloaded")
	}
}

func TestApplyingTwiceAndDisablingAndDeletingWorkForApache(t *testing.T) {
	h, m := apacheHost(t)
	ctx := context.Background()
	if _, err := m.Apply(ctx, spec()); err != nil {
		t.Fatal(err)
	}
	res, err := m.Apply(ctx, spec())
	if err != nil {
		t.Fatal(err)
	}
	if len(res.Changed) != 0 {
		t.Errorf("applying the same website twice must change nothing: %v", res.Changed)
	}
	off := spec()
	off.Enabled = false
	if _, err := m.Apply(ctx, off); err != nil {
		t.Fatal(err)
	}
	if h.Exists("etc/nimvor-apache-live/sites/nimvor-new.test.conf") {
		t.Error("a disabled website has no virtual host in the live instance")
	}
	if _, err := m.Apply(ctx, spec()); err != nil {
		t.Fatal(err)
	}
	body, _ := json.Marshal(map[string]any{"domain": "new.test"})
	if _, err := m.handleDelete(ctx, body); err != nil {
		t.Fatal(err)
	}
	for _, f := range []string{"etc/nimvor-apache-live/sites/nimvor-new.test.conf", "etc/php/8.3/fpm/pool.d/nimvor-new.test.conf"} {
		if h.Exists(f) {
			t.Errorf("%s must be gone after the website is deleted", f)
		}
	}
}

func TestNginxIsStillTheDefaultBackend(t *testing.T) {
	h := testhost.New(t)
	m := &Manager{Env: h.Env}
	if m.backend().id() != "nginx" {
		t.Fatal("Nginx is the default backend")
	}
	h.Env.Web = webserver.Apache
	if m.backend().id() != "apache" {
		t.Fatal("Apache backend when Apache is active")
	}
}
