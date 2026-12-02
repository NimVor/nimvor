package streammgr

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"os"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/validate"
	"github.com/NimVor/nimvor/agent/internal/webserver"
)

// Register adds the streaming actions.
func Register(r *actions.Registry, env *host.Env) {
	webserver.RegisterPanelSnippet("streams", ApacheSnippet)
	registerStats(r, env)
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
			"shoutcast_url": shoutcastURL, "proxy_ready": proxyReady(env),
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
			Mount     string `json:"mount"`
			Hostname  string `json:"hostname"`
			Port      int    `json:"port"`
			Format    string `json:"format"`
			Bitrate   int    `json:"bitrate_kbps"`
		}
		in.Listeners, in.Format, in.Bitrate = 100, "mp3", 128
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
		if in.Kind == Shoutcast {
			in.Mount = "/stream"
		} else if in.Mount == "" {
			in.Mount = "/live"
		}
		if err := validateMedia(in.Kind, in.Mount, in.Format, in.Bitrate); err != nil {
			return nil, host.Invalid(err)
		}
		in.Hostname = strings.ToLower(strings.TrimSpace(in.Hostname))
		if in.Hostname != "" {
			if err := validate.Domain("hostname", in.Hostname); err != nil {
				return nil, host.Invalid(err)
			}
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
		port := in.Port
		if port == 0 {
			var err error
			if port, err = nextPort(env, st); err != nil {
				return nil, err
			}
		} else if err := validatePort(env, st, Stream{Kind: in.Kind}, port); err != nil {
			return nil, host.Invalid(err)
		}
		prefix := "ic-"
		if in.Kind == Shoutcast {
			prefix = "sc-"
		}
		s := Stream{ID: prefix + randomHex(4), Kind: in.Kind, User: in.User, Name: in.Name, Port: port, Listeners: in.Listeners,
			Mount: in.Mount, Hostname: in.Hostname, Format: in.Format, Bitrate: in.Bitrate, Token: randomHex(8),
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
			return rollback("The stream did not start.", fmt.Errorf("%v\n%s", err, unitState(ctx, env, s)))
		}
		if err := confirmRunning(ctx, env, s); err != nil {
			return rollback("The stream's server started and stopped again.", err)
		}
		return withProxy(ctx, env, st, public(env, s)), nil
	}})

	r.Register(actions.Action{Name: "streams.logs", Description: "The last lines of a stream's own log (Icecast's error log, SHOUTcast's server log). Read-only; listener addresses (the access log) are never returned.", Handler: func(_ context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			ID    string `json:"id"`
			Lines int    `json:"lines"`
		}
		in.Lines = 100
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		if in.Lines < 1 || in.Lines > 500 {
			return nil, actions.InvalidParams("lines: 1 to 500")
		}
		s, err := find(env, in.ID)
		if err != nil {
			return nil, err
		}
		return map[string]any{"id": s.ID, "lines": tailLog(env, s, in.Lines)}, nil
	}})

	r.Register(actions.Action{Name: "streams.update", Mutating: true, Description: "Change a stream's name, listener limit, mount (Icecast), audio format, declared bitrate and/or give it new passwords (rotate_passwords); the stream restarts with the new file.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			ID        string    `json:"id"`
			Name      *string   `json:"name"`
			Listeners *int      `json:"max_listeners"`
			Mount     *string   `json:"mount"`
			Extra     *[]string `json:"extra_mounts"`
			Hostname  *string   `json:"hostname"`
			Port      *int      `json:"port"`
			Format    *string   `json:"format"`
			Bitrate   *int      `json:"bitrate_kbps"`
			Rotate    bool      `json:"rotate_passwords"`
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
		if in.Listeners == nil && in.Name == nil && in.Mount == nil && in.Hostname == nil && in.Port == nil && in.Extra == nil && in.Format == nil && in.Bitrate == nil && !in.Rotate {
			return nil, actions.InvalidParams("give something to change: name, max_listeners, mount, format, bitrate_kbps or rotate_passwords")
		}
		s := st.Streams[i]
		if in.Name != nil {
			if err := validateName(*in.Name); err != nil {
				return nil, host.Invalid(err)
			}
			s.Name = *in.Name
		}
		if in.Mount != nil && s.Kind == Icecast {
			s.Mount = *in.Mount
		}
		if in.Hostname != nil {
			h := strings.ToLower(strings.TrimSpace(*in.Hostname))
			if h != "" {
				if err := validate.Domain("hostname", h); err != nil {
					return nil, host.Invalid(err)
				}
			}
			s.Hostname = h
		}
		oldPort := s.Port
		if in.Port != nil && *in.Port != s.Port {
			if err := validatePort(env, st, s, *in.Port); err != nil {
				return nil, host.Invalid(err)
			}
			s.Port = *in.Port
		}
		if in.Extra != nil {
			s.ExtraMounts = append([]string{}, *in.Extra...)
		}
		if in.Format != nil {
			s.Format = *in.Format
		}
		if in.Bitrate != nil {
			s.Bitrate = *in.Bitrate
		}
		if err := validateMedia(s.Kind, s.Mount, s.Format, s.Bitrate); err != nil {
			return nil, host.Invalid(err)
		}
		if err := validateExtraMounts(s.Kind, s.Mount, s.ExtraMounts); err != nil {
			return nil, host.Invalid(err)
		}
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
		res := public(env, s)
		if s.Port != oldPort {
			res["old_ports"] = Stream{Kind: s.Kind, Port: oldPort}.Ports()
		}
		return withProxy(ctx, env, st, res), nil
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
		if in.Action != "stop" {
			// A service file written by an earlier version is brought up to date first.
			if err := refreshUnit(ctx, env, s); err != nil {
				return nil, actions.Failed("The stream's service file could not be updated.", err.Error())
			}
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
			return nil, actions.Failed("The stream did not "+in.Action+".", fmt.Sprintf("%v\n%s", err, unitState(ctx, env, s)))
		}
		if in.Action != "stop" {
			if err := confirmRunning(ctx, env, s); err != nil {
				return nil, actions.Failed("The stream's server started and stopped again.", err.Error())
			}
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
		return withProxy(ctx, env, st, map[string]any{"removed": s.ID, "ports": s.Ports()}), nil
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

// withProxy brings Nginx's stream addresses in line with st and adds the outcome to res. A failure does not undo the
// change: the stream still works on its own port; "proxy_error" says why its HTTPS address does not.
func withProxy(ctx context.Context, env *host.Env, st state, res map[string]any) map[string]any {
	ok, err := syncProxy(ctx, env, st)
	res["proxy_ready"] = ok
	if err != nil {
		res["proxy_error"] = err.Error()
	}
	return res
}

// proxyReady reports whether the panel's Nginx site serves the stream addresses.
func proxyReady(env *host.Env) bool {
	site, err := env.Root.ReadFile(siteFile(env))
	return err == nil && strings.Contains(string(site), proxyInclude) && env.Root.Exists(snippetFile())
}

// tailLog returns the last n lines of the stream's own log, reading at most the final 64 KB.
func tailLog(env *host.Env, s Stream, n int) []string {
	name := "/logs/error.log"
	if s.Kind == Shoutcast {
		name = "/sc_serv.log"
	}
	real, err := env.Root.Path(s.runDir() + name)
	if err != nil {
		return []string{}
	}
	f, err := os.Open(real)
	if err != nil {
		return []string{}
	}
	defer f.Close()
	const max = 64 << 10
	info, err := f.Stat()
	if err != nil {
		return []string{}
	}
	off := info.Size() - max
	if off < 0 {
		off = 0
	}
	buf := make([]byte, info.Size()-off)
	if _, err := f.ReadAt(buf, off); err != nil && err != io.EOF {
		return []string{}
	}
	lines := strings.Split(strings.TrimRight(string(buf), "\n"), "\n")
	if off > 0 && len(lines) > 0 {
		lines = lines[1:] // the first line is cut
	}
	if len(lines) > n {
		lines = lines[len(lines)-n:]
	}
	if len(lines) == 1 && lines[0] == "" {
		return []string{}
	}
	return lines
}

// confirmRunning checks that a service that was just started is still running a moment later: a streaming server
// that cannot read its configuration or open its port exits at once, which systemctl start does not report for a
// Type=simple service. On failure the error says what the service logged.
func confirmRunning(ctx context.Context, env *host.Env, s Stream) error {
	if env.Cfg.SimulateCommands {
		return nil
	}
	deadline := time.Now().Add(6 * time.Second)
	for time.Now().Before(deadline) {
		if env.UnitActive(ctx, s.Unit()) {
			select {
			case <-time.After(1500 * time.Millisecond):
			case <-ctx.Done():
				return ctx.Err()
			}
			if env.UnitActive(ctx, s.Unit()) {
				return nil
			}
			break
		}
		select {
		case <-time.After(250 * time.Millisecond):
		case <-ctx.Done():
			return ctx.Err()
		}
	}
	return fmt.Errorf("%s is not running.\n%s", s.Unit(), unitState(ctx, env, s))
}

// unitState is what the service says about itself: its state and the last lines of its log. Read-only; shown to the
// administrator with the failure.
func unitState(ctx context.Context, env *host.Env, s Stream) string {
	var b strings.Builder
	if out, _ := env.Runner.Run(ctx, "systemctl", "is-active", s.Unit()); len(out) > 0 {
		b.WriteString(s.Unit() + " is " + strings.TrimSpace(host.Output(out)) + ".\n")
	}
	if out, err := env.Runner.Run(ctx, "journalctl", "--no-pager", "-o", "cat", "-n", "15", "-u", s.Unit()); err == nil && len(out) > 0 {
		b.WriteString("Last lines of its log:\n" + strings.TrimSpace(host.Output(out)))
	}
	return b.String()
}

// refreshUnit rewrites the stream's service file when it differs from what this version would write, and tells systemd.
func refreshUnit(ctx context.Context, env *host.Env, s Stream) error {
	prog := s.program(env)
	if prog == "" {
		return nil // the program is gone: starting says so
	}
	want := s.unit(prog, env.AccountSlice(s.User))
	path := filepathJoin(env.M.UnitDir, s.Unit())
	if b, err := env.Root.ReadFile(path); err == nil && string(b) == want {
		return nil
	}
	set := env.Changes("stream-unit-" + s.ID)
	set.Write(path, []byte(want), 0o644, agentfs.RootOwner)
	if _, err := set.Apply(); err != nil {
		return err
	}
	return env.DaemonReload(ctx)
}
