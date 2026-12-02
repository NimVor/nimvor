package webserver

import (
	"context"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/nginx"
)

// VHosts lists the virtual hosts of the active web server, in the shape Nginx discovery uses (so what reads them, such as
// the certificate pages, does not care which engine is active).
func VHosts(ctx context.Context, env *host.Env) []nginx.VHost {
	if env.Engine().ID() == "apache" {
		return ApacheVHosts(env)
	}
	return env.Discovery.Nginx(ctx).VHosts
}

var (
	avhostOpen  = regexp.MustCompile(`(?i)^<VirtualHost\s+([^>]+)>`)
	aDirective  = regexp.MustCompile(`^(\S+)\s+(.*)$`)
	aPortInHost = regexp.MustCompile(`:(\d+)$`)
)

// ApacheVHosts reads the virtual hosts Apache includes (the enabled folder of the layout): names, certificate files, root and
// logs. It reads text only and understands the directives NimVor writes and the common ones; a virtual host it cannot read is
// still listed by its file.
func ApacheVHosts(env *host.Env) []nginx.VHost {
	var out []nginx.VHost
	files, _ := env.Root.Glob(filepath.Join(env.M.ApacheEnabled, "*.conf"))
	sort.Strings(files)
	for _, f := range files {
		b, err := env.Root.ReadFile(f)
		if err != nil {
			continue
		}
		out = append(out, parseApacheVHosts(string(b), f)...)
	}
	return out
}

func parseApacheVHosts(conf, file string) []nginx.VHost {
	var out []nginx.VHost
	var cur *nginx.VHost
	for i, raw := range strings.Split(conf, "\n") {
		line := strings.TrimSpace(raw)
		if line == "" || strings.HasPrefix(line, "#") {
			continue
		}
		if m := avhostOpen.FindStringSubmatch(line); m != nil {
			v := nginx.VHost{File: file, Line: i + 1, Enabled: true}
			for _, a := range strings.Fields(m[1]) {
				v.Listen = append(v.Listen, a)
				if p := aPortInHost.FindStringSubmatch(a); p != nil {
					if n, _ := strconv.Atoi(p[1]); n == 443 || n == 8443 {
						v.SSL = true
					}
				}
			}
			cur = &v
			continue
		}
		if strings.EqualFold(line, "</VirtualHost>") {
			if cur != nil {
				out = append(out, *cur)
			}
			cur = nil
			continue
		}
		if cur == nil {
			continue
		}
		m := aDirective.FindStringSubmatch(line)
		if m == nil {
			continue
		}
		val := strings.Trim(strings.TrimSpace(m[2]), `"`)
		switch strings.ToLower(m[1]) {
		case "servername":
			cur.ServerNames = append([]string{strings.ToLower(strings.Fields(val)[0])}, cur.ServerNames...)
		case "serveralias":
			for _, n := range strings.Fields(val) {
				cur.ServerNames = append(cur.ServerNames, strings.ToLower(n))
			}
		case "sslengine":
			cur.SSL = strings.EqualFold(val, "on")
		case "sslcertificatefile":
			cur.CertFile = val
		case "sslcertificatekeyfile":
			cur.KeyFile = val
		case "documentroot":
			cur.Root = val
		case "errorlog":
			cur.ErrorLog = val
		case "customlog":
			cur.AccessLog = strings.Fields(val)[0]
		case "protocols":
			cur.HTTP2 = strings.Contains(strings.ToLower(val), "h2")
		}
	}
	return out
}
