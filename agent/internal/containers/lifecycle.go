package containers

import (
	"context"
	"crypto/rand"
	"encoding/hex"
	"fmt"
	"io"
	"net"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// Names and shapes accepted from the panel. The agent checks everything again; execx checks the final command line a
// third time.
var (
	nameRe    = regexp.MustCompile(`^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$`)
	envNameRe = regexp.MustCompile(`^[A-Za-z_][A-Za-z0-9_]{0,127}$`)
	imageRe   = regexp.MustCompile(`^[a-zA-Z0-9][a-zA-Z0-9._/:@-]{0,254}$`)
	subdirRe  = regexp.MustCompile(`^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}(/[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}){0,4}$`)
	labelKey  = regexp.MustCompile(`^[a-z0-9][a-z0-9._-]{0,62}$`)
)

// PortMap publishes a container port on a host address. HostIP defaults to 127.0.0.1: nothing is reachable from
// outside unless the request says AllowPublic.
type PortMap struct {
	HostIP        string `json:"host_ip"`
	HostPort      int    `json:"host_port"`
	ContainerPort int    `json:"container_port"`
	Proto         string `json:"proto"`
}

// Mount attaches storage: a named volume (Source "name") or a folder NimVor keeps for the container (Source
// "data:sub/dir").
type Mount struct {
	Source   string `json:"source"`
	Target   string `json:"target"`
	ReadOnly bool   `json:"read_only"`
}

// EnvVar is one environment variable. Values go to the container through a root-only file that is removed after
// the container exists; they are never in a command line, a log or an answer.
type EnvVar struct {
	Name  string `json:"name"`
	Value string `json:"value"`
}

// Health is a health check run inside the container.
type Health struct {
	Command  string `json:"command"`
	Interval string `json:"interval"`
	Timeout  string `json:"timeout"`
	Retries  int    `json:"retries"`
}

// CreateRequest is a new container.
type CreateRequest struct {
	Engine      string            `json:"engine"`
	Name        string            `json:"name"`
	Image       string            `json:"image"`
	Owner       string            `json:"owner"`
	Site        string            `json:"site"`
	Ports       []PortMap         `json:"ports"`
	Env         []EnvVar          `json:"env"`
	Mounts      []Mount           `json:"mounts"`
	Network     string            `json:"network"`
	Restart     string            `json:"restart"`
	CPUs        string            `json:"cpus"`
	Memory      string            `json:"memory"`
	WorkDir     string            `json:"workdir"`
	Entrypoint  string            `json:"entrypoint"`
	User        string            `json:"user"`
	Hostname    string            `json:"hostname"`
	Command     []string          `json:"command"`
	Health      *Health           `json:"health"`
	Labels      map[string]string `json:"labels"`
	Start       bool              `json:"start"`
	AllowPublic bool              `json:"allow_public"`
	// AllowEscalation lets processes in the container gain privileges (setuid programs, sudo); off by default.
	AllowEscalation bool `json:"allow_escalation"`
}

func invalid(format string, a ...any) error { return actions.InvalidParams(fmt.Sprintf(format, a...)) }

func isLoopback(ip string) bool {
	p := net.ParseIP(strings.Trim(ip, "[]"))
	return p != nil && p.IsLoopback()
}

// validate fills defaults and refuses anything unsafe or malformed, with messages for the person who typed it.
func (r *CreateRequest) validate() error {
	if !nameRe.MatchString(r.Name) {
		return invalid("The container name may use letters, digits, dots, dashes and underscores, and must start with a letter or digit (63 characters at most).")
	}
	if !imageRe.MatchString(r.Image) || strings.Contains(r.Image, "..") {
		return invalid("That is not a valid image name. Use something like nginx:1.27 or ghcr.io/owner/app:tag.")
	}
	if r.Owner != "" && !regexp.MustCompile(`^[0-9]{1,10}$`).MatchString(r.Owner) {
		return invalid("The owner must be a number.")
	}
	if r.Site != "" && !regexp.MustCompile(`^[a-zA-Z0-9.-]{1,253}$`).MatchString(r.Site) {
		return invalid("The website name is not valid.")
	}
	seen := map[string]bool{}
	for i := range r.Ports {
		p := &r.Ports[i]
		if p.HostIP == "" {
			p.HostIP = "127.0.0.1"
		}
		if p.Proto == "" {
			p.Proto = "tcp"
		}
		if p.Proto != "tcp" && p.Proto != "udp" {
			return invalid("A port's protocol is tcp or udp.")
		}
		if net.ParseIP(strings.Trim(p.HostIP, "[]")) == nil {
			return invalid("%q is not an IP address.", p.HostIP)
		}
		if strings.Contains(p.HostIP, ":") && !strings.HasPrefix(p.HostIP, "[") {
			p.HostIP = "[" + p.HostIP + "]"
		}
		if p.HostPort < 1 || p.HostPort > 65535 || p.ContainerPort < 1 || p.ContainerPort > 65535 {
			return invalid("Ports are numbers from 1 to 65535.")
		}
		if !isLoopback(p.HostIP) && !r.AllowPublic {
			return invalid("Port %d would be reachable from other computers (address %s). Publish it on 127.0.0.1 and put a website in front of it, or approve public access explicitly.", p.HostPort, p.HostIP)
		}
		if p.HostPort < 1024 && !isLoopback(p.HostIP) && !r.AllowPublic {
			return invalid("Port %d is a privileged port and needs public access to be approved.", p.HostPort)
		}
		key := fmt.Sprintf("%s:%d/%s", p.HostIP, p.HostPort, p.Proto)
		if seen[key] {
			return invalid("Port %d is published twice.", p.HostPort)
		}
		seen[key] = true
	}
	if len(r.Ports) > 50 || len(r.Env) > 500 || len(r.Mounts) > 50 || len(r.Command) > 100 || len(r.Labels) > 50 {
		return invalid("That is more ports, variables, mounts, arguments or labels than NimVor accepts for one container.")
	}
	names := map[string]bool{}
	for _, e := range r.Env {
		if !envNameRe.MatchString(e.Name) {
			return invalid("%q is not a valid variable name (letters, digits and underscores; not starting with a digit).", e.Name)
		}
		if names[e.Name] {
			return invalid("The variable %s is set twice.", e.Name)
		}
		names[e.Name] = true
		if strings.ContainsAny(e.Value, "\x00\n\r") || len(e.Value) > 8192 {
			return invalid("The value of %s cannot contain line breaks and is limited to 8192 characters.", e.Name)
		}
	}
	targets := map[string]bool{}
	for _, m := range r.Mounts {
		if !strings.HasPrefix(m.Target, "/") || m.Target == "/" || strings.ContainsAny(m.Target, ":\x00\n") || strings.Contains(m.Target, "..") {
			return invalid("%q is not a valid folder inside the container.", m.Target)
		}
		if targets[m.Target] {
			return invalid("Two mounts use %s.", m.Target)
		}
		targets[m.Target] = true
		if sub, ok := strings.CutPrefix(m.Source, "data:"); ok {
			if !subdirRe.MatchString(sub) || strings.Contains(sub, "..") {
				return invalid("%q is not a valid data folder name.", sub)
			}
		} else if !nameRe.MatchString(m.Source) {
			return invalid("%q is not a valid volume name.", m.Source)
		}
	}
	if r.Network != "" && (!nameRe.MatchString(r.Network) || r.Network == "host") {
		return invalid("Choose a NimVor or bridge network, not the host's own network.")
	}
	if r.Restart == "" {
		r.Restart = "unless-stopped"
	}
	if !regexp.MustCompile(`^(no|always|unless-stopped|on-failure(:[0-9]{1,3})?)$`).MatchString(r.Restart) {
		return invalid("The restart policy is no, always, unless-stopped or on-failure[:count].")
	}
	if r.CPUs != "" {
		f, err := strconv.ParseFloat(r.CPUs, 64)
		if err != nil || f <= 0 || f > 256 || !regexp.MustCompile(`^[0-9]{1,3}(\.[0-9]{1,2})?$`).MatchString(r.CPUs) {
			return invalid("CPU limit is a number of CPUs such as 0.5 or 2.")
		}
	}
	if r.Memory != "" && !regexp.MustCompile(`^[0-9]{1,7}[bkmgBKMG]$`).MatchString(r.Memory) {
		return invalid("Memory limit is a number with b, k, m or g, such as 512m or 2g.")
	}
	if r.WorkDir != "" && (!strings.HasPrefix(r.WorkDir, "/") || strings.ContainsAny(r.WorkDir, ":\x00\n") || strings.Contains(r.WorkDir, "..")) {
		return invalid("The working folder must be an absolute path inside the container.")
	}
	if r.User != "" && !regexp.MustCompile(`^[0-9]{1,10}(:[0-9]{1,10})?$`).MatchString(r.User) {
		return invalid("The user is a numeric ID such as 1000 or 1000:1000.")
	}
	if r.Hostname != "" && !nameRe.MatchString(r.Hostname) {
		return invalid("The host name inside the container is not valid.")
	}
	if strings.ContainsAny(r.Entrypoint, "\x00\n\r") || len(r.Entrypoint) > 512 {
		return invalid("The entrypoint is not valid.")
	}
	for _, c := range r.Command {
		if strings.ContainsRune(c, 0) || len(c) > 4096 {
			return invalid("A command argument is not valid.")
		}
	}
	if h := r.Health; h != nil {
		d := regexp.MustCompile(`^[0-9]{1,5}[smh]$`)
		if strings.TrimSpace(h.Command) == "" || len(h.Command) > 1024 || strings.ContainsAny(h.Command, "\x00\n\r") {
			return invalid("The health check needs a command (one line).")
		}
		if (h.Interval != "" && !d.MatchString(h.Interval)) || (h.Timeout != "" && !d.MatchString(h.Timeout)) || h.Retries < 0 || h.Retries > 100 {
			return invalid("Health check times look like 30s, 2m or 1h, and retries are 0 to 100.")
		}
	}
	for k, v := range r.Labels {
		if !labelKey.MatchString(k) || strings.HasPrefix(k, "nimvor.") || strings.ContainsAny(v, "\x00\n\r") || len(v) > 256 {
			return invalid("The label %q is not valid (lower case, and the nimvor. prefix is NimVor's own).", k)
		}
	}
	return nil
}

// args builds the exact command line; execx.containerAllowed accepts it only if it has the shapes it expects.
func (r *CreateRequest) args(envFile string) []string {
	a := []string{"create", "--name", r.Name, "--label", execx.ManagedLabel}
	if r.Owner != "" {
		a = append(a, "--label", "nimvor.owner="+r.Owner)
	}
	if r.Site != "" {
		a = append(a, "--label", "nimvor.site="+r.Site)
	}
	keys := make([]string, 0, len(r.Labels))
	for k := range r.Labels {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	for _, k := range keys {
		a = append(a, "--label", k+"="+r.Labels[k])
	}
	if envFile != "" {
		a = append(a, "--env-file", envFile)
	}
	for _, p := range r.Ports {
		a = append(a, "-p", fmt.Sprintf("%s:%d:%d/%s", p.HostIP, p.HostPort, p.ContainerPort, p.Proto))
	}
	for _, m := range r.Mounts {
		src := m.Source
		if sub, ok := strings.CutPrefix(src, "data:"); ok {
			src = filepath.Join(execx.ContainerDataDir, r.Name, sub)
		}
		v := src + ":" + m.Target
		if m.ReadOnly {
			v += ":ro"
		}
		a = append(a, "-v", v)
	}
	add := func(flag, v string) {
		if v != "" {
			a = append(a, flag, v)
		}
	}
	add("--network", r.Network)
	add("--restart", r.restartPolicy())
	add("--cpus", r.CPUs)
	add("--memory", r.Memory)
	add("--workdir", r.WorkDir)
	add("--entrypoint", r.Entrypoint)
	add("--user", r.User)
	add("--hostname", r.Hostname)
	if h := r.Health; h != nil {
		add("--health-cmd", h.Command)
		add("--health-interval", h.Interval)
		add("--health-timeout", h.Timeout)
		if h.Retries > 0 {
			add("--health-retries", strconv.Itoa(h.Retries))
		}
	}
	if !r.AllowEscalation {
		a = append(a, "--security-opt", "no-new-privileges")
	}
	a = append(a, "--", r.Image)
	return append(a, r.Command...)
}

// ready checks that the runtime answers before anything is changed.
func ready(ctx context.Context, env *host.Env, e Engine) error {
	if !env.Runner.Available(e.ID) {
		return actions.NotFound(e.Name + " is not installed. Install it under Containers → Runtime first.")
	}
	if out, err := env.Runner.Run(ctx, e.ID, "info", "--format", "{{json .}}"); err != nil {
		return actions.Failed(e.Name+" is installed but is not answering. Start it under Containers → Runtime.", shorten(host.Output(out), err))
	}
	return nil
}

func randHex(n int) string {
	b := make([]byte, n)
	rand.Read(b)
	return hex.EncodeToString(b)
}

// friendly turns a runtime's error text into something a person can act on.
func friendly(what, out string, err error) error {
	low := strings.ToLower(out)
	switch {
	case strings.Contains(low, "is already in use") || strings.Contains(low, "already exists"):
		return actions.Conflict("A container with that name already exists.")
	case strings.Contains(low, "port is already allocated") || strings.Contains(low, "address already in use"):
		return actions.Conflict("A port is already in use on this server. Choose another host port.")
	case strings.Contains(low, "no such container") || strings.Contains(low, "no container with name"):
		return actions.NotFound("That container no longer exists.")
	case strings.Contains(low, "pull access denied") || strings.Contains(low, "repository does not exist") || strings.Contains(low, "manifest unknown") || strings.Contains(low, "not found: manifest"):
		return actions.Failed("The image could not be found or needs a login. Check its name and tag.", shorten(out, err))
	case strings.Contains(low, "toomanyrequests") || strings.Contains(low, "rate limit"):
		return actions.Failed("The registry refused the download because of its rate limit. Try again later.", shorten(out, err))
	case strings.Contains(low, "cannot remove a running container") || strings.Contains(low, "is running"):
		return actions.Conflict("The container is running. Stop it first, or confirm the forced removal.")
	}
	return actions.Failed(what, shorten(out, err))
}

// restartPolicy is the policy the runtime is given. Podman treats "unless-stopped" as "always", but its boot unit only
// starts containers that say "always", so that is what Podman gets.
func (r CreateRequest) restartPolicy() string {
	if r.Engine == Podman && r.Restart == "unless-stopped" {
		return "always"
	}
	return r.Restart
}

const podmanRestartUnit = "podman-restart.service"

// restartAtBoot turns on Podman's boot unit for a container that should come back after a reboot: Podman has no
// daemon to do it, and the unit is off by default. A failure is reported in the log, not as a failed container.
func restartAtBoot(ctx context.Context, env *host.Env, e Engine, r CreateRequest, log io.Writer) {
	if e.ID != Podman || r.restartPolicy() != "always" {
		return
	}
	if out, err := env.Runner.Run(ctx, "systemctl", "enable", "--", podmanRestartUnit); err != nil {
		fmt.Fprintf(log, "Warning: this container will not start by itself after a reboot, because %s could not be turned on: %s\n", podmanRestartUnit, shorten(host.Output(out), err))
	}
}

// Create builds and starts (if asked) one container. Image downloads can take minutes, so it runs as a job.
func Create(ctx context.Context, env *host.Env, e Engine, r CreateRequest, log io.Writer) (any, error) {
	if err := ready(ctx, env, e); err != nil {
		return nil, err
	}
	if out, _ := env.Runner.Run(ctx, e.ID, "ps", "-a", "--filter", "label="+execx.ManagedLabel, "--format", "{{.Names}}"); contains(lines(out), r.Name) {
		return nil, actions.Conflict("A container named " + r.Name + " already exists.")
	}
	for _, p := range r.Ports {
		if err := portFree(p); err != nil {
			return nil, err
		}
	}
	if err := ensureVolumes(ctx, env, e, r); err != nil {
		return nil, err
	}
	if err := checkNetwork(ctx, env, e, r.Network); err != nil {
		return nil, err
	}
	// Folders NimVor keeps for the container are made before it exists, so a failure leaves nothing running.
	for _, m := range r.Mounts {
		if sub, ok := strings.CutPrefix(m.Source, "data:"); ok {
			dir := filepath.Join(execx.ContainerDataDir, r.Name, sub)
			if _, err := env.Writer.MkdirAll(dir, 0o755, agentfs.RootOwner); err != nil {
				return nil, actions.Failed("Could not create the data folder "+sub+".", err.Error())
			}
		}
	}
	sweepEnvFiles(env)
	envFile := ""
	if len(r.Env) > 0 {
		envFile = filepath.Join(execx.ContainerEnvDir, randHex(16)+".env")
		var b strings.Builder
		for _, v := range r.Env {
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
	fmt.Fprintf(log, "Creating %s from %s (a download can take a few minutes)\n", r.Name, r.Image)
	out, err := env.Runner.RunWith(ctx, e.ID, execx.Opts{Output: log, Timeout: -1}, r.args(envFile)...)
	if err != nil {
		return nil, friendly("The container could not be created.", host.Output(out), err)
	}
	restartAtBoot(ctx, env, e, r, log)
	if r.Start {
		fmt.Fprintf(log, "Starting %s\n", r.Name)
		if out, err := env.Runner.Run(ctx, e.ID, "start", "--", r.Name); err != nil {
			// The container stays, so its logs can be read; it is reported as not started.
			tail := logsOf(ctx, env, e, r.Name, 20)
			return nil, actions.Failed("The container was created but did not start. It is kept so you can read its log or remove it.", shorten(host.Output(out)+"\n"+tail, err))
		}
	}
	return Inspect(ctx, env, e, r.Name)
}

func contains(l []string, s string) bool {
	for _, v := range l {
		if v == s {
			return true
		}
	}
	return false
}

func portFree(p PortMap) error {
	if p.Proto != "tcp" {
		return nil
	}
	l, err := net.Listen("tcp", net.JoinHostPort(strings.Trim(p.HostIP, "[]"), strconv.Itoa(p.HostPort)))
	if err != nil {
		return actions.Conflict(fmt.Sprintf("Port %d on %s is already in use on this server. Choose another host port.", p.HostPort, strings.Trim(p.HostIP, "[]")))
	}
	l.Close()
	return nil
}

func execxOpts(log io.Writer) execx.Opts { return execx.Opts{Output: log, Timeout: -1} }

func logsOf(ctx context.Context, env *host.Env, e Engine, name string, tail int) string {
	out, _ := env.Runner.Run(ctx, e.ID, "logs", "--tail", strconv.Itoa(tail), "--timestamps", "--", name)
	return strings.TrimSpace(string(out))
}
