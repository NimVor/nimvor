package host

import (
	"context"
)

// WebEngine is the web server that serves the websites: Nginx, today the only implementation NimVor manages websites with.
//
// Code that only has to validate or reload "the web server" after it changed something (a website, a certificate) goes
// through Env.WebTest, Env.WebReload and Env.WebPrecheck, so it keeps working when another engine is active. Code that
// writes Nginx-syntax files (ModSecurity, rate limits, real-IP, webmail and stream proxies, ...) still uses the Nginx*
// methods, by name: webengine_guard_test.go lists exactly which packages those are, and fails when another one joins them.
type WebEngine interface {
	// ID is the engine's short name ("nginx").
	ID() string
	// Unit is the engine's systemd unit.
	Unit(e *Env) string
	// Test validates the configuration as it is now; a failure is a *changeset.ValidationError.
	Test(ctx context.Context, e *Env) error
	// Precheck verifies the configuration before NimVor changes it, so a problem that was already there is not blamed on
	// (or hidden by) the change.
	Precheck(ctx context.Context, e *Env) error
	// Reload validates, then reloads the running server (a server that is not running is left alone).
	Reload(ctx context.Context, e *Env) error
}

// nginxEngine is the Nginx implementation: it delegates to the Nginx methods of Env, unchanged.
type nginxEngine struct{}

func (nginxEngine) ID() string                                 { return "nginx" }
func (nginxEngine) Unit(e *Env) string                         { return e.M.NginxUnit }
func (nginxEngine) Test(ctx context.Context, e *Env) error     { return e.NginxTest(ctx) }
func (nginxEngine) Precheck(ctx context.Context, e *Env) error { return e.PrecheckNginx(ctx) }
func (nginxEngine) Reload(ctx context.Context, e *Env) error   { return e.ReloadNginx(ctx) }

// Nginx is the default web engine.
var Nginx WebEngine = nginxEngine{}

// Engine is the active web engine (Nginx unless one was set).
func (e *Env) Engine() WebEngine {
	if e.Web != nil {
		return e.Web
	}
	return Nginx
}

// WebTest validates the active web server's configuration.
func (e *Env) WebTest(ctx context.Context) error { return e.Engine().Test(ctx, e) }

// WebPrecheck verifies the active web server's configuration before a change.
func (e *Env) WebPrecheck(ctx context.Context) error { return e.Engine().Precheck(ctx, e) }

// WebReload validates and reloads the active web server.
func (e *Env) WebReload(ctx context.Context) error { return e.Engine().Reload(ctx, e) }

// WebUnit is the active web server's systemd unit.
func (e *Env) WebUnit() string { return e.Engine().Unit(e) }
