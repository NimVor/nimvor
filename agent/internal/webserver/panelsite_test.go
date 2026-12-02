package webserver

import (
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/testhost"
)

// installerSite is the panel's site exactly as install.sh --public-https writes it (with the TLS snippet the SSL page adds).
const installerSite = `# Managed by NimVor (install.sh --public-https): the panel over HTTPS.
server {
    listen 8443 ssl;
    listen [::]:8443 ssl;
    server_name _;
    ssl_certificate     /etc/ssl/certs/nimvor-panel.crt;
    ssl_certificate_key /etc/ssl/private/nimvor-panel.key;
    ssl_protocols TLSv1.2 TLSv1.3;
    error_page 497 =301 https://$http_host$request_uri;
    client_max_body_size 256m;
    include /etc/nginx/nimvor-dbtools.d/*.conf;
    include /etc/nginx/nimvor-streams.d/*.conf;
    location = /terminal/ws {
        proxy_pass http://127.0.0.1:8091;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host $http_host;
        proxy_set_header X-Forwarded-For $remote_addr;
        proxy_buffering off;
        proxy_read_timeout 1h;
        proxy_send_timeout 1h;
    }
    location / {
        proxy_pass http://127.0.0.1:8090;
        proxy_set_header Host $http_host;
        proxy_set_header X-Forwarded-For $remote_addr;
        proxy_set_header X-Forwarded-Proto https;
        proxy_read_timeout 300s;
    }
}
`

func TestThePanelsSiteIsReadAsTheInstallerWritesIt(t *testing.T) {
	ps, err := ParsePanelSite(installerSite)
	if err != nil {
		t.Fatal(err)
	}
	if len(ps.Ports) != 1 || ps.Ports[0] != 8443 || !ps.IPv6 || ps.CertFile != "/etc/ssl/certs/nimvor-panel.crt" || ps.KeyFile != "/etc/ssl/private/nimvor-panel.key" {
		t.Errorf("%+v", ps)
	}
	if ps.Backend != "127.0.0.1:8090" || ps.Terminal != "127.0.0.1:8091" || ps.MaxBodyMB != 256 || ps.ServerName != "_" {
		t.Errorf("%+v", ps)
	}
	if len(ps.Includes) != 2 || len(ps.Unrecognised) != 0 {
		t.Errorf("includes %v unrecognised %v", ps.Includes, ps.Unrecognised)
	}
}

func TestAnythingUnknownInThePanelsSiteIsReportedNotDropped(t *testing.T) {
	conf := strings.Replace(installerSite, "    client_max_body_size 256m;\n", "    client_max_body_size 256m;\n    add_header X-Custom \"x\";\n    location /extra { return 204; }\n", 1)
	ps, err := ParsePanelSite(conf)
	if err != nil {
		t.Fatal(err)
	}
	if len(ps.Unrecognised) < 1 || !strings.Contains(strings.Join(ps.Unrecognised, "|"), "add_header X-Custom") {
		t.Errorf("unrecognised: %v", ps.Unrecognised)
	}
	_, _, f := RenderApachePanel(ps, "127.0.0.1", "8444", nil)
	got := ""
	for _, x := range f {
		if x.Level == "unsupported" {
			got += x.Message + "|"
		}
	}
	if !strings.Contains(got, "add_header X-Custom") {
		t.Errorf("an unknown directive must be a finding: %v", f)
	}
}

func TestASiteWithoutACertificateOrBackendIsRefused(t *testing.T) {
	if _, err := ParsePanelSite("server {\n    listen 8443 ssl;\n}\n"); err == nil {
		t.Error("no certificate and no backend")
	}
	if _, err := ParsePanelSite("# nothing"); err == nil {
		t.Error("no listen port")
	}
}

func TestTheApachePanelSiteForwardsLikeNginxButCannotBeGivenAForgedClientAddress(t *testing.T) {
	ps, _ := ParsePanelSite(installerSite)
	conf, mods, f := RenderApachePanel(ps, "127.0.0.1", "8444", nil)
	for _, want := range []string{
		"<VirtualHost 127.0.0.1:8444>", "SSLCertificateFile /etc/ssl/certs/nimvor-panel.crt", "ProxyPreserveHost On",
		"RequestHeader unset X-Forwarded-For early", `RequestHeader set X-Forwarded-Proto "https"`,
		`ProxyPassMatch "^(/terminal/ws)$" "ws://127.0.0.1:8091$1" timeout=3600`, "ProxyPass / http://127.0.0.1:8090/ timeout=300",
		"LimitRequestBody 268435456", "SSLProtocol -all +TLSv1.2 +TLSv1.3",
	} {
		if !strings.Contains(conf, want) {
			t.Errorf("conf lacks %q:\n%s", want, conf)
		}
	}
	// The unset must come before anything that adds the visitor's address: the panel trusts this proxy's X-Forwarded-For.
	if strings.Index(conf, "RequestHeader unset X-Forwarded-For early") > strings.Index(conf, "ProxyPass /") {
		t.Error("the visitor's own X-Forwarded-For must be removed before proxying")
	}
	if !strings.Contains(strings.Join(mods, ","), "proxy_wstunnel") {
		t.Errorf("modules: %v", mods)
	}
	var feats []string
	for _, x := range f {
		feats = append(feats, x.Feature+":"+x.Level)
	}
	got := strings.Join(feats, ",")
	for _, want := range []string{"Database tools:unsupported", "Radio streams:unsupported", "Plain HTTP on the HTTPS port:changed", "Server name:review"} {
		if !strings.Contains(got, want) {
			t.Errorf("finding %q expected in %s", want, got)
		}
	}
}

func TestSnippetFoldersThatAreEmptyHaveNothingToTranslateAndNothingToReport(t *testing.T) {
	h := testhost.New(t)
	conf := "server {\n    listen 8443 ssl;\n    server_name _;\n    ssl_certificate /c.crt;\n    ssl_certificate_key /c.key;\n    include /etc/nginx/nimvor-dbtools.d/*.conf;\n    include /etc/nginx/nimvor-streams.d/*.conf;\n    location / {\n        proxy_pass http://127.0.0.1:8090;\n    }\n}\n"
	ps, err := ParsePanelSite(conf)
	if err != nil {
		t.Fatal(err)
	}
	// Nothing installed: the includes are there, their folders are not.
	tr := SnippetsToTranslate(h.Env, ps)
	if !tr["dbtools:none"] || !tr["streams:none"] {
		t.Fatalf("empty folders: %v", tr)
	}
	_, _, findings := RenderApachePanel(ps, "127.0.0.1", "8444", tr)
	for _, f := range findings {
		if f.Level == "unsupported" {
			t.Errorf("nothing is lost when there is no database tool and no stream: %+v", f)
		}
	}
	// A snippet exists: it must be translated or reported, never silently skipped.
	os.MkdirAll(filepath.Join(h.Base, "etc/nginx/nimvor-streams.d"), 0o755)
	os.WriteFile(filepath.Join(h.Base, "etc/nginx/nimvor-streams.d/s.conf"), []byte("location /radio/x { }\n"), 0o644)
	tr = SnippetsToTranslate(h.Env, ps)
	if tr["streams:none"] || !tr["dbtools:none"] {
		t.Fatalf("a stream exists now: %v", tr)
	}
	_, _, findings = RenderApachePanel(ps, "127.0.0.1", "8444", tr)
	var lost bool
	for _, f := range findings {
		lost = lost || f.Level == "unsupported" && f.Feature == "Radio streams"
	}
	if !lost {
		t.Errorf("a stream that was not translated must still be reported: %+v", findings)
	}
}

func TestThePanelsSiteKeepsTheTerminalPathTheUploadLimitAndSendsPlainHTTPToHTTPS(t *testing.T) {
	ps, err := ParsePanelSite(installerSite)
	if err != nil {
		t.Fatal(err)
	}
	conf, _, _ := RenderApachePanel(ps, "127.0.0.1", "8444", map[string]bool{})
	for _, want := range []string{
		// Nginx passes the address on unchanged: the agent's WebSocket answers on /terminal/ws, not on /.
		`"ws://127.0.0.1:8091$1"`,
		// Apache does not apply LimitRequestBody to proxied requests.
		"LimitRequestBody 268435456", `RewriteCond expr "%{HTTP:Content-Length} -gt 268435456"`, "RewriteRule ^ - [R=413,L]",
		"ErrorDocument 400", "location.replace('https://'+location.host",
	} {
		if !strings.Contains(conf, want) {
			t.Errorf("lacks %q:\n%s", want, conf)
		}
	}
	if strings.Contains(conf, `"ws://127.0.0.1:8091/terminal/ws"`) || strings.Contains(conf, `"ws://127.0.0.1:8091/"`) {
		t.Error("the terminal must not be forwarded to the root of the agent's listener")
	}
}
