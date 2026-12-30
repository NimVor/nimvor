package containers

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"path/filepath"
	"reflect"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// containerConfig is what a container was created with, read back in full (the environment values included: they
// stay inside the agent and only go into a root-only file for the new container).
type containerConfig struct {
	Name string `json:"Name"`
	ID   string `json:"Id"`
	// the image this container was created from
	Config struct {
		Image       string            `json:"Image"`
		Env         []string          `json:"Env"`
		Cmd         []string          `json:"Cmd"`
		Entrypoint  json.RawMessage   `json:"Entrypoint"`
		WorkingDir  string            `json:"WorkingDir"`
		User        string            `json:"User"`
		Hostname    string            `json:"Hostname"`
		Labels      map[string]string `json:"Labels"`
		Healthcheck *struct {
			Test     []string `json:"Test"`
			Interval int64    `json:"Interval"`
			Timeout  int64    `json:"Timeout"`
			Retries  int      `json:"Retries"`
		} `json:"Healthcheck"`
	} `json:"Config"`
	State struct {
		Running bool `json:"Running"`
	} `json:"State"`
	HostConfig struct {
		RestartPolicy struct {
			Name              string `json:"Name"`
			MaximumRetryCount int    `json:"MaximumRetryCount"`
		} `json:"RestartPolicy"`
		Memory       int64                                          `json:"Memory"`
		NanoCpus     int64                                          `json:"NanoCpus"`
		NetworkMode  string                                         `json:"NetworkMode"`
		SecurityOpt  []string                                       `json:"SecurityOpt"`
		PortBindings map[string][]struct{ HostIp, HostPort string } `json:"PortBindings"`
	} `json:"HostConfig"`
	NetworkSettings struct {
		Networks map[string]json.RawMessage `json:"Networks"`
	} `json:"NetworkSettings"`
	Mounts []struct {
		Type        string `json:"Type"`
		Name        string `json:"Name"`
		Source      string `json:"Source"`
		Destination string `json:"Destination"`
		RW          bool   `json:"RW"`
	} `json:"Mounts"`
}

// imageConfig is what an image sets by itself.
type imageConfig struct {
	Config struct {
		Env         []string        `json:"Env"`
		Cmd         []string        `json:"Cmd"`
		Entrypoint  json.RawMessage `json:"Entrypoint"`
		WorkingDir  string          `json:"WorkingDir"`
		User        string          `json:"User"`
		Healthcheck *struct {
			Test []string `json:"Test"`
		} `json:"Healthcheck"`
	} `json:"Config"`
}

func stringList(raw json.RawMessage) []string {
	if len(raw) == 0 || string(raw) == "null" {
		return nil
	}
	var l []string
	if json.Unmarshal(raw, &l) == nil {
		return l
	}
	var s string
	if json.Unmarshal(raw, &s) == nil && s != "" {
		return []string{s}
	}
	return nil
}

func readConfig(ctx context.Context, env *host.Env, e Engine, name string) (containerConfig, error) {
	b, err := env.Runner.Run(ctx, e.ID, "inspect", "--format", "{{json .}}", "--", name)
	var c containerConfig
	if err != nil && len(b) == 0 {
		return c, friendly("Could not read the container.", host.Output(b), err)
	}
	if l := lines(b); len(l) == 0 || json.Unmarshal([]byte(l[0]), &c) != nil {
		return c, actions.NotFound("There is no container named " + name + ".")
	}
	return c, nil
}

func readImageConfig(ctx context.Context, env *host.Env, e Engine, ref string) (imageConfig, error) {
	b, err := env.Runner.Run(ctx, e.ID, "image", "inspect", "--format", "{{json .}}", "--", ref)
	var c imageConfig
	if err != nil && len(b) == 0 {
		return c, friendly("Could not read the image.", host.Output(b), err)
	}
	if l := lines(b); len(l) == 0 || json.Unmarshal([]byte(l[0]), &c) != nil {
		return c, actions.NotFound("The image " + ref + " is not on this server.")
	}
	return c, nil
}

// request rebuilds the creation request of a container. What the image sets by itself is left out, so a new image's own
// settings apply when the image is changed; only what the container's owner chose is carried over.
func (c containerConfig) request(engine, name string, img imageConfig) (CreateRequest, []string, error) {
	r := CreateRequest{Engine: engine, Name: name, Image: c.Config.Image, Owner: c.Config.Labels["nimvor.owner"], Site: c.Config.Labels["nimvor.site"], Start: c.State.Running}
	var notes []string
	imgEnv := map[string]bool{}
	for _, e := range img.Config.Env {
		imgEnv[e] = true
	}
	for _, e := range c.Config.Env {
		if n, v, ok := strings.Cut(e, "="); ok && !imgEnv[e] && n != "" {
			r.Env = append(r.Env, EnvVar{Name: n, Value: v})
		}
	}
	ep, imgEp := stringList(c.Config.Entrypoint), stringList(img.Config.Entrypoint)
	cmd := c.Config.Cmd
	switch {
	case !reflect.DeepEqual(ep, imgEp) && len(ep) > 0:
		r.Entrypoint = ep[0]
		r.Command = append(append([]string{}, ep[1:]...), cmd...)
	case !reflect.DeepEqual(cmd, img.Config.Cmd):
		r.Command = cmd
	}
	if c.Config.WorkingDir != img.Config.WorkingDir {
		r.WorkDir = c.Config.WorkingDir
	}
	if c.Config.User != img.Config.User {
		r.User = c.Config.User
	}
	if hc := c.Config.Healthcheck; hc != nil && len(hc.Test) == 2 && hc.Test[0] == "CMD-SHELL" && (img.Config.Healthcheck == nil || !reflect.DeepEqual(img.Config.Healthcheck.Test, hc.Test)) {
		h := &Health{Command: hc.Test[1], Retries: hc.Retries}
		if hc.Interval > 0 {
			h.Interval = strconv.FormatInt(hc.Interval/int64(time.Second), 10) + "s"
		}
		if hc.Timeout > 0 {
			h.Timeout = strconv.FormatInt(hc.Timeout/int64(time.Second), 10) + "s"
		}
		r.Health = h
	}
	r.Restart = c.HostConfig.RestartPolicy.Name
	if r.Restart == "on-failure" && c.HostConfig.RestartPolicy.MaximumRetryCount > 0 {
		r.Restart += ":" + strconv.Itoa(c.HostConfig.RestartPolicy.MaximumRetryCount)
	}
	if r.Restart == "" {
		r.Restart = "no"
	}
	if c.HostConfig.NanoCpus > 0 {
		r.CPUs = strconv.FormatFloat(float64(c.HostConfig.NanoCpus)/1e9, 'f', -1, 64)
	}
	if c.HostConfig.Memory > 0 {
		r.Memory = strconv.FormatInt(c.HostConfig.Memory>>20, 10) + "m"
	}
	if nm := c.HostConfig.NetworkMode; nm != "" && nm != "default" && nm != "bridge" {
		r.Network = nm
	}
	r.AllowEscalation = true
	for _, o := range c.HostConfig.SecurityOpt {
		if strings.HasPrefix(o, "no-new-privileges") {
			r.AllowEscalation = false
		}
	}
	for port, binds := range c.HostConfig.PortBindings {
		cp, proto, _ := strings.Cut(port, "/")
		cn, _ := strconv.Atoi(cp)
		for _, b := range binds {
			hp, _ := strconv.Atoi(b.HostPort)
			ip := b.HostIp
			if ip == "" {
				ip = "0.0.0.0"
			}
			r.Ports = append(r.Ports, PortMap{HostIP: ip, HostPort: hp, ContainerPort: cn, Proto: proto})
		}
	}
	sort.Slice(r.Ports, func(a, b int) bool { return r.Ports[a].HostPort < r.Ports[b].HostPort })
	prefix := execx.ContainerDataDir + "/" + name + "/"
	for _, m := range c.Mounts {
		switch {
		case m.Type == "volume" && regexp.MustCompile(`^[0-9a-f]{64}$`).MatchString(m.Name):
			return r, nil, actions.Failed("This container keeps data in an unnamed volume ("+m.Destination+"), which a new container would not get. It was not recreated.", "")
		case m.Type == "volume":
			r.Mounts = append(r.Mounts, Mount{Source: m.Name, Target: m.Destination, ReadOnly: !m.RW})
		case m.Type == "bind" && strings.HasPrefix(m.Source, prefix):
			r.Mounts = append(r.Mounts, Mount{Source: "data:" + strings.TrimPrefix(m.Source, prefix), Target: m.Destination, ReadOnly: !m.RW})
		default:
			return r, nil, actions.Failed("This container has storage NimVor did not set up ("+m.Destination+"). It was not recreated.", "")
		}
	}
	labels := map[string]string{}
	for k, v := range c.Config.Labels {
		if !strings.HasPrefix(k, "nimvor.") && !strings.HasPrefix(k, "org.opencontainers.") && !strings.HasPrefix(k, "com.docker.") && labelKey.MatchString(k) {
			labels[k] = v
		}
	}
	if len(labels) > 0 {
		r.Labels = labels
	}
	for n := range c.NetworkSettings.Networks {
		if n != "bridge" && n != c.HostConfig.NetworkMode && n != "default" {
			notes = append(notes, n)
		}
	}
	sort.Strings(notes)
	return r, notes, nil
}

// Changes are what a recreation may alter; empty fields keep what the container has.
type Changes struct {
	Image       string    `json:"image"`
	Ports       []PortMap `json:"ports"`
	SetPorts    bool      `json:"set_ports"`
	Network     *string   `json:"network"`
	Restart     string    `json:"restart"`
	CPUs        *string   `json:"cpus"`
	Memory      *string   `json:"memory"`
	Pull        bool      `json:"pull"`
	AllowPublic bool      `json:"allow_public"`
}

func (r *CreateRequest) apply(ch Changes) {
	if ch.Image != "" {
		r.Image = ch.Image
	}
	if ch.SetPorts {
		r.Ports = ch.Ports
	}
	if ch.Network != nil {
		r.Network = *ch.Network
	}
	if ch.Restart != "" {
		r.Restart = ch.Restart
	}
	if ch.CPUs != nil {
		r.CPUs = *ch.CPUs
	}
	if ch.Memory != nil {
		r.Memory = *ch.Memory
	}
	r.AllowPublic = ch.AllowPublic
}

// Recreate replaces a container by a new one with the same settings, data and environment and the changes asked for
// (a newer image, other ports, network, restart policy or limits). The old container is stopped and renamed, not
// deleted, until the new one runs; if the new one fails, it is removed and the old one is put back and started again.
// Volumes are never touched.
func Recreate(ctx context.Context, env *host.Env, e Engine, name string, ch Changes, log io.Writer) (any, error) {
	if err := ready(ctx, env, e); err != nil {
		return nil, err
	}
	old, err := Inspect(ctx, env, e, name)
	if err != nil {
		return nil, err
	}
	if len(name) > 56 {
		return nil, invalid("This container's name is too long to be replaced safely (56 characters at most).")
	}
	cfg, err := readConfig(ctx, env, e, name)
	if err != nil {
		return nil, err
	}
	wasRunning := cfg.State.Running
	imgBefore := old.ImageID
	if ch.Image != "" {
		if err := checkRef(ch.Image); err != nil {
			return nil, err
		}
	}
	target := cfg.Config.Image
	if ch.Image != "" {
		target = ch.Image
	}
	if ch.Pull || ch.Image != "" {
		if list, _ := inspectImages(ctx, env, e, []string{target}); len(list) == 0 || ch.Pull {
			fmt.Fprintf(log, "Downloading %s\n", target)
			if out, err := env.Runner.RunWith(ctx, e.ID, execx.Opts{Output: log, Timeout: -1}, "pull", "--", target); err != nil {
				return nil, actions.Failed(msg(friendly("The image could not be downloaded.", host.Output(out), err))+" The container was not changed.", shorten(host.Output(out), err))
			}
		}
	}
	img, err := readImageConfig(ctx, env, e, cfg.Config.Image)
	if err != nil {
		// The image the container came from may be gone (replaced by a newer pull); its settings are then those of the new one.
		if img, err = readImageConfig(ctx, env, e, target); err != nil {
			return nil, err
		}
	}
	req, extraNets, err := cfg.request(e.ID, name, img)
	if err != nil {
		return nil, err
	}
	req.apply(ch)
	if err := req.validate(); err != nil {
		return nil, err
	}
	if err := ensureVolumes(ctx, env, e, req); err != nil {
		return nil, err
	}
	if err := checkNetwork(ctx, env, e, req.Network); err != nil {
		return nil, err
	}
	// Ports the old container holds are free once it is stopped; any other clash is a refusal now.
	held := map[int]bool{}
	for _, p := range old.Ports {
		held[p.HostPort] = true
	}
	for _, p := range req.Ports {
		if !held[p.HostPort] {
			if err := portFree(p); err != nil {
				return nil, err
			}
		}
	}
	backup := name + "-old"
	if existing, _ := inspectMany(ctx, env, e, []string{backup}); len(existing) > 0 {
		return nil, actions.Conflict("A container named " + backup + " is left over from an earlier replacement. Look at it and remove it first.")
	}
	sweepEnvFiles(env)
	envFile := ""
	if len(req.Env) > 0 {
		envFile = filepath.Join(execx.ContainerEnvDir, randHex(16)+".env")
		var b strings.Builder
		for _, v := range req.Env {
			b.WriteString(v.Name + "=" + v.Value + "\n")
		}
		if _, err := env.Writer.MkdirAll(execx.ContainerEnvDir, 0o700, agentfs.RootOwner); err != nil {
			return nil, actions.Failed("Could not prepare the environment file.", err.Error())
		}
		if _, err := env.Writer.WriteFile(envFile, []byte(b.String()), 0o600, agentfs.RootOwner); err != nil {
			return nil, actions.Failed("Could not write the environment file.", err.Error())
		}
		defer env.Writer.Remove(envFile)
	}

	run := func(args ...string) ([]byte, error) {
		return env.Runner.RunWith(ctx, e.ID, execx.Opts{Output: log, Timeout: -1}, args...)
	}
	bg := context.Background()
	rollback := func(cause error) (any, error) {
		fmt.Fprintf(log, "Putting %s back\n", name)
		env.Runner.Run(bg, e.ID, "rm", "-f", "--", name)
		if out, err := env.Runner.Run(bg, e.ID, "rename", "--", backup, name); err != nil {
			return nil, actions.Failed("The replacement failed and the old container could not be put back under its name. It is still there as "+backup+".", shorten(host.Output(out), err)+" | "+cause.Error())
		}
		if wasRunning {
			env.Runner.Run(bg, e.ID, "start", "--", name)
		}
		var ae *actions.Error
		if errors.As(cause, &ae) {
			return nil, actions.Failed("The container was not changed: "+ae.Message, ae.Details)
		}
		return nil, actions.Failed("The container was not changed: "+cause.Error(), "")
	}

	if wasRunning {
		fmt.Fprintf(log, "Stopping %s\n", name)
		if out, err := run("stop", "--", name); err != nil {
			return nil, friendly("The container could not be stopped, so it was not changed.", host.Output(out), err)
		}
	}
	if out, err := run("rename", "--", name, backup); err != nil {
		if wasRunning {
			env.Runner.Run(bg, e.ID, "start", "--", name)
		}
		return nil, friendly("The container could not be set aside, so it was not changed.", host.Output(out), err)
	}
	fmt.Fprintf(log, "Creating the new %s from %s\n", name, req.Image)
	args := req.args(envFile)
	if out, err := run(args...); err != nil {
		return rollback(friendly("The new container could not be created.", host.Output(out), err))
	}
	restartAtBoot(ctx, env, e, req, log)
	for _, n := range extraNets {
		run("network", "connect", "--", n, name)
	}
	if wasRunning {
		if out, err := run("start", "--", name); err != nil {
			return rollback(friendly("The new container did not start.\n"+logsOf(ctx, env, e, name, 10), host.Output(out), err))
		}
		// It has to stay up for a moment, not just start.
		for i := 0; i < 6; i++ {
			select {
			case <-ctx.Done():
				return rollback(ctx.Err())
			case <-time.After(settleDelay):
			}
			c, err := Inspect(ctx, env, e, name)
			if err != nil || !c.Running || c.State == "restarting" {
				return rollback(actions.Failed("The new container started but did not stay running.\n"+logsOf(ctx, env, e, name, 10), ""))
			}
		}
	}
	if out, err := run("rm", "--", backup); err != nil {
		fmt.Fprintf(log, "The old container %s could not be removed: %s\n", backup, shorten(host.Output(out), err))
	}
	now, _ := Inspect(ctx, env, e, name)
	return map[string]any{"container": now, "image_changed": imgBefore != now.ImageID}, nil
}

// settleDelay is how long a new container must keep running between checks before the old one is deleted.
var settleDelay = 2 * time.Second
