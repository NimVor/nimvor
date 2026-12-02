package webserver

import (
	"context"
	"encoding/json"
	"path/filepath"

	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/changeset"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// The live Apache instance is NimVor's own Apache, run from its own complete configuration: nothing of the distribution's
// Apache configuration is involved, and the distribution's apache2/httpd service stays off. It is what "Apache is the active web
// server" means. Its configuration is written by the switch (see sites/web_switch.go) and is only ever started by it.
const (
	LiveDir    = "/etc/nimvor-apache-live"
	LiveUnit   = "nimvor-apache.service"
	LiveRunDir = "/run/nimvor-apache-live"
	LiveLogDir = "/var/log/nimvor-apache-live"
)

// LiveConf is the live instance's main configuration file.
func LiveConf() string { return LiveDir + "/httpd.conf" }

// LiveExists says whether a live Apache instance has been written.
func LiveExists(env *host.Env) bool { return env.Root.Exists(LiveConf()) }

// State is the saved choice of web engine.
type State struct {
	Active string `json:"active"`
	// LiveWarnings are settings that were changed while Apache is the web server and have no Apache translation, so they do not
	// take effect (they are listed on the Web Server page).
	LiveWarnings []string `json:"live_warnings,omitempty"`
}

func statePath(env *host.Env) string { return filepath.Join(env.Cfg.StateDir, "webserver.json") }

// LoadState returns the saved choice (Nginx when none was saved or the file cannot be read).
func LoadState(env *host.Env) State {
	st := State{Active: Default}
	if b, err := env.Root.ReadFile(statePath(env)); err == nil {
		var s State
		if json.Unmarshal(b, &s) == nil {
			if _, ok := Find(s.Active); ok {
				st = s
			}
		}
	}
	return st
}

// SaveState records the active engine. Only the switch calls it, after the new engine has served the panel and every website.
func SaveState(env *host.Env, active string) error {
	st := LoadState(env)
	st.Active = active
	if active != "apache" {
		st.LiveWarnings = nil
	}
	return saveState(env, st)
}

// SaveLiveWarnings records the settings of the live Apache instance that have no translation (replacing the previous list).
func SaveLiveWarnings(env *host.Env, warnings []string) error {
	st := LoadState(env)
	st.LiveWarnings = warnings
	return saveState(env, st)
}

func saveState(env *host.Env, st State) error {
	b, _ := json.MarshalIndent(st, "", "  ")
	set := env.Changes("webserver-state")
	set.Write(statePath(env), b, 0o600, agentfs.RootOwner)
	_, err := set.Commit(nil)
	return err
}

// Active returns the engine that serves the websites: Nginx unless a switch was made and the live Apache instance exists.
func Active(env *host.Env) host.WebEngine {
	if LoadState(env).Active == "apache" && LiveExists(env) {
		return Apache
	}
	return host.Nginx
}

// Apache is the Apache HTTP Server engine (Event MPM, PHP-FPM through proxy_fcgi). It validates and reloads the
// distribution's own Apache service; it becomes active only through the switch.
var Apache host.WebEngine = apacheEngine{}

type apacheEngine struct{}

func (apacheEngine) ID() string { return "apache" }

func (apacheEngine) Unit(*host.Env) string { return LiveUnit }

// ctl tests the live instance's own configuration with the Apache program of this system.
func ctl(e *host.Env) (id string, args []string) {
	id = "apache2"
	if !e.Runner.Available(id) && e.Runner.Available("httpd") {
		id = "httpd"
	}
	return id, []string{"-t", "-f", LiveConf()}
}

func (apacheEngine) Test(ctx context.Context, e *host.Env) error {
	id, args := ctl(e)
	out, err := e.Runner.Run(ctx, id, args...)
	if err != nil {
		return &changeset.ValidationError{Step: id + " -t", Output: host.Output(out), Err: err}
	}
	return nil
}

func (a apacheEngine) Precheck(ctx context.Context, e *host.Env) error {
	if err := a.Test(ctx, e); err != nil {
		return host.Precheck("Apache", err)
	}
	return nil
}

func (a apacheEngine) Reload(ctx context.Context, e *host.Env) error {
	if err := a.Test(ctx, e); err != nil {
		return err
	}
	if !e.UnitActive(ctx, a.Unit(e)) {
		e.Log.Warn("apache is not running; configuration written but not loaded")
		return nil
	}
	return e.Systemctl(ctx, "reload", a.Unit(e))
}
