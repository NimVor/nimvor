// Package tomcatmgr reports on Apache Tomcat, the Java application runtime that sits behind a web server as a reverse proxy
// target. Tomcat is independent of the web server: Nginx (or, later, another engine) forwards a website to its connector on the
// loopback address, as it does for any other proxied application.
//
// NimVor installs Tomcat from the distribution's packages (tomcat.install), keeps its connectors on 127.0.0.1 only
// (tomcat.restrict_to_loopback: server.xml is changed in one validated step and Tomcat is restarted, the previous file is put
// back if it does not come up) and reports whether it is installed, running and reachable from outside the host. Its service
// is started and stopped with services.control.
package tomcatmgr

import (
	"context"
	"encoding/json"
	"encoding/xml"
	"fmt"
	"io"
	"io/fs"
	"net"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/pkgs"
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
	// The agent cannot read which process owns a socket, so the connectors are the ones server.xml declares (or Tomcat's usual
	// ports when it cannot be read) and the address is the one the socket is really bound to, while Tomcat runs.
	declared, ajp := connectorsOf(env, fmt.Sprint(out["unit"]))
	ls, err := webserver.ListenersRaw(ctx, env, declared)
	out["listeners_known"] = err == nil
	running, _ := out["running"].(bool)
	var ports, bad []int
	seen, seenBad := map[int]bool{}, map[int]bool{}
	for _, l := range ls {
		if l.Process != "java" && !running {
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
	// A website is pointed at an HTTP connector, never at the AJP one.
	for _, p := range ports {
		if !ajp[p] {
			out["proxy_target"] = "http://127.0.0.1:" + strconv.Itoa(p)
			break
		}
	}
	return out
}

// ConfigDirs are the places Tomcat keeps server.xml on the supported distributions (by service name).
var configDirs = map[string]string{"tomcat10.service": "/etc/tomcat10", "tomcat9.service": "/etc/tomcat9", "tomcat.service": "/etc/tomcat"}

var (
	commentRe   = regexp.MustCompile(`(?s)<!--.*?-->`)
	connectorRe = regexp.MustCompile(`(?s)<Connector\b[^<>]*>`)
	addressRe   = regexp.MustCompile(`\saddress\s*=\s*"([^"]*)"`)
)

// Loopback returns server.xml with every connector bound to 127.0.0.1: a connector without an address gets one and one with
// another address is changed (a loopback address such as ::1 is kept). Commented-out connectors are left as they are. changed
// is false when nothing needed changing.
func Loopback(conf string) (out string, changed bool, err error) {
	if err := xml.NewDecoder(strings.NewReader(conf)).Decode(new(struct{ XMLName xml.Name })); err != nil {
		return "", false, fmt.Errorf("server.xml is not well-formed XML: %w", err)
	}
	var b strings.Builder
	last := 0
	process := func(seg string) string {
		return connectorRe.ReplaceAllStringFunc(seg, func(tag string) string {
			if m := addressRe.FindStringSubmatch(tag); m != nil {
				if ip := net.ParseIP(m[1]); ip != nil && ip.IsLoopback() || m[1] == "localhost" {
					return tag
				}
				changed = true
				return addressRe.ReplaceAllString(tag, ` address="127.0.0.1"`)
			}
			changed = true
			end := ">"
			body := strings.TrimSuffix(tag, ">")
			if strings.HasSuffix(body, "/") {
				end, body = "/>", strings.TrimSuffix(body, "/")
			}
			return strings.TrimRight(body, " \t\r\n") + ` address="127.0.0.1"` + end
		})
	}
	for _, loc := range commentRe.FindAllStringIndex(conf, -1) {
		b.WriteString(process(conf[last:loc[0]]))
		b.WriteString(conf[loc[0]:loc[1]])
		last = loc[1]
	}
	b.WriteString(process(conf[last:]))
	out = b.String()
	if err := xml.NewDecoder(strings.NewReader(out)).Decode(new(struct{ XMLName xml.Name })); err != nil {
		return "", false, fmt.Errorf("the changed server.xml is not well-formed: %w", err)
	}
	return out, changed, nil
}

var connectorPortRe = regexp.MustCompile(`port\s*=\s*"(\d+)"`)

// connectorsOf are the ports of the Connectors in the unit's server.xml (commented-out ones left out) and which of them speak AJP;
// Tomcat's usual ports when the file cannot be read.
func connectorsOf(env *host.Env, unit string) (ports []int, ajp map[int]bool) {
	ajp = map[int]bool{}
	dir, ok := configDirs[unit]
	if !ok {
		return ConnectorPorts, ajp
	}
	b, err := env.Root.ReadFile(filepath.Join(dir, "server.xml"))
	if err != nil {
		return ConnectorPorts, ajp
	}
	conf := commentRe.ReplaceAllString(string(b), "")
	seen := map[int]bool{}
	for _, tag := range connectorRe.FindAllString(conf, -1) {
		m := connectorPortRe.FindStringSubmatch(tag)
		if m == nil {
			continue
		}
		n, err := strconv.Atoi(m[1])
		if err != nil || n <= 0 || n >= 65536 || seen[n] {
			continue
		}
		seen[n] = true
		ports = append(ports, n)
		ajp[n] = strings.Contains(strings.ToUpper(tag), "AJP")
	}
	if len(ports) == 0 {
		return ConnectorPorts, ajp
	}
	return ports, ajp
}

func installedUnit(ctx context.Context, env *host.Env) string {
	states, _ := systemd.Client{Runner: env.Runner}.Status(ctx, Units)
	for _, s := range states {
		if s.LoadState == "loaded" {
			return s.Unit
		}
	}
	return ""
}

// packageName is the Tomcat package of this system: the newest of Tomcat 10 and 9 the package manager offers.
func packageName(ctx context.Context, env *host.Env) string {
	if env.Platform.PackageManager() == "dnf" {
		return "tomcat"
	}
	for _, p := range []string{"tomcat10", "tomcat9"} {
		out, err := env.Runner.Run(ctx, "apt-cache", "policy", p)
		if err == nil && strings.Contains(string(out), "Candidate:") && !strings.Contains(string(out), "Candidate: (none)") {
			return p
		}
	}
	return ""
}

// restrict writes server.xml with the connectors on the loopback address and restarts Tomcat; if Tomcat does not come back up
// the old file is put back and Tomcat is restarted again.
func restrict(ctx context.Context, env *host.Env, unit string) (bool, error) {
	dir, ok := configDirs[unit]
	if !ok {
		return false, actions.Failed("Tomcat's configuration folder is not known for "+unit+".", "")
	}
	path := filepath.Join(dir, "server.xml")
	cur, err := env.Root.ReadFile(path)
	if err != nil {
		return false, actions.Failed("Tomcat's server.xml could not be read.", err.Error())
	}
	next, changed, err := Loopback(string(cur))
	if err != nil {
		return false, actions.Failed("Tomcat's configuration was not changed.", err.Error())
	}
	if !changed {
		return false, nil
	}
	set := env.Changes("tomcat-loopback")
	mode := fs.FileMode(0o640)
	if st, err := env.Root.Stat(path); err == nil {
		mode = st.Mode().Perm()
	}
	set.Write(path, []byte(next), mode, agentfs.Keep)
	applied, err := set.Commit(nil)
	if err != nil {
		return false, host.FailWithValidation("Tomcat's configuration could not be written", err)
	}
	if env.UnitActive(ctx, unit) {
		if err := env.Systemctl(ctx, "restart", unit); err != nil || !env.UnitActive(ctx, unit) {
			applied.Rollback()
			_ = env.Systemctl(ctx, "restart", unit)
			return false, actions.Failed("Tomcat did not start with its connectors on 127.0.0.1, so the previous configuration was put back.", fmt.Sprint(err))
		}
	}
	return true, nil
}

// Register adds the Tomcat actions.
func Register(r *actions.Registry, env *host.Env) {
	for _, u := range configDirs {
		env.Writer.Policy.Patterns = append(env.Writer.Policy.Patterns, filepath.Join(u, "server.xml"))
	}
	registerDeploy(r, env)
	r.Register(actions.Action{Name: "tomcat.status", Description: "Apache Tomcat (the Java runtime behind a reverse proxy): installed, running, its connector ports and whether any is reachable from outside the host.", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		return Status(ctx, env), nil
	}})

	r.Register(actions.Action{Name: "tomcat.install", Mutating: true, Description: "Install Apache Tomcat from the distribution's packages as a job, keep its connectors on 127.0.0.1 only and start it. Websites reach it as a reverse-proxy target.", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		if installedUnit(ctx, env) != "" {
			return map[string]any{"installed": true, "already": true}, nil
		}
		if !pkgs.Available(env) {
			return nil, actions.Failed("The package manager is not available on this system.", "")
		}
		name := packageName(ctx, env)
		if name == "" {
			return nil, actions.Failed("This system's package sources offer no Tomcat package.", "")
		}
		j := env.Jobs.Start("tomcat.install", "server:packages", func(ctx context.Context, log io.Writer) (any, error) {
			if err := pkgs.InstallNative(ctx, env, log, []string{name}); err != nil {
				return nil, err
			}
			unit := installedUnit(ctx, env)
			if unit == "" {
				return nil, fmt.Errorf("Tomcat was installed but its service was not found")
			}
			// The package may have started Tomcat on every address: close that first, then bring it up on 127.0.0.1 only.
			if env.UnitActive(ctx, unit) {
				_ = env.Systemctl(ctx, "stop", unit)
			}
			if _, err := restrict(ctx, env, unit); err != nil {
				return nil, err
			}
			fmt.Fprintln(log, "Tomcat's connectors listen on 127.0.0.1 only.")
			if err := env.Systemctl(ctx, "enable", unit); err != nil {
				return nil, err
			}
			if err := env.Systemctl(ctx, "start", unit); err != nil {
				return nil, err
			}
			return map[string]any{"installed": true, "unit": unit}, nil
		})
		return map[string]any{"job_id": j.ID}, nil
	}})

	r.Register(actions.Action{Name: "tomcat.restrict_to_loopback", Mutating: true, Description: "Make Tomcat's connectors listen on 127.0.0.1 only: server.xml is changed in one validated step and Tomcat restarted; the previous file is put back if it does not come up.", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		unit := installedUnit(ctx, env)
		if unit == "" {
			return nil, actions.Conflict("Tomcat is not installed.")
		}
		defer env.LockWebConfig()()
		changed, err := restrict(ctx, env, unit)
		if err != nil {
			return nil, err
		}
		return map[string]any{"changed": changed}, nil
	}})
}

// UnitName is Tomcat's service on this server ("" when not installed).
func UnitName(ctx context.Context, env *host.Env) string { return installedUnit(ctx, env) }

// Webapps lists the web applications deployed in Tomcat besides its own
// ROOT, docs, examples and manager pages: what removing Tomcat would leave
// unreachable.
func Webapps(env *host.Env) []string {
	var out []string
	for _, pat := range []string{"/var/lib/tomcat*/webapps/*", "/usr/share/tomcat*/webapps/*"} {
		p, err := env.Root.Path(pat)
		if err != nil {
			continue
		}
		m, _ := filepath.Glob(p)
		for _, f := range m {
			switch n := filepath.Base(f); n {
			case "ROOT", "docs", "examples", "manager", "host-manager":
			default:
				out = append(out, n)
			}
		}
	}
	return out
}
