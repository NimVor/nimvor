package mailmgr

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/webserver"
)

func vhostNamed(vs []webserver.ExtraVhost, name string) (webserver.ExtraVhost, bool) {
	for _, v := range vs {
		if v.Name == name {
			return v, true
		}
	}
	return webserver.ExtraVhost{}, false
}

func TestMailNamesInApacheFormFollowWebmailLikeTheNginxFile(t *testing.T) {
	h, _ := mailWithDomain(t)
	e := env{h.Env}
	fakeLE(t, h, "mail.abc.com", "mail.abc.com", "webmail.abc.com")
	d, _ := e.load()
	n := namesFor("abc.com")
	dv := d.Domains["abc.com"]
	dv.Names = &n
	d.Domains["abc.com"] = dv
	if err := e.applyNames(context.Background(), d); err != nil {
		t.Fatal(err)
	}
	// Webmail off: both names answer on 443 and serve nothing.
	vs := ApacheVhosts(h.Env, "127.0.0.1", "8088", "8443")
	names, ok := vhostNamed(vs, "mailnames-abc.com")
	if !ok || len(vs) != 1 {
		t.Fatalf("only the names' file: %+v", vs)
	}
	for _, want := range []string{
		"<VirtualHost 127.0.0.1:8088>", "ServerName mail.abc.com", "ServerAlias webmail.abc.com", `RedirectMatch 404 "^/(?!\.well-known/acme-challenge/)"`,
		"<VirtualHost 127.0.0.1:8443>", "SSLEngine on", "ErrorDocument 404 \"No website is served at this name",
	} {
		if !strings.Contains(names.Conf, want) {
			t.Errorf("names lacks %q:\n%s", want, names.Conf)
		}
	}
	if strings.Contains(names.Conf, "proxy:unix") {
		t.Error("webmail is off: nothing is served by PHP")
	}

	// Webmail turned on: the names' file keeps mail's own blocks and a webmail site is added for the name.
	os.MkdirAll(filepath.Join(h.Base, "etc/nimvor-webmail"), 0o755)
	os.WriteFile(filepath.Join(h.Base, "etc/nimvor-webmail/webmail.json"), []byte(`{"enabled":true,"hostname":"webmail.example.net","php":"8.3"}`), 0o600)
	vs = ApacheVhosts(h.Env, "127.0.0.1", "8088", "8443")
	if _, ok := vhostNamed(vs, "webmail-abc.com"); !ok {
		t.Fatalf("webmail on: the name serves Roundcube: %+v", vs)
	}
	names, _ = vhostNamed(vs, "mailnames-abc.com")
	if strings.Contains(names.Conf, "ServerAlias webmail.abc.com") {
		t.Errorf("the name belongs to the webmail site now:\n%s", names.Conf)
	}
}

func TestTheWebmailSiteRunsOnlyIndexPHPAndRefusesTheRest(t *testing.T) {
	h, _ := mailWithDomain(t)
	e := env{h.Env}
	v := e.apacheWebmail("webmail", "webmail.example.net", "/etc/ssl/w.crt", "/etc/ssl/w.key", "127.0.0.1", "8088", "8443")
	for _, want := range []string{
		"ServerName webmail.example.net", "SSLCertificateFile /etc/ssl/w.crt", `Header always set Strict-Transport-Security "max-age=31536000"`,
		"LimitRequestBody 31457280", `<LocationMatch "^/index\.php$">`, "proxy:unix:/run/php/nimvor-webmail.sock|fcgi://localhost",
		`ProxyFCGISetEnvIf "true" HTTPS "on"`, `RedirectMatch 403 "/\.(?!well-known)"`, `(README|CHANGELOG|INSTALL|UPGRADING|LICENSE|composer\.|meta\.json|jsdeps\.json)`,
		`RedirectMatch 403 "^/(?!index\.php$).*\.(inc|sql|sh|dist|lock|log|md|txt|php)$"`, `RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/`,
		"Options -Indexes -FollowSymLinks",
	} {
		if !strings.Contains(v.Conf, want) {
			t.Errorf("webmail lacks %q:\n%s", want, v.Conf)
		}
	}
	if len(v.Findings) == 0 || v.Findings[0].Level == "unsupported" {
		t.Errorf("findings: %+v", v.Findings)
	}
}

func TestNothingIsRenderedWithoutMailNamesOrWebmail(t *testing.T) {
	h, _ := mailWithDomain(t)
	if vs := ApacheVhosts(h.Env, "127.0.0.1", "8088", "8443"); len(vs) != 0 {
		t.Errorf("no names and no webmail: %+v", vs)
	}
}
