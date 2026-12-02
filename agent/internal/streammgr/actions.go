package streammgr

import (
	"context"
	"encoding/json"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/validate"
)

// Register adds the streaming actions.
func Register(r *actions.Registry, env *host.Env) {
	r.Register(actions.Action{Name: "streams.status", Description: "Streaming servers: whether Icecast and SHOUTcast are installed, and every stream with its account, port and whether it runs (read-only; no passwords).", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		st := load(env)
		list := make([]map[string]any, 0, len(st.Streams))
		for _, s := range st.Streams {
			list = append(list, public(env, s))
		}
		return map[string]any{
			"icecast_installed":   icecastBin(env) != "",
			"shoutcast_installed": ShoutcastInstalled(env),
			"streams":             list,
			"port_first":          PortFirst, "port_last": PortLast,
			"max_per_account": MaxPerAccount, "hostname": hostName(env),
			"shoutcast_url": shoutcastURL,
		}, nil
	}})

	r.Register(actions.Action{Name: "streams.secrets", Description: "The passwords of one stream (for the broadcasting software and the server's administration page). Read-only; the panel shows them to the people allowed to manage the stream and records that it did.", Handler: func(_ context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			ID string `json:"id"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		s, err := find(env, in.ID)
		if err != nil {
			return nil, err
		}
		return map[string]any{"id": s.ID, "source_password": s.SourcePassword, "admin_password": s.AdminPassword}, nil
	}})

	r.Register(actions.Action{Name: "streams.install_shoutcast", Mutating: true, Description: "Download SHOUTcast DNAS from shoutcast.com (https only, size-limited, only the server program is unpacked) into /opt/nimvor-shoutcast. SHOUTcast is proprietary software under its own licence: confirm_licence must be true.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			ConfirmLicence bool `json:"confirm_licence"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		if !in.ConfirmLicence {
			return nil, actions.InvalidParams("confirm_licence: SHOUTcast DNAS is proprietary software; confirm that you accept its licence from shoutcast.com.")
		}
		return installShoutcast(ctx, env)
	}})

	r.Register(actions.Action{Name: "streams.create", Mutating: true, Description: "Create a streaming server (Icecast or SHOUTcast) for a website account: its own port, passwords, listener limit, configuration file and systemd service running as the account, started at once.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			Kind      string `json:"kind"`
			User      string `json:"user"`
			Name      string `json:"name"`
			Listeners int    `json:"max_listeners"`
		}
		in.Listeners = 100
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		if in.Kind != Icecast && in.Kind != Shoutcast {
			return nil, actions.InvalidParams("kind: icecast or shoutcast")
		}
		if err := validate.Username("user", in.User); err != nil {
			return nil, host.Invalid(err)
		}
		if err := validateName(in.Name); err != nil {
			return nil, host.Invalid(err)
		}
		if err := validateListeners(in.Listeners); err != nil {
			return nil, host.Invalid(err)
		}
		cred, _, err := env.Credential(in.User)
		if err != nil {
			return nil, actions.InvalidParams("user: " + err.Error())
		}
		mu.Lock()
		defer mu.Unlock()
		st := load(env)
		if len(st.Streams) >= MaxTotal {
			return nil, actions.Conflict("This server already runs the most streams it allows.")
		}
		n := 0
		for _, s := range st.Streams {
			if s.User == in.User {
				n++
			}
		}
		if n >= MaxPerAccount {
			return nil, actions.Conflict("This account already has the most streams it may have.")
		}
		port, err := nextPort(env, st)
		if err != nil {
			return nil, err
		}
		prefix := "ic-"
		if in.Kind == Shoutcast {
			prefix = "sc-"
		}
		s := Stream{ID: prefix + randomHex(4), Kind: in.Kind, User: in.User, Name: in.Name, Port: port, Listeners: in.Listeners,
			SourcePassword: randomHex(12), AdminPassword: randomHex(12)}
		prog := s.program(env)
		if prog == "" {
			if in.Kind == Shoutcast {
				return nil, actions.Conflict("SHOUTcast is not installed. Install it first.")
			}
			return nil, actions.Conflict("Icecast is not installed. Install it first.")
		}
		set := env.Changes("stream-" + s.ID)
		set.Mkdir(confDir, 0o755, agentfs.RootOwner)
		set.Mkdir(dataDir, 0o711, agentfs.RootOwner)
		set.Mkdir(s.runDir(), 0o750, agentfs.Owner{UID: int(cred.UID), GID: int(cred.GID)})
		set.Mkdir(s.runDir()+"/logs", 0o750, agentfs.Owner{UID: int(cred.UID), GID: int(cred.GID)})
		set.Write(s.confPath(), []byte(s.config(env, hostName(env))), 0o640, agentfs.Owner{UID: 0, GID: int(cred.GID)})
		set.Write(filepathJoin(env.M.UnitDir, s.Unit()), []byte(s.unit(prog, env.AccountSlice(s.User))), 0o644, agentfs.RootOwner)
		st.Streams = append(st.Streams, s)
		stageState(env, set, st)
		a, err := set.Apply()
		if err != nil {
			return nil, host.FailWithValidation("The stream was not created", err)
		}
		rollback := func(msg string, cause error) (any, error) {
			_ = env.Systemctl(ctx, "stop", s.Unit())
			_ = env.Systemctl(ctx, "disable", s.Unit())
			_ = a.Rollback()
			_ = env.DaemonReload(ctx)
			return nil, actions.Failed(msg, cause.Error())
		}
		if err := env.DaemonReload(ctx); err != nil {
			return rollback("systemd rejected the stream's service.", err)
		}
		if err := env.Systemctl(ctx, "enable", s.Unit()); err != nil {
			return rollback("The stream could not be enabled.", err)
		}
		if err := env.Systemctl(ctx, "restart", s.Unit()); err != nil {
			return rollback("The stream did not start. Check its log.", err)
		}
		return public(env, s), nil
	}})

	r.Register(actions.Action{Name: "streams.update", Mutating: true, Description: "Change a stream's listener limit and/or give it new passwords (rotate_passwords); the stream restarts with the new file.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			ID        string `json:"id"`
			Listeners *int   `json:"max_listeners"`
			Rotate    bool   `json:"rotate_passwords"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		mu.Lock()
		defer mu.Unlock()
		st := load(env)
		i, ok := st.find(in.ID)
		if !ok {
			return nil, actions.NotFound("There is no stream " + in.ID + ".")
		}
		if in.Listeners == nil && !in.Rotate {
			return nil, actions.InvalidParams("give max_listeners and/or rotate_passwords")
		}
		s := st.Streams[i]
		if in.Listeners != nil {
			if err := validateListeners(*in.Listeners); err != nil {
				return nil, host.Invalid(err)
			}
			s.Listeners = *in.Listeners
		}
		if in.Rotate {
			s.SourcePassword, s.AdminPassword = randomHex(12), randomHex(12)
		}
		cred, _, err := env.Credential(s.User)
		if err != nil {
			return nil, actions.Failed("The stream's account is no longer usable.", err.Error())
		}
		st.Streams[i] = s
		set := env.Changes("stream-update-" + s.ID)
		set.Write(s.confPath(), []byte(s.config(env, hostName(env))), 0o640, agentfs.Owner{UID: 0, GID: int(cred.GID)})
		stageState(env, set, st)
		a, err := set.Apply()
		if err != nil {
			return nil, host.FailWithValidation("The stream was not changed", err)
		}
		if env.UnitActive(ctx, s.Unit()) {
			if err := env.Systemctl(ctx, "restart", s.Unit()); err != nil {
				_ = a.Rollback()
				_ = env.Systemctl(ctx, "restart", s.Unit())
				return nil, actions.Failed("The stream did not restart with the change. The previous settings were restored.", err.Error())
			}
		}
		return public(env, s), nil
	}})

	r.Register(actions.Action{Name: "streams.control", Mutating: true, Description: "Start, stop or restart a stream (stop also keeps it from starting at boot).", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			ID     string `json:"id"`
			Action string `json:"action"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		s, err := find(env, in.ID)
		if err != nil {
			return nil, err
		}
		switch in.Action {
		case "start":
			if err := env.Systemctl(ctx, "enable", s.Unit()); err != nil {
				return nil, actions.Failed("The stream could not be enabled.", err.Error())
			}
			err = env.Systemctl(ctx, "start", s.Unit())
		case "restart":
			err = env.Systemctl(ctx, "restart", s.Unit())
		case "stop":
			_ = env.Systemctl(ctx, "disable", s.Unit())
			err = env.Systemctl(ctx, "stop", s.Unit())
		default:
			return nil, actions.InvalidParams("action: start, stop or restart")
		}
		if err != nil {
			return nil, actions.Failed("The stream did not "+in.Action+". Check its log.", err.Error())
		}
		return public(env, s), nil
	}})

	r.Register(actions.Action{Name: "streams.remove", Mutating: true, Description: "Stop and delete a stream: its service, configuration and logs. The listeners' port is not touched in the firewall.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			ID string `json:"id"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		mu.Lock()
		defer mu.Unlock()
		st := load(env)
		i, ok := st.find(in.ID)
		if !ok {
			return nil, actions.NotFound("There is no stream " + in.ID + ".")
		}
		s := st.Streams[i]
		_ = env.Systemctl(ctx, "stop", s.Unit())
		_ = env.Systemctl(ctx, "disable", s.Unit())
		st.Streams = append(st.Streams[:i], st.Streams[i+1:]...)
		set := env.Changes("stream-remove-" + s.ID)
		set.Remove(filepathJoin(env.M.UnitDir, s.Unit()))
		set.Remove(s.confPath())
		// Files only: the account's (then empty) folders stay, as the changeset removes no directories.
		for _, d := range []string{s.runDir(), s.runDir() + "/logs"} {
			if entries, err := env.Root.ReadDir(d); err == nil {
				for _, e := range entries {
					if !e.IsDir() {
						set.Remove(d + "/" + e.Name())
					}
				}
			}
		}
		stageState(env, set, st)
		if _, err := set.Apply(); err != nil {
			return nil, host.FailWithValidation("The stream was not removed", err)
		}
		_ = env.DaemonReload(ctx)
		return map[string]any{"removed": s.ID, "ports": s.Ports()}, nil
	}})
}

func find(env *host.Env, id string) (Stream, error) {
	if !idRe.MatchString(id) {
		return Stream{}, actions.InvalidParams("id: not a stream id")
	}
	st := load(env)
	i, ok := st.find(id)
	if !ok {
		return Stream{}, actions.NotFound("There is no stream " + id + ".")
	}
	return st.Streams[i], nil
}

func filepathJoin(parts ...string) string { return strings.Join(parts, "/") }
