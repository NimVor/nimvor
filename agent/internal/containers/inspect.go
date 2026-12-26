package containers

import (
	"context"
	"encoding/json"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// inspectJSON is what Docker and Podman both print for "inspect --format {{json .}}", reduced to what NimVor reads.
type inspectJSON struct {
	ID      string `json:"Id"`
	Image   string `json:"Image"`
	Name    string `json:"Name"`
	Created string `json:"Created"`
	State   struct {
		Status     string `json:"Status"`
		Running    bool   `json:"Running"`
		Paused     bool   `json:"Paused"`
		Restarting bool   `json:"Restarting"`
		ExitCode   int    `json:"ExitCode"`
		Error      string `json:"Error"`
		StartedAt  string `json:"StartedAt"`
		FinishedAt string `json:"FinishedAt"`
		Health     *struct {
			Status string `json:"Status"`
		} `json:"Health"`
	} `json:"State"`
	RestartCount int `json:"RestartCount"`
	Config       struct {
		Image      string            `json:"Image"`
		Labels     map[string]string `json:"Labels"`
		Env        []string          `json:"Env"`
		Cmd        []string          `json:"Cmd"`
		WorkingDir string            `json:"WorkingDir"`
		User       string            `json:"User"`
	} `json:"Config"`
	HostConfig struct {
		RestartPolicy struct {
			Name              string `json:"Name"`
			MaximumRetryCount int    `json:"MaximumRetryCount"`
		} `json:"RestartPolicy"`
		Memory      int64  `json:"Memory"`
		NanoCpus    int64  `json:"NanoCpus"`
		NetworkMode string `json:"NetworkMode"`
		// What was asked for: a container that is not running has no NetworkSettings.Ports.
		PortBindings map[string][]struct{ HostIp, HostPort string } `json:"PortBindings"`
	} `json:"HostConfig"`
	NetworkSettings struct {
		Ports    map[string][]struct{ HostIp, HostPort string } `json:"Ports"`
		Networks map[string]struct {
			IPAddress string `json:"IPAddress"`
		} `json:"Networks"`
	} `json:"NetworkSettings"`
	Mounts []struct {
		Type        string `json:"Type"`
		Name        string `json:"Name"`
		Source      string `json:"Source"`
		Destination string `json:"Destination"`
		RW          bool   `json:"RW"`
	} `json:"Mounts"`
}

// Container is one NimVor container as the panel sees it. Environment values are never included, only names.
type Container struct {
	Engine       string            `json:"engine"`
	ID           string            `json:"id"`
	Name         string            `json:"name"`
	Image        string            `json:"image"`
	ImageID      string            `json:"image_id"`
	State        string            `json:"state"`
	Running      bool              `json:"running"`
	Paused       bool              `json:"paused"`
	ExitCode     int               `json:"exit_code"`
	Error        string            `json:"error"`
	Health       string            `json:"health"`
	Created      string            `json:"created"`
	StartedAt    string            `json:"started_at"`
	Restart      string            `json:"restart"`
	RestartCount int               `json:"restart_count"`
	CPUs         float64           `json:"cpus"`
	MemoryMB     int64             `json:"memory_mb"`
	Network      string            `json:"network"`
	Addresses    []string          `json:"addresses"`
	Ports        []PortMap         `json:"ports"`
	Mounts       []Mount           `json:"mounts"`
	EnvNames     []string          `json:"env_names"`
	Command      []string          `json:"command"`
	WorkDir      string            `json:"workdir"`
	User         string            `json:"user"`
	Owner        string            `json:"owner"`
	Site         string            `json:"site"`
	Labels       map[string]string `json:"labels"`
	Managed      bool              `json:"managed"`
	// nets is every network the container is on, with its address there.
	nets map[string]string
	// service is the Compose service it runs, if it belongs to an application.
	service string
}

func (j inspectJSON) container(engine string) Container {
	c := Container{
		Engine: engine, Name: strings.TrimPrefix(j.Name, "/"), Image: j.Config.Image, State: j.State.Status, Running: j.State.Running,
		Paused: j.State.Paused, ExitCode: j.State.ExitCode, Error: j.State.Error, Created: j.Created, StartedAt: j.State.StartedAt,
		Restart: j.HostConfig.RestartPolicy.Name, RestartCount: j.RestartCount, Network: j.HostConfig.NetworkMode,
		Command: j.Config.Cmd, WorkDir: j.Config.WorkingDir, User: j.Config.User,
		CPUs: float64(j.HostConfig.NanoCpus) / 1e9, MemoryMB: j.HostConfig.Memory / (1 << 20),
		Ports: []PortMap{}, Mounts: []Mount{}, EnvNames: []string{}, Addresses: []string{}, Labels: map[string]string{},
	}
	if c.Command == nil {
		c.Command = []string{}
	}
	if c.Restart == "on-failure" && j.HostConfig.RestartPolicy.MaximumRetryCount > 0 {
		c.Restart += ":" + strconv.Itoa(j.HostConfig.RestartPolicy.MaximumRetryCount)
	}
	if c.Restart == "" {
		c.Restart = "no"
	}
	c.ID = j.ID
	c.ImageID = shortID(j.Image)
	if len(c.ID) > 12 {
		c.ID = c.ID[:12]
	}
	if j.State.Health != nil {
		c.Health = j.State.Health.Status
	}
	if j.State.Restarting {
		c.State = "restarting"
	}
	c.service = j.Config.Labels["com.docker.compose.service"]
	c.nets = map[string]string{}
	for name, n := range j.NetworkSettings.Networks {
		c.nets[name] = n.IPAddress
	}
	c.Managed = j.Config.Labels[execxManaged] == "true"
	c.Owner, c.Site = j.Config.Labels["nimvor.owner"], j.Config.Labels["nimvor.site"]
	for k, v := range j.Config.Labels {
		if !strings.HasPrefix(k, "nimvor.") && !strings.HasPrefix(k, "org.opencontainers.") && !strings.HasPrefix(k, "com.docker.") {
			c.Labels[k] = v
		}
	}
	for _, e := range j.Config.Env {
		if n, _, ok := strings.Cut(e, "="); ok && n != "" {
			c.EnvNames = append(c.EnvNames, n)
		}
	}
	sort.Strings(c.EnvNames)
	published := j.HostConfig.PortBindings
	if len(published) == 0 {
		published = j.NetworkSettings.Ports
	}
	for port, binds := range published {
		cp, proto, _ := strings.Cut(port, "/")
		cn, err := strconv.Atoi(cp)
		if err != nil {
			continue
		}
		for _, b := range binds {
			hp, err := strconv.Atoi(b.HostPort)
			if err != nil {
				continue
			}
			ip := b.HostIp
			if ip == "" {
				ip = "0.0.0.0"
			}
			c.Ports = append(c.Ports, PortMap{HostIP: ip, HostPort: hp, ContainerPort: cn, Proto: proto})
		}
	}
	sort.Slice(c.Ports, func(a, b int) bool {
		if c.Ports[a].HostPort != c.Ports[b].HostPort {
			return c.Ports[a].HostPort < c.Ports[b].HostPort
		}
		return c.Ports[a].HostIP < c.Ports[b].HostIP
	})
	for _, m := range j.Mounts {
		src := m.Name
		if src == "" || m.Type == "bind" {
			src = m.Source
		}
		c.Mounts = append(c.Mounts, Mount{Source: src, Target: m.Destination, ReadOnly: !m.RW})
	}
	for _, n := range j.NetworkSettings.Networks {
		if n.IPAddress != "" {
			c.Addresses = append(c.Addresses, n.IPAddress)
		}
	}
	sort.Strings(c.Addresses)
	return c
}

const execxManaged = "nimvor.managed"

var sinceRe = regexp.MustCompile(`^([0-9]{1,5}[smhd]|[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(\.[0-9]{1,9})?Z)$`)

// inspectMany reads containers by name. Names the runtime does not know are simply absent from the answer.
func inspectMany(ctx context.Context, env *host.Env, e Engine, names []string) ([]Container, error) {
	var out []Container
	for len(names) > 0 {
		n := len(names)
		if n > 100 {
			n = 100
		}
		args := append([]string{"inspect", "--format", "{{json .}}", "--"}, names[:n]...)
		names = names[n:]
		b, err := env.Runner.Run(ctx, e.ID, args...)
		if err != nil && len(b) == 0 {
			return nil, friendly("Could not read the containers.", host.Output(b), err)
		}
		for _, l := range lines(b) {
			var j inspectJSON
			if json.Unmarshal([]byte(l), &j) != nil || j.Name == "" {
				continue
			}
			out = append(out, j.container(e.ID))
		}
	}
	return out, nil
}

// Inspect reads one NimVor container.
func Inspect(ctx context.Context, env *host.Env, e Engine, name string) (Container, error) {
	if !nameRe.MatchString(name) {
		return Container{}, actions.InvalidParams("That is not a container name.")
	}
	list, err := inspectMany(ctx, env, e, []string{name})
	if err != nil {
		return Container{}, err
	}
	if len(list) == 0 {
		return Container{}, actions.NotFound("There is no container named " + name + ".")
	}
	if !list[0].Managed {
		// Containers NimVor did not create are not NimVor's to change or show.
		return Container{}, actions.NotFound("There is no container named " + name + " that NimVor manages.")
	}
	return list[0], nil
}

// List returns the containers NimVor created, newest first.
func List(ctx context.Context, env *host.Env, e Engine) ([]Container, error) {
	if err := ready(ctx, env, e); err != nil {
		return nil, err
	}
	out, err := env.Runner.Run(ctx, e.ID, "ps", "-a", "--filter", "label="+execx.ManagedLabel, "--format", "{{.Names}}")
	if err != nil {
		return nil, friendly("Could not list the containers.", host.Output(out), err)
	}
	var names []string
	for _, n := range lines(out) {
		if nameRe.MatchString(n) {
			names = append(names, n)
		}
	}
	list, err := inspectMany(ctx, env, e, names)
	if err != nil {
		return nil, err
	}
	managed := list[:0]
	for _, c := range list {
		if c.Managed {
			managed = append(managed, c)
		}
	}
	sort.Slice(managed, func(a, b int) bool { return managed[a].Created > managed[b].Created })
	if managed == nil {
		managed = []Container{}
	}
	return managed, nil
}

// act runs one lifecycle verb on a container NimVor manages.
func act(ctx context.Context, env *host.Env, e Engine, verb, name string, extra ...string) (any, error) {
	if err := ready(ctx, env, e); err != nil {
		return nil, err
	}
	c, err := Inspect(ctx, env, e, name)
	if err != nil {
		return nil, err
	}
	switch verb {
	case "start":
		if c.Running && !c.Paused {
			return c, nil // idempotent
		}
	case "stop":
		if !c.Running {
			return c, nil
		}
	case "pause":
		if !c.Running {
			return nil, actions.Conflict("Only a running container can be paused.")
		}
		if c.Paused {
			return c, nil
		}
	case "unpause":
		if !c.Paused {
			return c, nil
		}
	}
	args := append([]string{verb}, extra...)
	args = append(args, "--", name)
	if verb == "rename" {
		args = []string{"rename", "--", name, extra[0]}
	}
	if out, err := env.Runner.Run(ctx, e.ID, args...); err != nil {
		return nil, friendly("Could not "+verb+" "+name+".", host.Output(out), err)
	}
	target := name
	if verb == "rename" {
		target = extra[0]
	}
	if verb == "rm" {
		return map[string]any{"removed": name}, nil
	}
	return Inspect(ctx, env, e, target)
}

// Logs returns the last lines of a container's output (with times).
func Logs(ctx context.Context, env *host.Env, e Engine, name string, tail int, since string) (map[string]any, error) {
	if tail <= 0 || tail > 2000 {
		tail = 200
	}
	if err := ready(ctx, env, e); err != nil {
		return nil, err
	}
	if _, err := Inspect(ctx, env, e, name); err != nil {
		return nil, err
	}
	args := []string{"logs", "--tail", strconv.Itoa(tail), "--timestamps"}
	if since != "" {
		if !sinceRe.MatchString(since) {
			return nil, actions.InvalidParams("Use a period such as 10m or a time as the log shows it.")
		}
		args = append(args, "--since", since)
	}
	out, err := env.Runner.Run(ctx, e.ID, append(args, "--", name)...)
	if err != nil && len(out) == 0 {
		return nil, friendly("Could not read the log.", "", err)
	}
	return map[string]any{"name": name, "tail": tail, "since": since, "log": string(out), "at": time.Now().UTC().Format(time.RFC3339)}, nil
}
