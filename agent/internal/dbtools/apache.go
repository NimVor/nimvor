package dbtools

import (
	"fmt"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/host"
)

// ApacheSnippet is the Apache equivalent of renderSnippet for the tools installed now ("" when there are none): the same
// rules, written for Apache. Only a tool's front PHP files run (through the tools' own PHP-FPM pool, with HTTPS on) and every
// other .php file answers 404; dot files, the tools' settings, libraries and temporary folders and files with data
// extensions are refused. It is included by the Apache staging site; it is never written while Nginx serves the panel.
func ApacheSnippet(he *host.Env) string {
	e := env{he}
	ids := e.installedIDs(e.load())
	if len(ids) == 0 {
		return ""
	}
	alt := strings.Join(ids, "|")
	front := "^/dbtools/(" + alt + ")/" + frontPHP + "$"
	var b strings.Builder
	b.WriteString("# " + header + "\n")
	fmt.Fprintf(&b, "Alias \"/dbtools/\" \"%s/dbtools/\"\nProxyPass \"/dbtools/\" !\n", e.wwwDir())
	fmt.Fprintf(&b, "<Directory \"%s/dbtools/\">\n    Options -Indexes -FollowSymLinks\n    AllowOverride None\n    Require all granted\n    DirectoryIndex index.php\n    LimitRequestBody 115343360\n", e.wwwDir())
	b.WriteString("    Header always set X-Content-Type-Options \"nosniff\"\n    Header always set X-Frame-Options \"SAMEORIGIN\"\n    Header always set Referrer-Policy \"same-origin\"\n</Directory>\n")
	// A .php file that is not a front file does not exist as far as a visitor can tell.
	extra := ""
	for _, id := range ids {
		if id == "phpmyadmin" {
			extra = "(?!phpmyadmin/" + phpmyadminMessages + "$)"
		}
	}
	// Adminer's raw engine file accepts any database server; only index.php, which pins it to this one, may be reached.
	for _, id := range ids {
		if id == "adminer" {
			b.WriteString("RedirectMatch 404 \"^" + strings.ReplaceAll(rawAdminer, ".", "\\.") + "$\"\n")
		}
	}
	fmt.Fprintf(&b, "RedirectMatch 404 \"^/dbtools/(?!(?:%s)/%s$)%s.*\\.php$\"\n", alt, frontPHP, extra)
	b.WriteString("RedirectMatch 403 \"^/dbtools/.*/\\.\"\n")
	b.WriteString("RedirectMatch 403 \"^/dbtools/[a-z]+/(libraries|setup|vendor|templates|sql|tmp|config|doc|examples)/\"\n")
	b.WriteString("RedirectMatch 403 \"(?i)^/dbtools/.*\\.(inc|sql|sh|dist|lock|log|md|json|yml|xml)$\"\n")
	for _, pat := range []string{front, "^/dbtools/phpmyadmin/" + phpmyadminMessages + "$"} {
		if pat != front && !strings.Contains(alt, "phpmyadmin") {
			continue
		}
		fmt.Fprintf(&b, "<LocationMatch \"%s\">\n    SetHandler \"proxy:unix:%s|fcgi://localhost\"\n    ProxyFCGISetEnvIf \"true\" HTTPS \"on\"\n</LocationMatch>\n", pat, e.socket())
	}
	return b.String()
}
