package dbtools

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/testhost"
)

func TestTheApacheSnippetRunsOnlyFrontFilesAndRefusesTheRest(t *testing.T) {
	h := testhost.New(t)
	if ApacheSnippet(h.Env) != "" {
		t.Error("no tools, nothing to include")
	}
	p := filepath.Join(h.Base, strings.TrimPrefix(env{h.Env}.statePath(), "/"))
	os.MkdirAll(filepath.Dir(p), 0o755)
	os.WriteFile(p, []byte(`{"php":"8.3","tools":{"adminer":{"installed_at":"x"},"phpmyadmin":{"installed_at":"x"}}}`), 0o600)
	s := ApacheSnippet(h.Env)
	for _, want := range []string{
		`Alias "/dbtools/" "/var/lib/nimvor-dbtools/www/dbtools/"`, `ProxyPass "/dbtools/" !`,
		`<LocationMatch "^/dbtools/(adminer|phpmyadmin)/[A-Za-z0-9_-]+\.php$">`, `SetHandler "proxy:unix:`, `ProxyFCGISetEnvIf "true" HTTPS "on"`,
		`RedirectMatch 404 `, `RedirectMatch 403 "^/dbtools/.*/\."`, `(libraries|setup|vendor|templates|sql|tmp|config|doc|examples)/`,
		`Options -Indexes -FollowSymLinks`, `AllowOverride None`, `Header always set X-Frame-Options "SAMEORIGIN"`,
		`phpmyadmin/js/messages\.php`,
	} {
		if !strings.Contains(s, want) {
			t.Errorf("snippet lacks %q:\n%s", want, s)
		}
	}
}

// Adminer's engine file sits beside index.php and accepts any database server; index.php pins it to this one. The raw file must not be
// reachable on either web server (found on a real server: the front-file pattern matches any single-segment .php).
func TestTheRawAdminerFileIsRefusedByBothWebServers(t *testing.T) {
	h := testhost.New(t)
	p := filepath.Join(h.Base, strings.TrimPrefix(env{h.Env}.statePath(), "/"))
	os.MkdirAll(filepath.Dir(p), 0o755)
	os.WriteFile(p, []byte(`{"php":"8.3","tools":{"adminer":{"installed_at":"x"}}}`), 0o600)
	apache := ApacheSnippet(h.Env)
	if !strings.Contains(apache, `RedirectMatch 404 "^/dbtools/adminer/adminer\.php$"`) {
		t.Errorf("Apache must answer 404 for the raw file:\n%s", apache)
	}
	// The refusal comes before any handler is chosen: it is a redirect rule, not a location that PHP-FPM could also match.
	if strings.Index(apache, `adminer\.php$"`) > strings.Index(apache, "<LocationMatch") {
		t.Error("the refusal must come before the PHP locations")
	}
	nginx := env{h.Env}.renderSnippet([]string{"adminer"})
	if !strings.Contains(nginx, "location = /dbtools/adminer/adminer.php {\n        return 404;") {
		t.Errorf("Nginx must answer 404 for the raw file (an exact location beats the regular expressions):\n%s", nginx)
	}
	if strings.Contains(env{h.Env}.renderSnippet([]string{"phpmyadmin"}), "adminer.php") {
		t.Error("phpMyAdmin alone has no such file")
	}
}

func TestAnOlderInstallationGetsTheRuleWhenTheAgentStarts(t *testing.T) {
	h, e := setup(t)
	p := filepath.Join(h.Base, strings.TrimPrefix(e.statePath(), "/"))
	os.MkdirAll(filepath.Dir(p), 0o755)
	os.WriteFile(p, []byte(`{"php":"8.3","tools":{"adminer":{"installed_at":"x"}}}`), 0o600)
	old := strings.Replace(e.renderSnippet([]string{"adminer"}), "    location = /dbtools/adminer/adminer.php {\n        return 404;\n    }\n", "", 1)
	if strings.Contains(old, rawAdminer) {
		t.Fatal("the old text must lack the rule")
	}
	file := filepath.Join(h.Base, strings.TrimPrefix(e.snippetFile(), "/"))
	os.MkdirAll(filepath.Dir(file), 0o755)
	os.WriteFile(file, []byte(old), 0o644)
	e.repairSnippet(context.Background())
	got, _ := os.ReadFile(file)
	if !strings.Contains(string(got), "location = /dbtools/adminer/adminer.php") {
		t.Fatalf("the rule was not added:\n%s", got)
	}
	// Once is enough.
	before := string(got)
	e.repairSnippet(context.Background())
	again, _ := os.ReadFile(file)
	if string(again) != before {
		t.Error("a second repair must change nothing")
	}
}
