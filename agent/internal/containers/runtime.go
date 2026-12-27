// Package containers manages the server's container runtime (Docker or
// Podman) and the containers that run on it. The panel never runs a
// command: it calls the named actions registered here, and every command
// line passes through execx's allowlist (execx.containerAllowed).
package containers

import (
	"context"
	"encoding/json"
	"fmt"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/host"
)

// Engine ids.
const (
	Docker = "docker"
	Podman = "podman"
)

// Engines are the supported runtimes, in the order NimVor prefers them when
// the administrator has not chosen.
var Engines = []string{Docker, Podman}

// Engine describes one runtime: its command, the systemd units that run it
// and the packages that install it.
type Engine struct {
	ID    string
	Name  string
	Units []string // started and stopped together; the first is the main unit
	// Daemonless: Podman has no daemon, only a socket for API clients.
	Daemonless bool
}

// Lookup returns a supported engine.
func Lookup(id string) (Engine, bool) {
	switch id {
	case Docker:
		return Engine{ID: Docker, Name: "Docker", Units: []string{"docker.service", "docker.socket"}}, true
	case Podman:
		return Engine{ID: Podman, Name: "Podman", Units: []string{"podman.socket"}, Daemonless: true}, true
	}
	return Engine{}, false
}

// Capabilities are what a runtime can do here; later features ask a
// capability, never the engine's name.
type Capabilities struct {
	Compose bool `json:"compose"`
	// ComposeChecks: this Compose can check a file without reading what it refers to; NimVor needs that to deploy.
	ComposeChecks bool   `json:"compose_checks"`
	ComposeTool   string `json:"compose_tool"`
	Rootless      bool   `json:"rootless"`
	CgroupV2      bool   `json:"cgroup_v2"`
	HealthChecks  bool   `json:"health_checks"`
	Pods          bool   `json:"pods"`
	LiveRestore   bool   `json:"-"`
	ResourceLimit bool   `json:"resource_limits"`
}

// Status is one runtime as the administrator sees it.
type Status struct {
	Engine        string       `json:"engine"`
	Name          string       `json:"name"`
	Installed     bool         `json:"installed"`
	Version       string       `json:"version"`
	Unit          string       `json:"unit"`
	UnitState     string       `json:"unit_state"`
	Enabled       bool         `json:"enabled"`
	Reachable     bool         `json:"reachable"`
	StorageDriver string       `json:"storage_driver"`
	CgroupDriver  string       `json:"cgroup_driver"`
	CgroupVersion string       `json:"cgroup_version"`
	ComposeVer    string       `json:"compose_version"`
	Capabilities  Capabilities `json:"capabilities"`
	Containers    int          `json:"containers"`
	Running       int          `json:"running"`
	Images        int          `json:"images"`
	Volumes       int          `json:"volumes"`
	Networks      int          `json:"networks"`
	Installable   bool         `json:"installable"`
	InstallNote   string       `json:"install_note"`
	Error         string       `json:"error,omitempty"`
}

func lines(b []byte) []string {
	var out []string
	for _, l := range strings.Split(string(b), "\n") {
		if l = strings.TrimSpace(l); l != "" {
			out = append(out, l)
		}
	}
	return out
}

// versionOf pulls "27.3.1" from "Docker version 27.3.1, build abc" or
// "podman version 4.9.3".
func versionOf(out string) string {
	f := strings.Fields(strings.TrimSpace(out))
	for i, w := range f {
		if strings.EqualFold(w, "version") && i+1 < len(f) {
			return strings.Trim(f[i+1], ",")
		}
	}
	return ""
}

// The parts of "info --format {{json .}}" NimVor reads, for both runtimes.
type infoJSON struct {
	// Docker
	ServerVersion   string   `json:"ServerVersion"`
	Driver          string   `json:"Driver"`
	CgroupDriver    string   `json:"CgroupDriver"`
	CgroupVersion   string   `json:"CgroupVersion"`
	SecurityOptions []string `json:"SecurityOptions"`
	LiveRestore     bool     `json:"LiveRestoreEnabled"`
	DockerRootDir   string   `json:"DockerRootDir"`
	// Podman
	Host struct {
		CgroupManager string `json:"cgroupManager"`
		CgroupVersion string `json:"cgroupVersion"`
		Security      struct {
			Rootless bool `json:"rootless"`
		} `json:"security"`
	} `json:"host"`
	Store struct {
		GraphDriverName string `json:"graphDriverName"`
		VolumePath      string `json:"volumePath"`
	} `json:"store"`
	Version struct {
		Version string `json:"Version"`
	} `json:"version"`
}

func (i infoJSON) rootless() bool {
	if i.Host.Security.Rootless {
		return true
	}
	for _, o := range i.SecurityOptions {
		if strings.Contains(o, "rootless") {
			return true
		}
	}
	return false
}

// Detect reports one runtime without changing anything.
func Detect(ctx context.Context, env *host.Env, id string) Status {
	e, ok := Lookup(id)
	if !ok {
		return Status{Engine: id, Error: "unknown runtime"}
	}
	st := Status{Engine: e.ID, Name: e.Name, Unit: e.Units[0], UnitState: "unknown"}
	st.Installable, st.InstallNote = installable(env, e)
	if !env.Runner.Available(e.ID) {
		return st
	}
	out, err := env.Runner.Run(ctx, e.ID, "--version")
	// podman-docker puts a "docker" command in front of Podman: that is not Docker.
	if e.ID == Docker && err == nil && strings.Contains(strings.ToLower(string(out)), "podman") {
		st.Installable, st.InstallNote = false, "The docker command here is Podman's (the podman-docker package). To install Docker, remove that package first; NimVor does not remove it for you."
		return st
	}
	st.Installed = true
	if err == nil {
		st.Version = versionOf(string(out))
	}
	st.UnitState, st.Enabled = unitState(ctx, env, e.Units[0])

	out, err = env.Runner.Run(ctx, e.ID, "info", "--format", "{{json .}}")
	if err != nil {
		st.Error = shorten(host.Output(out), err)
		return st
	}
	var info infoJSON
	if err := json.Unmarshal(out, &info); err != nil {
		st.Error = "the runtime answered, but not in a form NimVor understands"
		return st
	}
	st.Reachable = true
	if v := firstNonEmpty(info.ServerVersion, info.Version.Version); v != "" {
		st.Version = v
	}
	st.StorageDriver = firstNonEmpty(info.Driver, info.Store.GraphDriverName)
	st.CgroupDriver = firstNonEmpty(info.CgroupDriver, info.Host.CgroupManager)
	st.CgroupVersion = firstNonEmpty(info.CgroupVersion, info.Host.CgroupVersion)
	st.Capabilities = Capabilities{
		Rootless:      info.rootless(),
		CgroupV2:      strings.HasPrefix(st.CgroupVersion, "2") || st.CgroupVersion == "v2",
		HealthChecks:  true,
		Pods:          e.ID == Podman,
		ResourceLimit: true,
		LiveRestore:   info.LiveRestore,
	}
	if e.ID == Docker {
		if v, err := env.Runner.Run(ctx, Docker, "compose", "version", "--short"); err == nil {
			if s := strings.TrimSpace(string(v)); s != "" {
				st.ComposeVer, st.Capabilities.Compose, st.Capabilities.ComposeTool = s, true, "docker compose"
				help, err := env.Runner.Run(ctx, Docker, "compose", "config", "--help")
				st.Capabilities.ComposeChecks = err == nil && strings.Contains(string(help), "--no-env-resolution")
			}
		}
	}
	st.Containers, st.Running = countContainers(ctx, env, e.ID)
	st.Images = count(ctx, env, e.ID, "images", "--format", "{{.ID}}")
	st.Volumes = count(ctx, env, e.ID, "volume", "ls", "--format", "{{.Name}}")
	st.Networks = count(ctx, env, e.ID, "network", "ls", "--format", "{{.Name}}")
	return st
}

func firstNonEmpty(s ...string) string {
	for _, v := range s {
		if v != "" {
			return v
		}
	}
	return ""
}

func shorten(out string, err error) string {
	out = strings.TrimSpace(out)
	if out == "" {
		out = err.Error()
	}
	if len(out) > 400 {
		out = out[:400] + "…"
	}
	return out
}

func count(ctx context.Context, env *host.Env, id string, args ...string) int {
	out, err := env.Runner.Run(ctx, id, args...)
	if err != nil {
		return 0
	}
	return len(lines(out))
}

func countContainers(ctx context.Context, env *host.Env, id string) (total, running int) {
	out, err := env.Runner.Run(ctx, id, "ps", "-a", "--format", "{{.State}}")
	if err != nil {
		return 0, 0
	}
	for _, s := range lines(out) {
		total++
		if strings.EqualFold(s, "running") {
			running++
		}
	}
	return total, running
}

// unitState reads systemd's view of a unit without changing it.
func unitState(ctx context.Context, env *host.Env, unit string) (state string, enabled bool) {
	out, _ := env.Runner.Run(ctx, "systemctl", "is-active", "--", unit)
	state = strings.TrimSpace(string(out))
	if state == "" {
		state = "unknown"
	}
	out, _ = env.Runner.Run(ctx, "systemctl", "is-enabled", "--", unit)
	enabled = strings.TrimSpace(string(out)) == "enabled"
	return state, enabled
}

// installable says whether NimVor can install the runtime here, and how or why not. Packages come from the system's
// own repositories; Docker on the RHEL family is the exception (docker_repo.go).
func installable(env *host.Env, e Engine) (bool, string) {
	if e.ID == Docker && env.Platform.PackageManager() == "dnf" && !fromDockerRepo(env) {
		return false, "Docker is not in this system's own package repositories, and NimVor adds Docker's only on AlmaLinux, Rocky Linux and RHEL 9 and 10. Install Docker CE yourself and NimVor will detect it, or use Podman."
	}
	if !pkgManagerAvailable(env) {
		return false, "The package manager is not available."
	}
	if e.ID == Docker && fromDockerRepo(env) {
		note := "Adds Docker Inc.'s signed repository (download.docker.com) and installs Docker Engine and Docker Compose from it. "
		if env.Platform.PackageManager() == "dnf" {
			return true, note + "Docker's containerd.io replaces the system's runc and containerd packages; if something installed still needs them, the installation stops."
		}
		return true, note + "If an installed package would have to be removed for it, nothing is installed."
	}
	note := fmt.Sprintf("Installs %s from this system's package repositories.", strings.Join(packagesFor(env, e), ", "))
	if e.ID == Docker {
		note = strings.TrimSuffix(note, ".") + ", with Docker Compose when they have it."
	}
	return true, note
}

func packagesFor(env *host.Env, e Engine) []string {
	if e.ID == Docker && fromDockerRepo(env) {
		return dockerCEPackages
	}
	if e.ID == Docker {
		return []string{"docker.io"}
	}
	return []string{"podman"}
}
