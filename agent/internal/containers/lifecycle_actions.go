package containers

import (
	"context"
	"encoding/json"
	"io"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
)

type nameRequest struct {
	Engine  string `json:"engine"`
	Name    string `json:"name"`
	NewName string `json:"new_name"`
	Tail    int    `json:"tail"`
	Force   bool   `json:"force"`
}

func (r nameRequest) engine() (Engine, error) { return engineRequest{Engine: r.Engine}.engine() }

func registerLifecycle(r *actions.Registry, env *host.Env) {
	r.Register(actions.Action{Name: "container.list", Description: "The containers NimVor created on a runtime, with state, ports and limits. Environment values are never included.", Timeout: 60 * time.Second, Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in nameRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		e, err := in.engine()
		if err != nil {
			return nil, err
		}
		l, err := List(ctx, env, e)
		if err != nil {
			return nil, err
		}
		return map[string]any{"containers": l}, nil
	}})
	r.Register(actions.Action{Name: "container.inspect", Description: "One NimVor container in detail (environment variable names, mounts, published ports, health).", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in nameRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		e, err := in.engine()
		if err != nil {
			return nil, err
		}
		if err := ready(ctx, env, e); err != nil {
			return nil, err
		}
		return Inspect(ctx, env, e, in.Name)
	}})
	r.Register(actions.Action{Name: "container.logs", Description: "The last lines of a NimVor container's output.", Timeout: 60 * time.Second, Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in nameRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		e, err := in.engine()
		if err != nil {
			return nil, err
		}
		return Logs(ctx, env, e, in.Name, in.Tail)
	}})
	r.Register(actions.Action{Name: "container.create", Mutating: true, Description: "Create a container (and start it) from an image: ports on 127.0.0.1 unless public access is approved, no host access, environment through a root-only file (a job).", Timeout: 30 * time.Second, Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in CreateRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		e, err := engineRequest{Engine: in.Engine}.engine()
		if err != nil {
			return nil, err
		}
		if err := in.validate(); err != nil {
			return nil, err
		}
		if err := ready(ctx, env, e); err != nil {
			return nil, err
		}
		j := env.Jobs.Start("container.create", "container:"+in.Name, func(ctx context.Context, log io.Writer) (any, error) {
			return Create(ctx, env, e, in, log)
		})
		return map[string]any{"job_id": j.ID}, nil
	}})
	for _, verb := range []string{"start", "stop", "restart", "pause", "unpause"} {
		verb := verb
		r.Register(actions.Action{Name: "container." + verb, Mutating: true, Timeout: 90 * time.Second, Description: "Container " + verb + " (only containers NimVor created).", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
			var in nameRequest
			if err := host.Decode(raw, &in); err != nil {
				return nil, err
			}
			e, err := in.engine()
			if err != nil {
				return nil, err
			}
			return act(ctx, env, e, verb, in.Name)
		}})
	}
	r.Register(actions.Action{Name: "container.rename", Mutating: true, Description: "Rename a NimVor container.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in nameRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		e, err := in.engine()
		if err != nil {
			return nil, err
		}
		if !nameRe.MatchString(in.NewName) {
			return nil, invalid("The new name may use letters, digits, dots, dashes and underscores.")
		}
		if in.NewName == in.Name {
			return Inspect(ctx, env, e, in.Name)
		}
		if _, err := Inspect(ctx, env, e, in.NewName); err == nil {
			return nil, actions.Conflict("A container named " + in.NewName + " already exists.")
		}
		return act(ctx, env, e, "rename", in.Name, in.NewName)
	}})
	r.Register(actions.Action{Name: "container.remove", Mutating: true, Timeout: 90 * time.Second, Description: "Remove a NimVor container. Its volumes and data folders are kept; a running container needs force.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in nameRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		e, err := in.engine()
		if err != nil {
			return nil, err
		}
		if in.Force {
			return act(ctx, env, e, "rm", in.Name, "-f")
		}
		return act(ctx, env, e, "rm", in.Name)
	}})
}
