// Package http3conf turns HTTP/3 (QUIC) on or off for the websites Nginx serves. HTTP/3 runs over UDP port 443 next to the TCP port 443
// HTTP/1.1 and HTTP/2 use; a browser learns about it from an Alt-Svc header on an ordinary HTTPS response and switches by itself, so a
// website that cannot be reached over UDP keeps working over TCP.
//
// It is one switch for the server, written as one snippet that every HTTPS website includes (the way the TLS profile is): the QUIC
// listeners, `http3 on` and the Alt-Svc header. A separate default server owns the one `reuseport` socket nginx wants per address, so
// that connections are spread over the workers correctly. Turning it off empties the snippet and removes the default server.
package http3conf

import (
	"context"
	"encoding/json"
	"path/filepath"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/capability"
	"github.com/NimVor/nimvor/agent/internal/changeset"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// Path is the snippet every HTTPS website includes (next to the site folders, like the TLS profile).
func Path(e *host.Env) string {
	return filepath.Join(filepath.Dir(e.M.NginxAvailable), "nimvor-http3.conf")
}

// Include is the line a website's server block carries.
func Include(e *host.Env) string { return "    include " + Path(e) + ";\n" }

func defaultServerFile(e *host.Env) string {
	return filepath.Join(e.M.NginxAvailable, "nimvor-http3-default.conf")
}

func defaultServerLink(e *host.Env) string {
	return filepath.Join(e.M.NginxEnabled, "nimvor-http3-default.conf")
}

func statePath(e *host.Env) string { return filepath.Join(e.Cfg.StateDir, "http3.json") }

// Enabled says whether HTTP/3 was turned on.
func Enabled(e *host.Env) bool {
	b, err := e.Root.ReadFile(statePath(e))
	if err != nil {
		return false
	}
	var s struct {
		Enabled bool `json:"enabled"`
	}
	return json.Unmarshal(b, &s) == nil && s.Enabled
}

// Render is the snippet's content.
func Render(enabled, ipv6 bool) string {
	var b strings.Builder
	b.WriteString("# Managed by NimVor (Server → Web server → HTTP/3). Included by every NimVor HTTPS website; changes here are overwritten.\n")
	if !enabled {
		b.WriteString("# HTTP/3 is off.\n")
		return b.String()
	}
	b.WriteString("listen 443 quic;\n")
	if ipv6 {
		b.WriteString("listen [::]:443 quic;\n")
	}
	// quic_retry makes a client prove its address before the server answers, so the server cannot be used to amplify traffic.
	b.WriteString("http3 on;\nquic_retry on;\nadd_header Alt-Svc 'h3=\":443\"; ma=86400' always;\n")
	return b.String()
}

// defaultServer owns the reuseport QUIC socket and refuses a handshake for a name no website has.
func defaultServer(ipv6 bool) string {
	var b strings.Builder
	b.WriteString("# Managed by NimVor (HTTP/3): the one QUIC socket per address (reuseport), refusing names no website serves.\nserver {\n")
	b.WriteString("    listen 443 quic reuseport default_server;\n")
	if ipv6 {
		b.WriteString("    listen [::]:443 quic reuseport default_server;\n")
	}
	b.WriteString("    server_name _;\n    ssl_reject_handshake on;\n}\n")
	return b.String()
}

// Ensure adds the (empty) snippet to set when it does not exist yet, so a website that includes it never fails nginx -t.
func Ensure(e *host.Env, set *changeset.Set) {
	if !e.Root.Exists(Path(e)) {
		set.Write(Path(e), []byte(Render(Enabled(e), e.IPv6())), 0o644, agentfs.RootOwner)
	}
}

// Support says whether this Nginx can serve HTTP/3 and, when it cannot, why in words the administrator can act on.
func Support(ctx context.Context, e *host.Env) (ok bool, reason, version string) {
	if e.Web != nil && e.Web.ID() != "nginx" {
		return false, "Apache is the web server. Apache has no HTTP/3 support in NimVor; switch back to Nginx to use it.", ""
	}
	if !e.Runner.Available("nginx") {
		return false, "Nginx is not installed.", ""
	}
	out, _ := e.Runner.Run(ctx, "nginx", "-V")
	n := capability.ParseV(string(out))
	version = n.Version
	if !e.NginxAtLeast(ctx, 1, 25, 1) {
		return false, "This Nginx (" + orUnknown(version) + ") is older than 1.25.1, the first release with HTTP/3 in its stable form. Install Nginx 1.25.1 or newer (nginx.org's packages, or a distribution that ships it).", version
	}
	if !strings.Contains(n.Configure, "--with-http_v3_module") {
		return false, "This Nginx (" + orUnknown(version) + ") was built without the HTTP/3 module (--with-http_v3_module). Install a build that has it, such as the packages from nginx.org.", version
	}
	return true, "", version
}

func orUnknown(v string) string {
	if v == "" {
		return "version unknown"
	}
	return v
}

// vhostFiles are NimVor's own website files that carry the TLS profile include (every HTTPS website written since it exists).
func vhostFiles(e *host.Env, tlsInclude string) []string {
	files, _ := e.Root.Glob(filepath.Join(e.M.NginxAvailable, "nimvor-*.conf"))
	var out []string
	for _, f := range files {
		b, err := e.Root.ReadFile(f)
		if err == nil && strings.Contains(string(b), strings.TrimSpace(tlsInclude)) {
			out = append(out, f)
		}
	}
	return out
}

// addInclude puts the HTTP/3 include after the TLS include in an existing website's file; it reports whether the file changed.
func addInclude(conf, tlsInclude, inc string) (string, bool) {
	if strings.Contains(conf, strings.TrimSpace(inc)) {
		return conf, false
	}
	tls := strings.TrimRight(tlsInclude, "\n") + "\n"
	if !strings.Contains(conf, tls) {
		return conf, false
	}
	return strings.Replace(conf, tls, tls+inc, 1), true
}
