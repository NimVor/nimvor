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
	Keep    string   `json:"keep"`
	Engine  string   `json:"engine"`
	Name    string   `json:"name"`
	NewName string   `json:"new_name"`
	Tail    int      `json:"tail"`
	Since   string   `json:"since"`
	Names   []string `json:"names"`
	Force   bool     `json:"force"`
}

func (r nameRequest) engine() (Engine, error) { return engineRequest{Engine: r.Engine}.engine() }

type recreateRequest struct {
	Engine string `json:"engine"`
	Name   string `json:"name"`
	Changes
}

func registerLifecycle(r *actions.Registry, env *host.Env) {
	r.Register(actions.Action{Name: "container.plan", Description: "Check what creating a container would do (name, ports, storage, network, image) without changing anything.", Timeout: 60 * time.Second, Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in CreateRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		e, err := engineRequest{Engine: in.Engine}.engine()
		if err != nil {
			return nil, err
		}
		return PlanCreate(ctx, env, e, in), nil
	}})
	r.Register(actions.Action{Name: "container.recreate", Mutating: true, Timeout: 30 * time.Second, Description: "Replace a NimVor container by a new one with the same data and environment and the changes asked for (newer image, ports, network, restart policy, limits); the old one is put back if the new one fails (a job).", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in recreateRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		e, err := engineRequest{Engine: in.Engine}.engine()
		if err != nil {
			return nil, err
		}
		if _, err := Inspect(ctx, env, e, in.Name); err != nil {
			return nil, err
		}
		j := env.Jobs.Start("container.recreate", "container:"+in.Name, func(ctx context.Context, log io.Writer) (any, error) {
			return Recreate(ctx, env, e, in.Name, in.Changes, log)
		})
		return map[string]any{"job_id": j.ID}, nil
	}})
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
	r.Register(actions.Action{Name: "container.stats", Description: "CPU, memory, network and disk use of the running NimVor containers (all, or the names given), sampled once.", Timeout: 60 * time.Second, Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in nameRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		e, err := in.engine()
		if err != nil {
			return nil, err
		}
		names := in.Names
		if in.Name != "" {
			names = []string{in.Name}
		}
		for _, n := range names {
			if !nameRe.MatchString(n) {
				return nil, invalid("That is not a container name.")
			}
		}
		st, err := Stats(ctx, env, e, names)
		if err != nil {
			return nil, err
		}
		return map[string]any{"stats": st}, nil
	}})
	r.Register(actions.Action{Name: "container.overview", Description: "The Containers dashboard for a runtime: counts by state, health, what the running containers use, and disk use.", Timeout: 90 * time.Second, Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in nameRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		e, err := in.engine()
		if err != nil {
			return nil, err
		}
		return BuildOverview(ctx, env, e)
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
		return Logs(ctx, env, e, in.Name, in.Tail, in.Since)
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
	r.Register(actions.Action{Name: "container.recover", Mutating: true, Timeout: 2 * time.Minute, Description: "After an interrupted replacement, keep the current container or the one set aside as <name>-old and remove the other.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in nameRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		e, err := in.engine()
		if err != nil {
			return nil, err
		}
		return Recover(ctx, env, e, in.Name, in.Keep)
	}})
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

type imageRequest struct {
	Engine string `json:"engine"`
	Image  string `json:"image"`
	Term   string `json:"term"`
}

func (r imageRequest) engine() (Engine, error) { return engineRequest{Engine: r.Engine}.engine() }

func registerImages(r *actions.Registry, env *host.Env) {
	get := func(raw json.RawMessage) (imageRequest, Engine, error) {
		var in imageRequest
		if err := host.Decode(raw, &in); err != nil {
			return in, Engine{}, err
		}
		e, err := in.engine()
		return in, e, err
	}
	r.Register(actions.Action{Name: "image.list", Description: "The images in a container runtime's store, with the NimVor containers that use each.", Timeout: 60 * time.Second, Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		_, e, err := get(raw)
		if err != nil {
			return nil, err
		}
		l, err := ListImages(ctx, env, e)
		if err != nil {
			return nil, err
		}
		return map[string]any{"images": l}, nil
	}})
	r.Register(actions.Action{Name: "image.inspect", Description: "One image: tags, digests, size, architecture and the containers that use it.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		in, e, err := get(raw)
		if err != nil {
			return nil, err
		}
		return InspectImage(ctx, env, e, in.Image)
	}})
	r.Register(actions.Action{Name: "image.search", Description: "Search the runtime's default registry for images.", Timeout: 60 * time.Second, Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		in, e, err := get(raw)
		if err != nil {
			return nil, err
		}
		return Search(ctx, env, e, in.Term)
	}})
	r.Register(actions.Action{Name: "image.pull", Mutating: true, Timeout: 30 * time.Second, Description: "Download an image (a job). Running containers keep the image they were created from.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		in, e, err := get(raw)
		if err != nil {
			return nil, err
		}
		if err := checkRef(in.Image); err != nil {
			return nil, err
		}
		if err := ready(ctx, env, e); err != nil {
			return nil, err
		}
		j := env.Jobs.Start("image.pull", "image:"+in.Image, func(ctx context.Context, log io.Writer) (any, error) {
			return Pull(ctx, env, e, in.Image, log)
		})
		return map[string]any{"job_id": j.ID}, nil
	}})
	r.Register(actions.Action{Name: "image.remove", Mutating: true, Timeout: 90 * time.Second, Description: "Remove one image that no container uses.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		in, e, err := get(raw)
		if err != nil {
			return nil, err
		}
		return RemoveImage(ctx, env, e, in.Image)
	}})
	r.Register(actions.Action{Name: "image.prune", Mutating: true, Timeout: 120 * time.Second, Description: "Remove images that have no name and no container. Named images are never removed.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		_, e, err := get(raw)
		if err != nil {
			return nil, err
		}
		return PruneImages(ctx, env, e)
	}})
}
