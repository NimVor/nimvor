package sites

import (
	"context"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

func preview(t *testing.T, h *testhost.Host, s Spec) ApachePreview {
	t.Helper()
	m := &Manager{Env: h.Env}
	ps := m.PreviewApache([]Spec{s})
	if len(ps) != 1 {
		t.Fatalf("one preview expected: %+v", ps)
	}
	return ps[0]
}

func findings(p ApachePreview, level string) []string {
	var out []string
	for _, f := range p.Findings {
		if f.Level == level {
			out = append(out, f.Feature)
		}
	}
	return out
}

func TestAPHPSiteBecomesAnEventMPMVirtualHostOnItsOwnPHPFPMPool(t *testing.T) {
	h := testhost.New(t)
	s := spec()
	s.Redirects = []Redirect{{From: "/old.html", To: "/new", Code: 301}}
	p := preview(t, h, s)
	for _, want := range []string{
		"<VirtualHost *:80>", "ServerName new.test", "ServerAlias www.new.test",
		`SetHandler "proxy:unix:`, "nimvor-new.test.sock|fcgi://localhost\"", "FallbackResource /index.php",
		"AllowOverride None", "-Indexes +SymLinksIfOwnerMatch", `RedirectMatch 301 "^/old\.html$" "/new"`,
		`<LocationMatch "/\.(?!well-known)">`, `Header always set X-Content-Type-Options "nosniff"`,
	} {
		if !strings.Contains(p.Conf, want) {
			t.Errorf("conf lacks %q:\n%s", want, p.Conf)
		}
	}
	if strings.Contains(p.Conf, "SSLEngine") {
		t.Error("an HTTP-only site must not get an SSL virtual host")
	}
	if strings.Join(p.Modules, ",") != "alias,headers,mpm_event,proxy,proxy_fcgi,rewrite,setenvif" {
		t.Errorf("modules: %v", p.Modules)
	}
}

func TestHTTPSForcesTheRedirectButKeepsCertificateChecksWorking(t *testing.T) {
	h := testhost.New(t)
	s := spec()
	s.HTTPS, s.ForceHTTPS, s.HSTS = true, true, true
	s.CertFile, s.KeyFile = "/etc/letsencrypt/live/new.test/fullchain.pem", "/etc/letsencrypt/live/new.test/privkey.pem"
	p := preview(t, h, s)
	for _, want := range []string{
		"<VirtualHost *:443>", "SSLEngine on", "SSLCertificateFile /etc/letsencrypt/live/new.test/fullchain.pem", "Protocols h2 http/1.1",
		"RewriteCond %{REQUEST_URI} !^/\\.well-known/acme-challenge/", "RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]",
		`Header always set Strict-Transport-Security "max-age=31536000"`,
	} {
		if !strings.Contains(p.Conf, want) {
			t.Errorf("conf lacks %q:\n%s", want, p.Conf)
		}
	}
	if !strings.Contains(strings.Join(findings(p, "translated"), ","), "TLS settings") {
		t.Error("the server-wide TLS profile is carried over to Apache and the preview says so")
	}
}

func TestAProxySiteKeepsItsTargetAndWebSockets(t *testing.T) {
	h := testhost.New(t)
	s := Spec{Domain: "app.test", User: "app", Kind: "proxy", ProxyPass: "http://127.0.0.1:8080", Enabled: true}
	p := preview(t, h, s)
	for _, want := range []string{"ProxyPass / http://127.0.0.1:8080/", "ProxyPassReverse / http://127.0.0.1:8080/", "ProxyPreserveHost On", "RewriteRule ^/?(.*) ws://127.0.0.1:8080/$1 [P,L]"} {
		if !strings.Contains(p.Conf, want) {
			t.Errorf("conf lacks %q:\n%s", want, p.Conf)
		}
	}
	if !strings.Contains(strings.Join(p.Modules, ","), "proxy_wstunnel") {
		t.Errorf("modules: %v", p.Modules)
	}
}

func TestNginxOnlySettingsAreReportedNeverDroppedSilently(t *testing.T) {
	h := testhost.New(t)
	s := spec()
	s.Headers = &HeaderPolicy{Clickjacking: "sameorigin", Referrer: "off", Permissions: "off"}
	s.Cache = &CachePolicy{StaticTTL: 3600, PageCache: &PageCache{Enabled: true, TTL: 300}}
	s.Nginx = &NginxTuning{FastcgiBufferKB: 32}
	s.BandwidthExceeded = true
	p := preview(t, h, s)
	got := strings.Join(findings(p, "unsupported"), ",")
	if !strings.Contains(got, "Nginx tuning") {
		t.Errorf("an unsupported %q must be reported, got %s", "Nginx tuning", got)
	}
	if strings.Contains(got, "Page cache") || !strings.Contains(strings.Join(findings(p, "translated"), ","), "Page cache") {
		t.Errorf("the page cache is translated now, not unsupported: %s", got)
	}
}

func TestACustomHeaderPolicyIsTranslatedEachHeaderOnce(t *testing.T) {
	h := testhost.New(t)
	s := spec()
	s.HTTPS, s.HSTS = true, true
	s.CertFile, s.KeyFile = "/etc/letsencrypt/live/new.test/fullchain.pem", "/etc/letsencrypt/live/new.test/privkey.pem"
	s.Headers = &HeaderPolicy{Clickjacking: "deny", Referrer: "no-referrer", Permissions: "off", CSP: "default-src 'self'", HSTS: HSTSPolicy{Enabled: true, MaxAge: 600, IncludeSubdomains: true}}
	p := preview(t, h, s)
	https := p.Conf[strings.Index(p.Conf, "<VirtualHost *:443>"):]
	for _, want := range []string{
		`Header always set X-Frame-Options "DENY"`,
		`Header always set Content-Security-Policy "default-src 'self'; frame-ancestors 'none'"`,
		`Header always set Referrer-Policy "no-referrer"`,
		`Header always set Strict-Transport-Security "max-age=600; includeSubDomains"`,
		`Header always set X-Content-Type-Options "nosniff"`,
	} {
		if strings.Count(https, want) != 1 {
			t.Errorf("want %q exactly once in the HTTPS site:\n%s", want, https)
		}
	}
	if strings.Contains(https, "Permissions-Policy") || strings.Contains(https, "max-age=31536000") {
		t.Errorf("the customer's choices replace the defaults:\n%s", p.Conf)
	}
	if got := findings(p, "unsupported"); len(got) != 0 {
		t.Errorf("a header policy is translated, not reported lost: %v", got)
	}
}

func TestAPercentSignInAHeaderIsNotReadAsAFormatCode(t *testing.T) {
	h := testhost.New(t)
	s := spec()
	s.HTTPS = true
	s.CertFile, s.KeyFile = "/etc/letsencrypt/live/new.test/fullchain.pem", "/etc/letsencrypt/live/new.test/privkey.pem"
	s.Headers = &HeaderPolicy{Clickjacking: "off", Referrer: "off", Permissions: "off", CSP: "img-src https://a.example/x%20y"}
	p := preview(t, h, s)
	if !strings.Contains(p.Conf, `"img-src https://a.example/x%%20y"`) {
		t.Errorf("a literal percent sign must be written %%%%:\n%s", p.Conf)
	}
}

func TestModSecurityIsReportedOnlyWhenTheSiteHasRules(t *testing.T) {
	h := testhost.New(t)
	s := spec()
	if got := findings(preview(t, h, s), "unsupported"); len(got) != 0 {
		t.Errorf("a plain site has nothing unsupported: %v", got)
	}
	m := &Manager{Env: h.Env}
	l := m.layout(s)
	l.ModSecActive = true
	if got := strings.Join(findings(RenderApache(s, l), "unsupported"), ","); !strings.Contains(got, "ModSecurity") {
		t.Errorf("rules the site has must be reported: %s", got)
	}
}

func TestProtectionThatCannotBeTranslatedIsReportedAndTheRestIsTranslated(t *testing.T) {
	h := testhost.New(t)
	p := filepath.Join(h.Base, strings.TrimPrefix(h.Env.Cfg.StateDir, "/"), "webprotect.json")
	os.MkdirAll(filepath.Dir(p), 0o755)
	os.WriteFile(p, []byte(`{"sites":{"new.test":{"password":[{"path":"/admin/","realm":"Staff","user":"a","hash":"x"}],"limits":[{"name":"login","match":"exact","path":"/wp-login.php","rate":5,"unit":"m","burst":2,"enabled":true}],"access":[{"kind":"ip","value":"1.2.3.4","action":"deny"}],"countries":{"mode":"deny","codes":["XX"]}}}}`), 0o600)
	pv := preview(t, h, spec())
	got := strings.Join(findings(pv, "unsupported"), ",")
	for _, want := range []string{"Traffic limits", "Country restriction"} {
		if !strings.Contains(got, want) {
			t.Errorf("%s must be reported as not translated, got %s", want, got)
		}
	}
	if strings.Contains(got, "Allow and deny list") || !strings.Contains(pv.Conf, `Require not ip 1.2.3.4/32`) {
		t.Errorf("the allow and deny list is translated:\n%s", pv.Conf)
	}
	if !strings.Contains(pv.Conf, `<LocationMatch "^/admin/">`) || !strings.Contains(pv.Conf, "AuthType Basic") || !strings.Contains(strings.Join(pv.Modules, ","), "auth_basic") {
		t.Errorf("the password protection is translated:\n%s", pv.Conf)
	}
}

func TestAnInvalidSiteIsReportedNotSkipped(t *testing.T) {
	h := testhost.New(t)
	p := preview(t, h, Spec{Domain: "not a domain", User: "x", Kind: "php"})
	if len(p.Findings) != 1 || p.Findings[0].Level != "invalid" || p.Conf != "" {
		t.Errorf("%+v", p)
	}
}

func TestThePreviewActionIsReadOnlyAndWritesNothing(t *testing.T) {
	h := testhost.New(t)
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	a, err := r.Lookup("sites.apache_preview")
	if err != nil || a.Mutating {
		t.Fatalf("sites.apache_preview must exist and be read-only: %v", err)
	}
	before := snapshot(t, h.Base)
	body, _ := json.Marshal(map[string]any{"sites": []Spec{spec()}})
	res, err := a.Handler(context.Background(), body)
	if err != nil {
		t.Fatal(err)
	}
	if m, ok := res.(map[string]any); !ok || len(m["previews"].([]ApachePreview)) != 1 {
		t.Fatalf("result: %#v", res)
	}
	if after := snapshot(t, h.Base); after != before {
		t.Errorf("the preview changed the host:\nbefore %s\nafter  %s", before, after)
	}
	if h.Runner.Called("systemctl reload -- nginx.service") || h.Runner.Called("nginx -t") {
		t.Error("the preview must not reload or test anything")
	}
}

// snapshot lists every file under base with its size, so a test can tell nothing was written.
func snapshot(t *testing.T, base string) string {
	t.Helper()
	var b strings.Builder
	filepath.Walk(base, func(p string, info os.FileInfo, err error) error {
		if err == nil && !info.IsDir() {
			b.WriteString(p + ":" + string(rune('0'+info.Size()%10)) + "|")
		}
		return nil
	})
	return b.String()
}

func TestBrowserCacheRulesAreTranslatedWithTheSamePrivatePageRules(t *testing.T) {
	h := testhost.New(t)
	s := spec()
	s.Cache = &CachePolicy{StaticTTL: 3600, DynamicMode: "public", DynamicTTL: 120, BypassPaths: []string{"/members.area"}}
	p := preview(t, h, s)
	for _, want := range []string{
		`ExpiresDefault "access plus 3600 seconds"`,
		`Header set Cache-Control "private, no-store" "expr=`,
		`Header setifempty Cache-Control "public, max-age=120" "expr=`,
		`-n %{HTTP:Authorization}`, `-n %{resp:Set-Cookie}`, `wp-admin`, `members\.area`, `%{REQUEST_METHOD} in {'GET', 'HEAD'}`,
	} {
		if !strings.Contains(p.Conf, want) {
			t.Errorf("conf lacks %q", want)
		}
	}
	if !strings.Contains(strings.Join(p.Modules, ","), "expires") {
		t.Errorf("mod_expires is needed for the static lifetime: %v", p.Modules)
	}
	for _, f := range findings(p, "unsupported") {
		if f == "Browser cache rules" {
			t.Error("browser-cache rules are translated, not reported lost")
		}
	}
	s.Cache = &CachePolicy{DynamicMode: "app"}
	if q := preview(t, h, s); strings.Contains(q.Conf, "Cache-Control") || strings.Contains(q.Conf, "Expires") {
		t.Errorf("leaving caching to the application writes nothing:\n%s", q.Conf)
	}
}

func TestTheBrotliSwitchIsHonouredAndSaidNotReportedLost(t *testing.T) {
	h := testhost.New(t)
	off := false
	s := spec()
	s.Cache = &CachePolicy{DynamicMode: "app", Brotli: &off}
	p := preview(t, h, s)
	if got := findings(p, "unsupported"); len(got) != 0 {
		t.Errorf("Brotli off is what Apache does: %v", got)
	}
	if got := strings.Join(findings(p, "review"), ","); !strings.Contains(got, "Brotli compression") {
		t.Errorf("the difference must still be said: %s", got)
	}
}

func TestTheBandwidthPageAndTheResponseTimeLogAreTranslated(t *testing.T) {
	h := testhost.New(t)
	s := spec()
	s.BandwidthExceeded = true
	m := &Manager{Env: h.Env}
	l := m.layout(s)
	l.Timing = true
	p := RenderApache(s, m.withProtection(l, s.Domain))
	for _, want := range []string{
		`ErrorDocument 503 "<!doctype html>`, `Bandwidth limit exceeded`, `RedirectMatch 503 "^/(?!\.well-known/acme-challenge/)"`,
		`Header always set Cache-Control "no-store"`, `CustomLog logs/timing.log nimvor_rt`,
	} {
		if !strings.Contains(p.Conf, want) {
			t.Errorf("lacks %q:\n%s", want, p.Conf)
		}
	}
	if strings.Contains(p.Conf, "FallbackResource /index.php") || strings.Contains(p.Conf, "SetHandler") {
		t.Errorf("nothing but the page is served while the limit is exceeded:\n%s", p.Conf)
	}
	if got := strings.Join(findings(p, "unsupported"), ","); got != "" {
		t.Errorf("both are translated: %s", got)
	}
	if got := strings.Join(findings(p, "changed"), ","); !strings.Contains(got, "Bandwidth limit page") {
		t.Errorf("509 became 503 and must be said: %s", got)
	}
}

func TestNginxTuningAndTheReadTimeoutsAreTranslated(t *testing.T) {
	h := testhost.New(t)
	on := true
	s := spec()
	s.PHP.MaxExecSeconds = 30
	p := preview(t, h, s)
	if !strings.Contains(p.Conf, "ProxyTimeout 40\n") {
		t.Errorf("a PHP script may run its limit plus ten seconds, as on Nginx (Apache's own default would cut it at 60):\n%s", p.Conf)
	}
	s.Nginx = &NginxTuning{ReadTimeoutSeconds: 120, SendTimeoutSeconds: 30, BodyTimeoutSeconds: 40, KeepaliveSeconds: 7, RateLimitKBps: 512, Gzip: &on, GzipLevel: 6, FastcgiBufferKB: 32, Extra: []string{"client_body_buffer_size 256k"}}
	p = preview(t, h, s)
	for _, want := range []string{
		"ProxyTimeout 120\n", "Timeout 30\n", "RequestReadTimeout body=40\n", "KeepAliveTimeout 7\n",
		"SetOutputFilter RATE_LIMIT\n", `SetEnvIf Request_URI "." rate-limit=512`, "AddOutputFilterByType DEFLATE text/html", "DeflateCompressionLevel 6\n",
	} {
		if !strings.Contains(p.Conf, want) {
			t.Errorf("lacks %q:\n%s", want, p.Conf)
		}
	}
	for _, mod := range []string{"reqtimeout", "ratelimit", "deflate", "filter"} {
		if !strings.Contains(strings.Join(p.Modules, ","), mod) {
			t.Errorf("module %s is needed: %v", mod, p.Modules)
		}
	}
	lost := strings.Join(findings(p, "unsupported"), "|")
	if strings.Count(lost, "Nginx tuning") != 2 {
		t.Errorf("only the FastCGI buffer and the custom directive have no translation: %s", lost)
	}
	proxy := Spec{Domain: "app.test", User: "app", Kind: "proxy", ProxyPass: "http://127.0.0.1:8080", Enabled: true}
	if q := preview(t, h, proxy); !strings.Contains(q.Conf, "ProxyTimeout 300\n") {
		t.Errorf("a proxied website waits 300 seconds like on Nginx:\n%s", q.Conf)
	}
}

func TestTheCertificateChallengeFolderIsPermittedAndNeverFallsBackToTheWebsite(t *testing.T) {
	h := testhost.New(t)
	p := preview(t, h, spec())
	for _, want := range []string{
		`Alias "/.well-known/acme-challenge/" "/var/www/nimvor-acme/.well-known/acme-challenge/"`,
		`<Directory "/var/www/nimvor-acme/.well-known/acme-challenge/">`, "Require all granted", "FallbackResource disabled", "ForceType text/plain",
	} {
		if !strings.Contains(p.Conf, want) {
			t.Errorf("without %q Apache answers 403 for the challenge (its default refuses every folder that is not a website's), or serves the website for a missing token:\n%s", want, p.Conf)
		}
	}
}

func TestAPHPWebsiteKeepsNginxsPathInfoAndBodyLimit(t *testing.T) {
	h := testhost.New(t)
	s := spec()
	s.ClientMaxBodyMB = 2
	p := preview(t, h, s)
	for _, want := range []string{
		`ProxyFCGISetEnvIf "-z reqenv('PATH_INFO')" PATH_INFO ""`,
		"LimitRequestBody 2097152", `RewriteCond expr "%{HTTP:Content-Length} -gt 2097152"`, "RewriteRule ^ - [R=413,L]",
	} {
		if !strings.Contains(p.Conf, want) {
			t.Errorf("lacks %q:\n%s", want, p.Conf)
		}
	}
	st := Spec{Domain: "static.test", User: "st", Kind: "static", ClientMaxBodyMB: 2, Enabled: true, DocumentRoot: "/x"}
	if q := preview(t, h, st); strings.Contains(q.Conf, "R=413") {
		t.Errorf("Apache enforces LimitRequestBody itself for static files:\n%s", q.Conf)
	}
}

func TestAProxiedApplicationIsToldTheVisitorsAddressLikeOnNginx(t *testing.T) {
	h := testhost.New(t)
	p := preview(t, h, Spec{Domain: "app.test", User: "app", Kind: "proxy", ProxyPass: "http://127.0.0.1:8080", Enabled: true})
	for _, want := range []string{"ProxyPreserveHost On", `RequestHeader set X-Forwarded-Proto "expr=%{REQUEST_SCHEME}"`, `RequestHeader set X-Real-IP "expr=%{REMOTE_ADDR}"`} {
		if !strings.Contains(p.Conf, want) {
			t.Errorf("lacks %q:\n%s", want, p.Conf)
		}
	}
}

func TestHtaccessIsOffByDefaultAndAllowedPerWebsiteWithoutOpeningAccessRules(t *testing.T) {
	h := testhost.New(t)
	render := func(mode string) (string, []string) {
		s := spec()
		s.Htaccess = mode
		p := preview(t, h, s)
		return p.Conf, findings(p, "review")
	}
	off, f := render("")
	if !strings.Contains(off, "AllowOverride None") || strings.Contains(strings.Join(f, ","), ".htaccess") {
		t.Errorf("off by default:\n%s %v", off, f)
	}
	common, f := render("common")
	if !strings.Contains(common, "AllowOverride FileInfo Indexes Options=Indexes,MultiViews,SymLinksIfOwnerMatch") {
		t.Errorf("common:\n%s", common)
	}
	for _, bad := range []string{"AuthConfig", "Limit ", "AllowOverride All"} {
		if strings.Contains(common, bad) {
			t.Errorf("common must not allow %s", bad)
		}
	}
	if !strings.Contains(strings.Join(f, ","), ".htaccess") {
		t.Error("the preview must warn that Nginx ignores .htaccess")
	}
	if all, _ := render("all"); !strings.Contains(all, "AllowOverride All") {
		t.Errorf("all:\n%s", all)
	}
	// Wherever .htaccess is read, it cannot proxy to this computer; where it is not, nothing is added.
	for mode, want := range map[string]bool{"": false, "common": true, "all": true} {
		conf, _ := render(mode)
		if got := strings.Contains(conf, "ProxyBlock 127.0.0.1 ::1 localhost 0.0.0.0"); got != want {
			t.Errorf("mode %q: ProxyBlock %v, want %v", mode, got, want)
		}
	}
	bad := spec()
	bad.Htaccess = "everything"
	if err := bad.Normalize("/home/nimvor/sites", t.TempDir()); err == nil {
		t.Error("an unknown .htaccess mode was accepted")
	}
}

func TestThePageCacheIsTranslatedToModCacheWithTheSameBypassRules(t *testing.T) {
	h := testhost.New(t)
	s := spec()
	s.Cache = &CachePolicy{PageCache: &PageCache{Enabled: true, TTL: 600}, BypassPaths: []string{"/shop/cart.php"}}
	p := preview(t, h, s)
	for _, want := range []string{
		"CacheQuickHandler off", "CacheRoot " + apachePageCacheDir(s.Domain), "CacheDefaultExpire 600", "CacheMaxExpire 600", "CacheIgnoreNoLastMod On", "CacheLock on",
		"CacheIgnoreHeaders Set-Cookie", "CacheEnable disk /",
		// Both are needed: the request header alone lets the answer to a signed-in visitor replace the cached page.
		`SetEnvIfExpr`, `no-cache nimvor_nocache`, `RequestHeader set Cache-Control "no-cache" env=nimvor_nocache`,
		`-n %{HTTP:Authorization}`, `wp-admin|wp-login`, `/shop/cart\.php`, `%{THE_REQUEST} =~ m#^\S+ \S*[?%;]#`,
		`Header onsuccess merge Cache-Control "private" "expr=-n %{resp:Set-Cookie}"`, `X-Page-Cache`,
	} {
		if !strings.Contains(p.Conf, want) {
			t.Errorf("conf lacks %q:\n%s", want, p.Conf)
		}
	}
	if !strings.Contains(strings.Join(findings(p, "translated"), ","), "Page cache") || len(findings(p, "unsupported")) != 0 {
		t.Errorf("the preview should say the page cache is translated: %+v", p.Findings)
	}
	for _, mod := range []string{"cache", "cache_disk"} {
		found := false
		for _, m := range p.Modules {
			found = found || m == mod
		}
		if !found {
			t.Errorf("module %s is not requested: %v", mod, p.Modules)
		}
	}
	off := spec()
	if q := preview(t, h, off); strings.Contains(q.Conf, "CacheEnable") {
		t.Error("a website without the page cache must not get one")
	}
}
