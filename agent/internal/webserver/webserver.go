// Package webserver describes the web servers a NimVor host may run (Nginx, Apache HTTP Server, OpenLiteSpeed), says
// which of them owns ports 80 and 443, and guards those ports.
//
// Nginx is the default and, in this release, the only engine NimVor manages websites with. Apache and OpenLiteSpeed are
// only detected (installed, version, running); nothing here installs, configures or starts them, and a site's
// configuration is never rewritten for another engine. The one-owner rule for ports 80/443 is enforced by CheckStart.
package webserver

import (
	"context"
	"encoding/json"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/systemd"
)

// Default is the engine NimVor uses unless an administrator explicitly chooses another.
const Default = "nginx"

// Engine is one supported web server.
type Engine struct {
	ID    string
	Name  string
	Units []string
	// Procs are the process names a listener of this engine shows up under.
	Procs []string
	// Managed says whether NimVor builds website configuration for it (only Nginx, today).
	Managed bool
}

// Engines lists the supported web servers, the default first.
var Engines = []Engine{
	{ID: "nginx", Name: "Nginx", Units: []string{"nginx.service"}, Procs: []string{"nginx"}, Managed: true},
	{ID: "apache", Name: "Apache HTTP Server", Units: []string{LiveUnit, "apache2.service", "httpd.service"}, Procs: []string{"apache2", "httpd"}},
	{ID: "openlitespeed", Name: "OpenLiteSpeed", Units: []string{"lshttpd.service", "lsws.service"}, Procs: []string{"openlitespeed", "litespeed", "lshttpd", "lscgid"}},
}

// WebPorts are the ports that exactly one web server may own on an address.
var WebPorts = []int{80, 443}

// Find returns the engine with the given ID.
func Find(id string) (Engine, bool) {
	for _, e := range Engines {
		if e.ID == id {
			return e, true
		}
	}
	return Engine{}, false
}

// EngineOfProc maps a process name to an engine ID ("" when it is not a known web server).
func EngineOfProc(name string) string {
	for _, e := range Engines {
		for _, p := range e.Procs {
			if name == p {
				return e.ID
			}
		}
	}
	return ""
}

// Listener is one socket listening on a web port.
type Listener struct {
	Port    int    `json:"port"`
	Address string `json:"address"`
	Process string `json:"process"`
	PID     int    `json:"pid"`
	// Engine is the web server the process belongs to ("" for other software).
	Engine string `json:"engine"`
	// Inferred is true when the agent could not read the socket's process (it runs without the right to inspect other
	// accounts' processes) and the engine is the one whose service is running.
	Inferred bool `json:"inferred,omitempty"`
}

var (
	listenerRe = regexp.MustCompile(`^LISTEN\s+\d+\s+\d+\s+(\S+):(\d+)\s+\S+(?:\s+users:\((.*)\))?`)
	procRe     = regexp.MustCompile(`\("([^"]+)",pid=(\d+)`)
)

// ParseListeners reads `ss -H -ltnp` output and returns the sockets on web ports.
func ParseListeners(out string) []Listener { return ParseListenersOn(out, WebPorts) }

// ParseListenersOn reads `ss -H -ltnp` output and returns the sockets on the given ports.
func ParseListenersOn(out string, ports []int) []Listener {
	var res []Listener
	for _, line := range strings.Split(out, "\n") {
		m := listenerRe.FindStringSubmatch(strings.TrimSpace(line))
		if m == nil {
			continue
		}
		port, _ := strconv.Atoi(m[2])
		if !inPorts(port, ports) {
			continue
		}
		l := Listener{Port: port, Address: strings.Trim(m[1], "[]")}
		if p := procRe.FindStringSubmatch(m[3]); p != nil {
			l.Process = p[1]
			l.PID, _ = strconv.Atoi(p[2])
			l.Engine = EngineOfProc(p[1])
		}
		res = append(res, l)
	}
	sort.Slice(res, func(i, j int) bool {
		if res[i].Port != res[j].Port {
			return res[i].Port < res[j].Port
		}
		return res[i].Address < res[j].Address
	})
	return res
}

func inPorts(p int, ports []int) bool {
	for _, w := range ports {
		if p == w {
			return true
		}
	}
	return false
}

// Listeners returns who listens on 80 and 443 right now.
func Listeners(ctx context.Context, env *host.Env) ([]Listener, error) {
	return ListenersOn(ctx, env, WebPorts)
}

// ListenersOn returns who listens on the given ports right now.
func ListenersOn(ctx context.Context, env *host.Env, ports []int) ([]Listener, error) {
	out, err := env.Runner.Run(ctx, "ss", "-H", "-ltnp")
	if err != nil {
		return nil, err
	}
	return attribute(ctx, env, ParseListenersOn(string(out), ports)), nil
}

// ListenersRaw is ListenersOn without naming the web server behind a socket whose process cannot be read (for ports that are
// not web ports, such as Tomcat's).
func ListenersRaw(ctx context.Context, env *host.Env, ports []int) ([]Listener, error) {
	out, err := env.Runner.Run(ctx, "ss", "-H", "-ltnp")
	if err != nil {
		return nil, err
	}
	return ParseListenersOn(string(out), ports), nil
}

// RunningEngines are the engines whose service is active now.
func RunningEngines(ctx context.Context, env *host.Env) []Engine {
	var out []Engine
	for _, e := range Engines {
		for _, u := range e.Units {
			if env.UnitActive(ctx, u) {
				out = append(out, e)
				break
			}
		}
	}
	return out
}

// attribute names the web server behind listeners whose process could not be read. The agent runs as root with a deliberately
// small set of capabilities, so `ss -p` shows no process for sockets of other accounts' processes (it would need the right to
// ptrace them, which NimVor does not grant). When exactly one web server's service is running, the web ports belong to it: a web
// server that could not bind its port would not be running. With none or several running nothing is guessed.
func attribute(ctx context.Context, env *host.Env, ls []Listener) []Listener {
	unknown := false
	for _, l := range ls {
		unknown = unknown || l.Process == ""
	}
	if !unknown {
		return ls
	}
	running := RunningEngines(ctx, env)
	if len(running) != 1 {
		return ls
	}
	for i := range ls {
		if ls[i].Process == "" {
			ls[i].Process, ls[i].Engine, ls[i].Inferred = running[0].Procs[0], running[0].ID, true
		}
	}
	return ls
}

// OtherOwner returns the name of another engine (not id) that listens on a web port, with the port.
func OtherOwner(listeners []Listener, id string) (string, int) {
	for _, l := range listeners {
		if l.Engine != "" && l.Engine != id {
			if e, ok := Find(l.Engine); ok {
				return e.Name, l.Port
			}
		}
	}
	return "", 0
}

// CheckStart refuses to start or restart engine id while another web server owns port 80 or 443. When the owners cannot
// be read (no ss) it does not block: the web server's own start would fail on a busy port.
func CheckStart(ctx context.Context, env *host.Env, id string) error {
	ls, err := Listeners(ctx, env)
	if err != nil {
		return nil
	}
	if name, port := OtherOwner(ls, id); name != "" {
		e, _ := Find(id)
		return actions.Conflict(name + " is using port " + strconv.Itoa(port) + ", so " + e.Name + " cannot be started: only one web server may own ports 80 and 443 on an address. Stop " + name + " first, or use the web server switch when it is available.")
	}
	return nil
}

var apacheVersionRe = regexp.MustCompile(`Apache/([0-9][0-9.]*)`)

func versionOf(ctx context.Context, env *host.Env, e Engine) string {
	switch e.ID {
	case "nginx":
		if out, err := env.Runner.Run(ctx, "nginx", "-v"); err == nil || len(out) > 0 {
			if m := regexp.MustCompile(`nginx/([0-9][0-9.]*)`).FindStringSubmatch(string(out)); m != nil {
				return m[1]
			}
		}
	case "apache":
		for _, id := range []string{"apache2", "httpd"} {
			if !env.Runner.Available(id) {
				continue
			}
			if out, err := env.Runner.Run(ctx, id, "-v"); err == nil {
				if m := apacheVersionRe.FindStringSubmatch(string(out)); m != nil {
					return m[1]
				}
			}
		}
	case "openlitespeed":
		if b, err := env.Root.ReadFile("/usr/local/lsws/VERSION"); err == nil {
			return strings.TrimSpace(string(b))
		}
	}
	return ""
}

func installed(env *host.Env, e Engine) bool {
	switch e.ID {
	case "nginx":
		return env.Runner.Available("nginx")
	case "apache":
		return env.Runner.Available("apache2") || env.Runner.Available("httpd")
	case "openlitespeed":
		return env.Root.Exists("/usr/local/lsws/bin/openlitespeed") || env.Root.Exists("/usr/local/lsws/VERSION")
	}
	return false
}

// EngineStatus is what the panel shows for one engine.
type EngineStatus struct {
	ID          string     `json:"id"`
	Name        string     `json:"name"`
	Installed   bool       `json:"installed"`
	Version     string     `json:"version"`
	Unit        string     `json:"unit"`
	Running     bool       `json:"running"`
	Enabled     bool       `json:"enabled"`
	MainPID     int        `json:"main_pid"`
	MemoryBytes *uint64    `json:"memory_bytes"`
	ActiveSince *time.Time `json:"active_since"`
	// Managed: NimVor builds websites' configuration for this engine.
	Managed bool `json:"managed"`
	// ConfigOK and ConfigError are only filled for a managed, installed engine.
	ConfigOK    *bool  `json:"config_ok"`
	ConfigError string `json:"config_error"`
}

// Status describes every engine and the owners of ports 80 and 443.
// UnmanagedSite is a website found in Nginx's configuration that NimVor did not create.
type UnmanagedSite struct {
	Domain string `json:"domain"`
	Config string `json:"config"`
}

// UnmanagedSites lists the enabled websites in Nginx's configuration that NimVor did not create (their configuration file is not one of
// NimVor's "nimvor-*.conf"). NimVor writes Apache's configuration only for the websites it manages, so after a switch to Apache these
// stop being served: they are what the switch warns about.
func UnmanagedSites(ctx context.Context, env *host.Env) []UnmanagedSite {
	out := []UnmanagedSite{}
	for _, w := range env.Discovery.Websites(ctx).Websites {
		if !w.Enabled || w.Domain == "" {
			continue
		}
		ours, first := false, ""
		for _, f := range w.ConfigFiles {
			if first == "" {
				first = f
			}
			if strings.HasPrefix(filepath.Base(f), "nimvor-") {
				ours = true
			}
		}
		if !ours {
			out = append(out, UnmanagedSite{Domain: w.Domain, Config: first})
		}
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Domain < out[j].Domain })
	return out
}

func Status(ctx context.Context, env *host.Env) map[string]any {
	var engines []EngineStatus
	var units []string
	for _, e := range Engines {
		units = append(units, e.Units...)
	}
	states, _ := systemd.Client{Runner: env.Runner}.Status(ctx, units)
	byUnit := map[string]systemd.Service{}
	for _, s := range states {
		byUnit[s.Unit] = s
	}
	for _, e := range Engines {
		st := EngineStatus{ID: e.ID, Name: e.Name, Installed: installed(env, e), Managed: e.Managed, Unit: e.Units[0]}
		st.Version = versionOf(ctx, env, e)
		for _, u := range e.Units {
			if s, ok := byUnit[u]; ok && s.LoadState == "loaded" {
				st.Unit, st.Running = u, s.Running
				st.Enabled = s.UnitFileState == "enabled"
				st.MainPID, st.MemoryBytes, st.ActiveSince = s.MainPID, s.MemoryBytes, s.ActiveSince
				st.Installed = true
				break
			}
		}
		if e.ID == "nginx" && st.Installed {
			ok := true
			if err := env.NginxTest(ctx); err != nil {
				ok = false
				st.ConfigError = host.Output([]byte(err.Error()))
			}
			st.ConfigOK = &ok
		}
		engines = append(engines, st)
	}
	out := map[string]any{"default": Default, "active": Active(env).ID(), "engines": engines, "ports": []int(WebPorts), "switch_available": false}
	ls, err := Listeners(ctx, env)
	out["listeners_known"] = err == nil
	if ls == nil {
		ls = []Listener{}
	}
	out["listeners"] = ls
	// What a switch to Apache would leave unserved (only meaningful while Nginx serves).
	if Active(env).ID() == "nginx" {
		out["unmanaged_sites"] = UnmanagedSites(ctx, env)
	}
	var conflicts []string
	active := Active(env)
	for _, l := range ls {
		if l.Engine != "" && l.Engine != active.ID() {
			if e, ok := Find(l.Engine); ok {
				conflicts = append(conflicts, e.Name+" is listening on port "+strconv.Itoa(l.Port)+" but NimVor's websites are served by "+activeName(active)+".")
			}
		} else if l.Engine == "" && l.Process != "" {
			conflicts = append(conflicts, l.Process+" (not a web server NimVor manages) is listening on port "+strconv.Itoa(l.Port)+".")
		}
	}
	if running := RunningEngines(ctx, env); len(running) > 1 {
		var names []string
		for _, e := range running {
			names = append(names, e.Name)
		}
		conflicts = append(conflicts, strings.Join(names, " and ")+" are running at the same time: only one web server may own ports 80 and 443.")
	}
	out["conflicts"] = dedupe(conflicts)
	warn := LoadState(env).LiveWarnings
	if warn == nil {
		warn = []string{}
	}
	out["live_warnings"] = warn
	out["capabilities"] = Capabilities
	gate, checks := SwitchGate(env, installed(env, Engines[1]))
	out["readiness"], out["switch_available"] = checks, gate
	return out
}

func dedupe(in []string) []string {
	seen := map[string]bool{}
	out := []string{}
	for _, s := range in {
		if !seen[s] {
			seen[s] = true
			out = append(out, s)
		}
	}
	return out
}

// Register adds webserver.status.
func Register(r *actions.Registry, env *host.Env) {
	// The engine every generic validate/reload goes through: Nginx, unless a switch was made (not possible yet).
	env.Web = Active(env)
	r.Register(actions.Action{Name: "webserver.status", Description: "The web servers on this host (Nginx, Apache, OpenLiteSpeed): installed, version, state, resource use, and which one owns ports 80 and 443.", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		return Status(ctx, env), nil
	}})
}

func activeName(e host.WebEngine) string {
	if x, ok := Find(e.ID()); ok {
		return x.Name
	}
	return e.ID()
}
