// Package tomcatmgr reports on Apache Tomcat, the Java application runtime that sits behind a web server as a reverse proxy
// target. Tomcat is independent of the web server: Nginx (or, later, another engine) forwards a website to its connector on the
// loopback address, as it does for any other proxied application.
//
// This release only reports: whether Tomcat is installed, whether it runs, and whether its connector is reachable from outside
// the host (it should listen on 127.0.0.1 only). NimVor does not install or reconfigure Tomcat; its service can be started and
// stopped with services.control.
package tomcatmgr

import (
	"context"
	"encoding/json"
	"net"
	"sort"
	"strconv"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/systemd"
	"github.com/NimVor/nimvor/agent/internal/webserver"
)

// Units are the service names Tomcat has on the supported distributions, newest first.
var Units = []string{"tomcat10.service", "tomcat9.service", "tomcat.service"}

// ConnectorPorts are the HTTP connector ports looked at (Tomcat's default and the common alternative).
var ConnectorPorts = []int{8080, 8081}

// Exposed reports whether any listener is reachable from other hosts (anything but the loopback address).
func Exposed(ls []webserver.Listener) bool {
	for _, l := range ls {
		if ip := net.ParseIP(l.Address); ip == nil || !ip.IsLoopback() {
			return true
		}
	}
	return false
}

// Status describes Tomcat on this host.
func Status(ctx context.Context, env *host.Env) map[string]any {
	out := map[string]any{"installed": false, "running": false, "unit": "", "ports": []int{}, "exposed": false, "exposed_ports": []int{}}
	states, _ := systemd.Client{Runner: env.Runner}.Status(ctx, Units)
	for _, s := range states {
		if s.LoadState != "loaded" {
			continue
		}
		out["installed"], out["unit"], out["running"] = true, s.Unit, s.Running
		out["enabled"] = s.UnitFileState == "enabled"
		out["main_pid"], out["memory_bytes"] = s.MainPID, s.MemoryBytes
		break
	}
	ls, err := webserver.ListenersOn(ctx, env, ConnectorPorts)
	out["listeners_known"] = err == nil
	var ports, bad []int
	seen, seenBad := map[int]bool{}, map[int]bool{}
	for _, l := range ls {
		if l.Process != "java" {
			continue
		}
		if !seen[l.Port] {
			seen[l.Port] = true
			ports = append(ports, l.Port)
		}
		if Exposed([]webserver.Listener{l}) && !seenBad[l.Port] {
			seenBad[l.Port] = true
			bad = append(bad, l.Port)
		}
	}
	sort.Ints(ports)
	sort.Ints(bad)
	if ports == nil {
		ports = []int{}
	}
	if bad == nil {
		bad = []int{}
	}
	out["ports"], out["exposed_ports"], out["exposed"] = ports, bad, len(bad) > 0
	if len(ports) > 0 {
		out["proxy_target"] = "http://127.0.0.1:" + strconv.Itoa(ports[0])
	}
	return out
}

// Register adds tomcat.status.
func Register(r *actions.Registry, env *host.Env) {
	r.Register(actions.Action{Name: "tomcat.status", Description: "Apache Tomcat (the Java runtime behind a reverse proxy): installed, running, its connector ports and whether any is reachable from outside the host.", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		return Status(ctx, env), nil
	}})
}
