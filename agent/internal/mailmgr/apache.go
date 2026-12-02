package mailmgr

import (
	"fmt"
	"regexp"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/webserver"
)

var (
	ngCertRe = regexp.MustCompile(`(?m)^\s*ssl_certificate\s+([^;]+);`)
	ngKeyRe  = regexp.MustCompile(`(?m)^\s*ssl_certificate_key\s+([^;]+);`)
	ngNameRe = regexp.MustCompile(`(?m)^\s*server_name\s+([^;]+);`)
)

// ApacheVhosts renders the webmail site and the mail names' sites in Apache form, from the same state the Nginx files are
// written from (the webmail site's own Nginx file supplies its host name and certificate). Nothing is written here: the
// Apache staging instance writes what this returns, and only while Nginx still serves the real sites.
func ApacheVhosts(he *host.Env, addr, httpPort, httpsPort string) []webserver.ExtraVhost {
	e := env{he}
	var out []webserver.ExtraVhost
	w := e.loadWebmail()
	// The webmail site itself.
	if b, err := e.Root.ReadFile(e.webmailVhost()); err == nil && w.Enabled && w.Hostname != "" {
		cert, key := "", ""
		if m := ngCertRe.FindSubmatch(b); m != nil {
			cert = strings.TrimSpace(string(m[1]))
		}
		if m := ngKeyRe.FindSubmatch(b); m != nil {
			key = strings.TrimSpace(string(m[1]))
		}
		if cert != "" && key != "" {
			out = append(out, e.apacheWebmail("webmail", w.Hostname, cert, key, addr, httpPort, httpsPort))
		}
	}
	// The mail names of every domain that has them turned on.
	d, err := e.load()
	if err != nil {
		return out
	}
	for _, dom := range namesDomains(d) {
		n := *d.Domains[dom].Names
		_, ready := e.certReady(n)
		own := w.Enabled && w.Hostname == n.Webmail
		serveWebmail := ready && w.Enabled && !own
		names := n.Mail
		if !serveWebmail && !own {
			names += " " + n.Webmail
		}
		var b strings.Builder
		fmt.Fprintf(&b, "# Managed by NimVor (email → mail names), translated from its Nginx configuration.\n<VirtualHost %s:%s>\n    ServerName %s\n", addr, httpPort, strings.Fields(names)[0])
		if f := strings.Fields(names); len(f) > 1 {
			fmt.Fprintf(&b, "    ServerAlias %s\n", strings.Join(f[1:], " "))
		}
		b.WriteString(e.apacheAcmeAlias() + "    RedirectMatch 404 \"^/(?!\\.well-known/acme-challenge/)\"\n</VirtualHost>\n")
		mods := []string{"mpm_event", "alias"}
		if ready {
			live := leLive(n.Cert)
			idle := n.Mail
			if !serveWebmail && !own {
				idle += " " + n.Webmail
			}
			f := strings.Fields(idle)
			fmt.Fprintf(&b, "\n<VirtualHost %s:%s>\n    ServerName %s\n", addr, httpsPort, f[0])
			if len(f) > 1 {
				fmt.Fprintf(&b, "    ServerAlias %s\n", strings.Join(f[1:], " "))
			}
			fmt.Fprintf(&b, "    SSLEngine on\n    SSLCertificateFile %s/fullchain.pem\n    SSLCertificateKeyFile %s/privkey.pem\n    Protocols h2 http/1.1\n", live, live)
			b.WriteString("    ErrorDocument 404 \"No website is served at this name. Mail apps connect here (IMAP 993, SMTP 587); webmail is turned on in NimVor under Email.\"\n    RedirectMatch 404 \"^\"\n</VirtualHost>\n")
			mods = append(mods, "ssl", "http2")
		}
		x := webserver.ExtraVhost{Name: "mailnames-" + dom, Conf: b.String(), Modules: mods, Findings: []webserver.Finding{}}
		out = append(out, x)
		if serveWebmail {
			live := leLive(n.Cert)
			out = append(out, e.apacheWebmail("webmail-"+dom, n.Webmail, live+"/fullchain.pem", live+"/privkey.pem", addr, httpPort, httpsPort))
		}
	}
	return out
}

func (e env) apacheAcmeAlias() string {
	root := strings.TrimRight(e.M.ACMERoot, "/")
	return fmt.Sprintf("    Alias \"/.well-known/acme-challenge/\" \"%s/.well-known/acme-challenge/\"\n    <Directory \"%s/.well-known/acme-challenge/\">\n        Require all granted\n        AllowOverride None\n        Options None\n    </Directory>\n", root, root)
}

// apacheWebmail is Roundcube over HTTPS (and the redirect from HTTP that leaves the certificate challenge alone): only
// index.php runs, through the webmail PHP-FPM pool with HTTPS on; every other .php file, dot files, documentation and files that
// may hold settings are refused.
func (e env) apacheWebmail(name, hostname, cert, key, addr, httpPort, httpsPort string) webserver.ExtraVhost {
	var b strings.Builder
	b.WriteString("# " + webmailHeader + " (translated from its Nginx configuration)\n")
	fmt.Fprintf(&b, "<VirtualHost %s:%s>\n    ServerName %s\n%s    RewriteEngine On\n    RewriteCond %%{REQUEST_URI} !^/\\.well-known/acme-challenge/\n    RewriteRule ^ https://%%{HTTP_HOST}%%{REQUEST_URI} [R=301,L]\n</VirtualHost>\n\n", addr, httpPort, hostname, e.apacheAcmeAlias())
	fmt.Fprintf(&b, "<VirtualHost %s:%s>\n    ServerName %s\n    SSLEngine on\n    SSLCertificateFile %s\n    SSLCertificateKeyFile %s\n    Protocols h2 http/1.1\n", addr, httpsPort, hostname, cert, key)
	b.WriteString("    Header always set Strict-Transport-Security \"max-age=31536000\"\n    Header always set X-Content-Type-Options \"nosniff\"\n    Header always set Referrer-Policy \"same-origin\"\n")
	fmt.Fprintf(&b, "    DocumentRoot %s\n    DirectoryIndex index.php\n    LimitRequestBody 31457280\n", e.M.RoundcubePublic)
	b.WriteString("    ErrorLog /var/log/nimvor-apache/webmail.error.log\n    CustomLog /var/log/nimvor-apache/webmail.access.log combined\n")
	fmt.Fprintf(&b, "    <Directory %s>\n        Options -Indexes -FollowSymLinks\n        AllowOverride None\n        Require all granted\n    </Directory>\n", e.M.RoundcubePublic)
	b.WriteString(e.apacheAcmeAlias())
	// Refusals first (mod_alias handles every RedirectMatch before the Alias), then the one PHP file that runs.
	b.WriteString("    RedirectMatch 403 \"/\\.(?!well-known)\"\n")
	b.WriteString("    RedirectMatch 403 \"(^|/)(README|CHANGELOG|INSTALL|UPGRADING|LICENSE|composer\\.|meta\\.json|jsdeps\\.json)\"\n")
	b.WriteString("    RedirectMatch 403 \"^/(?!index\\.php$).*\\.(inc|sql|sh|dist|lock|log|md|txt|php)$\"\n")
	fmt.Fprintf(&b, "    <LocationMatch \"^/index\\.php$\">\n        SetHandler \"proxy:unix:%s|fcgi://localhost\"\n        ProxyFCGISetEnvIf \"true\" HTTPS \"on\"\n    </LocationMatch>\n</VirtualHost>\n", e.webmailSocket())
	return webserver.ExtraVhost{
		Name: name, Conf: b.String(),
		Modules:  []string{"mpm_event", "alias", "headers", "rewrite", "ssl", "http2", "proxy", "proxy_fcgi", "setenvif"},
		Findings: []webserver.Finding{{Feature: "Webmail", Level: "review", Message: "Roundcube is served with only index.php running through its PHP-FPM pool. Checked for routing and refusals; PHP itself was not run through Apache. The server-wide TLS profile is not carried over."}},
	}
}
