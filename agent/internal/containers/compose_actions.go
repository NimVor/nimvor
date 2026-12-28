package containers

import (
	"context"
	"encoding/json"
	"io"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
)

type composeNameRequest struct {
	// All asks compose.stats for every application, not only the tenant ones.
	All     bool   `json:"all"`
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
	// One of the application's own jobs: they run one after another.
	appJob := func(name, description string, fn func(ctx context.Context, in appBackupRequest, log io.Writer) (any, error)) {
		r.Register(actions.Action{Name: name, Mutating: true, Timeout: 30 * time.Second, Description: description, Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
			var in appBackupRequest
			if err := host.Decode(raw, &in); err != nil {
				return nil, err
			}
			if err := projectOK(in.Name); err != nil {
				return nil, err
			}
			if err := in.check(name); err != nil {
				return nil, err
			}
			if _, err := ownedBy(env, in.Name, in.TenantOwner); err != nil {
				return nil, err
			}
			if _, err := composeEngine(ctx, env); err != nil {
				return nil, err
			}
			j := env.Jobs.Start(name, "compose:"+in.Name, func(ctx context.Context, log io.Writer) (any, error) { return fn(ctx, in, log) })
			return map[string]any{"job_id": j.ID}, nil
		}})
	}
	appJob("compose.backup", "Back up a tenant application: its file, settings and volumes (a job).", func(ctx context.Context, in appBackupRequest, log io.Writer) (any, error) {
		b, err := backupApp(ctx, env, in.Name, in.TenantOwner, in.Kind, in.Keep, in.Caps, in.Meta, log)
		if err != nil || len(in.Targets) == 0 {
			return b, err
		}
		return PushBackup(ctx, env, in.Name, in.TenantOwner, b.File, in.Targets, log)
	})
	appJob("compose.backup_push", "Copy one application backup to the backup storages and check each copy (a job).", func(ctx context.Context, in appBackupRequest, log io.Writer) (any, error) {
		return PushBackup(ctx, env, in.Name, in.TenantOwner, in.File, in.Targets, log)
	})
	appJob("compose.restore", "Put a tenant application back as one of its backups has it, with a safety copy first (a job).", func(ctx context.Context, in appBackupRequest, log io.Writer) (any, error) {
		if len(in.Targets) > 0 {
			// The copy named is brought back first, if it is no longer on this server.
			if _, err := FetchBackup(ctx, env, in.Targets[0], in.Name, in.TenantOwner, in.File, log); err != nil {
				return nil, err
			}
		}
		return RestoreApp(ctx, env, in.Name, in.TenantOwner, in.File, log)
	})
	appJob("compose.upgrade", "Deploy a new version of a tenant application with a safety copy; files and data are put back if it fails (a job).", func(ctx context.Context, in appBackupRequest, log io.Writer) (any, error) {
		return UpgradeApp(ctx, env, in.Name, in.TenantOwner, in.YAML, log)
	})
	r.Register(actions.Action{Name: "compose.recover", Mutating: true, Timeout: 30 * time.Second, Description: "Create an application this server does not have from a copy in a backup storage (a job). Administrators only.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in appBackupRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		if err := projectOK(in.Name); err != nil {
			return nil, err
		}
		if in.TenantOwner != "" || !ownerRe.MatchString(in.Owner) || in.Limits == nil || !appBackupRe.MatchString(in.File) || len(in.Targets) != 1 {
			return nil, invalid("Recovery needs a storage, a backup, the account it goes to and its limits.")
		}
		if err := in.Targets[0].check(); err != nil {
			return nil, err
		}
		if _, err := composeEngine(ctx, env); err != nil {
			return nil, err
		}
		j := env.Jobs.Start("compose.recover", "compose:"+in.Name, func(ctx context.Context, log io.Writer) (any, error) {
			return RecoverApp(ctx, env, in.Targets[0], in.Name, in.File, in.Owner, *in.Limits, log)
		})
		return map[string]any{"job_id": j.ID}, nil
	}})
	r.Register(actions.Action{Name: "compose.remote_backups", Description: "The copies of application backups in one storage.", Timeout: 5 * time.Minute, Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in appBackupRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		if len(in.Targets) != 1 {
			return nil, invalid("Choose one storage.")
		}
		if err := in.Targets[0].check(); err != nil {
			return nil, err
		}
		if in.Name != "" || in.TenantOwner != "" {
			if err := projectOK(in.Name); err != nil {
				return nil, err
			}
			if _, err := ownedBy(env, in.Name, in.TenantOwner); err != nil {
				return nil, err
			}
		}
		list, unreadable, err := RemoteBackups(ctx, env, in.Targets[0], in.Name, in.TenantOwner)
		if err != nil {
			return nil, actions.Failed("The storage could not be read.", err.Error())
		}
		return map[string]any{"backups": list, "unreadable": unreadable}, nil
	}})
	r.Register(actions.Action{Name: "compose.backup_download", Description: "Read a chunk of an application backup (base64).", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in appBackupRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		if err := projectOK(in.Name); err != nil {
			return nil, err
		}
		if _, err := ownedBy(env, in.Name, in.TenantOwner); err != nil {
			return nil, err
		}
		return ReadAppBackup(env, in.Name, in.TenantOwner, in.File, in.Offset)
	}})
	r.Register(actions.Action{Name: "compose.backups", Description: "The application backups of one application, or of all.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in appBackupRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		if in.Name != "" || in.TenantOwner != "" {
			if err := projectOK(in.Name); err != nil {
				return nil, err
			}
			if _, err := ownedBy(env, in.Name, in.TenantOwner); err != nil {
				return nil, err
			}
		}
		return map[string]any{"backups": ListAppBackups(env, in.Name, in.TenantOwner)}, nil
	}})
	r.Register(actions.Action{Name: "compose.backup_remove", Mutating: true, Description: "Delete one application backup.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in appBackupRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		if err := projectOK(in.Name); err != nil {
			return nil, err
		}
		if _, err := ownedBy(env, in.Name, in.TenantOwner); err != nil {
			return nil, err
		}
		for _, t := range in.Targets {
			if err := t.check(); err != nil {
				return nil, err
			}
		}
		if err := RemoveAppBackup(env, in.Name, in.TenantOwner, in.File); err != nil {
			// A copy may outlive the backup on this server: it is removed below if it is the caller's.
			if len(in.Targets) == 0 {
				return nil, err
			}
		}
		var left []string
		for _, t := range in.Targets {
			if err := removeOwnCopy(ctx, env, t, in.Name, in.TenantOwner, in.File); err != nil {
				left = append(left, t.Name)
			}
		}
		if len(left) > 0 {
			return nil, actions.Failed("The backup was deleted here, but its copy could not be removed from: "+strings.Join(left, ", ")+".", "")
		}
		return map[string]any{"removed": in.File}, nil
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
		apps, err := ComposeStats(ctx, env, in.Name, in.All && in.Name == "" && in.TenantOwner == "")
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

type appBackupRequest struct {
	Name        string      `json:"name"`
	TenantOwner string      `json:"tenant_owner"`
	Kind        string      `json:"kind"`
	Keep        int         `json:"keep"`
	Caps        []BackupCap `json:"caps"`
	File        string      `json:"file"`
	YAML        string      `json:"yaml"`

	Targets []RemoteTarget    `json:"targets"`
	Meta    map[string]string `json:"meta"`
	Offset  int64             `json:"offset"`
	// Owner and Limits are for recovery: the account the application goes to.
	Owner  string        `json:"owner"`
	Limits *TenantLimits `json:"limits"`
}

// check refuses what the action cannot use before a job is started.
func (r appBackupRequest) check(action string) error {
	for _, t := range r.Targets {
		if err := t.check(); err != nil {
			return err
		}
	}
	if len(r.Targets) > 5 || len(r.Meta) > 20 {
		return invalid("Too many backup storages or details.")
	}
	for k, v := range r.Meta {
		if len(k) > 40 || len(v) > 2000 {
			return invalid("A backup detail is too long.")
		}
	}
	switch {
	case action == "compose.backup_push" && (!appBackupRe.MatchString(r.File) || len(r.Targets) == 0):
		return invalid("Choose a backup and where to copy it.")
	case action == "compose.backup" && r.Kind != backupManual && r.Kind != backupScheduled:
		return invalid("A backup is manual or scheduled.")
	case action == "compose.backup" && (r.Keep < 0 || r.Keep > 30 || len(r.Caps) == 0):
		return invalid("A backup needs the plan's backup space, and keeps at most 30 scheduled copies.")
	case action == "compose.restore" && !appBackupRe.MatchString(r.File):
		return invalid("That is not a backup file name.")
	case action == "compose.upgrade" && (r.YAML == "" || len(r.YAML) > 64<<10):
		return invalid("The new compose file is missing or too large.")
	}
	return nil
}
