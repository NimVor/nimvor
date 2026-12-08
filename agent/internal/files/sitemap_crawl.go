package files

import (
	"bytes"
	"context"
	"crypto/tls"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"path"
	"regexp"
	"strconv"
	"strings"
	"time"
)

// Discovery builds the sitemap of a website whose pages are made by a script (WordPress, a framework with a front controller): there is
// no file per page, so the pages are visited, from the server itself, and their links followed. The visits go to this server's own
// address (127.0.0.1) with the website's name, so they never leave the machine; they are one at a time, with a short pause, and a
// "too many requests" or "unavailable" answer is waited out and retried rather than given up on, so a traffic limit slows a discovery
// down but cannot stop it. Only pages of the website itself are followed, never another site, and a page asking not to be listed
// (robots.txt, noindex, a canonical address that is another page) is left out.
const (
	crawlDefaultPages   = 5000
	crawlMaxPages       = 50000
	crawlDefaultMinutes = 10
	crawlMaxMinutes     = 60
	crawlMaxDepth       = 12
	crawlMaxBody        = 2 << 20
	crawlPause          = 100 * time.Millisecond
	crawlRequestTimeout = 20 * time.Second
	crawlUserAgent      = "NimVor-Sitemap/1 (visiting this website from its own server to list its pages)"
)

// loopbackAddr is where the website is reached: this server, on the port of its scheme. Tests point it at their own server.
var loopbackAddr = func(scheme string) string {
	if scheme == "https" {
		return "127.0.0.1:443"
	}
	return "127.0.0.1:80"
}

var (
	hrefRe      = regexp.MustCompile(`(?is)<a\s[^>]*?href\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>"']+))[^>]*>`)
	relNofollow = regexp.MustCompile(`(?i)\brel\s*=\s*["']?[^"'>]*\bnofollow\b`)
	canonicalRe = regexp.MustCompile(`(?is)<link\s[^>]*?rel\s*=\s*["']?canonical["']?[^>]*?>`)
	hrefAttr    = regexp.MustCompile(`(?is)href\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>"']+))`)
	locRe       = regexp.MustCompile(`(?is)<loc>\s*([^<\s][^<]*?)\s*</loc>`)
	assetExt    = map[string]bool{
		".jpg": true, ".jpeg": true, ".png": true, ".gif": true, ".webp": true, ".avif": true, ".svg": true, ".ico": true, ".bmp": true, ".css": true, ".js": true,
		".mjs": true, ".map": true, ".json": true, ".xml": true, ".txt": true, ".pdf": true, ".zip": true, ".gz": true, ".tar": true, ".rar": true, ".7z": true,
		".mp3": true, ".mp4": true, ".webm": true, ".mov": true, ".avi": true, ".woff": true, ".woff2": true, ".ttf": true, ".otf": true, ".eot": true,
		".doc": true, ".docx": true, ".xls": true, ".xlsx": true, ".ppt": true, ".pptx": true, ".exe": true, ".dmg": true, ".iso": true, ".csv": true, ".rss": true, ".atom": true,
	}
	appSitemapPaths = []string{"/sitemap.xml", "/sitemap_index.xml", "/wp-sitemap.xml"}
)

// webClient reaches the website through the server's own address, whatever its name resolves to, and never follows a redirect to
// another host.
func webClient(base, ip string) (*http.Client, string, error) {
	u, err := url.Parse(base)
	if err != nil {
		return nil, "", err
	}
	host := u.Hostname()
	dial := loopbackAddr(u.Scheme)
	if ip != "" && net.ParseIP(ip) != nil {
		// A website bound to one address of its own (not every address of the server) is reached at that address, still on this machine.
		port := "80"
		if u.Scheme == "https" {
			port = "443"
		}
		dial = net.JoinHostPort(ip, port)
	}
	tr := &http.Transport{
		DialContext: func(ctx context.Context, network, _ string) (net.Conn, error) {
			return (&net.Dialer{Timeout: 5 * time.Second}).DialContext(ctx, "tcp", dial)
		},
		// The connection stays on this machine and is made to the website's own name, so its certificate is not what is being checked
		// (it may be expired or self-signed, and the page would still be a page of the website).
		TLSClientConfig:     &tls.Config{ServerName: host, InsecureSkipVerify: true},
		DisableKeepAlives:   false,
		MaxIdleConnsPerHost: 2,
		IdleConnTimeout:     30 * time.Second,
	}
	c := &http.Client{
		Transport: tr,
		Timeout:   crawlRequestTimeout,
		CheckRedirect: func(req *http.Request, via []*http.Request) error {
			if len(via) >= 5 || req.URL.Hostname() != host {
				return http.ErrUseLastResponse
			}
			return nil
		},
	}
	return c, host, nil
}

// probeAppSitemap says whether the website's application answers /sitemap.xml with a sitemap of its own (not one NimVor wrote), and
// the addresses in it. A website that cannot be reached gives false: the check is a safeguard, never a reason to fail.
func probeAppSitemap(ctx context.Context, base, ip string) (bool, []string) {
	c, host, err := webClient(base, ip)
	if err != nil {
		return false, nil
	}
	c.Timeout = 6 * time.Second
	body, status, err := fetchBody(ctx, c, base+"/sitemap.xml")
	if err != nil || status != 200 || bytes.Contains(body, []byte(sitemapMarker)) || !bytes.Contains(bytes.ToLower(body), []byte("<urlset")) && !bytes.Contains(bytes.ToLower(body), []byte("<sitemapindex")) {
		return false, nil
	}
	var locs []string
	seen := map[string]bool{}
	var read func(data []byte, depth int)
	read = func(data []byte, depth int) {
		isIndex := bytes.Contains(bytes.ToLower(data), []byte("<sitemapindex"))
		for _, m := range locRe.FindAllSubmatch(data, -1) {
			l := strings.TrimSpace(string(m[1]))
			u, err := url.Parse(l)
			if err != nil || u.Hostname() != host || seen[l] {
				continue
			}
			seen[l] = true
			if isIndex && depth < 2 && len(seen) < 60 {
				if sub, st, err := fetchBody(ctx, c, l); err == nil && st == 200 {
					read(sub, depth+1)
				}
				continue
			}
			if !isIndex && len(locs) < crawlMaxPages {
				locs = append(locs, l)
			}
		}
	}
	read(body, 0)
	return true, locs
}

func fetchBody(ctx context.Context, c *http.Client, target string) ([]byte, int, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, target, nil)
	if err != nil {
		return nil, 0, err
	}
	req.Header.Set("User-Agent", crawlUserAgent)
	resp, err := c.Do(req)
	if err != nil {
		return nil, 0, err
	}
	defer resp.Body.Close()
	b, _ := io.ReadAll(io.LimitReader(resp.Body, crawlMaxBody))
	return b, resp.StatusCode, nil
}

type discovery struct {
	ctx     context.Context
	base    string
	log     io.Writer
	o       SitemapOptions
	allowed func(addr string) bool
	seeds   []string // addresses from the website's own sitemap
	res     *SitemapResult
}

type crawlItem struct {
	path  string
	depth int
}

func (d *discovery) logf(format string, a ...any) { fmt.Fprintf(d.log, format+"\n", a...) }

func (d *discovery) run() ([]sitemapURL, error) {
	c, host, err := webClient(d.base, d.o.ConnectIP)
	if err != nil {
		return nil, err
	}
	maxPages := d.o.MaxPages
	if maxPages <= 0 {
		maxPages = crawlDefaultPages
	}
	if maxPages > crawlMaxPages {
		maxPages = crawlMaxPages
	}
	minutes := d.o.MaxMinutes
	if minutes <= 0 {
		minutes = crawlDefaultMinutes
	}
	if minutes > crawlMaxMinutes {
		minutes = crawlMaxMinutes
	}
	ctx, cancel := context.WithTimeout(d.ctx, time.Duration(minutes)*time.Minute)
	defer cancel()
	d.logf("Visiting %s from this server (at most %d pages, %d minutes).", d.base, maxPages, minutes)

	// The home page must answer, or there is nothing to follow: say so in words the customer can act on.
	if _, status, err := d.get(ctx, c, "/"); err != nil {
		return nil, fmt.Errorf("The website could not be reached from this server (%v). Check that it is running and that its address points here.", err)
	} else if status >= 500 {
		return nil, fmt.Errorf("The website's home page answers with an error (%d), so its pages cannot be discovered.", status)
	}

	var out []sitemapURL
	seen := map[string]bool{}
	var queue []crawlItem
	enqueue := func(p string, depth int) {
		if p == "" || seen[p] || depth > crawlMaxDepth {
			return
		}
		seen[p] = true
		queue = append(queue, crawlItem{p, depth})
	}
	enqueue("/", 0)
	for _, l := range d.seeds {
		if p := d.localPath(l, host); p != "" {
			enqueue(p, 1)
			d.res.FromApp++
		}
	}
	for _, x := range d.o.ExtraAddress {
		if p := d.localPath(strings.TrimSpace(x), host); p != "" {
			enqueue(p, 1)
		}
	}
	if d.res.FromApp > 0 {
		d.logf("The website's own sitemap named %d address(es); they are visited too.", d.res.FromApp)
	}

	for len(queue) > 0 {
		if ctx.Err() != nil {
			d.res.Stopped = "time"
			break
		}
		if d.res.Visited >= maxPages {
			d.res.Stopped = "pages"
			break
		}
		it := queue[0]
		queue = queue[1:]
		time.Sleep(crawlPause)
		body, status, mod, ctype, robots, err := d.page(ctx, c, it.path)
		d.res.Visited++
		if d.res.Visited%50 == 0 {
			d.logf("Visited %d pages, %d waiting, %d listed.", d.res.Visited, len(queue), len(out))
		}
		if err != nil || status >= 400 || status < 200 {
			d.res.Failed++
			continue
		}
		if !strings.Contains(ctype, "html") {
			continue
		}
		listed := !strings.Contains(robots, "noindex") && !noindexMeta.Match(body)
		if canon := canonicalOf(body); canon != "" {
			if cp := d.localPath(canon, host); cp != "" && cp != it.path {
				enqueue(cp, it.depth+1) // this page is another page's copy: list that one
				listed = false
			}
		}
		if listed && d.allowed(it.path) {
			out = append(out, sitemapURL{loc: it.path, mod: mod})
		} else if !listed || !d.allowed(it.path) {
			d.res.Skipped++
		}
		if strings.Contains(robots, "nofollow") {
			continue
		}
		for _, link := range linksOf(body) {
			if p := d.localPath(link.href, host, it.path); p != "" && !link.nofollow {
				enqueue(p, it.depth+1)
			}
		}
	}
	if d.res.Stopped == "" && len(queue) > 0 {
		d.res.Stopped = "pages"
	}
	d.logf("Done: %d pages visited, %d listed, %d could not be read%s.", d.res.Visited, len(out), d.res.Failed, map[string]string{"": "", "pages": ", stopped at the page limit", "time": ", stopped at the time limit"}[d.res.Stopped])
	return out, nil
}

// get fetches one address, waiting out a "too many requests" or "unavailable" answer (a traffic limit) a few times.
func (d *discovery) get(ctx context.Context, c *http.Client, p string) ([]byte, int, error) {
	b, status, _, _, _, err := d.page(ctx, c, p)
	return b, status, err
}

func (d *discovery) page(ctx context.Context, c *http.Client, p string) (body []byte, status int, mod time.Time, ctype, robots string, err error) {
	wait := time.Second
	failures := 0
	for attempt := 0; attempt < 5; attempt++ {
		req, rerr := http.NewRequestWithContext(ctx, http.MethodGet, d.base+p, nil)
		if rerr != nil {
			return nil, 0, time.Time{}, "", "", rerr
		}
		req.Header.Set("User-Agent", crawlUserAgent)
		req.Header.Set("Accept", "text/html,application/xhtml+xml;q=0.9,*/*;q=0.1")
		resp, derr := c.Do(req)
		if derr != nil {
			err = derr
			if ctx.Err() != nil {
				return nil, 0, time.Time{}, "", "", ctx.Err()
			}
			// A refused connection or a timeout is tried once more; only a traffic limit's answer is worth waiting out for long.
			if failures++; failures >= 2 {
				break
			}
			if !sleepCtx(ctx, wait) {
				return nil, 0, time.Time{}, "", "", ctx.Err()
			}
			wait *= 2
			continue
		}
		ct := strings.ToLower(resp.Header.Get("Content-Type"))
		var data []byte
		if strings.Contains(ct, "html") {
			data, _ = io.ReadAll(io.LimitReader(resp.Body, crawlMaxBody))
		}
		resp.Body.Close()
		if resp.StatusCode == http.StatusTooManyRequests || resp.StatusCode == http.StatusServiceUnavailable {
			pause := wait
			if ra, e := strconv.Atoi(resp.Header.Get("Retry-After")); e == nil && ra > 0 {
				pause = time.Duration(ra) * time.Second
			}
			if pause > 30*time.Second {
				pause = 30 * time.Second
			}
			d.logf("%s answered %d (a traffic limit); waiting %s.", p, resp.StatusCode, pause)
			if !sleepCtx(ctx, pause) {
				return nil, 0, time.Time{}, "", "", ctx.Err()
			}
			wait *= 2
			status = resp.StatusCode
			continue
		}
		if t, e := http.ParseTime(resp.Header.Get("Last-Modified")); e == nil {
			mod = t
		}
		return data, resp.StatusCode, mod, ct, strings.ToLower(resp.Header.Get("X-Robots-Tag")), nil
	}
	if err == nil {
		err = fmt.Errorf("answered %d every time", status)
	}
	return nil, status, time.Time{}, "", "", err
}

func sleepCtx(ctx context.Context, d time.Duration) bool {
	t := time.NewTimer(d)
	defer t.Stop()
	select {
	case <-ctx.Done():
		return false
	case <-t.C:
		return true
	}
}

// localPath turns a link into a path of this website, or "" when it is another site, another scheme, a file that is not a page, an
// address with a query string, or too odd to list. from is the page the link was on (for a relative link).
func (d *discovery) localPath(link, host string, from ...string) string {
	link = strings.TrimSpace(link)
	if link == "" || strings.HasPrefix(link, "#") {
		return ""
	}
	base := &url.URL{Scheme: "https", Host: host, Path: "/"}
	if len(from) > 0 {
		base.Path = from[0]
	}
	u, err := url.Parse(link)
	if err != nil {
		return ""
	}
	u = base.ResolveReference(u)
	if (u.Scheme != "http" && u.Scheme != "https") || u.Hostname() != host || u.RawQuery != "" || u.User != nil {
		return ""
	}
	p := u.EscapedPath()
	if p == "" {
		p = "/"
	}
	if len(p) > 300 || strings.ContainsAny(p, " <>\"'\\\x00") || strings.Contains(p, "//") {
		return ""
	}
	if clean := path.Clean(u.Path); clean != strings.TrimSuffix(u.Path, "/") && u.Path != "/" && clean != u.Path {
		return "" // a path with dot segments left in it
	}
	if assetExt[strings.ToLower(path.Ext(u.Path))] {
		return ""
	}
	return p
}

type pageLink struct {
	href     string
	nofollow bool
}

func linksOf(body []byte) []pageLink {
	var out []pageLink
	for _, m := range hrefRe.FindAllSubmatch(body, -1) {
		h := string(m[1])
		if h == "" {
			h = string(m[2])
		}
		if h == "" {
			h = string(m[3])
		}
		out = append(out, pageLink{href: htmlUnescape(h), nofollow: relNofollow.Match(m[0])})
	}
	return out
}

func canonicalOf(body []byte) string {
	m := canonicalRe.Find(body)
	if m == nil {
		return ""
	}
	h := hrefAttr.FindSubmatch(m)
	if h == nil {
		return ""
	}
	for _, g := range h[1:] {
		if len(g) > 0 {
			return htmlUnescape(string(g))
		}
	}
	return ""
}

func htmlUnescape(s string) string {
	return strings.NewReplacer("&amp;", "&", "&#38;", "&", "&quot;", `"`, "&#34;", `"`, "&#39;", "'", "&#x27;", "'").Replace(s)
}
