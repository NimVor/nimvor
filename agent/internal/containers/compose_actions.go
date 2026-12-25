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
}

func registerCompose(r *actions.Registry, env *host.Env) {
	r.Register(actions.Action{Name: "container.free_ports", Description: "Free ports on 127.0.0.1 (from 20000), for applications that need a local port.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			Count int `json:"count"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		return map[string]any{"ports": FreePorts(in.Count)}, nil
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
		e, err := composeEngine(ctx, env)
		if err != nil {
			return nil, err
		}
		return composeInfo(ctx, env, e, in.Name, true)
	}})
	r.Register(actions.Action{Name: "compose.logs", Description: "The last lines of a Compose application's output.", Timeout: 60 * time.Second, Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in composeNameRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		return ComposeLogs(ctx, env, in.Name, in.Service, in.Tail, in.Since)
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
			j := env.Jobs.Start("compose."+verb, "compose:"+in.Name, func(ctx context.Context, log io.Writer) (any, error) {
				return ControlCompose(ctx, env, in.Name, verb, log)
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
		j := env.Jobs.Start("compose.remove", "compose:"+in.Name, func(ctx context.Context, log io.Writer) (any, error) {
			return RemoveCompose(ctx, env, in.Name, in.Volumes, log)
		})
		return map[string]any{"job_id": j.ID}, nil
	}})
}
