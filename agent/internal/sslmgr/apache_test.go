package sslmgr

import (
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/testhost"
)

func TestTheHostNameSiteIsWrittenForApacheWithTheSameChallengeAndRefusals(t *testing.T) {
	h := testhost.New(t)
	env := h.Env
	if got := ApacheHostnameVhost(env, "127.0.0.1", "8088", "8443"); len(got) != 0 {
		t.Fatalf("no host-name site yet, got %v", got)
	}
	os.MkdirAll(filepath.Dir(filepath.Join(h.Base, hostnameSite(env))), 0o755)
	os.WriteFile(filepath.Join(h.Base, hostnameSite(env)), []byte("server {\n    listen 80;\n    server_name panel.example.org;\n}\n"), 0o644)
	got := ApacheHostnameVhost(env, "127.0.0.1", "8088", "8443")
	if len(got) != 1 {
		t.Fatalf("want one vhost, got %d", len(got))
	}
	c := got[0].Conf
	for _, want := range []string{"<VirtualHost 127.0.0.1:8088>", "ServerName panel.example.org", "/.well-known/acme-challenge/", "RedirectMatch 404"} {
		if !strings.Contains(c, want) {
			t.Errorf("missing %q in\n%s", want, c)
		}
	}
	if got[0].Name != "hostname" {
		t.Errorf("name = %q", got[0].Name)
	}
}
