package sslmgr

import (
	"fmt"
	"regexp"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/webserver"
)

var hostnameNameRe = regexp.MustCompile(`(?m)^\s*server_name\s+([^;]+);`)

// ApacheHostnameVhost is the server's host-name site (the one that answers the certificate challenge for the host name) in
// Apache form, from the name in its Nginx file: the challenge path is served from the shared challenge folder and every
// other address answers 404, exactly like the Nginx site.
func ApacheHostnameVhost(env *host.Env, addr, httpPort, _ string) []webserver.ExtraVhost {
	b, err := env.Root.ReadFile(hostnameSite(env))
	if err != nil {
		return nil
	}
	m := hostnameNameRe.FindSubmatch(b)
	if m == nil {
		return nil
	}
	names := strings.Fields(string(m[1]))
	if len(names) == 0 {
		return nil
	}
	root := strings.TrimRight(env.M.ACMERoot, "/")
	var c strings.Builder
	c.WriteString("# Managed by NimVor (SSL/TLS → Services): Let's Encrypt for the server's host name (translated from its Nginx configuration).\n")
	fmt.Fprintf(&c, "<VirtualHost %s:%s>\n    ServerName %s\n", addr, httpPort, names[0])
	if len(names) > 1 {
		fmt.Fprintf(&c, "    ServerAlias %s\n", strings.Join(names[1:], " "))
	}
	fmt.Fprintf(&c, "    Alias \"/.well-known/acme-challenge/\" \"%s/.well-known/acme-challenge/\"\n    <Directory \"%s/.well-known/acme-challenge/\">\n        Require all granted\n        AllowOverride None\n        Options None\n    </Directory>\n", root, root)
	c.WriteString("    RedirectMatch 404 \"^/(?!\\.well-known/acme-challenge/)\"\n</VirtualHost>\n")
	return []webserver.ExtraVhost{{Name: "hostname", Conf: c.String(), Modules: []string{"mpm_event", "alias"}, Findings: []webserver.Finding{}}}
}
