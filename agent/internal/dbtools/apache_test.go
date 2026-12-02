package dbtools

import (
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
