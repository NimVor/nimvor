// Package services starts, stops and reloads an allowlisted set of units.
package services

import (
	"context"
	"encoding/json"
	"path"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/systemd"
	"github.com/NimVor/nimvor/agent/internal/validate"
	"github.com/NimVor/nimvor/agent/internal/webserver"
)

// controllable lists unit patterns NimVor may operate on.
var controllable = []string{
	"nginx.service", "php*-fpm.service", "php*-php-fpm.service", "mariadb.service", "mysql.service", "mysqld.service",
	"redis-server.service", "redis.service", "valkey.service", "memcached.service", "mongod.service", "nimvor-ftpd.service", "named.service", "postfix.service", "dovecot.service", "nimvor-opendkim.service", "rspamd.service", "cron.service", "crond.service", "fail2ban.service", "ssh.service", "sshd.service",
	"clamav-freshclam.service", "tomcat10.service", "tomcat9.service", "tomcat.service", "nimvor-worker-*.service", "nimvor-panel.service",
}

// neverStop protects remote access and the panel itself.
var neverStop = map[string]bool{"ssh.service": true, "sshd.service": true, "nimvor-panel.service": true}

// Allowed reports whether unit may be controlled.
func Allowed(unit string) bool {
	for _, p := range controllable {
		if ok, _ := path.Match(p, unit); ok {
			return true
		}
	}
	return false
}

// Register adds services.control.
func Register(r *actions.Registry, env *host.Env) {
	registerNimvor(r, env)
	registerRestartAll(r, env)
	registerSelfUpdate(r, env)
	r.Register(actions.Action{Name: "services.control", Mutating: true, Description: "Start, stop, restart, reload, enable or disable an allowlisted service.", Handler: func(ctx context.Context, p json.RawMessage) (any, error) {
		var in struct {
			Unit string `json:"unit"`
			Op   string `json:"op"`
		}
		if err := host.Decode(p, &in); err != nil {
			return nil, err
		}
		if err := validate.Unit("unit", in.Unit); err != nil {
			return nil, host.Invalid(err)
		}
		if !Allowed(in.Unit) {
			return nil, actions.InvalidParams("unit: " + in.Unit + " cannot be controlled from NimVor")
		}
		switch in.Op {
		case "start", "restart", "reload", "enable":
		case "stop", "disable":
			if neverStop[in.Unit] {
				return nil, actions.InvalidParams(in.Unit + " cannot be stopped from NimVor; you could lock yourself out")
			}
		default:
			return nil, actions.InvalidParams("op must be start, stop, restart, reload, enable or disable")
		}
		// Never (re)load a configuration that does not pass its test.
		if in.Unit == env.M.NginxUnit || strings.HasPrefix(in.Unit, "php") {
			defer env.LockWebConfig()()
		}
		if in.Unit == env.M.NginxUnit && (in.Op == "reload" || in.Op == "restart" || in.Op == "start") {
			if err := env.NginxTest(ctx); err != nil {
				return nil, host.FailWithValidation("Nginx was not "+in.Op+"ed", err)
			}
		}
		// Only one web server may own ports 80 and 443.
		if in.Unit == env.M.NginxUnit && (in.Op == "start" || in.Op == "restart") {
			if err := webserver.CheckStart(ctx, env, "nginx"); err != nil {
				return nil, err
			}
		}
		if in.Unit == "ssh.service" || in.Unit == "sshd.service" {
			if out, err := env.Runner.Run(ctx, "sshd", "-t"); err != nil {
				return nil, actions.Failed("The SSH configuration test failed; SSH was not restarted.", host.Output(out))
			}
		}
		if st, err := (systemd.Client{Runner: env.Runner}).Status(ctx, []string{in.Unit}); err == nil && len(st) > 0 && st[0].LoadState == "not-found" {
			return nil, actions.Conflict(in.Unit + " is not installed on this server (or, for NimVor's own services, not set up yet).")
		}
		if in.Unit == env.M.NginxUnit && in.Op == "restart" {
			// The panel is served through Nginx: restarting it now would cut the connection that carries this
			// very answer ("Failed to fetch" in the browser). The configuration has just passed its test, so
			// answer first and restart a moment later, as for the panel and the agent.
			unit := in.Unit
			go restartNginxLater(env, unit)
			return map[string]any{"unit": unit, "op": in.Op, "scheduled": true}, nil
		}
		if err := env.Systemctl(ctx, in.Op, in.Unit); err != nil {
			return nil, actions.Failed("The service operation failed.", err.Error())
		}
		return map[string]any{"unit": in.Unit, "op": in.Op, "active": env.UnitActive(ctx, in.Unit)}, nil
	}})
}

// restartNginxLater restarts Nginx after restartDelay and makes sure it is running afterwards: a stopped
// Nginx would take the panel down with it.
func restartNginxLater(env *host.Env, unit string) {
	time.Sleep(restartDelay)
	ctx := context.Background()
	if err := env.Systemctl(ctx, "restart", unit); err != nil {
		env.Log.Error("nginx restart", "unit", unit, "err", err)
		if !env.UnitActive(ctx, unit) {
			if err := env.Systemctl(ctx, "start", unit); err != nil {
				env.Log.Error("nginx start after a failed restart", "unit", unit, "err", err)
			}
		}
	}
}
