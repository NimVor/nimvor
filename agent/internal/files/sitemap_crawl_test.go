package files

import (
	"context"
	"errors"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

type (
	testhostHost    = testhost.Host
	actionsRegistry = actions.Registry
)

// scriptSite is a website with no files for its pages: a front controller answers every address.
func scriptSite(t *testing.T, appSitemap bool) (*httptest.Server, *atomic.Int32) {
	t.Helper()
	var limited atomic.Int32
	mux := http.NewServeMux()
	page := func(body string, head string) http.HandlerFunc {
		return func(w http.ResponseWriter, r *http.Request) {
			if r.Host != "site.test" {
				http.Error(w, "wrong host "+r.Host, 400)
				return
			}
			w.Header().Set("Content-Type", "text/html; charset=utf-8")
			w.Header().Set("Last-Modified", "Mon, 02 Jan 2026 15:04:05 GMT")
			w.Write([]byte("<html><head>" + head + "</head><body>" + body + "</body></html>"))
		}
	}
	mux.HandleFunc("/", func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/" {
			http.NotFound(w, r)
			return
		}
		page(`<a href="/about">About</a> <a href="/blog/">Blog</a> <a href='/blog/post-1'>Post</a> <a href="https://other.example/x">out</a>
			<a href="mailto:a@b.c">mail</a> <a href="#top">top</a> <a href="/search?q=1">search</a> <a href="/logo.png">logo</a>
			<a href="/private">private</a> <a href="/admin/">admin</a> <a href="/copy">copy</a> <a href="/limited">limited</a> <a href="/nofollow" rel="nofollow">nf</a>
			<a href="/broken">broken</a> <a href="../about">rel</a> <a href="/a%20b">enc</a>`, "")(w, r)
	})
	mux.HandleFunc("/about", page(`<a href="/">home</a>`, `<link rel="canonical" href="https://site.test/about">`))
	mux.HandleFunc("/blog/", page(`<a href="/blog/post-1">1</a> <a href="/blog/post-2">2</a>`, ""))
	mux.HandleFunc("/blog/post-1", page("one", ""))
	mux.HandleFunc("/blog/post-2", page("two", ""))
	mux.HandleFunc("/private", page("secret", `<meta name="robots" content="noindex, follow">`))
	mux.HandleFunc("/admin/", page("admin", ""))
	mux.HandleFunc("/copy", page("copy", `<link rel="canonical" href="/about">`))
	mux.HandleFunc("/nofollow", page("nf", ""))
	mux.HandleFunc("/a%20b", page("space", ""))
	mux.HandleFunc("/limited", func(w http.ResponseWriter, r *http.Request) {
		if limited.Add(1) == 1 {
			w.Header().Set("Retry-After", "1")
			http.Error(w, "slow down", http.StatusTooManyRequests)
			return
		}
		page("finally", "")(w, r)
	})
	mux.HandleFunc("/broken", func(w http.ResponseWriter, r *http.Request) { http.Error(w, "boom", 500) })
	mux.HandleFunc("/robots.txt", func(w http.ResponseWriter, r *http.Request) { w.Write([]byte("User-agent: *\nDisallow: /admin/\n")) })
	if appSitemap {
		mux.HandleFunc("/sitemap.xml", func(w http.ResponseWriter, r *http.Request) {
			w.Header().Set("Content-Type", "application/xml")
			w.Write([]byte(`<?xml version="1.0"?><urlset><url><loc>https://site.test/hidden-from-links</loc></url><url><loc>https://elsewhere.test/x</loc></url></urlset>`))
		})
		mux.HandleFunc("/hidden-from-links", page("only the application's sitemap names me", ""))
	}
	srv := httptest.NewServer(mux)
	old := loopbackAddr
	loopbackAddr = func(string) string { return srv.Listener.Addr().String() }
	t.Cleanup(func() { srv.Close(); loopbackAddr = old })
	return srv, &limited
}

// discover runs a discovery through the action and waits for its job.
func discover(t *testing.T, h *testhostHost, r *actionsRegistry, extra map[string]any) (*SitemapResult, error) {
	t.Helper()
	params := map[string]any{"base_url": "http://site.test", "mode": "discover"}
	for k, v := range extra {
		params[k] = v
	}
	res, err := do(t, r, "files.sitemap", params)
	if err != nil {
		return nil, err
	}
	id := res.(map[string]any)["job_id"].(string)
	ctx, cancel := context.WithTimeout(context.Background(), 60*time.Second)
	defer cancel()
	j, err := h.Env.Jobs.Wait(ctx, id)
	if err != nil {
		t.Fatal(err)
	}
	if j.Status != "succeeded" {
		return nil, errors.New(j.Error)
	}
	return j.Result.(*SitemapResult), nil
}

func TestDiscoveryFollowsLinksOfAScriptSiteAndRespectsWhatItAsksFor(t *testing.T) {
	h, r, root := setup(t)
	put(t, root, "public_html/robots.txt", "User-agent: *\nDisallow: /admin/\n")
	_, limited := scriptSite(t, false)
	out, err := discover(t, h, r, nil)
	if err != nil {
		t.Fatal(err)
	}
	b, _ := os.ReadFile(filepath.Join(root, "public_html/sitemap.xml"))
	x := string(b)
	for _, want := range []string{"<loc>http://site.test/</loc>", "/about</loc>", "/blog/</loc>", "/blog/post-1</loc>", "/blog/post-2</loc>", "/limited</loc>", "/a%20b</loc>", "<lastmod>2026-01-02</lastmod>", sitemapMarker} {
		if !strings.Contains(x, want) {
			t.Errorf("missing %q in\n%s", want, x)
		}
	}
	for _, not := range []string{"/private", "/admin", "/copy", "/nofollow", "other.example", "mailto", "search", "logo.png", "/broken", "#top"} {
		if strings.Contains(x, not) {
			t.Errorf("should not list %q:\n%s", not, x)
		}
	}
	if limited.Load() < 2 {
		t.Error("a traffic limit's answer (429) must be waited out and the page asked for again")
	}
	if out.Failed != 1 {
		t.Errorf("only /broken could not be read, got %d", out.Failed)
	}
	if out.URLs != 7 || out.Stopped != "" {
		t.Errorf("urls=%d stopped=%q", out.URLs, out.Stopped)
	}
}

func TestDiscoveryStopsAtThePageLimitAndSaysSo(t *testing.T) {
	h, r, _ := setup(t)
	scriptSite(t, false)
	out, err := discover(t, h, r, map[string]any{"max_pages": 3})
	if err != nil {
		t.Fatal(err)
	}
	if out.Visited != 3 || out.Stopped != "pages" {
		t.Errorf("visited=%d stopped=%q", out.Visited, out.Stopped)
	}
}

func TestAnApplicationsOwnSitemapIsNeverHiddenByAFile(t *testing.T) {
	h, r, root := setup(t)
	scriptSite(t, true)
	if _, err := discover(t, h, r, nil); err == nil || !strings.Contains(err.Error(), "already serves its own sitemap") {
		t.Fatalf("expected the application's sitemap to be refused, got %v", err)
	}
	// The same safeguard protects the file mode.
	if _, err := do(t, r, "files.sitemap", map[string]any{"base_url": "http://site.test"}); err == nil {
		t.Fatal("the files mode hid the application's sitemap")
	}
	if _, err := os.Stat(filepath.Join(root, "public_html/sitemap.xml")); err == nil {
		t.Fatal("a sitemap file was written anyway")
	}
	// Replacing it is a choice, and the addresses it named are visited too.
	out, err := discover(t, h, r, map[string]any{"overwrite": true})
	if err != nil {
		t.Fatal(err)
	}
	b, _ := os.ReadFile(filepath.Join(root, "public_html/sitemap.xml"))
	if !strings.Contains(string(b), "/hidden-from-links</loc>") || strings.Contains(string(b), "elsewhere.test") || out.FromApp != 1 {
		t.Errorf("from app=%d:\n%s", out.FromApp, b)
	}
}

func TestDiscoveryOfAWebsiteThatIsDownSaysSo(t *testing.T) {
	h, r, _ := setup(t)
	old := loopbackAddr
	loopbackAddr = func(string) string { return "127.0.0.1:1" } // nothing listens here
	defer func() { loopbackAddr = old }()
	if _, err := discover(t, h, r, nil); err == nil || !strings.Contains(err.Error(), "could not be reached") {
		t.Fatalf("got %v", err)
	}
}
