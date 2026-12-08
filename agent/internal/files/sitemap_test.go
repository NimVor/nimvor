package files

import (
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func put(t *testing.T, root, rel, body string) {
	t.Helper()
	p := filepath.Join(root, rel)
	os.MkdirAll(filepath.Dir(p), 0o755)
	if err := os.WriteFile(p, []byte(body), 0o644); err != nil {
		t.Fatal(err)
	}
}

func TestSitemapListsPagesAndSkipsTheRest(t *testing.T) {
	_, r, root := setup(t)
	put(t, root, "public_html/index.html", "<html>home</html>")
	put(t, root, "public_html/index.php", "<?php")
	put(t, root, "public_html/about.html", "<html>about</html>")
	put(t, root, "public_html/my page & more.html", "<html>x</html>")
	put(t, root, "public_html/private.html", `<html><head><meta name="robots" content="noindex,follow"></head></html>`)
	put(t, root, "public_html/blog/index.html", "<html></html>")
	put(t, root, "public_html/blog/post-1.html", "<html></html>")
	put(t, root, "public_html/secret/page.html", "<html></html>")
	put(t, root, "public_html/wp-admin/index.html", "<html></html>")
	put(t, root, "public_html/.git/x.html", "<html></html>")
	put(t, root, "public_html/app.php", "<?php")
	put(t, root, "public_html/robots.txt", "User-agent: *\nDisallow: /secret/\n")
	res, err := do(t, r, "files.sitemap", map[string]any{"base_url": "https://site.test"})
	if err != nil {
		t.Fatal(err)
	}
	out := res.(*SitemapResult)
	b, _ := os.ReadFile(filepath.Join(root, "public_html/sitemap.xml"))
	x := string(b)
	for _, want := range []string{"<loc>https://site.test/</loc>", "<loc>https://site.test/about.html</loc>", "<loc>https://site.test/blog/</loc>", "<loc>https://site.test/blog/post-1.html</loc>", "my%20page%20&amp;%20more.html", "<lastmod>", sitemapMarker} {
		if !strings.Contains(x, want) {
			t.Errorf("missing %q in\n%s", want, x)
		}
	}
	for _, not := range []string{"private.html", "secret", "wp-admin", ".git", "app.php", "index.php"} {
		if strings.Contains(x, not) {
			t.Errorf("should not list %q", not)
		}
	}
	if out.URLs != 5 || out.Skipped != 2 {
		t.Errorf("urls=%d skipped=%d", out.URLs, out.Skipped)
	}
	// Running again changes nothing but the time stamps and is accepted (our own marker).
	if _, err := do(t, r, "files.sitemap", map[string]any{"base_url": "https://site.test"}); err != nil {
		t.Fatal(err)
	}
}

func TestSitemapKeepsAForeignFileUnlessAsked(t *testing.T) {
	_, r, root := setup(t)
	put(t, root, "public_html/a.html", "<html></html>")
	put(t, root, "public_html/sitemap.xml", "<urlset>mine</urlset>")
	if _, err := do(t, r, "files.sitemap", map[string]any{"base_url": "https://site.test"}); err == nil {
		t.Fatal("a sitemap NimVor did not write was replaced")
	}
	if b, _ := os.ReadFile(filepath.Join(root, "public_html/sitemap.xml")); string(b) != "<urlset>mine</urlset>" {
		t.Fatal("the foreign sitemap changed")
	}
	if _, err := do(t, r, "files.sitemap", map[string]any{"base_url": "https://site.test", "overwrite": true}); err != nil {
		t.Fatal(err)
	}
}

func TestSitemapSplitsAboveFiftyThousandAndCleansUp(t *testing.T) {
	_, r, root := setup(t)
	dir := filepath.Join(root, "public_html/many")
	os.MkdirAll(dir, 0o755)
	for i := 0; i < 50001; i++ {
		os.WriteFile(filepath.Join(dir, fmt.Sprintf("p%d.html", i)), nil, 0o644)
	}
	res, err := do(t, r, "files.sitemap", map[string]any{"base_url": "https://site.test"})
	if err != nil {
		t.Fatal(err)
	}
	out := res.(*SitemapResult)
	if out.URLs != 50002 || len(out.Files) != 3 {
		t.Fatalf("urls=%d files=%v", out.URLs, out.Files)
	}
	idx, _ := os.ReadFile(filepath.Join(root, "public_html/sitemap.xml"))
	if !strings.Contains(string(idx), "<sitemapindex") || !strings.Contains(string(idx), "sitemap-2.xml") {
		t.Fatal("no index")
	}
	os.RemoveAll(dir)
	res, err = do(t, r, "files.sitemap", map[string]any{"base_url": "https://site.test"})
	if err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(filepath.Join(root, "public_html/sitemap-2.xml")); err == nil {
		t.Fatal("stale part kept")
	}
}

func TestSitemapRobotsLineAndExtras(t *testing.T) {
	_, r, root := setup(t)
	put(t, root, "public_html/a.html", "<html></html>")
	put(t, root, "public_html/robots.txt", "User-agent: *\nDisallow: /x/")
	res, err := do(t, r, "files.sitemap", map[string]any{"base_url": "https://site.test", "update_robots": true, "extra": []string{"/shop/item?id=1", "bad path", "/ok"}})
	if err != nil {
		t.Fatal(err)
	}
	if res.(*SitemapResult).Robots != "added" {
		t.Fatalf("robots %q", res.(*SitemapResult).Robots)
	}
	rb, _ := os.ReadFile(filepath.Join(root, "public_html/robots.txt"))
	if !strings.Contains(string(rb), "Disallow: /x/") || !strings.Contains(string(rb), "Sitemap: https://site.test/sitemap.xml") {
		t.Fatalf("robots: %s", rb)
	}
	sm, _ := os.ReadFile(filepath.Join(root, "public_html/sitemap.xml"))
	if !strings.Contains(string(sm), "/ok</loc>") || strings.Contains(string(sm), "bad path") {
		t.Fatalf("extras: %s", sm)
	}
	if _, err := do(t, r, "files.sitemap", map[string]any{"base_url": "ftp://x"}); err == nil {
		t.Fatal("bad base_url accepted")
	}
}
