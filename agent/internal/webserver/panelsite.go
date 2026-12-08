package webserver

import (
	"fmt"
	"github.com/NimVor/nimvor/agent/internal/host"
	"net"
	"regexp"
	"sort"
	"strconv"
	"strings"
)

// PanelSite is what NimVor's own HTTPS site (nimvor-panel.conf, written by the installer) says: where it listens, its
// certificate, and where it forwards the panel and the web terminal. Reading it into a struct, instead of translating text,
// means the Apache translation says what it could not carry over.
type PanelSite struct {
	Ports      []int  `json:"ports"`
	IPv6       bool   `json:"ipv6"`
	ServerName string `json:"server_name"`
	CertFile   string `json:"cert_file"`
	KeyFile    string `json:"key_file"`
	MaxBodyMB  int    `json:"max_body_mb"`
	// Backend is the panel's loopback address ("127.0.0.1:8090"); Terminal the web terminal's ("" when there is none).
	Backend  string `json:"backend"`
	Terminal string `json:"terminal"`
	// Includes are the Nginx snippet globs the site includes (database tools, radio streams, the TLS profile).
	Includes []string `json:"includes"`
	// Unrecognised are lines the translation does not understand; they are reported, never dropped silently.
	Unrecognised []string `json:"unrecognised"`
}

var (
	listenRe   = regexp.MustCompile(`^listen\s+(?:\[::\]:)?(\d+)\b`)
	listen6Re  = regexp.MustCompile(`^listen\s+\[::\]:(\d+)\b`)
	nameRe     = regexp.MustCompile(`^server_name\s+([^;]+);`)
	certRe     = regexp.MustCompile(`^ssl_certificate\s+([^;]+);`)
	keyRe      = regexp.MustCompile(`^ssl_certificate_key\s+([^;]+);`)
	bodyRe     = regexp.MustCompile(`^client_max_body_size\s+(\d+)([kKmMgG]?);`)
	proxyRe    = regexp.MustCompile(`^proxy_pass\s+http://(127\.0\.0\.1|\[::1\]|localhost):(\d+)/?;`)
	includeRe  = regexp.MustCompile(`^include\s+([^;]+);`)
	knownLines = regexp.MustCompile(`^(ssl_protocols\s|error_page\s+497\s|proxy_http_version\s|proxy_set_header\s|proxy_buffering\s|proxy_read_timeout\s|proxy_send_timeout\s)`)
)

// ParsePanelSite reads the panel's Nginx site.
func ParsePanelSite(conf string) (PanelSite, error) {
	ps := PanelSite{MaxBodyMB: 1}
	loc := ""
	depth := 0
	for _, raw := range strings.Split(conf, "\n") {
		line := strings.TrimSpace(raw)
		if line == "" || strings.HasPrefix(line, "#") {
			continue
		}
		switch {
		case line == "server {":
			depth = 1
			continue
		case depth == 1 && line == "location = /terminal/ws {":
			loc, depth = "terminal", 2
			continue
		case depth == 1 && line == "location / {":
			loc, depth = "root", 2
			continue
		case line == "}":
			if depth == 2 {
				loc, depth = "", 1
			} else {
				depth = 0
			}
			continue
		}
		if depth == 2 {
			if m := proxyRe.FindStringSubmatch(line); m != nil {
				addr := m[1] + ":" + m[2]
				if loc == "terminal" {
					ps.Terminal = addr
				} else {
					ps.Backend = addr
				}
				continue
			}
			if knownLines.MatchString(line) {
				continue
			}
			ps.Unrecognised = append(ps.Unrecognised, line)
			continue
		}
		switch {
		case listen6Re.MatchString(line):
			ps.IPv6 = true
		case listenRe.MatchString(line):
			p, _ := strconv.Atoi(listenRe.FindStringSubmatch(line)[1])
			ps.Ports = append(ps.Ports, p)
		case nameRe.MatchString(line):
			ps.ServerName = strings.Fields(nameRe.FindStringSubmatch(line)[1])[0]
		case keyRe.MatchString(line):
			ps.KeyFile = strings.TrimSpace(keyRe.FindStringSubmatch(line)[1])
		case certRe.MatchString(line):
			ps.CertFile = strings.TrimSpace(certRe.FindStringSubmatch(line)[1])
		case bodyRe.MatchString(line):
			m := bodyRe.FindStringSubmatch(line)
			n, _ := strconv.Atoi(m[1])
			switch strings.ToLower(m[2]) {
			case "g":
				n *= 1024
			case "k":
				n = (n + 1023) / 1024
			}
			ps.MaxBodyMB = n
		case includeRe.MatchString(line):
			ps.Includes = append(ps.Includes, strings.TrimSpace(includeRe.FindStringSubmatch(line)[1]))
		case knownLines.MatchString(line):
		default:
			ps.Unrecognised = append(ps.Unrecognised, line)
		}
	}
	if len(ps.Ports) == 0 {
		return ps, fmt.Errorf("the panel's site has no listen port")
	}
	if ps.CertFile == "" || ps.KeyFile == "" || ps.Backend == "" {
		return ps, fmt.Errorf("the panel's site lacks a certificate or the panel's address")
	}
	return ps, nil
}

// Finding is one thing the translation could not carry over exactly (same levels as a website's).
type Finding struct {
	Feature string `json:"feature"`
	Level   string `json:"level"`
	Message string `json:"message"`
}

// RenderApachePanel translates the panel's site to an Apache virtual host listening on addr:port. The panel and the web
// terminal are forwarded exactly as Nginx does: the visitor's address is the only X-Forwarded-For value (a header the visitor
// sent is removed first, because the panel trusts the proxy's), Host is kept, the protocol is https, and the terminal is a
// WebSocket that may stay open for an hour. translated names the Nginx snippets ("dbtools", "streams") whose Apache
// equivalents were written to panel.d/ and are included; the others are reported.
func RenderApachePanel(ps PanelSite, addr, port string, translated map[string]bool) (conf string, modules []string, findings []Finding) {
	return RenderApachePanelAt(ps, addr, port, translated, "/etc/nimvor-apache/panel.d")
}

// RenderApachePanelAt is RenderApachePanel with the folder the snippets are included from.
func RenderApachePanelAt(ps PanelSite, addr, port string, translated map[string]bool, panelDir string) (conf string, modules []string, findings []Finding) {
	modules = []string{"mpm_event", "headers", "proxy", "proxy_http", "ssl", "http2", "setenvif", "rewrite", "alias"}
	var b strings.Builder
	b.WriteString("# Managed by NimVor. Do not edit: changes are overwritten when the panel's HTTPS site is saved.\n# NimVor's own HTTPS site (translated from its Nginx configuration)\n\n")
	fmt.Fprintf(&b, "<VirtualHost %s:%s>\n", addr, port)
	name := ps.ServerName
	if name == "" || name == "_" {
		name = "panel.localhost"
		findings = append(findings, Finding{"Server name", "review", "The Nginx site answers for any name (server_name _); the Apache virtual host is the default one for its port."})
	}
	fmt.Fprintf(&b, "    ServerName %s\n", name)
	fmt.Fprintf(&b, "    SSLEngine on\n    SSLCertificateFile %s\n    SSLCertificateKeyFile %s\n    Protocols h2 http/1.1\n", ps.CertFile, ps.KeyFile)
	fmt.Fprintf(&b, "    LimitRequestBody %d\n", ps.MaxBodyMB*1024*1024)
	// Apache does not apply LimitRequestBody to a request it hands to a proxy target: a body larger than the limit announced in
	// its Content-Length is refused before it is read.
	fmt.Fprintf(&b, "    RewriteEngine On\n    RewriteCond expr \"%%{HTTP:Content-Length} -gt %d\"\n    RewriteRule ^ - [R=413,L]\n", ps.MaxBodyMB*1024*1024)
	// Plain HTTP sent to this TLS port: Nginx redirects it (error 497); Apache can only answer with an error page, which sends the
	// browser to the same address over HTTPS.
	b.WriteString("    ErrorDocument 400 \"<!doctype html><title>HTTPS required</title><p>This address uses HTTPS. <a href='/'>Continue</a><script>location.replace('https://'+location.host+location.pathname+location.search)</script>\"\n")
	b.WriteString("    ProxyPreserveHost On\n    ProxyRequests Off\n")
	b.WriteString("    RequestHeader unset X-Forwarded-For early\n    RequestHeader set X-Forwarded-Proto \"https\"\n")
	if ps.Terminal != "" {
		modules = append(modules, "proxy_wstunnel")
		// The captured path and its $1 stop Apache from appending the visitor's path to the target's.
		fmt.Fprintf(&b, "    ProxyPassMatch \"^(/terminal/ws)$\" \"ws://%s$1\" timeout=3600\n", ps.Terminal)
	}
	// The snippets (database tools, radio streams) come before the catch-all that forwards everything else to the panel.
	fmt.Fprintf(&b, "    IncludeOptional %s/*.conf\n", panelDir)
	fmt.Fprintf(&b, "    ProxyPass / http://%s/ timeout=300\n    ProxyPassReverse / http://%s/\n", ps.Backend, ps.Backend)
	b.WriteString("</VirtualHost>\n")

	findings = append(findings, Finding{"Plain HTTP on the HTTPS port", "changed", "Nginx answers a plain-HTTP request on the panel's port with a redirect to https (error 497). Apache answers it with a 400 page that sends a browser to the same address over HTTPS (command-line clients see the 400)."})
	for _, inc := range ps.Includes {
		switch {
		case strings.Contains(inc, "nimvor-dbtools.d") && translated["dbtools:none"], strings.Contains(inc, "nimvor-streams.d") && translated["streams:none"]:
			// The folder the Nginx site includes holds no snippet yet (no database tool, no radio stream): nothing to translate.
		case strings.Contains(inc, "nimvor-dbtools.d") && translated["dbtools"]:
			modules = append(modules, "proxy_fcgi")
			findings = append(findings, Finding{"Database tools", "review", "phpMyAdmin and Adminer are translated: only a tool's front PHP files run, through the tools' PHP-FPM pool. Not run against PHP-FPM in testing."})
		case strings.Contains(inc, "nimvor-streams.d") && translated["streams"]:
			findings = append(findings, Finding{"Radio streams", "translated", "Each stream's HTTPS address (/radio/<token>) is forwarded to the stream's loopback port."})
		case strings.Contains(inc, "nimvor-dbtools.d"):
			findings = append(findings, Finding{"Database tools", "unsupported", "The phpMyAdmin and Adminer locations are Nginx snippets and are not translated yet: they would not be reachable through Apache."})
		case strings.Contains(inc, "nimvor-streams.d"):
			findings = append(findings, Finding{"Radio streams", "unsupported", "The HTTPS address of each radio stream (/radio/<token>) is an Nginx snippet and is not translated yet: players on the panel's address would not work."})
		default:
			if strings.Contains(inc, "nimvor-tls.conf") {
				findings = append(findings, Finding{"TLS profile", "translated", "The server-wide TLS configuration (protocols, ciphers, session tickets) is written as Apache's server-level SSL directives, so the panel follows it."})
			} else {
				findings = append(findings, Finding{"Included file", "review", "The included file (" + inc + ") is Nginx syntax and is not carried over."})
			}
		}
	}
	for _, l := range ps.Unrecognised {
		findings = append(findings, Finding{"Unrecognised setting", "unsupported", "Not translated: " + l})
	}
	if ip := net.ParseIP(strings.TrimSuffix(strings.TrimPrefix(strings.Split(ps.Backend, ":")[0], "["), "]")); ip != nil && !ip.IsLoopback() {
		findings = append(findings, Finding{"Panel address", "review", "The panel is not on the loopback address."})
	}
	return b.String(), modules, findings
}

// panelSnippets are the Apache forms of the panel site's Nginx snippets, by name. The packages that write the Nginx snippets
// (database tools, radio streams) register their Apache renderer here when their actions are registered, so the code that
// stages or writes the panel's Apache site needs to import neither of them.
var panelSnippets = map[string]func(*host.Env) string{}

// RegisterPanelSnippet adds the Apache renderer of a panel snippet; it returns "" when there is nothing to include.
func RegisterPanelSnippet(name string, render func(*host.Env) string) { panelSnippets[name] = render }

// PanelSnippets renders every registered snippet that has something to include.
// SnippetsToTranslate says, for each of the panel site's snippet folders (database tools, radio streams), whether the Nginx site
// includes one: the returned map has "<name>:none" set when the include is there but its folder holds no snippet, so there is
// nothing to translate and nothing to report.
func SnippetsToTranslate(env *host.Env, ps PanelSite) map[string]bool {
	out := map[string]bool{}
	for _, inc := range ps.Includes {
		for _, name := range []struct{ key, dir string }{{"dbtools", "nimvor-dbtools.d"}, {"streams", "nimvor-streams.d"}} {
			if !strings.Contains(inc, name.dir) {
				continue
			}
			if files, err := env.Root.Glob(inc); err != nil || len(files) == 0 {
				out[name.key+":none"] = true
			}
		}
	}
	return out
}

func PanelSnippets(env *host.Env) map[string]string {
	out := map[string]string{}
	for name, render := range panelSnippets {
		if text := render(env); text != "" {
			out[name] = text
		}
	}
	return out
}

// ExtraVhost is a virtual host of one of NimVor's own services (webmail, the mail names) in Apache form.
type ExtraVhost struct {
	// Name becomes the file name (nimvor-ext-<Name>.conf).
	Name     string    `json:"name"`
	Conf     string    `json:"conf"`
	Modules  []string  `json:"modules"`
	Findings []Finding `json:"findings"`
}

var extraVhosts = map[string]func(env *host.Env, addr, httpPort, httpsPort string) []ExtraVhost{}

// RegisterExtraVhosts adds a package's Apache renderer for its own virtual hosts (webmail, mail names); like the panel's
// snippets, the registry keeps staging free of imports of the packages that own them.
func RegisterExtraVhosts(name string, render func(env *host.Env, addr, httpPort, httpsPort string) []ExtraVhost) {
	extraVhosts[name] = render
}

// ExtraVhosts renders every registered service's virtual hosts for the given listen address and ports, in a stable order.
func ExtraVhosts(env *host.Env, addr, httpPort, httpsPort string) []ExtraVhost {
	var names []string
	for n := range extraVhosts {
		names = append(names, n)
	}
	sort.Strings(names)
	var out []ExtraVhost
	for _, n := range names {
		out = append(out, extraVhosts[n](env, addr, httpPort, httpsPort)...)
	}
	return out
}
