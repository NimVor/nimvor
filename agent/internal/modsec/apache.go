package modsec

import (
	"path/filepath"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/host"
)

// ModSecurity on Apache. The rule files NimVor writes for Nginx (main.conf, the OWASP Core Rule Set, the custom rules) are in the
// language both engines read, so Apache's mod_security2 loads the same files; only the per-website switches differ in form:
// Nginx's "modsecurity on;" is Apache's SecRuleEngine. Nothing here writes a file: the Apache staging and live instances write what
// these return.

var apacheModuleDirs = []string{"/usr/lib/apache2/modules", "/usr/lib64/httpd/modules", "/usr/lib/httpd/modules"}

// ModuleInstalled says whether Apache's ModSecurity module is on this host (libapache2-mod-security2, or mod_security on the Red Hat
// family). Without it a website that uses ModSecurity cannot be translated, and says so.
func ModuleInstalled(e *host.Env) bool {
	for _, d := range apacheModuleDirs {
		if e.Root.Exists(filepath.Join(d, "mod_security2.so")) && e.Root.Exists(filepath.Join(d, "mod_unique_id.so")) {
			return true
		}
	}
	return false
}

// ApacheGlobal is the server-wide part: the same rules file as Nginx, loaded once with the engine off, so a website that does not
// turn it on is not inspected (as with "modsecurity off;" in Nginx's http level). "" when ModSecurity is not turned on or its rules
// are not written.
func ApacheGlobal(e *host.Env) string {
	st := Load(e)
	main := filepath.Join(Dir(e), "main.conf")
	if !st.Config.Enabled || !e.Root.Exists(main) {
		return ""
	}
	return header + "Include " + main + "\nSecRuleEngine Off\n"
}

// ApacheSite is what a website's virtual host needs: the engine on (or detection only) and the rules it removed, taken from the
// same file Nginx includes for it, so the two always agree. "" when ModSecurity is off for the website.
func ApacheSite(e *host.Env, domain string) string {
	b, err := e.Root.ReadFile(SitePath(e, domain))
	if err != nil {
		return ""
	}
	engine := "On"
	var removes []string
	for _, line := range strings.Split(string(b), "\n") {
		line = strings.TrimSpace(line)
		switch {
		case line == "SecRuleEngine DetectionOnly":
			engine = "DetectionOnly"
		case strings.HasPrefix(line, "SecRuleRemoveById "):
			removes = append(removes, line)
		}
	}
	var out strings.Builder
	out.WriteString("    SecRuleEngine " + engine + "\n")
	for _, r := range removes {
		out.WriteString("    " + r + "\n")
	}
	return out.String()
}
