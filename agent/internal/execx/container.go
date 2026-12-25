package execx

import (
	"fmt"
	"strings"
)

// Container runtimes (Docker and Podman) are driven only through command
// lines NimVor builds itself. containerAllowed is the one place that decides
// which: an exact list of read-only shapes here, and the validated builders
// of the later container actions, which pass through the same function.
// Anything else, above all an option that gives a container the host
// (--privileged, --cap-add, --device, --pid=host, --network=host, a mount of
// the runtime's own socket ...), is refused whatever the caller sends.
//
// The command runs as root in a transient unit started by PID 1, like a
// package transaction (unconfined): Podman starts containers itself and Docker's
// client needs its socket, neither of which the agent's own sandbox allows. This
// is a deliberate, narrow exception, only for these two programs with these
// argument shapes.

var containerReadOnly = map[string]bool{
	"--version":                     true,
	"version --format {{json .}}":   true,
	"info --format {{json .}}":      true,
	"compose version --short":       true,
	"ps -a --format {{.State}}":     true,
	"images --format {{.ID}}":       true,
	"volume ls --format {{.Name}}":  true,
	"network ls --format {{.Name}}": true,
}

// containerAllowed reports whether a docker or podman command line is one NimVor runs.
func containerAllowed(id string, args []string) bool {
	line := strings.Join(args, " ")
	if containerReadOnly[line] {
		// "compose" is a Docker subcommand; Podman has no such thing built in.
		return !(id == "podman" && len(args) > 0 && args[0] == "compose")
	}
	return false
}

func containerErr(id string, args []string) error {
	return fmt.Errorf("%w: %s %s", ErrNotAllowed, id, strings.Join(args, " "))
}
