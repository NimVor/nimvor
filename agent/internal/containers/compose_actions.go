package containers

import (
	"context"
	"encoding/json"
	"io"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
)

type composeNameRequest struct {
	Name    string `json:"name"`
	Service string `json:"service"`
	Tail    int    `json:"tail"`
	Volumes bool   `json:"volumes"`
	Since   string `json:"since"`
	// TenantOwner is set on every request made for a hosting account: the application must be that account's.
	TenantOwner string `json:"tenant_owner"`
}

func registerCompose(r *actions.Registry, env *host.Env) {
	r.Register(actions.Action{Name: "container.free_ports", Description: "Free ports on 127.0.0.1 (from 20000), for applications that need a local port.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			Count int `json:"count"`
			// Exclude lists ports already spoken for, whether or not something listens on them now.
			Exclude []int `json:"exclude"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		return map[string]any{"ports": FreePorts(in.Count, append(in.Exclude, tenantPorts(env)...)...)}, nil
	}})
	r.Register(actions.Action{Name: "compose.validate", Description: "Check a compose file and its environment without deploying anything: Docker Compose reads it, NimVor refuses options that give containers access to the host.", Timeout: 90 * time.Second, Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in ComposeRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		return ValidateCompose(ctx, env, in)
	}})
	r.Register(actions.Action{Name: "compose.list", Description: "The Compose applications, with how many of their services run.", Timeout: 90 * time.Second, Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		l, err := ListCompose(ctx, env)
		return map[string]any{"applications": l}, err
	}})
	r.Register(actions.Action{Name: "compose.status", Description: "One Compose application: its file, the names of its environment variables (never the values) and its services.", Timeout: 60 * time.Second, Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in composeNameRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		if err := projectOK(in.Name); err != nil {
			return nil, err
		}
		m, err := ownedBy(env, in.Name, in.TenantOwner)
		if err != nil {
			return nil, err
		}
		e, err := composeEngine(ctx, env)
		if err != nil {
			return nil, err
		}
		// A tenant sees the state of their application, not the file NimVor runs it from.
		return composeInfo(ctx, env, e, in.Name, m == nil || in.TenantOwner == "")
	}})
	r.Register(actions.Action{Name: "compose.logs", Description: "The last lines of a Compose application's output.", Timeout: 60 * time.Second, Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in composeNameRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		if err := projectOK(in.Name); err != nil {
			return nil, err
		}
		m, err := ownedBy(env, in.Name, in.TenantOwner)
		if err != nil {
			return nil, err
		}
		res, err := ComposeLogs(ctx, env, in.Name, in.Service, in.Tail, in.Since)
		if err != nil || m == nil {
			return res, err
		}
		return redactTenantLogs(env, in.Name, res), nil
	}})
	r.Register(actions.Action{Name: "compose.stats", Description: "State, health, restarts and use of the containers of one application, or of every tenant application.", Timeout: 90 * time.Second, Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in composeNameRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		// Only the administrator's side may ask about all of them.
		if in.Name != "" || in.TenantOwner != "" {
			if err := projectOK(in.Name); err != nil {
				return nil, err
			}
			if _, err := ownedBy(env, in.Name, in.TenantOwner); err != nil {
				return nil, err
			}
		}
		apps, err := ComposeStats(ctx, env, in.Name)
		if err != nil {
			return nil, err
		}
		return map[string]any{"apps": apps}, nil
	}})
	r.Register(actions.Action{Name: "compose.storage", Description: "How much each volume of a Compose application holds.", Timeout: 90 * time.Second, Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in composeNameRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		if err := projectOK(in.Name); err != nil {
			return nil, err
		}
		if _, err := ownedBy(env, in.Name, in.TenantOwner); err != nil {
			return nil, err
		}
		return ComposeStorage(ctx, env, in.Name)
	}})
	r.Register(actions.Action{Name: "compose.deploy", Mutating: true, Timeout: 30 * time.Second, Description: "Check, write and start a Compose application (a job); an update that fails goes back to the previous version.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in ComposeRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		if err := projectOK(in.Name); err != nil {
			return nil, err
		}
		if err := in.limits(); err != nil {
			return nil, err
		}
		if _, err := composeEngine(ctx, env); err != nil {
			return nil, err
		}
		j := env.Jobs.Start("compose.deploy", "compose:"+in.Name, func(ctx context.Context, log io.Writer) (any, error) {
			return DeployCompose(ctx, env, in, log)
		})
		return map[string]any{"job_id": j.ID}, nil
	}})
	for _, verb := range []string{"start", "stop", "restart", "update"} {
		verb := verb
		r.Register(actions.Action{Name: "compose." + verb, Mutating: true, Timeout: 30 * time.Second, Description: "Compose application: " + verb + " (a job).", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
			var in composeNameRequest
			if err := host.Decode(raw, &in); err != nil {
				return nil, err
			}
			if err := projectOK(in.Name); err != nil {
				return nil, err
			}
			if _, err := ownedBy(env, in.Name, in.TenantOwner); err != nil {
				return nil, err
			}
			j := env.Jobs.Start("compose."+verb, "compose:"+in.Name, func(ctx context.Context, log io.Writer) (any, error) {
				return ControlCompose(ctx, env, in.Name, verb, in.TenantOwner, log)
			})
			return map[string]any{"job_id": j.ID}, nil
		}})
	}
	r.Register(actions.Action{Name: "compose.remove", Mutating: true, Timeout: 30 * time.Second, Description: "Remove a Compose application's containers, networks and files (a job). Its volumes are kept unless volumes is set.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in composeNameRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		if err := projectOK(in.Name); err != nil {
			return nil, err
		}
		if _, err := ownedBy(env, in.Name, in.TenantOwner); err != nil {
			return nil, err
		}
		j := env.Jobs.Start("compose.remove", "compose:"+in.Name, func(ctx context.Context, log io.Writer) (any, error) {
			return RemoveCompose(ctx, env, in.Name, in.Volumes, in.TenantOwner, log)
		})
		return map[string]any{"job_id": j.ID}, nil
	}})
	r.Register(actions.Action{Name: "compose.transfer", Mutating: true, Description: "Give a tenant application to another account.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			Name  string `json:"name"`
			Owner string `json:"owner"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		return TransferCompose(env, in.Name, in.Owner)
	}})
	for verb, suspend := range map[string]bool{"suspend": true, "resume": false} {
		verb, suspend := verb, suspend
		r.Register(actions.Action{Name: "compose." + verb, Mutating: true, Timeout: 30 * time.Second, Description: "Tenant application: " + verb + " (a job). A suspended application is stopped and its owner cannot start it.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
			var in composeNameRequest
			if err := host.Decode(raw, &in); err != nil {
				return nil, err
			}
			if err := projectOK(in.Name); err != nil {
				return nil, err
			}
			if in.TenantOwner != "" {
				return nil, actions.Conflict("An account cannot suspend or resume applications.")
			}
			j := env.Jobs.Start("compose."+verb, "compose:"+in.Name, func(ctx context.Context, log io.Writer) (any, error) {
				return SuspendCompose(ctx, env, in.Name, suspend, log)
			})
			return map[string]any{"job_id": j.ID}, nil
		}})
	}
}
