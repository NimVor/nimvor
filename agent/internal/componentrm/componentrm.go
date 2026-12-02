// Package componentrm removes the installable services (MongoDB, PostgreSQL,
// MariaDB, Redis, Memcached, FTP, DNS, Tomcat, malware scanner, Fail2ban) with the
// care that removing a server holding customers' data needs:
//
//   - the plan is shown first (packages, services, the databases that exist,
//     what stays on disk);
//   - the packages are removed, never purged: the data directories and the
//     configuration stay, so installing the service again finds its data;
//   - a service that holds databases is removed only after the administrator
//     accepts that they stay on disk, unreachable, and types the component's
//     name; an unreadable server counts as holding data;
//   - the package manager may remove only these packages: when others need
//     them nothing is removed and they are named;
//   - when the removal fails the services that were running are started
//     again.
package componentrm

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"sort"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/dbmgr"
	"github.com/NimVor/nimvor/agent/internal/dnsmgr"
	"github.com/NimVor/nimvor/agent/internal/ftpmgr"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/mongomgr"
	"github.com/NimVor/nimvor/agent/internal/pgmgr"
	"github.com/NimVor/nimvor/agent/internal/pkgs"
	"github.com/NimVor/nimvor/agent/internal/tomcatmgr"
)

// spec describes one removable service.
type spec struct {
	id, name string
	// patterns are shell-style native package-name patterns; names are
	// NimVor package names resolved for this system.
	patterns []string
	names    []string
	units    func(env *host.Env) []string
	// data lists what the server holds that removal would orphan: the
	// databases, or a description of configured hosting. An error means it
	// could not be asked.
	data func(ctx context.Context, env *host.Env) ([]string, error)
	// kept names the paths that stay on disk.
	kept []string
	// forget drops NimVor's saved connection to the server.
	forget func(env *host.Env)
	// blockers are reasons the service must not be removed now.
	blockers func(ctx context.Context, env *host.Env) []string
}

func fixed(u ...string) func(*host.Env) []string { return func(*host.Env) []string { return u } }

var specs = []spec{
	{id: "mongodb", name: "MongoDB", patterns: []string{"mongodb-org", "mongodb-org-*", "mongodb-mongosh", "mongodb-database-tools"},
		units: fixed("mongod.service"), kept: []string{"/var/lib/mongodb", "/etc/mongod.conf"},
		data:   mongomgr.UserDatabases,
		forget: mongomgr.Forget},
	{id: "postgresql", name: "PostgreSQL",
		patterns: []string{"postgresql", "postgresql-[0-9]*", "postgresql-contrib", "postgresql-server", "postgresql[0-9]*-server", "postgresql[0-9]*-contrib"},
		units:    fixed("postgresql.service"), kept: []string{"/var/lib/postgresql", "/var/lib/pgsql", "/etc/postgresql"},
		data:   pgmgr.UserDatabases,
		forget: pgmgr.Forget},
	{id: "database", name: "MariaDB", names: []string{"mariadb-server"},
		units: func(env *host.Env) []string { return env.M.MySQLUnit }, kept: []string{"/var/lib/mysql", "/etc/mysql"},
		data: dbmgr.UserDatabases},
	{id: "redis", name: "Redis", names: []string{"redis-server"},
		units: func(env *host.Env) []string { return []string{env.M.RedisUnit} }, kept: []string{"/var/lib/redis"}},
	{id: "memcached", name: "Memcached", names: []string{"memcached"},
		units: func(env *host.Env) []string { return []string{env.M.MemcachedUnit} }},
	{id: "ftp", name: "FTP server", names: []string{"pure-ftpd"},
		units: func(*host.Env) []string { return []string{ftpmgr.Unit, "pure-ftpd.service"} },
		data: func(_ context.Context, env *host.Env) ([]string, error) {
			if ftpmgr.Configured(env) {
				return []string{"the FTP accounts and settings NimVor set up"}, nil
			}
			return nil, nil
		}},
	{id: "dns", name: "DNS server", names: []string{"bind9"},
		units: func(env *host.Env) []string { return dnsmgr.Units(env) },
		data: func(_ context.Context, env *host.Env) ([]string, error) {
			if dnsmgr.Configured(env) {
				return []string{"the DNS zones this server answers for"}, nil
			}
			return nil, nil
		}},
	{id: "tomcat", name: "Apache Tomcat", patterns: []string{"tomcat", "tomcat[0-9]*"},
		units: func(env *host.Env) []string { return []string{"tomcat10.service", "tomcat9.service", "tomcat.service"} },
		kept:  []string{"/var/lib/tomcat10", "/var/lib/tomcat9", "/var/lib/tomcat", "/etc/tomcat10", "/etc/tomcat9", "/etc/tomcat"},
		data: func(_ context.Context, env *host.Env) ([]string, error) {
			if w := tomcatmgr.Webapps(env); len(w) > 0 {
				return []string{"the deployed web applications " + strings.Join(w, ", ")}, nil
			}
			return nil, nil
		}},
	{id: "clamav", name: "Malware scanner (ClamAV)", names: []string{"clamav", "clamav-freshclam"},
		units: fixed("clamav-freshclam.service", "clamav-daemon.service")},
	{id: "fail2ban", name: "Fail2ban", names: []string{"fail2ban"}, units: fixed("fail2ban.service")},
}

func find(id string) *spec {
	for i := range specs {
		if specs[i].id == id {
			return &specs[i]
		}
	}
	return nil
}

// Plan is what removing one component would do.
type Plan struct {
	ID        string   `json:"id"`
	Name      string   `json:"name"`
	Installed bool     `json:"installed"`
	Packages  []string `json:"packages"`
	Units     []string `json:"units"`
	// Data is what the server holds that removal leaves unreachable.
	Data []string `json:"data"`
	// DataError is set when the server could not be asked what it holds:
	// that counts as holding data.
	DataError string `json:"data_error,omitempty"`
	// Kept are the paths that stay on disk (those that exist).
	Kept     []string `json:"kept"`
	Blockers []string `json:"blockers"`
	// NeedsAcceptance: data exists or is unknown.
	NeedsAcceptance bool `json:"needs_acceptance"`
}

func packagesOf(ctx context.Context, env *host.Env, s *spec) []string {
	var natives []string
	for _, n := range s.names {
		if p, ok := env.Platform.PackageName(n); ok {
			natives = append(natives, p)
		}
	}
	found := map[string]bool{}
	for n := range pkgs.InstalledNative(ctx, env, natives) {
		found[n] = true
	}
	for _, n := range pkgs.InstalledMatching(ctx, env, s.patterns) {
		found[n] = true
	}
	out := make([]string, 0, len(found))
	for n := range found {
		out = append(out, n)
	}
	sort.Strings(out)
	return out
}

func plan(ctx context.Context, env *host.Env, s *spec) Plan {
	p := Plan{ID: s.id, Name: s.name, Packages: packagesOf(ctx, env, s), Units: []string{}, Data: []string{}, Kept: []string{}, Blockers: []string{}}
	p.Installed = len(p.Packages) > 0
	if !p.Installed {
		return p
	}
	if s.units != nil {
		p.Units = append(p.Units, s.units(env)...)
	}
	for _, k := range s.kept {
		if env.Root.Exists(k) {
			p.Kept = append(p.Kept, k)
		}
	}
	if s.blockers != nil {
		p.Blockers = append(p.Blockers, s.blockers(ctx, env)...)
	}
	if s.data != nil {
		d, err := s.data(ctx, env)
		switch {
		case err != nil:
			p.DataError = strings.TrimPrefix(err.Error(), "conflict: ")
		case len(d) > 0:
			p.Data = d
		}
	}
	p.NeedsAcceptance = len(p.Data) > 0 || p.DataError != ""
	return p
}

// Register adds components.remove_plan and components.remove.
func Register(r *actions.Registry, env *host.Env) {
	r.Register(actions.Action{Name: "components.remove_plan", Timeout: time.Minute, Description: "What removing a service (mongodb, postgresql, database, redis, memcached, ftp, dns, clamav, fail2ban) would do: its packages and services, the databases it holds, what stays on disk, and anything that blocks it. Changes nothing.", Handler: func(ctx context.Context, p json.RawMessage) (any, error) {
		var in struct {
			ID string `json:"id"`
		}
		if err := host.Decode(p, &in); err != nil {
			return nil, err
		}
		s := find(in.ID)
		if s == nil {
			return nil, actions.InvalidParams("id: this component cannot be removed here")
		}
		return plan(ctx, env, s), nil
	}})

	r.Register(actions.Action{Name: "components.remove", Mutating: true, Timeout: time.Minute, Description: "Remove a service's packages (job). Stops and disables it first; keeps its data and configuration on disk; refuses while it holds databases unless accept_data is true; confirm must be the component's id; refused when other packages need these; starts it again when the removal fails.", Handler: func(ctx context.Context, p json.RawMessage) (any, error) {
		var in struct {
			ID         string `json:"id"`
			Confirm    string `json:"confirm"`
			AcceptData bool   `json:"accept_data"`
		}
		if err := host.Decode(p, &in); err != nil {
			return nil, err
		}
		s := find(in.ID)
		if s == nil {
			return nil, actions.InvalidParams("id: this component cannot be removed here")
		}
		pl := plan(ctx, env, s)
		if !pl.Installed {
			return nil, actions.Conflict(s.name + " is not installed.")
		}
		if len(pl.Blockers) > 0 {
			return nil, actions.Conflict(s.name + " cannot be removed now: " + strings.Join(pl.Blockers, "; "))
		}
		if in.Confirm != s.id {
			return nil, actions.InvalidParams("confirm: type \"" + s.id + "\" to confirm the removal")
		}
		if pl.NeedsAcceptance && !in.AcceptData {
			what := "it holds " + strings.Join(pl.Data, ", ")
			if pl.DataError != "" {
				what = "what it holds could not be checked (" + pl.DataError + ")"
			}
			return nil, actions.Conflict(s.name + ": " + what + ". The data stays on disk but nothing can reach it. Take a backup, then accept that to continue.")
		}
		j := env.Jobs.Start("components.remove", "server:packages", func(ctx context.Context, log io.Writer) (any, error) {
			return nil, remove(ctx, env, log, s, pl)
		})
		return map[string]any{"job_id": j.ID}, nil
	}})
}

func remove(ctx context.Context, env *host.Env, log io.Writer, s *spec, pl Plan) error {
	var wasActive, wasEnabled []string
	for _, u := range pl.Units {
		if env.UnitActive(ctx, u) {
			wasActive = append(wasActive, u)
		}
		if out, _ := env.Runner.Run(ctx, "systemctl", "is-enabled", "--", u); strings.TrimSpace(string(out)) == "enabled" {
			wasEnabled = append(wasEnabled, u)
		}
	}
	for _, u := range wasActive {
		fmt.Fprintf(log, "Stopping %s…\n", u)
		if err := env.Systemctl(ctx, "stop", u); err != nil {
			restore(ctx, env, log, wasActive, nil)
			return fmt.Errorf("%s could not be stopped, so nothing was removed: %w", u, err)
		}
	}
	for _, u := range wasEnabled {
		if err := env.Systemctl(ctx, "disable", u); err != nil {
			fmt.Fprintf(log, "  %s could not be disabled (it goes with the package): %v\n", u, err)
		}
	}
	fmt.Fprintf(log, "Removing %s…\n", strings.Join(pl.Packages, ", "))
	if err := pkgs.RemoveNative(ctx, env, log, pl.Packages); err != nil {
		fmt.Fprintln(log, "The removal failed; starting what was running again.")
		restore(ctx, env, log, wasActive, wasEnabled)
		return err
	}
	if s.forget != nil {
		s.forget(env)
	}
	fmt.Fprintf(log, "  ✓ %s is removed.\n", s.name)
	if len(pl.Kept) > 0 {
		fmt.Fprintf(log, "Its data and configuration stay on disk: %s. Installing %s again finds them; delete them yourself when you are sure they are not needed.\n", strings.Join(pl.Kept, ", "), s.name)
	}
	return nil
}

func restore(ctx context.Context, env *host.Env, log io.Writer, active, enabled []string) {
	for _, u := range enabled {
		_ = env.Systemctl(ctx, "enable", u)
	}
	for _, u := range active {
		if err := env.Systemctl(ctx, "start", u); err != nil {
			fmt.Fprintf(log, "  %s could not be started again: %v\n", u, err)
		}
	}
}
