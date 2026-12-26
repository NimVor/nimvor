package sites

import (
	"fmt"
	"path/filepath"
	"sort"
	"strings"
)

// ApacheFinding is one thing the translation of a website to Apache could not carry over exactly. Nothing is dropped
// silently: every Nginx-specific setting a website uses is reported, with how serious it is.
//
//	unsupported: the setting has no translation yet; Apache would serve the website without it.
//	changed:     translated with a different behaviour; read the message.
//	review:      translated, but worth a look before switching.
type ApacheFinding struct {
	Domain  string `json:"domain"`
	Feature string `json:"feature"`
	Level   string `json:"level"`
	Message string `json:"message"`
}

// ApachePreview is the translation of one website: the virtual host Apache would use, the modules it needs and the
// findings. It is only text: rendering it changes nothing on the host.
type ApachePreview struct {
	Domain   string          `json:"domain"`
	Conf     string          `json:"conf"`
	Modules  []string        `json:"modules"`
	Findings []ApacheFinding `json:"findings"`
	// Files are files the virtual host reads (the networks of a country restriction), path to contents; never sent to the panel.
	Files map[string]string `json:"-"`
}

// RenderApache translates a website to an Apache HTTP Server virtual host (Event MPM, PHP through PHP-FPM with
// mod_proxy_fcgi). All values were validated by Spec.Normalize, so none can break out of a directive.
func RenderApache(s Spec, l Layout) ApachePreview {
	p := ApachePreview{Domain: s.Domain, Findings: []ApacheFinding{}}
	mods := map[string]bool{"mpm_event": true, "alias": true, "headers": true, "rewrite": true}
	find := func(feature, level, msg string) {
		p.Findings = append(p.Findings, ApacheFinding{Domain: s.Domain, Feature: feature, Level: level, Message: msg})
	}
	var b strings.Builder
	fmt.Fprintf(&b, "# %s\n# Website: %s (translated from its Nginx configuration)\n\n", header, s.Domain)

	apacheUpstream(&b, s, mods, find)
	httpPort, httpsPort := orDefault(l.ApacheHTTPPort, "80"), orDefault(l.ApacheHTTPSPort, "443")
	listen := func(port string) string {
		addr := "*"
		if s.IPv4 != "" {
			addr = s.IPv4
		}
		if l.ApacheAddr != "" {
			addr = l.ApacheAddr
		}
		out := fmt.Sprintf("<VirtualHost %s:%s", addr, port)
		if s.IPv6 != "" && l.ApacheAddr == "" {
			out += fmt.Sprintf(" [%s]:%s", s.IPv6, port)
		}
		return out + ">\n"
	}
	names := s.Names()
	head := func() {
		fmt.Fprintf(&b, "    ServerName %s\n", names[0])
		if len(names) > 1 {
			fmt.Fprintf(&b, "    ServerAlias %s\n", strings.Join(names[1:], " "))
		}
	}
	acme := func() {
		fmt.Fprintf(&b, "    Alias \"/.well-known/acme-challenge/\" \"%s/.well-known/acme-challenge/\"\n", strings.TrimRight(l.ACMERoot, "/"))
		fmt.Fprintf(&b, "    <Directory \"%s/.well-known/acme-challenge/\">\n        Require all granted\n        AllowOverride None\n        Options None\n    </Directory>\n", strings.TrimRight(l.ACMERoot, "/"))
	}

	// Port 80: the site itself, or a redirect to HTTPS that leaves certificate checks alone.
	b.WriteString(listen(httpPort))
	head()
	if s.HTTPS && s.ForceHTTPS {
		acme()
		b.WriteString("    RewriteEngine On\n    RewriteCond %{REQUEST_URI} !^/\\.well-known/acme-challenge/\n    RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]\n</VirtualHost>\n")
	} else {
		apacheBody(&b, s, l, mods, find)
		b.WriteString("</VirtualHost>\n")
	}

	if s.HTTPS {
		mods["ssl"] = true
		mods["http2"] = true
		b.WriteString("\n" + listen(httpsPort))
		head()
		fmt.Fprintf(&b, "    SSLEngine on\n    SSLCertificateFile %s\n    SSLCertificateKeyFile %s\n    Protocols h2 http/1.1\n", s.CertFile, s.KeyFile)
		find("TLS settings", "translated", "The server-wide TLS configuration (protocols, ciphers, session tickets) is written as Apache's server-level SSL directives and applies to this website.")
		switch {
		case s.Headers != nil:
			if v := s.Headers.hstsValue(); v != "" {
				fmt.Fprintf(&b, "    Header always set Strict-Transport-Security %s\n", apacheString(v))
			}
		case s.HSTS:
			b.WriteString("    Header always set Strict-Transport-Security \"max-age=31536000\"\n")
		}
		apacheBody(&b, s, l, mods, find)
		b.WriteString("</VirtualHost>\n")
	}
	if l.IPv6 && s.IPv6 == "" {
		find("IPv6 listeners", "review", "Nginx listens on [::] for this website; the Apache virtual host listens on every address of the ports Apache is configured for.")
	}

	for _, m := range l.ApacheProtectModules {
		mods[m] = true
	}
	for _, f := range l.ApacheProtectFindings {
		find(f.Feature, f.Level, f.Message)
	}
	switch s.Kind {
	case "php":
		mods["proxy"], mods["proxy_fcgi"], mods["setenvif"] = true, true, true
	case "proxy":
		mods["proxy"], mods["proxy_http"], mods["proxy_wstunnel"] = true, true, true
	}
	p.Files = l.ApacheFiles
	for m := range mods {
		p.Modules = append(p.Modules, m)
	}
	sort.Strings(p.Modules)
	p.Conf = b.String()
	return p
}

func apacheBody(b *strings.Builder, s Spec, l Layout, mods map[string]bool, find func(feature, level, msg string)) {
	apacheUntranslated(s, l, find)
	fmt.Fprintf(b, "    DocumentRoot %s\n", s.DocumentRoot)
	fmt.Fprintf(b, "    ErrorLog %s\n    CustomLog %s combined\n", filepath.Join(l.LogDir, "error.log"), filepath.Join(l.LogDir, "access.log"))
	if l.Timing {
		// The resource monitor's response-time log: "<seconds.millis> <status> <milliseconds>ms" (Nginx writes seconds).
		fmt.Fprintf(b, "    CustomLog %s %s\n", filepath.Join(l.LogDir, TimingLog), TimingFormat)
	}
	if s.Kind == "php" {
		b.WriteString("    DirectoryIndex index.php index.html index.htm\n")
	} else {
		b.WriteString("    DirectoryIndex index.html index.htm\n")
	}
	// Nginx reads no .htaccess, so it is off unless the website asks for it; a link is followed only when its owner matches.
	opts := "-Indexes +SymLinksIfOwnerMatch"
	if s.Autoindex && s.Kind != "proxy" {
		opts = "+Indexes +SymLinksIfOwnerMatch"
	}
	override := htaccessOverride(s.Htaccess)
	if s.Kind == "proxy" {
		// Everything is handed to the application, so there is nothing for a .htaccess file to do.
		override = "None"
	}
	fmt.Fprintf(b, "    <Directory %s>\n        AllowOverride %s\n        Options %s\n        Require all granted\n    </Directory>\n", s.DocumentRoot, override, opts)
	if override != "None" {
		// A .htaccess file may proxy ([P] or SetHandler), and Apache makes that connection as itself: without this a website
		// could reach other services on this computer, including other accounts' applications. PHP's socket is not affected.
		b.WriteString("    <IfModule mod_proxy.c>\n        ProxyBlock 127.0.0.1 ::1 localhost 0.0.0.0\n    </IfModule>\n")
	}
	if s.ClientMaxBodyMB > 0 {
		limit := s.ClientMaxBodyMB * 1024 * 1024
		fmt.Fprintf(b, "    LimitRequestBody %d\n", limit)
		if s.Kind != "static" {
			// Apache does not apply LimitRequestBody to a request it hands to PHP-FPM or a proxy target, so a body larger than the
			// limit announced in its Content-Length is refused before it is read.
			fmt.Fprintf(b, "    RewriteEngine On\n    RewriteCond expr \"%%{HTTP:Content-Length} -gt %d\"\n    RewriteRule ^ - [R=413,L]\n", limit)
		}
	}
	b.WriteString("    Header always set X-Content-Type-Options \"nosniff\"\n")
	if s.Headers != nil {
		// The customer's choices replace the bundle: no header twice.
		b.WriteString(s.Headers.apacheHeaderLines())
	} else if s.SecurityHeaders {
		b.WriteString("    Header always set Referrer-Policy \"strict-origin-when-cross-origin\"\n    Header always set X-Frame-Options \"SAMEORIGIN\"\n")
		b.WriteString("    Header always set Permissions-Policy \"camera=(), microphone=(), geolocation=(), payment=(), usb=()\"\n")
		if s.HTTPS {
			b.WriteString("    Header always set Content-Security-Policy \"upgrade-insecure-requests\"\n")
		}
	}
	apacheCache(b, s, mods)
	apachePageCache(b, s, mods)
	apacheTuning(b, s, mods, find)
	b.WriteString("    <LocationMatch \"/\\.(?!well-known)\">\n        Require all denied\n    </LocationMatch>\n")
	b.WriteString("    <FilesMatch \"^php\\.ini$\">\n        Require all denied\n    </FilesMatch>\n")
	apacheAcme(b, l)
	b.WriteString(l.ApacheProtect)
	if l.ApacheModSec != "" {
		mods["security2"], mods["unique_id"] = true, true
		b.WriteString(l.ApacheModSec)
	}
	if s.BandwidthExceeded {
		// Every request but the certificate challenge gets the "bandwidth limit exceeded" page, nothing else is served. Apache
		// does not know status 509 (it refuses the configuration), so the page is sent with 503.
		b.WriteString("    Header always set Cache-Control \"no-store\"\n")
		fmt.Fprintf(b, "    ErrorDocument 503 \"%s\"\n    RedirectMatch 503 \"^/(?!\\.well-known/acme-challenge/)\"\n", bandwidthPageHTML)
		find("Bandwidth limit page", "changed", "Nginx answers 509 Bandwidth Limit Exceeded; Apache does not know that status and sends the same page with 503 Service Unavailable.")
		return
	}
	for _, r := range s.Redirects {
		fmt.Fprintf(b, "    RedirectMatch %d \"^%s$\" \"%s\"\n", r.Code, regexpQuote(r.From), r.To)
	}
	switch s.Kind {
	case "php":
		fmt.Fprintf(b, "    <FilesMatch \"\\.php$\">\n        SetHandler \"proxy:unix:%s|fcgi://localhost\"\n    </FilesMatch>\n", l.Socket)
		b.WriteString("    FallbackResource /index.php\n")
		// Nginx always hands PHP a PATH_INFO, empty when the address has none; Apache leaves it out.
		b.WriteString("    ProxyFCGISetEnvIf \"-z reqenv('PATH_INFO')\" PATH_INFO \"\"\n")
		readTimeout := s.PHP.MaxExecSeconds + 10
		if s.Nginx != nil && s.Nginx.ReadTimeoutSeconds > 0 {
			readTimeout = s.Nginx.ReadTimeoutSeconds
		}
		fmt.Fprintf(b, "    ProxyTimeout %d\n", readTimeout)
	case "static":
		// served from the document root
	case "proxy":
		target := strings.TrimRight(s.ProxyPass, "/")
		// What Nginx tells a proxied application: the Host, the scheme, and the visitor's address in X-Real-IP (X-Forwarded-For is added
		// by Apache's proxy, appended to whatever the visitor sent, as on Nginx).
		fmt.Fprintf(b, "    ProxyPreserveHost On\n    RequestHeader set X-Forwarded-Proto \"expr=%%{REQUEST_SCHEME}\"\n    RequestHeader set X-Real-IP \"expr=%%{REMOTE_ADDR}\"\n")
		if strings.HasPrefix(target, "https://") {
			// The application's own HTTPS on this computer: its certificate is its own (often self-signed), so it is not verified.
			b.WriteString("    SSLProxyEngine on\n    SSLProxyVerify none\n    SSLProxyCheckPeerCN off\n    SSLProxyCheckPeerName off\n    SSLProxyCheckPeerExpire off\n")
		}
		fmt.Fprintf(b, "    RewriteEngine On\n    RewriteCond %%{HTTP:Upgrade} =websocket [NC]\n    RewriteRule ^/?(.*) %s/$1 [P,L]\n", strings.Replace(strings.Replace(target, "https://", "wss://", 1), "http://", "ws://", 1))
		if upstreamOn(s) {
			pool := upstreamName(s.Domain)
			// The balancer's members are the pool; replies are rewritten as for the first one.
			fmt.Fprintf(b, "    ProxyPass / balancer://%s%s/\n    ProxyPassReverse / %s/\n", pool, strings.TrimRight(proxyPathOf(s.ProxyPass), "/"), target)
		} else {
			fmt.Fprintf(b, "    ProxyPass / %s/\n    ProxyPassReverse / %s/\n", target, target)
		}
		if p := strings.TrimRight(proxyPathOf(s.ProxyPass), "/"); p != "" {
			fmt.Fprintf(b, "    ProxyPassReverseCookiePath %s /\n", p)
		}
		proxyRead := 300
		if s.Nginx != nil && s.Nginx.ReadTimeoutSeconds > 0 {
			proxyRead = s.Nginx.ReadTimeoutSeconds
		}
		fmt.Fprintf(b, "    ProxyTimeout %d\n", proxyRead)
	}

	if s.Kind == "php" {
		find("PHP-FPM", "review", "PHP stays on the website's own PHP-FPM pool, reached through proxy_fcgi on the same socket; the pool is not changed.")
	}
	_ = mods
}

func orDefault(v, d string) string {
	if v == "" {
		return d
	}
	return v
}

// htaccessOverride is the AllowOverride value of a website's choice. "common" lets .htaccess use rewrites and redirects, headers, error
// pages, expiry, index settings and the Options that cannot widen what the website may do; it leaves out AuthConfig and Limit, because
// those carry Require, which would let a file inside the website replace NimVor's access lists and password protection.
func htaccessOverride(mode string) string {
	switch mode {
	case "common":
		return "FileInfo Indexes Options=Indexes,MultiViews,SymLinksIfOwnerMatch"
	case "all":
		return "All"
	}
	return "None"
}

// apacheAcme serves the certificate challenge folder: the alias and the permission for the folder behind it (Apache's default
// refuses every folder that is not a website's, so without the permission the challenge answers 403).
func apacheAcme(b *strings.Builder, l Layout) {
	root := strings.TrimRight(l.ACMERoot, "/")
	fmt.Fprintf(b, "    Alias \"/.well-known/acme-challenge/\" \"%s/.well-known/acme-challenge/\"\n", root)
	fmt.Fprintf(b, "    <Directory \"%s/.well-known/acme-challenge/\">\n        Require all granted\n        AllowOverride None\n        Options None\n        FallbackResource disabled\n        ForceType text/plain\n    </Directory>\n", root)
}

// regexpQuote escapes the characters of a redirect path that mean something in a regular expression. Normalize allows
// only letters, digits and . _ ~ / - in a path, so only the dot needs it.
func regexpQuote(p string) string { return strings.ReplaceAll(p, ".", "\\.") }

// apacheCache translates the website's browser-cache rules (the Nginx maps of webpolicy.go) into mod_headers conditions and
// mod_expires: static assets get the static lifetime unless the request is signed in or the path is sensitive; every other
// response gets the dynamic mode's Cache-Control, "private, no-store" for sensitive paths, signed-in visitors, responses that set
// a cookie and anything but GET/HEAD, and nothing when the application sent its own.
func apacheCache(b *strings.Builder, s Spec, mods map[string]bool) {
	c := s.Cache
	if c == nil || (c.StaticTTL == 0 && c.DynamicMode == "app") {
		return
	}
	sensitive := `%{REQUEST_URI} =~ m#^/(?:` + sensitivePaths + `)(?:/|\.|-|$)#i`
	if len(c.BypassPaths) > 0 {
		esc := make([]string, len(c.BypassPaths))
		for i, p := range c.BypassPaths {
			esc[i] = strings.ReplaceAll(p, ".", `\.`)
		}
		sensitive += ` || %{REQUEST_URI} =~ m#^(?:` + strings.Join(esc, "|") + `)(?:/|\.|$)#i`
	}
	static := `!(` + sensitive + `) && %{REQUEST_URI} =~ m#\.(?:` + staticExt + `)$#i`
	readOnly := `%{REQUEST_METHOD} in {'GET', 'HEAD'}`
	if c.StaticTTL > 0 {
		mods["expires"] = true
		fmt.Fprintf(b, "    <If \"%s && %s && -z %%{HTTP:Authorization}\">\n        ExpiresActive On\n        ExpiresDefault \"access plus %d seconds\"\n    </If>\n", static, readOnly, c.StaticTTL)
	}
	if c.DynamicMode == "app" {
		return
	}
	var value string
	switch c.DynamicMode {
	case "revalidate":
		value = "no-cache"
	case "no-store":
		value = "no-store"
	case "public":
		value = fmt.Sprintf("public, max-age=%d", c.DynamicTTL)
	}
	private := `(` + sensitive + `) || -n %{HTTP:Authorization} || %{HTTP_COOKIE} =~ m#(?:` + sessionCookies + `)#i || -n %{resp:Set-Cookie} || !(` + readOnly + `)`
	fmt.Fprintf(b, "    Header set Cache-Control \"private, no-store\" \"expr=!(%s) && (%s)\"\n", static, private)
	fmt.Fprintf(b, "    Header setifempty Cache-Control \"%s\" \"expr=!(%s) && !(%s)\"\n", value, static, private)
}

// apacheUntranslated says what Nginx does for this website that has no Apache translation: said, never dropped.
func apacheUntranslated(s Spec, l Layout, find func(feature, level, msg string)) {
	switch s.Htaccess {
	case "common":
		find(".htaccess files", "review", "Apache reads this website's .htaccess files for rewrites, redirects, headers, error pages, expiry and index settings. Access rules (Require, Order) and PHP settings (php_value) in them are not allowed, and Nginx never reads .htaccess: the rules in them stop working if the website is moved back to Nginx.")
	case "all":
		find(".htaccess files", "review", "Apache reads this website's .htaccess files with every directive allowed, so a file inside the website can change its access rules and options. Nginx never reads .htaccess: the rules in them stop working if the website is moved back to Nginx. PHP settings (php_value) are not valid with PHP-FPM; put them in the website's PHP settings.")
	}
	if s.Cache != nil && s.Cache.DynamicMode != "" && s.Cache.DynamicMode != "app" {
		find("Browser cache rules", "review", "Nginx adds a second Cache-Control header next to the application's own on private pages; Apache replaces it, so each response carries one.")
	}
	if pageCacheOn(s) {
		find("Page cache", "translated", "The page cache is translated to Apache's mod_cache_disk with the same rules: nothing is cached or served from the cache for signed-in visitors, sensitive or listed paths, query strings, cookies or non-GET requests, and responses that set a cookie or say private are not stored. Pages are kept for the chosen time and each website's cache is limited to 256 MB by the agent's cleaner. The response header is X-Cache (HIT or MISS); X-Page-Cache says BYPASS for a skipped request.")
	}
	if s.Cache != nil && s.Cache.Brotli != nil && !*s.Cache.Brotli {
		find("Brotli compression", "review", "Brotli is off for this website, as set; NimVor does not turn Brotli on for Apache at all, so nothing is compressed with it (Nginx compresses the other websites by default).")
	}
	if l.ModSecActive && l.ApacheModSec == "" {
		find("ModSecurity", "unsupported", "ModSecurity is on for this website, but Apache's ModSecurity module (libapache2-mod-security2, or mod_security) is not installed: the website would not be protected.")
	}
	if l.ModSecActive && l.ApacheModSec != "" {
		find("ModSecurity", "review", "The same rule files run in Apache's mod_security2 (ModSecurity 2) instead of Nginx's libmodsecurity 3; rules can behave slightly differently between the two, so watch the audit log after the switch.")
	}
	if l.Timing {
		find("Response-time log", "review", "The response-time log is written with whole milliseconds instead of Nginx's seconds with decimals; the resource monitor reads both.")
	}
}

// apacheTuning translates the administrator's per-website Nginx tuning: timeouts, the download rate and compression. The FastCGI
// buffer size and the free-form directives have no Apache counterpart and are reported one by one.
func apacheTuning(b *strings.Builder, s Spec, mods map[string]bool, find func(feature, level, msg string)) {
	t := s.Nginx
	if t == nil {
		return
	}
	if t.SendTimeoutSeconds > 0 {
		fmt.Fprintf(b, "    Timeout %d\n", t.SendTimeoutSeconds)
	}
	if t.BodyTimeoutSeconds > 0 {
		mods["reqtimeout"] = true
		fmt.Fprintf(b, "    RequestReadTimeout body=%d\n", t.BodyTimeoutSeconds)
	}
	if t.KeepaliveSeconds > 0 {
		fmt.Fprintf(b, "    KeepAliveTimeout %d\n", t.KeepaliveSeconds)
	}
	if t.RateLimitKBps > 0 {
		mods["ratelimit"] = true
		fmt.Fprintf(b, "    SetOutputFilter RATE_LIMIT\n    SetEnvIf Request_URI \".\" rate-limit=%d\n", t.RateLimitKBps)
	}
	if t.Gzip != nil && *t.Gzip {
		mods["deflate"], mods["filter"] = true, true
		b.WriteString("    AddOutputFilterByType DEFLATE text/html text/plain text/css text/xml application/javascript application/json application/xml image/svg+xml\n")
		if t.GzipLevel > 0 {
			fmt.Fprintf(b, "    DeflateCompressionLevel %d\n", t.GzipLevel)
		}
	} else if t.Gzip == nil && t.GzipLevel > 0 {
		find("Nginx tuning", "review", "A compression level was set but compression is not turned on for this website; Apache does not compress unless the website's tuning turns it on.")
	}
	if t.FastcgiBufferKB > 0 {
		find("Nginx tuning", "unsupported", fmt.Sprintf("The FastCGI buffer size (%d KB) has no Apache equivalent; Apache's default buffering applies.", t.FastcgiBufferKB))
	}
	for _, line := range t.Extra {
		find("Nginx tuning", "unsupported", fmt.Sprintf("The custom Nginx directive %q has no Apache translation and is not applied.", line))
	}
}
