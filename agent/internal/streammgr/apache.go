package streammgr

import (
	"fmt"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/host"
)

// ApacheSnippet is the Apache equivalent of renderProxy for the streams that exist now ("" when there are none): one
// exact path per stream, forwarded to its loopback port with the visitor's Host kept. A stream never ends, so the request has
// no timeout beyond an hour and nothing is buffered or compressed on the way. It is included by the Apache staging site (and,
// later, by the active Apache's panel site); it is never written while Nginx serves the panel.
func ApacheSnippet(env *host.Env) string {
	streams := load(env).Streams
	if len(streams) == 0 {
		return ""
	}
	var b strings.Builder
	b.WriteString("# Managed by NimVor (streaming). Do not edit: changes are overwritten.\n")
	for _, s := range streams {
		// The empty group and its $1 are what stop Apache from appending the visitor's path to the target's: the stream server gets
		// exactly its mountpoint (and the query string), as Nginx gives it.
		fmt.Fprintf(&b, "ProxyPassMatch \"^%s()$\" \"http://127.0.0.1:%d%s$1\" timeout=3600 flushpackets=on\n", s.ProxyPath(), s.Port, s.Mount)
	}
	return b.String()
}
