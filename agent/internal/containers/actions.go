package containers

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"regexp"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/pkgs"
)

func pkgManagerAvailable(env *host.Env) bool { return pkgs.Available(env) }

// engineRequest names the runtime an action is about.
type engineRequest struct {
	Engine string `json:"engine"`
	// Confirm accepts the consequence an action warned about (stopping or restarting a
	// runtime stops the containers running on it).
	Confirm bool `json:"confirm"`
}

func (r engineRequest) engine() (Engine, error) {
	e, ok := Lookup(r.Engine)
	if !ok {
		return Engine{}, actions.InvalidParams("engine must be docker or podman")
	}
	return e, nil
}

// DetectAll reports every supported runtime.
func DetectAll(ctx context.Context, env *host.Env) map[string]any {
	var list []Status
	for _, id := range Engines {
		list = append(list, Detect(ctx, env, id))
	}
	return map[string]any{"runtimes": list}
}

// Install installs a runtime; see installable for where its packages come from.
func Install(ctx context.Context, env *host.Env, e Engine, log io.Writer) (any, error) {
	if st := Detect(ctx, env, e.ID); st.Installed {
		return nil, actions.Conflict(e.Name + " is already installed (version " + st.Version + "). NimVor does not change an existing runtime.")
	}
	ok, why := installable(env, e)
	if !ok {
		return nil, actions.Failed(why, "")
	}
	fmt.Fprintf(log, "Installing %s\n", strings.Join(packagesFor(env, e), ", "))
	// Decided before installing: afterwards the repository itself would answer yes.
	upstream := e.ID == Docker && fromDockerRepo(env)
	if upstream {
		if err := installDockerCE(ctx, env, e, log); err != nil {
			return nil, err
		}
	} else if err := pkgs.Install(ctx, env, log, packagesFor(env, e)); err != nil {
		return nil, actions.Failed("The "+e.Name+" installation failed. Nothing else on the server was changed.", err.Error())
	}
	if e.ID == Docker && !upstream {
		addDockerExtras(ctx, env, log)
	}
	// Podman needs no start; Docker's Debian package starts and enables its own service.
	st := Detect(ctx, env, e.ID)
	if !st.Installed {
		return nil, actions.Failed(e.Name+" was installed but is not found afterwards.", "")
	}
	fmt.Fprintf(log, "%s %s is installed.\n", e.Name, st.Version)
	return st, nil
}

// addDockerExtras installs what Debian and Ubuntu split off docker.io: the docker command where it is its own
// package (docker-cli, Debian 13) and Docker Compose v2 (docker-compose-v2 on Ubuntu; docker-compose on Debian when
// it is version 2). Each is installed only if the repositories offer it, after docker.io so the package lists are
// fresh. A failure is reported in the log and does not undo the runtime: Compose applications stay unavailable
// until it is installed.
func addDockerExtras(ctx context.Context, env *host.Env, log io.Writer) {
	var extras []string
	if candidate(ctx, env, "docker-cli") != "" {
		extras = append(extras, "docker-cli")
	}
	if candidate(ctx, env, "docker-compose-v2") != "" {
		extras = append(extras, "docker-compose-v2")
	} else if v := candidate(ctx, env, "docker-compose"); strings.HasPrefix(strings.TrimPrefix(v, "v"), "2.") {
		extras = append(extras, "docker-compose")
	} else {
		fmt.Fprintln(log, "This system's repositories have no Docker Compose version 2, so Compose applications and the catalog are not available.")
	}
	if len(extras) == 0 {
		return
	}
	fmt.Fprintf(log, "Installing %s\n", strings.Join(extras, ", "))
	if err := pkgs.Install(ctx, env, log, extras); err != nil {
		fmt.Fprintf(log, "Could not install %s: %v\n", strings.Join(extras, ", "), err)
	}
}

var candidateRe = regexp.MustCompile(`(?m)^\s+Candidate:\s*(?:[0-9]+:)?(\S+)`)

// candidate is the version apt would install, "" when the repositories offer none.
func candidate(ctx context.Context, env *host.Env, name string) string {
	out, err := env.Runner.Run(ctx, "apt-cache", "policy", "--", name)
	if err != nil {
		return ""
	}
	m := candidateRe.FindStringSubmatch(string(out))
	if m == nil || m[1] == "(none)" {
		return ""
	}
	return m[1]
}

// systemctlUnits runs one systemctl verb on the runtime's units.
func systemctlUnits(ctx context.Context, env *host.Env, verb string, e Engine) error {
	for _, u := range e.Units {
		args := []string{verb, "--", u}
		if out, err := env.Runner.Run(ctx, "systemctl", args...); err != nil {
			if verb == "stop" || verb == "disable" {
				// A unit that does not exist cannot be stopped; that is not a failure.
				if strings.Contains(string(out), "not loaded") || strings.Contains(string(out), "does not exist") {
					continue
				}
			}
			return fmt.Errorf("systemctl %s %s: %s", verb, u, strings.TrimSpace(host.Output(out)))
		}
	}
	return nil
}

func control(ctx context.Context, env *host.Env, r engineRequest, verb string) (any, error) {
	e, err := r.engine()
	if err != nil {
		return nil, err
	}
	st := Detect(ctx, env, e.ID)
	if !st.Installed {
		return nil, actions.NotFound(e.Name + " is not installed.")
	}
	if (verb == "stop" || verb == "restart") && st.Running > 0 && !r.Confirm && !st.Capabilities.LiveRestore {
		return nil, actions.Conflict(fmt.Sprintf("%d container(s) are running. %s of %s stops them. Confirm to continue.", st.Running, strings.ToUpper(verb[:1])+verb[1:], e.Name))
	}
	if err := systemctlUnits(ctx, env, verb, e); err != nil {
		return nil, actions.Failed("Could not "+verb+" "+e.Name+".", err.Error())
	}
	// Podman's boot unit is what brings containers back after a reboot: it follows the runtime's own setting.
	if e.ID == Podman && (verb == "enable" || verb == "disable") {
		if out, err := env.Runner.Run(ctx, "systemctl", verb, "--", podmanRestartUnit); err != nil {
			return nil, actions.Failed("Could not "+verb+" "+podmanRestartUnit+".", host.Output(out))
		}
	}
	return Detect(ctx, env, e.ID), nil
}

// Register adds the runtime and container actions.
func Register(r *actions.Registry, env *host.Env) {
	registerLifecycle(r, env)
	registerImages(r, env)
	registerVolumesNetworks(r, env)
	registerCompose(r, env)
	r.Register(actions.Action{Name: "container_runtime.detect", Description: "Detect Docker and Podman: installed, version, service state, features. Read-only.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		return DetectAll(ctx, env), nil
	}})
	r.Register(actions.Action{Name: "container_runtime.status", Description: "One container runtime's status, with counts of containers, images, volumes and networks.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in engineRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		e, err := in.engine()
		if err != nil {
			return nil, err
		}
		return Detect(ctx, env, e.ID), nil
	}})
	r.Register(actions.Action{Name: "container_runtime.install", Mutating: true, Description: "Install Docker or Podman from the system's own package repositories (a job).", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in engineRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		e, err := in.engine()
		if err != nil {
			return nil, err
		}
		if st := Detect(ctx, env, e.ID); st.Installed {
			return nil, actions.Conflict(e.Name + " is already installed. NimVor does not change an existing runtime.")
		}
		if ok, why := installable(env, e); !ok {
			return nil, actions.Failed(why, "")
		}
		j := env.Jobs.Start("container_runtime.install", "container_runtime:"+e.ID, func(ctx context.Context, log io.Writer) (any, error) {
			return Install(ctx, env, e, log)
		})
		return map[string]any{"job_id": j.ID}, nil
	}, Timeout: 30 * time.Second})
	for _, verb := range []string{"start", "stop", "restart", "enable", "disable"} {
		verb := verb
		r.Register(actions.Action{Name: "container_runtime." + verb, Mutating: true, Timeout: 2 * time.Minute, Description: strings.ToUpper(verb[:1]) + verb[1:] + " a container runtime's service" + map[bool]string{true: " (it starts at boot)", false: ""}[verb == "enable"] + ".", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
			var in engineRequest
			if err := host.Decode(raw, &in); err != nil {
				return nil, err
			}
			return control(ctx, env, in, verb)
		}})
	}
}
