package webserver

// Support says how an engine handles a feature.
//
//	native:         the engine does it itself, with its own configuration and modules.
//	translated:     NimVor writes the equivalent configuration for this engine.
//	not_translated: NimVor has no translation yet; a website that uses it would lose it on this engine (and the migration
//	                preview says so, per website).
//	not_integrated: the engine is not managed by NimVor at all.
//	not_available:  the engine does not offer it.
type Support string

const (
	Native        Support = "native"
	Translated    Support = "translated"
	NotTranslated Support = "not_translated"
	NotIntegrated Support = "not_integrated"
	NotAvailable  Support = "not_available"
)

// Capability is one feature and how each engine handles it. The engines differ: nothing here forces a feature of one engine
// onto another, and a feature without a translation is listed as such instead of being hidden behind a common interface.
type Capability struct {
	ID            string  `json:"id"`
	Name          string  `json:"name"`
	Nginx         Support `json:"nginx"`
	Apache        Support `json:"apache"`
	OpenLiteSpeed Support `json:"openlitespeed"`
	Note          string  `json:"note"`
}

// Capabilities is the feature matrix. Update it with the translation: a feature moves from not_translated to translated in
// the same change that adds the translation and its test.
var Capabilities = []Capability{
	{"vhost", "Virtual hosts, aliases, redirects, HTTPS redirect and HSTS", Native, Translated, NotIntegrated, "Previewed and staged; see the migration preview."},
	{"php", "PHP through PHP-FPM, one pool per website", Native, Translated, NotIntegrated, "Apache reaches the same pool socket with mod_proxy_fcgi. OpenLiteSpeed would use its own LSPHP (LSAPI), which NimVor does not integrate."},
	{"proxy", "Reverse-proxy websites, WebSocket, Tomcat", Native, Translated, NotIntegrated, "Tomcat runs behind whichever engine is active."},
	{"panel", "NimVor's own HTTPS site and the web terminal", Native, Translated, NotIntegrated, "Staged and compared on loopback."},
	{"dbtools", "phpMyAdmin and Adminer", Native, Translated, NotIntegrated, "Front PHP files only, through the tools' PHP-FPM pool; everything else refused. Checked on Apache for the refusals and the routing; PHP itself was not run through Apache."},
	{"streams", "Radio stream HTTPS addresses", Native, Translated, NotIntegrated, "Each /radio/<token> is forwarded to the stream's loopback port without buffering; checked on Apache."},
	{"webmail", "Webmail and mail host-name sites", Native, Translated, NotIntegrated, "Roundcube runs only index.php through its PHP-FPM pool; every other file type is refused. Routing and refusals checked on Apache; PHP itself was not run through Apache."},
	{"ssl", "Websites' certificates: issue, renewal hook, certificate pages", Native, Translated, NotIntegrated, "Apache answers the challenge path; the renewal hook reloads whichever web server runs; the certificate pages read Apache's virtual hosts. Renewal itself has not been run against Apache."},
	{"ssl_services", "Certificates of the panel and the server's host name", Native, Translated, NotIntegrated, "Choosing, issuing or reverting a certificate edits the panel's and the host-name Nginx site, then re-renders the live Apache instance, which serves the same certificate, the host-name challenge site and the server-wide TLS profile (protocols, ciphers, session tickets as Apache's SSL directives). Checked with generated configurations; issuing a certificate through Apache was not run against Let's Encrypt."},
	{"modsecurity", "ModSecurity web application firewall", Native, Translated, NotIntegrated, "The same rule files (main, OWASP CRS, custom) run in Apache's mod_security2, with the same per-website mode and removed rules; checked on Apache 2.4.58 with the CRS (blocking, detection only, removed rule, off). Needs libapache2-mod-security2 (mod_security); without it a website that uses ModSecurity is reported as losing it. ModSecurity 2 and 3 can differ on some rules."},
	{"access", "Allow and deny lists (addresses, browsers, URLs), server-wide and per website", Native, Translated, NotIntegrated, "Allow wins over deny, the most specific network decides inside a list, the certificate challenge is always served; checked on Apache 2.4.58 with nested networks, IPv6, browsers, URLs and a password section. Refused visitors get 403: Apache cannot send 404 or close the connection from an access rule (the preview says so)."},
	{"ratelimit", "Traffic limits (requests per address)", Native, Translated, NotIntegrated, "Run as ModSecurity rules with a per-address counter that drains at the limit's rate, like Nginx's limit_req: the first burst+1 requests pass, then the limit's status (429 or 503) until it has drained; only the limit's path is refused, allow-listed addresses and the certificate challenge are exempt; checked on Apache 2.4.58. Needs Apache's ModSecurity module. 444 (close the connection) answers 429 and a limit per address and browser counts the address alone; both are reported. Not available on a website where ModSecurity only detects."},
	{"country", "Country allow or deny", Native, Translated, NotIntegrated, "No GeoIP module is needed: NimVor already holds each country's networks, which are written to a file ModSecurity matches in a prefix tree (checked with 300,000 networks and IPv6). An allow entry in the access lists, the certificate challenge and, for \"only these countries\", private networks beat the restriction as on Nginx; a refused visitor gets the website's status (403 or 404; 444 answers 403). Needs Apache's ModSecurity module and uses tens of megabytes for a large country list. Not available on a website where ModSecurity only detects."},
	{"protect", "Password, hotlink and WordPress protection", Native, Translated, NotIntegrated, "The same password files, hotlink rules (own-site referrer compared by Host name) and WordPress hardening; a password is still asked for after an access list allows the visitor. Checked on Apache 2.4.58."},
	{"realip", "Real visitor address behind a CDN or proxy", Native, Translated, NotIntegrated, "mod_remoteip trusts CF-Connecting-IP only from the listed networks; checked on Apache 2.4.58 (trusted, untrusted and off)."},
	{"cache", "Browser-cache rules", Native, Translated, NotIntegrated, "Static lifetime (mod_expires) and the dynamic mode with the same private-page rules; checked on Apache 2.4.58 for static files, pages, signed-in visitors, cookies, sensitive paths, POST and errors. Nginx adds a second Cache-Control on private pages; Apache replaces the application's."},
	{"tuning", "Per-website Nginx tuning, read timeouts, bandwidth page, response-time log", Native, Translated, NotIntegrated, "Read timeouts (a PHP script may run its limit plus ten seconds, a proxied website waits 300 seconds, as on Nginx), send, body and keep-alive timeouts, the download rate (mod_ratelimit) and compression (mod_deflate) are translated; checked on Apache 2.4.58 including a slow FastCGI. The FastCGI buffer size and free-form directives have no Apache equivalent and are reported one by one. The bandwidth page is sent with 503 (Apache does not know 509). The response-time log is written in milliseconds."},
	{"pagecache", "Page cache and Brotli per website", Native, Translated, NotIntegrated, "The PHP page cache is Apache's mod_cache_disk with the same rules (nothing cached or served from the cache for signed-in visitors, sensitive or listed paths, query strings, cookies or non-GET requests; responses that set a cookie or say private are not stored), checked on Apache 2.4.58 against a backend that varies its answers. The agent keeps each website's cache under 256 MB. The header is X-Cache (HIT or MISS), X-Page-Cache says BYPASS. NimVor does not turn Brotli on for Apache at all; the per-website switch is honoured and said in the preview."},
	{"headers", "Security-header policy (CSP, framing, permissions)", Native, Translated, NotIntegrated, "Each header once, as on Nginx; a literal % is written %% (mod_headers reads it as a format code). Checked on Apache 2.4.58."},
	{"upstream", "Upstream pools for proxy websites (several local backends)", Native, Translated, NotIntegrated, "Nginx balances (round robin, least connections, ip_hash), takes a failing backend out for fail_timeout after max_fails failures and retries the request on the next one for errors, timeouts and 502/503/504. Apache uses mod_proxy_balancer (by request count or by busyness, checked with apache2 -t): it takes an unreachable backend out and tries another, but does not move a request the backend answered with 502, 503 or 504, has no ip_hash and no max_fails; the preview says so."},
	{"http3", "HTTP/3 (QUIC)", Native, NotAvailable, NotIntegrated, "Nginx 1.25.1 or newer built with the HTTP/3 module, on UDP 443 (turn it on under Server → Web server; the firewall must allow UDP 443). Apache has no HTTP/3 support in NimVor."},
	{"htaccess", ".htaccess files", NotAvailable, Native, NotIntegrated, "Off by default so a website behaves the same on both engines. A website can allow them on Apache (website → Advanced): \"common\" for rewrites, redirects, headers, error pages and expiry; \"all\" for every directive. Nginx does not read .htaccess: the rules in them stop working if the website goes back to Nginx (the preview says so)."},
}
