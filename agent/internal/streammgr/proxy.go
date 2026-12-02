package streammgr

import (
	"context"
	"fmt"
	"path/filepath"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// Listeners reach a stream through the panel's HTTPS address: https://panel/radio/<token>. Without that, a player
// on an HTTPS page could not play the stream at all (a browser blocks audio from http://host:8100 on such a page).
// Nginx forwards the path to the stream's loopback port. The location blocks live in one snippet that the panel's
// Nginx site includes, exactly as the database tools' do; it only exists when the panel is served by Nginx.

const (
	proxyDir     = "/etc/nginx/nimvor-streams.d"
	proxyInclude = "include " + proxyDir + "/*.conf;"
	panelSite    = "nimvor-panel.conf"
)

func siteFile(env *host.Env) string { return filepath.Join(env.M.NginxAvailable, panelSite) }

func snippetFile() string { return proxyDir + "/streams.conf" }

// ProxyPath is the public path of a stream.
func (s Stream) ProxyPath() string { return "/radio/" + s.Token }

// renderProxy is the snippet for the streams: one exact-match location per stream, no buffering (a stream never
// ends), long timeouts and no compression.
func renderProxy(streams []Stream) string {
	var b strings.Builder
	b.WriteString("# Managed by NimVor (streaming). Do not edit: changes are overwritten.\n")
	for _, s := range streams {
		fmt.Fprintf(&b, "location = %s {\n    proxy_pass http://127.0.0.1:%d%s;\n    proxy_http_version 1.1;\n    proxy_set_header Connection \"\";\n    proxy_set_header Host $host;\n    proxy_buffering off;\n    proxy_cache off;\n    gzip off;\n    proxy_read_timeout 12h;\n    proxy_send_timeout 12h;\n    add_header Cache-Control \"no-store\" always;\n}\n", s.ProxyPath(), s.Port, s.Mount)
	}
	return b.String()
}

// withInclude adds the include line after the panel site's client_max_body_size line, and reports whether it changed.
func withInclude(site string) (string, bool, error) {
	if strings.Contains(site, proxyInclude) {
		return site, false, nil
	}
	lines := strings.Split(site, "\n")
	for i, l := range lines {
		if strings.HasPrefix(strings.TrimSpace(l), "client_max_body_size") {
			out := append([]string{}, lines[:i+1]...)
			out = append(out, "    "+proxyInclude)
			out = append(out, lines[i+1:]...)
			return strings.Join(out, "\n"), true, nil
		}
	}
	return "", false, fmt.Errorf("the panel's Nginx site has no client_max_body_size line to add the include after")
}

// syncProxy writes the snippet for the streams in st (and the include line when it is missing), checks Nginx's
// configuration and reloads it; on failure the previous files come back. It returns false, nil when the panel is
// not served by Nginx (nothing to do).
func syncProxy(ctx context.Context, env *host.Env, st state) (bool, error) {
	site, err := env.Root.ReadFile(siteFile(env))
	if err != nil {
		return false, nil
	}
	newSite, changed, err := withInclude(string(site))
	if err != nil {
		return false, err
	}
	set := env.Changes("stream-proxy")
	set.Mkdir(proxyDir, 0o755, agentfs.RootOwner)
	set.Write(snippetFile(), []byte(renderProxy(st.Streams)), 0o644, agentfs.RootOwner)
	if changed {
		set.Write(siteFile(env), []byte(newSite), 0o644, agentfs.RootOwner)
	}
	a, err := set.Commit(func() error { return env.NginxTest(ctx) })
	if err != nil {
		return false, fmt.Errorf("Nginx rejected the stream addresses: %w", err)
	}
	if err := env.ReloadNginx(ctx); err != nil {
		_ = a.Rollback()
		_ = env.ReloadNginx(ctx)
		return false, fmt.Errorf("Nginx did not reload: %w", err)
	}
	return true, nil
}
