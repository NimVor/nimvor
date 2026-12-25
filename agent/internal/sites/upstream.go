package sites

import (
	"context"
	"encoding/json"
	"fmt"
	"net"
	"net/http"
	"regexp"
	"strings"
	"sync"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// An UpstreamPool lets a proxy website spread its requests over several copies of its application (several Node or Python processes on
// different local ports) instead of one. The backends stay on this machine, like a proxy website's single target.
//
// Nginx watches them passively: a backend that fails max_fails times within fail_timeout is left out for fail_timeout seconds and the
// request goes to the next one, so a crashed process costs nobody a page. Active checks (asking each backend for a page on a
// schedule) need Nginx Plus; NimVor's agent can ask on demand and shows the answer on the website's page.
type UpstreamPool struct {
	Servers []UpstreamServer `json:"servers"`
	// Method: round_robin (default), least_conn (the backend with the fewest open requests) or ip_hash (a visitor sticks to one backend).
	Method string `json:"method,omitempty"`
	// MaxFails and FailTimeout: failures within the time (seconds) that take a backend out for as long.
	MaxFails    int `json:"max_fails,omitempty"`
	FailTimeout int `json:"fail_timeout,omitempty"`
	// Keepalive is how many idle connections to the backends are kept open per worker (0: none).
	Keepalive int `json:"keepalive,omitempty"`
	// HealthPath is the page the on-demand check asks for ("" checks that the port accepts a connection).
	HealthPath string `json:"health_path,omitempty"`
}

// UpstreamServer is one backend.
type UpstreamServer struct {
	Addr   string `json:"addr"` // 127.0.0.1:3001
	Weight int    `json:"weight,omitempty"`
	// Backup backends only receive requests while every other one is unavailable.
	Backup bool `json:"backup,omitempty"`
}

const maxUpstreamServers = 16

var (
	upstreamAddrRe = regexp.MustCompile(`^(127\.0\.0\.1|\[::1\]|localhost):[0-9]{2,5}$`)
	healthPathRe   = regexp.MustCompile(`^/[A-Za-z0-9._~/%-]{0,120}$`)
)

func (p *UpstreamPool) normalize() error {
	if len(p.Servers) == 0 || len(p.Servers) > maxUpstreamServers {
		return fail("upstream.servers", "use 1 to 16 backends")
	}
	seen := map[string]bool{}
	active := 0
	for i := range p.Servers {
		s := &p.Servers[i]
		if !upstreamAddrRe.MatchString(s.Addr) {
			return fail("upstream.servers", "every backend must be a local address such as 127.0.0.1:3001")
		}
		if seen[s.Addr] {
			return fail("upstream.servers", "%s is listed twice", s.Addr)
		}
		seen[s.Addr] = true
		if s.Weight == 0 {
			s.Weight = 1
		}
		if s.Weight < 1 || s.Weight > 100 {
			return fail("upstream.servers", "a weight is 1 to 100")
		}
		if !s.Backup {
			active++
		}
	}
	if active == 0 {
		return fail("upstream.servers", "at least one backend must not be a backup")
	}
	switch p.Method {
	case "", "round_robin":
		p.Method = "round_robin"
	case "least_conn", "ip_hash":
	default:
		return fail("upstream.method", "use round_robin, least_conn or ip_hash")
	}
	if p.Method == "ip_hash" {
		for _, s := range p.Servers {
			if s.Backup {
				return fail("upstream.method", "ip_hash cannot be used with backup backends")
			}
		}
	}
	if p.MaxFails == 0 {
		p.MaxFails = 3
	}
	if p.MaxFails < 1 || p.MaxFails > 20 {
		return fail("upstream.max_fails", "use 1 to 20")
	}
	if p.FailTimeout == 0 {
		p.FailTimeout = 30
	}
	if p.FailTimeout < 5 || p.FailTimeout > 600 {
		return fail("upstream.fail_timeout", "use 5 to 600 seconds")
	}
	if p.Keepalive < 0 || p.Keepalive > 128 {
		return fail("upstream.keepalive", "use 0 to 128")
	}
	if p.HealthPath != "" && !healthPathRe.MatchString(p.HealthPath) {
		return fail("upstream.health_path", "a path such as /health")
	}
	return nil
}

func upstreamName(domain string) string { return siteVar(domain, "up") }

// proxyPathOf is the path part of a proxy target ("http://127.0.0.1:3000/app" → "/app"; none → "").
func proxyPathOf(target string) string {
	target = strings.TrimPrefix(target, "https://")
	i := strings.Index(strings.TrimPrefix(target, "http://"), "/")
	if i < 0 {
		return ""
	}
	return strings.TrimPrefix(target, "http://")[i:]
}

// upstreamOn reports whether the website balances over a pool of more than one backend.
func upstreamOn(s Spec) bool {
	return s.Kind == "proxy" && s.Upstream != nil && len(s.Upstream.Servers) > 1
}

// renderUpstreamNginx is the pool's definition, written above the server blocks (the http context).
func renderUpstreamNginx(s Spec) string {
	if !upstreamOn(s) {
		return ""
	}
	p := s.Upstream
	var b strings.Builder
	fmt.Fprintf(&b, "upstream %s {\n", upstreamName(s.Domain))
	if p.Method == "least_conn" || p.Method == "ip_hash" {
		fmt.Fprintf(&b, "    %s;\n", strings.ReplaceAll(p.Method, "round_robin", ""))
	}
	for _, sv := range p.Servers {
		fmt.Fprintf(&b, "    server %s weight=%d max_fails=%d fail_timeout=%ds", sv.Addr, sv.Weight, p.MaxFails, p.FailTimeout)
		if sv.Backup {
			b.WriteString(" backup")
		}
		b.WriteString(";\n")
	}
	if p.Keepalive > 0 {
		fmt.Fprintf(&b, "    keepalive %d;\n", p.Keepalive)
	}
	b.WriteString("}\n")
	if p.Keepalive > 0 {
		// Connections to the backends are only kept for reuse when the request does not say "Connection: close", which the shared map
		// sends for every request without an Upgrade header. This website's own map sends nothing in that case (and "upgrade" for a
		// WebSocket as before).
		fmt.Fprintf(&b, "map $http_upgrade %s {\n    default upgrade;\n    ''      \"\";\n}\n", upstreamConnVar(s.Domain))
	}
	return b.String()
}

// upstreamConnVar is the name of a pooled website's own Connection header variable.
func upstreamConnVar(domain string) string { return "$" + siteVar(domain, "conn") }

// nginxProxyTarget is what proxy_pass names: the website's single target, or its pool.
func nginxProxyTarget(s Spec) string {
	target := s.ProxyPass
	if upstreamOn(s) {
		target = "http://" + upstreamName(s.Domain) + proxyPathOf(s.ProxyPass)
	}
	// A target with a path ("/shop") must end in a slash: with "location /" Nginx replaces the matched "/" by the target's path, so
	// "/shop" would turn "/a" into "/shopa".
	if p := proxyPathOf(target); p != "" && !strings.HasSuffix(p, "/") {
		target += "/"
	}
	return target
}

// nginxProxyCookiePath maps a cookie the application scopes to its own path ("/shop", a Tomcat context) back to the website's root, so a
// website served from "/" keeps its session cookie.
func nginxProxyCookiePath(s Spec) string {
	p := strings.TrimRight(proxyPathOf(s.ProxyPass), "/")
	if p == "" {
		return ""
	}
	return fmt.Sprintf("        proxy_cookie_path %s/ /;\n        proxy_cookie_path %s /;\n", p, p)
}

// nginxProxyRetry makes a request that failed on one backend go to the next, for the errors a dead or overloaded process gives.
func nginxProxyRetry(s Spec) string {
	if !upstreamOn(s) {
		return ""
	}
	return fmt.Sprintf("        proxy_next_upstream error timeout http_502 http_503 http_504;\n        proxy_next_upstream_tries %d;\n        proxy_next_upstream_timeout %ds;\n", len(s.Upstream.Servers), s.Upstream.FailTimeout)
}

// apacheUpstream writes the pool as a mod_proxy_balancer cluster and returns the name the virtual hosts proxy to ("" when there is none).
// Apache has no ip_hash, so a sticky pool balances by request count and says so.
func apacheUpstream(b *strings.Builder, s Spec, mods map[string]bool, find func(feature, level, msg string)) string {
	if !upstreamOn(s) {
		return ""
	}
	p := s.Upstream
	name := upstreamName(s.Domain)
	mods["proxy"], mods["proxy_http"], mods["proxy_balancer"], mods["slotmem_shm"] = true, true, true, true
	method := "byrequests"
	if p.Method == "least_conn" {
		method = "bybusyness"
		mods["lbmethod_bybusyness"] = true
	} else {
		mods["lbmethod_byrequests"] = true
	}
	if p.Method == "ip_hash" {
		find("Upstream pool", "changed", "Nginx's ip_hash keeps a visitor on one backend; Apache's balancer has no equivalent here and spreads requests by count, so a visitor can move between backends.")
	}
	fmt.Fprintf(b, "<Proxy \"balancer://%s\">\n", name)
	for _, sv := range p.Servers {
		fmt.Fprintf(b, "    BalancerMember \"http://%s\" loadfactor=%d retry=%d", sv.Addr, sv.Weight, p.FailTimeout)
		if sv.Backup {
			b.WriteString(" status=+H")
		}
		b.WriteString("\n")
	}
	fmt.Fprintf(b, "    ProxySet lbmethod=%s\n</Proxy>\n\n", method)
	find("Upstream pool", "review", fmt.Sprintf("The pool is translated to a balancer of %d backends. Apache takes a backend that cannot be reached out for %d seconds and sends the request to another one; unlike Nginx it does not move a request that the backend answered with 502, 503 or 504, and the number of failures that take a backend out (max_fails) has no setting and is one. WebSocket connections go to the first backend.", len(p.Servers), p.FailTimeout))
	return name
}

// upstreamHealth is one backend's answer to an on-demand check.
type upstreamHealth struct {
	Addr      string `json:"addr"`
	Up        bool   `json:"up"`
	Status    int    `json:"status,omitempty"`
	LatencyMS int64  `json:"latency_ms"`
	Error     string `json:"error,omitempty"`
}

// checkUpstreams asks every backend at once: a connection to its port and, when a path is given, a page of it. A status below 500 is
// "up" (a 401 or 404 still means the process answers). Only local addresses are accepted, so this cannot be used to probe anything else.
func checkUpstreams(ctx context.Context, addrs []string, path string) []upstreamHealth {
	out := make([]upstreamHealth, len(addrs))
	var wg sync.WaitGroup
	for i, a := range addrs {
		wg.Add(1)
		go func(i int, a string) {
			defer wg.Done()
			r := upstreamHealth{Addr: a}
			start := time.Now()
			dctx, cancel := context.WithTimeout(ctx, 4*time.Second)
			defer cancel()
			conn, err := (&net.Dialer{}).DialContext(dctx, "tcp", strings.TrimPrefix(strings.TrimSuffix(a, "]"), "["))
			if err != nil {
				r.Error = "nothing is listening on " + a
				r.LatencyMS = time.Since(start).Milliseconds()
				out[i] = r
				return
			}
			conn.Close()
			r.Up = true
			if path != "" {
				req, _ := http.NewRequestWithContext(dctx, http.MethodGet, "http://"+a+path, nil)
				req.Header.Set("User-Agent", "NimVor-health-check")
				c := &http.Client{Timeout: 4 * time.Second, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
				resp, err := c.Do(req)
				if err != nil {
					r.Up, r.Error = false, "the port is open but "+path+" did not answer"
				} else {
					resp.Body.Close()
					r.Status = resp.StatusCode
					if resp.StatusCode >= 500 {
						r.Up, r.Error = false, fmt.Sprintf("%s answered %d", path, resp.StatusCode)
					}
				}
			}
			r.LatencyMS = time.Since(start).Milliseconds()
			out[i] = r
		}(i, a)
	}
	wg.Wait()
	return out
}

func (m *Manager) registerUpstreamHealth(r *actions.Registry) {
	r.Register(actions.Action{Name: "sites.upstream_health", Timeout: 20 * time.Second, Description: "Ask the local backends of a proxy website's pool whether they answer: a connection to each port and, with a path, a page of it (an answer below 500 is up). Local addresses only; read-only.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			Servers []string `json:"servers"`
			Path    string   `json:"path"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		if len(in.Servers) == 0 || len(in.Servers) > maxUpstreamServers {
			return nil, actions.InvalidParams(fmt.Sprintf("servers: 1 to %d local addresses", maxUpstreamServers))
		}
		for _, a := range in.Servers {
			if !upstreamAddrRe.MatchString(a) {
				return nil, actions.InvalidParams("servers: only local addresses such as 127.0.0.1:3001")
			}
		}
		if in.Path != "" && !healthPathRe.MatchString(in.Path) {
			return nil, actions.InvalidParams("path: a path such as /health")
		}
		return map[string]any{"servers": checkUpstreams(ctx, in.Servers, in.Path)}, nil
	}})
}
