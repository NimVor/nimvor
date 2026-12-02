package webserver

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/testhost"
)

const apacheSample = `# Managed by NimVor.
<VirtualHost *:80>
    ServerName shop.test
    ServerAlias www.shop.test cdn.shop.test
    DocumentRoot /home/nimvor/shop.test/public_html
    ErrorLog /home/nimvor/shop.test/logs/error.log
    CustomLog /home/nimvor/shop.test/logs/access.log combined
</VirtualHost>

<VirtualHost *:443>
    ServerName shop.test
    ServerAlias www.shop.test
    SSLEngine on
    SSLCertificateFile /etc/letsencrypt/live/shop.test/fullchain.pem
    SSLCertificateKeyFile /etc/letsencrypt/live/shop.test/privkey.pem
    Protocols h2 http/1.1
    DocumentRoot /home/nimvor/shop.test/public_html
</VirtualHost>
`

func TestApacheVirtualHostsAreReadInTheShapeNginxDiscoveryUses(t *testing.T) {
	vs := parseApacheVHosts(apacheSample, "/etc/apache2/sites-enabled/nimvor-shop.test.conf")
	if len(vs) != 2 {
		t.Fatalf("two virtual hosts expected: %+v", vs)
	}
	a, b := vs[0], vs[1]
	if strings.Join(a.ServerNames, ",") != "shop.test,www.shop.test,cdn.shop.test" || a.SSL || a.Root != "/home/nimvor/shop.test/public_html" || a.AccessLog != "/home/nimvor/shop.test/logs/access.log" {
		t.Errorf("http host: %+v", a)
	}
	if !b.SSL || !b.HTTP2 || b.CertFile != "/etc/letsencrypt/live/shop.test/fullchain.pem" || b.KeyFile != "/etc/letsencrypt/live/shop.test/privkey.pem" || !b.Enabled {
		t.Errorf("https host: %+v", b)
	}
}

func TestVHostsFollowsTheActiveEngine(t *testing.T) {
	h := testhost.New(t)
	dir := filepath.Join(h.Base, "etc/apache2/sites-enabled")
	os.MkdirAll(dir, 0o755)
	os.WriteFile(filepath.Join(dir, "nimvor-shop.test.conf"), []byte(apacheSample), 0o644)
	ctx := context.Background()
	if n, want := len(VHosts(ctx, h.Env)), len(h.Env.Discovery.Nginx(ctx).VHosts); n != want {
		t.Errorf("with Nginx active the Nginx virtual hosts are listed, not the Apache files: %d vs %d", n, want)
	}
	h.Env.Web = Apache
	if n := len(VHosts(ctx, h.Env)); n != 2 {
		t.Errorf("with Apache active its virtual hosts are listed: %d", n)
	}
}
