package webprotect

import (
	"fmt"
	"sort"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/webserver"
)

// ApacheProtect is a website's protection in Apache form: the text that goes inside each of its virtual hosts, the modules it
// needs and what could not be translated.
type ApacheProtect struct {
	Conf     string
	Modules  []string
	Findings []webserver.Finding
}

// botPattern is the user-agent list of the WordPress bad-bot rule (same list as the Nginx rule).
const botPattern = "sqlmap|nikto|wpscan|nmap|masscan|zgrab|acunetix|nessus|dirbuster|gobuster|havij|w3af|netsparker|fimap|jorgee"

// Apache translates a website's password protection, WordPress hardening and hotlink protection. The server-wide and
// per-website allow/deny lists, the country restrictions and the traffic limits have no translation yet: they are reported, so
// a website that uses them is never switched without knowing. Nothing is written.
func Apache(e *host.Env, domain string) ApacheProtect {
	st := Load(e)
	s := st.Sites[domain]
	var out ApacheProtect
	find := func(feature, level, msg string) {
		out.Findings = append(out.Findings, webserver.Finding{Feature: feature, Level: level, Message: msg})
	}
	var b strings.Builder
	mods := map[string]bool{}
	accessConf, accessFindings := apacheAccess(st, domain)
	for _, f := range accessFindings {
		find(f.Feature, f.Level, f.Message)
	}
	if accessConf != "" {
		mods["authz_core"], mods["authz_host"] = true, true
	}
	// The access rules come first; a password section after them must be met as well, not replace them.
	b.WriteString(accessConf)
	merge := ""
	if accessConf != "" {
		merge = "        AuthMerging And\n"
	}
	if s == nil || s.empty() {
		out.Conf = accessConf
		for m := range mods {
			out.Modules = append(out.Modules, m)
		}
		sort.Strings(out.Modules)
		return out
	}
	if s.Countries != nil {
		find("Country restriction", "unsupported", "The country restriction needs a GeoIP module that NimVor does not set up for Apache.")
	}
	active := 0
	for _, l := range s.Limits {
		if l.Enabled {
			active++
		}
	}
	if active > 0 {
		find("Traffic limits", "unsupported", fmt.Sprintf("%d traffic limit%s (request rates per address) would not apply: Apache has no built-in equivalent of Nginx's request limiting.", active, plural(active, "", "s")))
	}

	// Password protection: the longest matching path decides, so the shortest comes first and the longest last.
	if len(s.Password) > 0 {
		mods["auth_basic"], mods["authn_core"], mods["authn_file"], mods["authz_user"], mods["authz_core"] = true, true, true, true, true
		list := append([]Protected{}, s.Password...)
		sort.SliceStable(list, func(i, j int) bool { return len(list[i].Path) < len(list[j].Path) })
		for _, p := range list {
			i := indexOf(s.Password, p.Path)
			match := "^" + quoteRe(p.Path)
			if p.Path == "/" {
				// Certificates keep renewing behind a password.
				match = "^/(?!\\.well-known/acme-challenge/)"
			}
			fmt.Fprintf(&b, "    <LocationMatch \"%s\">\n        AuthType Basic\n        AuthName %q\n        AuthBasicProvider file\n        AuthUserFile %s\n%s        Require valid-user\n    </LocationMatch>\n", match, p.Realm, passwdPath(e, domain, i), merge)
		}
		find("Password protection", "review", "The same password files are used; the hashes are checked by the system's crypt, as Nginx does.")
	}

	// WordPress hardening, per installation path.
	paths := make([]string, 0, len(s.WordPress))
	for p := range s.WordPress {
		paths = append(paths, p)
	}
	sort.Strings(paths)
	for _, p := range paths {
		rules := map[string]bool{}
		for _, r := range s.WordPress[p] {
			rules[r] = true
		}
		q := quoteRe(p)
		fmt.Fprintf(&b, "    # WordPress in %s\n", p)
		deny := func(match string) {
			fmt.Fprintf(&b, "    <LocationMatch \"(?i)%s\">\n        Require all denied\n    </LocationMatch>\n", match)
		}
		if rules[BlockSensitive] {
			deny("^" + q + `(wp-config\.php|wp-config-sample\.php|readme\.html|license\.txt|wp-admin/install\.php|wp-admin/setup-config\.php)$`)
			deny("^" + q + `.*\.(sql|sqlite|bak|old|orig|save|swp|log|ini|sh|dist)$`)
		}
		if rules[BlockXMLRPC] {
			fmt.Fprintf(&b, "    <Location \"%sxmlrpc.php\">\n        Require all denied\n    </Location>\n", p)
		}
		if rules[BlockAuthorScan] {
			mods["rewrite"] = true
			fmt.Fprintf(&b, "    RewriteEngine On\n    RewriteCond %%{QUERY_STRING} (^|&)author=[0-9]\n    RewriteRule ^%s(index\\.php)?$ - [F]\n", q)
		}
		if rules[NoPHPUploads] {
			deny("^" + q + `wp-content/uploads/.*\.(php[0-9]?|phtml|phar|pht)$`)
		}
		if rules[NoPHPIncludes] {
			deny("^" + q + `wp-includes/(?!js/tinymce/wp-tinymce\.php$|ms-files\.php$).*\.php$`)
		}
		if rules[BlockBots] {
			mods["rewrite"] = true
			fmt.Fprintf(&b, "    RewriteEngine On\n    RewriteCond %%{HTTP_USER_AGENT} \"(%s)\" [NC]\n    RewriteRule ^ - [F]\n", botPattern)
		}
	}

	// Hotlink protection: a request that names another site as its referrer is refused for the protected file types;
	// requests without a referrer, or with one that is not a web address, are served (Nginx's "none" and "blocked").
	if h := s.Hotlink; h != nil {
		mods["rewrite"] = true
		exts := h.Extensions
		if len(exts) == 0 {
			exts = DefaultExtensions
		}
		// A pattern cannot contain a variable, so the referrer and the Host header are tested together and compared by a
		// back-reference: the referrer is the website itself when both name the same host.
		b.WriteString("    RewriteEngine On\n    RewriteCond %{HTTP_REFERER} ^https?://\n")
		b.WriteString("    RewriteCond %{HTTP_REFERER}@@%{HTTP_HOST} !^https?://([^/:@]+)(:[0-9]+)?[^@]*@@\\1(:[0-9]+)?$ [NC]\n")
		for _, host := range h.Allowed {
			re := quoteRe(host)
			if strings.HasPrefix(host, "*.") {
				re = "([^/:]+\\.)?" + quoteRe(strings.TrimPrefix(host, "*."))
			}
			fmt.Fprintf(&b, "    RewriteCond %%{HTTP_REFERER} !^https?://%s(:[0-9]+)?(/|$) [NC]\n", re)
		}
		fmt.Fprintf(&b, "    RewriteRule ^(?!.*/\\.).*\\.(%s)$ - [F,NC]\n", strings.Join(exts, "|"))
		find("Hotlink protection", "changed", "A request is treated as coming from the website itself when its referrer is the requested Host name; Nginx compares with the website's configured names and aliases. Aliases that differ from the requested Host should be added as allowed sites.")
	}
	out.Conf = b.String()
	for m := range mods {
		out.Modules = append(out.Modules, m)
	}
	sort.Strings(out.Modules)
	return out
}

func plural(n int, one, many string) string {
	if n == 1 {
		return one
	}
	return many
}
