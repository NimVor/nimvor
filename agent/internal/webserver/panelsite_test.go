package webserver

import (
	"strings"
	"testing"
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
		`ProxyPassMatch "^/terminal/ws$" "ws://127.0.0.1:8091/" timeout=3600`, "ProxyPass / http://127.0.0.1:8090/ timeout=300",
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
