package http3conf

import (
	"context"
	"encoding/json"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/security"
	"github.com/NimVor/nimvor/agent/internal/selinux"
	"github.com/NimVor/nimvor/agent/internal/tlsprofile"
)

// Register adds the HTTP/3 actions.
func Register(r *actions.Registry, env *host.Env) {
	r.Register(actions.Action{Name: "webserver.http3", Description: "HTTP/3 (QUIC): whether this Nginx can serve it (version and module), whether it is on, how many HTTPS websites carry it, whether Nginx listens on UDP 443 and whether the firewall lets UDP 443 in.", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		return status(ctx, env), nil
	}})

	r.Register(actions.Action{Name: "webserver.http3_set", Mutating: true, Description: "Turn HTTP/3 on or off for every HTTPS website of Nginx: writes the snippet the websites include and the QUIC default server, checks with nginx -t and reloads; restores everything if the check or reload fails. It does not change the firewall: UDP 443 must be open for browsers to use it.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			Enabled bool `json:"enabled"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		if in.Enabled {
			if ok, why, _ := Support(ctx, env); !ok {
				return nil, actions.Conflict(why)
			}
		}
		unlock := env.LockWebConfig()
		defer unlock()
		if in.Enabled {
			// SELinux must let the web server use UDP 443 (the policy allows TCP 443 only on some releases). A refusal is said, not fatal:
			// nginx -t below is what decides.
			if err := selinux.PortProto(ctx, env, "http_port_t", "udp", 443); err != nil {
				env.Log.Warn("selinux", "err", err)
			}
		}
		ipv6 := env.IPv6()
		set := env.Changes("http3")
		set.Write(Path(env), []byte(Render(in.Enabled, ipv6)), 0o644, agentfs.RootOwner)
		st, _ := json.Marshal(map[string]bool{"enabled": in.Enabled})
		set.Write(statePath(env), st, 0o600, agentfs.RootOwner)
		migrated := 0
		if in.Enabled {
			set.Write(defaultServerFile(env), []byte(defaultServer(ipv6)), 0o644, agentfs.RootOwner)
			set.Link(defaultServerFile(env), defaultServerLink(env))
			// Websites written before this existed do not carry the include yet: add it after their TLS include.
			tls := tlsprofile.Include(env)
			for _, f := range vhostFiles(env, tls) {
				b, err := env.Root.ReadFile(f)
				if err != nil {
					continue
				}
				if next, changed := addInclude(string(b), tls, Include(env)); changed {
					set.Write(f, []byte(next), 0o644, agentfs.RootOwner)
					migrated++
				}
			}
		} else {
			set.Remove(defaultServerLink(env))
			set.Remove(defaultServerFile(env))
		}
		applied, err := set.Commit(func() error { return env.NginxTest(ctx) })
		if err != nil {
			return nil, host.FailWithValidation("HTTP/3 was not changed", err)
		}
		if len(applied.Changed) > 0 {
			if err := env.ReloadNginx(ctx); err != nil {
				applied.Rollback()
				env.ReloadNginx(ctx)
				return nil, host.FailWithValidation("Nginx did not reload; the previous configuration was restored", err)
			}
		}
		out := status(ctx, env)
		out["migrated_websites"] = migrated
		return out, nil
	}})
}

func status(ctx context.Context, env *host.Env) map[string]any {
	ok, why, version := Support(ctx, env)
	tls := tlsprofile.Include(env)
	include := Include(env)
	carrying, https := 0, 0
	for _, f := range vhostFiles(env, tls) {
		https++
		if b, err := env.Root.ReadFile(f); err == nil && strings.Contains(string(b), strings.TrimSpace(include)) {
			carrying++
		}
	}
	out := map[string]any{
		"supported": ok, "reason": why, "nginx_version": version, "enabled": Enabled(env),
		"https_websites": https, "websites_with_http3": carrying, "snippet": Path(env),
	}
	listening := false
	for _, l := range security.Listening(env) {
		if l.Proto == "udp" && l.Port == 443 && !l.Local {
			listening = true
		}
	}
	out["listening_udp_443"] = listening
	fw := map[string]any{"state": "unknown"}
	if st, err := security.Firewall(ctx, env); err == nil {
		fw["backend"] = st.Backend
		switch {
		case !st.Installed || !st.Active:
			fw["state"] = "inactive"
		case security.PortCovered(security.PortSpec{Port: "443", Proto: "udp"}, st.Rules):
			fw["state"] = "open"
		default:
			fw["state"] = "closed"
		}
	}
	out["firewall"] = fw
	return out
}
