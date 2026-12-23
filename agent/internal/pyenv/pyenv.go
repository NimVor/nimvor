// Package pyenv manages a website's Python virtual environment and its pip packages.
//
// The environment is a folder named .venv inside the website's project folder, owned by the website's account. Every
// command runs as that account, never as root, with pip told never to prompt. A package request is a plain name with an
// optional version, never an option, so a request cannot become a pip flag; a requirements file is read from inside the
// project only. Which interpreter makes the environment is chosen from the interpreters NimVor lists (the system's own
// or a NimVor-managed runtime).
package pyenv

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"path/filepath"
	"regexp"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/runtimemgr"
	"github.com/NimVor/nimvor/agent/internal/validate"
)

// Site identifies a website's project folder.
type Site struct {
	Domain  string `json:"domain"`
	User    string `json:"user"`
	Root    string `json:"root"`
	Project string `json:"project,omitempty"` // folder inside the website, default the website folder itself
}

// pkgRe is one requirement: a name, optional extras and an optional version constraint. Nothing that starts with "-"
// can match, nor a URL, a path or a VCS reference.
var pkgRe = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._-]{0,80}(\[[A-Za-z0-9,_-]{1,60}\])?((==|>=|<=|~=|!=|<|>)[A-Za-z0-9.*+!_-]{1,40})?$`)

var reqFileRe = regexp.MustCompile(`^[A-Za-z0-9._/-]{1,120}$`)

// ValidPackage reports whether a requirement is acceptable.
func ValidPackage(p string) bool { return pkgRe.MatchString(p) }

type paths struct {
	root, project, venv, real string // real is the project folder on disk
	realVenv                  string // and its .venv on disk
	cred                      *execx.Credential
}

func resolve(env *host.Env, s Site) (*paths, error) {
	if err := validate.Domain("domain", s.Domain); err != nil {
		return nil, host.Invalid(err)
	}
	if err := validate.Username("user", s.User); err != nil {
		return nil, host.Invalid(err)
	}
	if s.Root == "" {
		s.Root = filepath.Join(env.Cfg.SitesRoot, s.Domain)
	}
	if err := validate.Within("root", env.Cfg.SitesRoot, s.Root); err != nil {
		return nil, host.Invalid(err)
	}
	if err := validate.RelPath("project", s.Project); err != nil {
		return nil, host.Invalid(err)
	}
	proj := filepath.Join(s.Root, s.Project)
	if err := validate.Within("project", s.Root, proj); err != nil {
		return nil, host.Invalid(err)
	}
	if !env.Root.IsDir(proj) {
		return nil, actions.InvalidParams("project: that folder does not exist in the website")
	}
	cred, _, err := env.Credential(s.User)
	if err != nil {
		return nil, actions.InvalidParams("user: " + err.Error())
	}
	real, err := env.Root.Path(proj)
	if err != nil {
		return nil, host.Invalid(err)
	}
	return &paths{root: s.Root, project: proj, venv: filepath.Join(proj, ".venv"), real: real, realVenv: filepath.Join(real, ".venv"), cred: cred}, nil
}

// execAs runs a program as the website's account with its arguments passed as arguments (never interpolated into a
// shell string): sh -c 'exec "$@"' sh <program> <args...>.
func execAs(ctx context.Context, env *host.Env, p *paths, timeout time.Duration, out io.Writer, bin string, args ...string) ([]byte, error) {
	a := append([]string{"-c", `exec "$@"`, "sh", bin}, args...)
	o := execx.Opts{As: p.cred, Dir: p.real, Timeout: timeout, Env: []string{"PIP_DISABLE_PIP_VERSION_CHECK=1", "PIP_NO_INPUT=1", "PYTHONDONTWRITEBYTECODE=1", "PYTHONNOUSERSITE=1"}}
	if out != nil {
		o.Output = out
	}
	return env.Runner.RunWith(ctx, "sh", o, a...)
}

// Interpreter resolves "", "system", or "python:<version>" to an interpreter file.
func Interpreter(env *host.Env, selection string) (string, error) {
	if selection == "" || selection == "system" {
		for _, c := range []string{"/usr/bin/python3", "/usr/local/bin/python3"} {
			if env.Root.Exists(c) {
				return c, nil
			}
		}
		return "", fmt.Errorf("Python 3 is not installed on this server; install it under Packages or add a Python runtime")
	}
	dir, err := runtimemgr.BinDir(env, selection)
	if err != nil {
		return "", err
	}
	_, ver, _ := strings.Cut(selection, ":")
	for _, name := range []string{"python3", "python" + ver} {
		if env.Root.Exists(filepath.Join(dir, name)) {
			return filepath.Join(dir, name), nil
		}
	}
	return "", fmt.Errorf("the Python %s runtime has no interpreter", ver)
}

// Package is one installed package.
type Package struct {
	Name    string `json:"name"`
	Version string `json:"version"`
}

// Env describes a project's environment.
type Env struct {
	Exists       bool      `json:"exists"`
	Path         string    `json:"path"`
	Python       string    `json:"python,omitempty"`
	Pip          string    `json:"pip,omitempty"`
	Packages     []Package `json:"packages"`
	Requirements []string  `json:"requirements_files"`
	PyProject    bool      `json:"pyproject"`
}

var pipVerRe = regexp.MustCompile(`^pip ([0-9][0-9A-Za-z.]*)`)

// Describe reports the environment of a project.
func Describe(ctx context.Context, env *host.Env, s Site) (*Env, error) {
	p, err := resolve(env, s)
	if err != nil {
		return nil, err
	}
	e := &Env{Path: p.venv, Packages: []Package{}, Requirements: []string{}}
	for _, f := range []string{"requirements.txt", "requirements-dev.txt", "requirements/base.txt", "requirements/dev.txt"} {
		if env.Root.Exists(filepath.Join(p.project, f)) {
			e.Requirements = append(e.Requirements, f)
		}
	}
	e.PyProject = env.Root.Exists(filepath.Join(p.project, "pyproject.toml"))
	py := filepath.Join(p.realVenv, "bin/python")
	if !env.Root.Exists(filepath.Join(p.venv, "bin/python")) {
		return e, nil
	}
	e.Exists = true
	if out, err := execAs(ctx, env, p, 30*time.Second, nil, py, "--version"); err == nil {
		e.Python = strings.TrimSpace(strings.TrimPrefix(strings.TrimSpace(string(out)), "Python"))
	}
	if out, err := execAs(ctx, env, p, 30*time.Second, nil, py, "-m", "pip", "--version"); err == nil {
		if m := pipVerRe.FindStringSubmatch(strings.TrimSpace(string(out))); m != nil {
			e.Pip = m[1]
		}
	}
	if out, err := execAs(ctx, env, p, time.Minute, nil, py, "-m", "pip", "list", "--format=json", "--disable-pip-version-check"); err == nil {
		var list []Package
		if json.Unmarshal(bytes.TrimSpace(out), &list) == nil {
			e.Packages = list
		}
	}
	return e, nil
}

// CreateRequest makes (or remakes) the environment.
type CreateRequest struct {
	Site
	Python   string `json:"python,omitempty"` // "", "system" or "python:<version>"
	Recreate bool   `json:"recreate,omitempty"`
}

// Create makes the environment with the chosen interpreter.
func Create(ctx context.Context, env *host.Env, in CreateRequest, log io.Writer) (*Env, error) {
	p, err := resolve(env, in.Site)
	if err != nil {
		return nil, err
	}
	if env.Root.Exists(filepath.Join(p.venv, "bin/python")) && !in.Recreate {
		return nil, actions.Conflict("This project already has a Python environment. Remove it first, or choose to recreate it.")
	}
	hostBin, err := Interpreter(env, in.Python)
	if err != nil {
		return nil, actions.Failed(err.Error(), "")
	}
	bin, err := env.Root.Path(hostBin)
	if err != nil {
		return nil, actions.Failed(err.Error(), "")
	}
	if env.Root.Exists(p.venv) {
		if _, err := execAs(ctx, env, p, 5*time.Minute, log, "/bin/rm", "-rf", "--", p.realVenv); err != nil {
			return nil, actions.Failed("The old environment could not be removed.", err.Error())
		}
	}
	fmt.Fprintf(log, "Creating the environment with %s\n", bin)
	out, err := execAs(ctx, env, p, 5*time.Minute, nil, bin, "-m", "venv", p.realVenv)
	if err != nil {
		msg := "The environment could not be created."
		if strings.Contains(string(out), "ensurepip") || strings.Contains(string(out), "No module named venv") {
			msg += " This Python lacks the venv module: on Debian and Ubuntu install the python3-venv package under Packages."
		}
		return nil, actions.Failed(msg, tail(string(out)))
	}
	return Describe(ctx, env, in.Site)
}

// InstallRequest installs packages.
type InstallRequest struct {
	Site
	Packages     []string `json:"packages,omitempty"`
	Requirements string   `json:"requirements,omitempty"` // a file inside the project
	Upgrade      bool     `json:"upgrade,omitempty"`
}

func (in InstallRequest) check(env *host.Env, p *paths) error {
	if len(in.Packages) == 0 && in.Requirements == "" {
		return actions.InvalidParams("packages: name a package or a requirements file")
	}
	if len(in.Packages) > 50 {
		return actions.InvalidParams("packages: at most 50 at a time")
	}
	for _, pk := range in.Packages {
		if !pkgRe.MatchString(pk) {
			return actions.InvalidParams("packages: \"" + trunc(pk) + "\" is not a package name with an optional version (for example requests or flask==3.0.0)")
		}
	}
	if in.Requirements != "" {
		if !reqFileRe.MatchString(in.Requirements) || strings.HasPrefix(in.Requirements, "-") || strings.HasPrefix(in.Requirements, "/") || strings.Contains(in.Requirements, "..") {
			return actions.InvalidParams("requirements: use a file inside the project, such as requirements.txt")
		}
		if !env.Root.Exists(filepath.Join(p.project, in.Requirements)) {
			return actions.InvalidParams("requirements: " + in.Requirements + " does not exist in the project")
		}
	}
	return nil
}

func trunc(s string) string {
	if len(s) > 60 {
		return s[:60] + "…"
	}
	return s
}

func tail(s string) string {
	s = strings.TrimSpace(s)
	if len(s) > 2000 {
		s = "…" + s[len(s)-2000:]
	}
	return s
}

// Install runs pip install in the environment (called inside a job).
func Install(ctx context.Context, env *host.Env, in InstallRequest, log io.Writer) (*Env, error) {
	p, err := resolve(env, in.Site)
	if err != nil {
		return nil, err
	}
	if err := in.check(env, p); err != nil {
		return nil, err
	}
	py := filepath.Join(p.realVenv, "bin/python")
	if !env.Root.Exists(filepath.Join(p.venv, "bin/python")) {
		return nil, actions.Failed("This project has no Python environment yet. Create it first.", "")
	}
	args := []string{"-m", "pip", "install", "--disable-pip-version-check", "--no-input"}
	if in.Upgrade {
		args = append(args, "--upgrade")
	}
	if in.Requirements != "" {
		args = append(args, "-r", in.Requirements)
	}
	args = append(args, in.Packages...)
	fmt.Fprintf(log, "$ pip install %s\n", strings.Join(args[5:], " "))
	if _, err := execAs(ctx, env, p, 30*time.Minute, log, py, args...); err != nil {
		return nil, actions.Failed("pip could not install the packages (see the log).", "")
	}
	return Describe(ctx, env, in.Site)
}

// UninstallRequest removes packages.
type UninstallRequest struct {
	Site
	Packages []string `json:"packages"`
}

// Uninstall removes packages from the environment.
func Uninstall(ctx context.Context, env *host.Env, in UninstallRequest) (*Env, error) {
	p, err := resolve(env, in.Site)
	if err != nil {
		return nil, err
	}
	if len(in.Packages) == 0 || len(in.Packages) > 50 {
		return nil, actions.InvalidParams("packages: name one to 50 packages")
	}
	for _, pk := range in.Packages {
		if !regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._-]{0,80}$`).MatchString(pk) {
			return nil, actions.InvalidParams("packages: \"" + trunc(pk) + "\" is not a package name")
		}
		switch strings.ToLower(pk) {
		case "pip", "setuptools", "wheel":
			return nil, actions.InvalidParams("packages: " + pk + " is part of the environment itself")
		}
	}
	py := filepath.Join(p.realVenv, "bin/python")
	if !env.Root.Exists(filepath.Join(p.venv, "bin/python")) {
		return nil, actions.Failed("This project has no Python environment.", "")
	}
	args := append([]string{"-m", "pip", "uninstall", "--yes", "--disable-pip-version-check"}, in.Packages...)
	if out, err := execAs(ctx, env, p, 10*time.Minute, nil, py, args...); err != nil {
		return nil, actions.Failed("pip could not remove the packages.", tail(string(out)))
	}
	return Describe(ctx, env, in.Site)
}

// Remove deletes the environment; the project's own files are not touched.
func Remove(ctx context.Context, env *host.Env, s Site) error {
	p, err := resolve(env, s)
	if err != nil {
		return err
	}
	if !env.Root.Exists(p.venv) {
		return actions.NotFound("This project has no Python environment.")
	}
	if _, err := execAs(ctx, env, p, 5*time.Minute, nil, "/bin/rm", "-rf", "--", p.realVenv); err != nil {
		return actions.Failed("The environment could not be removed.", err.Error())
	}
	return nil
}

// Register adds the actions.
func Register(r *actions.Registry, env *host.Env) {
	r.Register(actions.Action{Name: "pyenv.status", Description: "A website project's Python environment (.venv): whether it exists, its Python and pip versions, the installed packages, the requirements files found, and the interpreters it can be made with. Changes nothing.", Timeout: 2 * time.Minute, Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var s Site
		if err := host.Decode(raw, &s); err != nil {
			return nil, err
		}
		e, err := Describe(ctx, env, s)
		if err != nil {
			return nil, err
		}
		return map[string]any{"environment": e, "interpreters": interpreters(env)}, nil
	}})

	r.Register(actions.Action{Name: "pyenv.create", Mutating: true, Timeout: 6 * time.Minute, Description: "Create a website project's Python virtual environment (.venv) with the system's Python or a NimVor-managed runtime, as the website's account. An existing one is only replaced when asked.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in CreateRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		return Create(ctx, env, in, io.Discard)
	}})

	r.Register(actions.Action{Name: "pyenv.install", Mutating: true, Description: "Install pip packages (plain names with optional versions) or a requirements file from inside the project into the project's virtual environment, as the website's account (job).", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in InstallRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		p, err := resolve(env, in.Site)
		if err != nil {
			return nil, err
		}
		if err := in.check(env, p); err != nil {
			return nil, err
		}
		j := env.Jobs.Start("pyenv.install", "site:"+in.Domain, func(ctx context.Context, log io.Writer) (any, error) {
			return Install(ctx, env, in, log)
		})
		return map[string]any{"job_id": j.ID}, nil
	}})

	r.Register(actions.Action{Name: "pyenv.uninstall", Mutating: true, Timeout: 11 * time.Minute, Description: "Remove pip packages from a website project's virtual environment.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in UninstallRequest
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		return Uninstall(ctx, env, in)
	}})

	r.Register(actions.Action{Name: "pyenv.remove", Mutating: true, Timeout: 6 * time.Minute, Description: "Delete a website project's Python virtual environment (.venv). The project's own files are not touched.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var s Site
		if err := host.Decode(raw, &s); err != nil {
			return nil, err
		}
		return map[string]any{"removed": true}, Remove(ctx, env, s)
	}})
}

type interp struct {
	Selection string `json:"selection"`
	Label     string `json:"label"`
	Managed   bool   `json:"managed"`
}

func interpreters(env *host.Env) []interp {
	out := []interp{}
	if _, err := Interpreter(env, "system"); err == nil {
		out = append(out, interp{Selection: "system", Label: "The system's Python 3"})
	}
	for _, rt := range runtimemgr.List(env).Python {
		out = append(out, interp{Selection: "python:" + rt.Version, Label: "Python " + rt.Version + " (installed by NimVor)", Managed: true})
	}
	return out
}
