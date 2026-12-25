package containers

import (
	"context"
	"encoding/json"
	"io"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
)

type volnetRequest struct {
	Engine    string `json:"engine"`
	Name      string `json:"name"`
	Subnet    string `json:"subnet"`
	Internal  bool   `json:"internal"`
	Container string `json:"container"`
	File      string `json:"file"`
	Volume    string `json:"volume"`
	Overwrite bool   `json:"overwrite"`
	Image     string `json:"image"`
}

func registerVolumesNetworks(r *actions.Registry, env *host.Env) {
	get := func(raw json.RawMessage) (volnetRequest, Engine, error) {
		var in volnetRequest
		if err := host.Decode(raw, &in); err != nil {
			return in, Engine{}, err
		}
		e, err := engineRequest{Engine: in.Engine}.engine()
		return in, e, err
	}
	read := func(name, desc string, f func(context.Context, volnetRequest, Engine) (any, error)) {
		r.Register(actions.Action{Name: name, Description: desc, Timeout: 60 * time.Second, Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
			in, e, err := get(raw)
			if err != nil {
				return nil, err
			}
			return f(ctx, in, e)
		}})
	}
	write := func(name, desc string, f func(context.Context, volnetRequest, Engine) (any, error)) {
		r.Register(actions.Action{Name: name, Mutating: true, Description: desc, Timeout: 90 * time.Second, Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
			in, e, err := get(raw)
			if err != nil {
				return nil, err
			}
			return f(ctx, in, e)
		}})
	}
	job := func(name, desc string, check func(context.Context, volnetRequest, Engine) error, run func(context.Context, volnetRequest, Engine, io.Writer) (any, error)) {
		r.Register(actions.Action{Name: name, Mutating: true, Description: desc, Timeout: 30 * time.Second, Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
			in, e, err := get(raw)
			if err != nil {
				return nil, err
			}
			if err := ready(ctx, env, e); err != nil {
				return nil, err
			}
			if err := check(ctx, in, e); err != nil {
				return nil, err
			}
			j := env.Jobs.Start(name, "volume:"+in.Name+in.Volume, func(ctx context.Context, log io.Writer) (any, error) { return run(ctx, in, e, log) })
			return map[string]any{"job_id": j.ID}, nil
		}})
	}

	read("volume.list", "The volumes NimVor created, with the containers that use each and how many backups exist.", func(ctx context.Context, in volnetRequest, e Engine) (any, error) {
		l, err := ListVolumes(ctx, env, e)
		return map[string]any{"volumes": l}, err
	})
	read("volume.inspect", "One volume with its size.", func(ctx context.Context, in volnetRequest, e Engine) (any, error) {
		return InspectVolume(ctx, env, e, in.Name)
	})
	write("volume.create", "Create an empty volume labelled as NimVor's.", func(ctx context.Context, in volnetRequest, e Engine) (any, error) {
		return CreateVolume(ctx, env, e, in.Name)
	})
	write("volume.remove", "Delete a volume NimVor created and its data, when no container uses it.", func(ctx context.Context, in volnetRequest, e Engine) (any, error) {
		return RemoveVolume(ctx, env, e, in.Name)
	})
	job("volume.backup", "Archive a volume's files into a root-only backup (a job).", func(ctx context.Context, in volnetRequest, e Engine) error {
		_, err := InspectVolume(ctx, env, e, in.Name)
		return err
	}, func(ctx context.Context, in volnetRequest, e Engine, log io.Writer) (any, error) {
		return BackupVolume(ctx, env, e, in.Name, log)
	})
	job("volume.restore", "Unpack a backup into a new volume, or an existing one when overwriting is confirmed (a job).", func(ctx context.Context, in volnetRequest, e Engine) error {
		if !backupRe.MatchString(in.File) {
			return invalid("That is not a backup file name.")
		}
		if !volumeRe.MatchString(in.Volume) {
			return invalid("The volume name may use letters, digits, dots, dashes and underscores.")
		}
		return nil
	}, func(ctx context.Context, in volnetRequest, e Engine, log io.Writer) (any, error) {
		return RestoreVolume(ctx, env, e, RestoreRequest{Engine: in.Engine, File: in.File, Volume: in.Volume, Overwrite: in.Overwrite, Image: in.Image}, log)
	})
	r.Register(actions.Action{Name: "volume.backups", Description: "The volume backups on this server.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		return map[string]any{"backups": ListBackups(env)}, nil
	}})
	r.Register(actions.Action{Name: "volume.backup_remove", Mutating: true, Description: "Delete one volume backup file.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		in, _, _ := get(raw)
		if err := DeleteBackup(env, in.File); err != nil {
			return nil, err
		}
		return map[string]any{"removed": in.File}, nil
	}})

	read("network.list", "The runtime's networks; the ones NimVor created are marked.", func(ctx context.Context, in volnetRequest, e Engine) (any, error) {
		l, err := ListNetworks(ctx, env, e)
		return map[string]any{"networks": l}, err
	})
	read("network.inspect", "One network with the containers on it.", func(ctx context.Context, in volnetRequest, e Engine) (any, error) {
		if err := ready(ctx, env, e); err != nil {
			return nil, err
		}
		return oneNetwork(ctx, env, e, in.Name)
	})
	write("network.create", "Create a bridge network (optionally internal, with a private subnet) labelled as NimVor's.", func(ctx context.Context, in volnetRequest, e Engine) (any, error) {
		return CreateNetwork(ctx, env, e, in.Name, in.Subnet, in.Internal)
	})
	write("network.connect", "Connect a NimVor container to a NimVor network.", func(ctx context.Context, in volnetRequest, e Engine) (any, error) {
		return Attach(ctx, env, e, in.Name, in.Container, true)
	})
	write("network.disconnect", "Disconnect a NimVor container from a NimVor network.", func(ctx context.Context, in volnetRequest, e Engine) (any, error) {
		return Attach(ctx, env, e, in.Name, in.Container, false)
	})
	write("network.remove", "Remove a NimVor network when no container is attached.", func(ctx context.Context, in volnetRequest, e Engine) (any, error) {
		return RemoveNetwork(ctx, env, e, in.Name)
	})
}
