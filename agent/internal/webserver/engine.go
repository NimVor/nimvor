package webserver

import (
	"context"
	"encoding/json"
	"path/filepath"

	"github.com/NimVor/nimvor/agent/internal/changeset"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// SwitchAvailable says whether an engine other than Nginx may become the active one. It is false in this release: every
// writer of Nginx-syntax files (see host's nginxBound list) needs an Apache translation first, and the switch with its
// rollback is not built. While it is false the saved choice is ignored and Nginx stays active.
const SwitchAvailable = false

// State is the saved choice of web engine.
type State struct {
	Active string `json:"active"`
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

// Active returns the engine that serves the websites. It is Nginx unless a switch was made, and a switch cannot be made
// while SwitchAvailable is false.
func Active(env *host.Env) host.WebEngine {
	if SwitchAvailable && LoadState(env).Active == "apache" {
		return Apache
	}
	return host.Nginx
}

// Apache is the Apache HTTP Server engine (Event MPM, PHP-FPM through proxy_fcgi). It validates and reloads the
// distribution's own Apache service; it is not selectable while SwitchAvailable is false.
var Apache host.WebEngine = apacheEngine{}

type apacheEngine struct{}

func (apacheEngine) ID() string { return "apache" }

func (apacheEngine) Unit(e *host.Env) string {
	if e.Platform.PackageManager() == "dnf" {
		return "httpd.service"
	}
	return "apache2.service"
}

// ctl is the program that tests the distribution's own configuration: apache2ctl on Debian and Ubuntu (it sets up the
// environment the configuration needs), httpd on AlmaLinux and Rocky.
func ctl(e *host.Env) (id string, args []string) {
	if e.Platform.PackageManager() == "dnf" {
		return "httpd", []string{"-t"}
	}
	return "apache2ctl", []string{"configtest"}
}

func (apacheEngine) Test(ctx context.Context, e *host.Env) error {
	id, args := ctl(e)
	out, err := e.Runner.Run(ctx, id, args...)
	if err != nil {
		return &changeset.ValidationError{Step: id + " " + args[0], Output: host.Output(out), Err: err}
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
