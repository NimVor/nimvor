package deploy

import (
	"context"
	"encoding/json"
	"fmt"
	"path/filepath"
	"regexp"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/validate"
)

// RepoRequest names a website's Git checkout.
type RepoRequest struct {
	Domain string `json:"domain"`
	User   string `json:"user"`
	Root   string `json:"root"`
	Path   string `json:"path"`
	Branch string `json:"branch,omitempty"`
	Force  bool   `json:"force,omitempty"`
}

type repo struct {
	req    RepoRequest
	cred   *execx.Credential
	dir    string // the checkout on disk
	gitEnv []string
}

func openRepo(env *host.Env, in RepoRequest) (*repo, error) {
	if err := validate.Domain("domain", in.Domain); err != nil {
		return nil, host.Invalid(err)
	}
	if err := validate.Username("user", in.User); err != nil {
		return nil, host.Invalid(err)
	}
	if in.Root == "" {
		in.Root = filepath.Join(env.Cfg.SitesRoot, in.Domain)
	}
	if err := validate.Within("root", env.Cfg.SitesRoot, in.Root); err != nil {
		return nil, host.Invalid(err)
	}
	if in.Path == "" || in.Path == "." {
		return nil, actions.InvalidParams("path: choose the folder of the checkout inside the website")
	}
	if err := validate.RelPath("path", in.Path); err != nil {
		return nil, host.Invalid(err)
	}
	if err := validate.Within("path", in.Root, filepath.Join(in.Root, in.Path)); err != nil {
		return nil, host.Invalid(err)
	}
	if in.Branch != "" {
		if err := validate.GitRef("branch", in.Branch); err != nil {
			return nil, host.Invalid(err)
		}
	}
	if !env.Root.Exists(filepath.Join(in.Root, in.Path, ".git")) {
		return nil, actions.NotFound(in.Path + " is not a Git checkout yet. Deploy once to clone the repository.")
	}
	cred, _, err := env.Credential(in.User)
	if err != nil {
		return nil, actions.InvalidParams("user: " + err.Error())
	}
	root, _ := env.Root.Path(in.Root)
	dir, err := env.Root.Path(filepath.Join(in.Root, in.Path))
	if err != nil {
		return nil, host.Invalid(err)
	}
	return &repo{req: in, cred: cred, dir: dir, gitEnv: gitEnv(root)}, nil
}

// git runs one git command as the website's account. Hooks and the file/ext transports are off, and so is the file
// system monitor (a repository's own configuration must not start programs for a plain status).
func (r *repo) git(ctx context.Context, env *host.Env, timeout time.Duration, args ...string) (string, error) {
	a := append([]string{"-c", "core.fsmonitor=false", "-c", "core.pager=cat"}, gitArgs(args...)...)
	out, err := env.Runner.RunWith(ctx, "git", execx.Opts{As: r.cred, Dir: r.dir, Env: append(r.gitEnv, "GIT_OPTIONAL_LOCKS=0"), Timeout: timeout}, a...)
	return strings.TrimRight(string(out), "\r\n"), err
}

var credRe = regexp.MustCompile(`(https?://)[^/@\s]+@`)

// hideCredentials removes a user name and password (or token) from a remote URL.
func hideCredentials(s string) string { return credRe.ReplaceAllString(s, "${1}") }

// FileChange is one changed path.
type FileChange struct {
	Status string `json:"status"` // the two-letter porcelain code
	Path   string `json:"path"`
}

// Commit is one line of the history.
type Commit struct {
	Hash    string `json:"hash"`
	Author  string `json:"author"`
	Date    string `json:"date"`
	Subject string `json:"subject"`
}

// Branch is a local or remote branch.
type Branch struct {
	Name    string `json:"name"`
	Remote  bool   `json:"remote"`
	Current bool   `json:"current"`
	Hash    string `json:"hash"`
	Date    string `json:"date"`
	Subject string `json:"subject"`
}

// RepoStatus is the state of a checkout.
type RepoStatus struct {
	Branch   string       `json:"branch"`
	Detached bool         `json:"detached"`
	Upstream string       `json:"upstream,omitempty"`
	Ahead    int          `json:"ahead"`
	Behind   int          `json:"behind"`
	Clean    bool         `json:"clean"`
	Changes  []FileChange `json:"changes"`
	More     int          `json:"more_changes,omitempty"`
	Remotes  []string     `json:"remotes"`
	Branches []Branch     `json:"branches"`
	Log      []Commit     `json:"log"`
}

var aheadRe = regexp.MustCompile(`ahead ([0-9]+)`)
var behindRe = regexp.MustCompile(`behind ([0-9]+)`)

// Status reports the checkout's branch, changes, remotes, branches and recent history without changing anything.
func Status(ctx context.Context, env *host.Env, in RepoRequest) (*RepoStatus, error) {
	r, err := openRepo(env, in)
	if err != nil {
		return nil, err
	}
	st := &RepoStatus{Changes: []FileChange{}, Remotes: []string{}, Branches: []Branch{}, Log: []Commit{}}
	out, err := r.git(ctx, env, time.Minute, "status", "--porcelain=v1", "--branch", "--untracked-files=normal")
	if err != nil {
		return nil, actions.Failed("The checkout could not be read. It may be damaged; deploy again to repair it.", "")
	}
	for i, line := range strings.Split(out, "\n") {
		if i == 0 && strings.HasPrefix(line, "## ") {
			head := strings.TrimPrefix(line, "## ")
			if strings.HasPrefix(head, "HEAD (no branch)") {
				st.Detached = true
				st.Branch = "(detached)"
			} else if strings.HasPrefix(head, "No commits yet on ") {
				st.Branch = strings.TrimPrefix(head, "No commits yet on ")
			} else {
				name, rest, _ := strings.Cut(head, "...")
				st.Branch = name
				if rest != "" {
					up, _, _ := strings.Cut(rest, " ")
					st.Upstream = up
					if m := aheadRe.FindStringSubmatch(rest); m != nil {
						fmt.Sscan(m[1], &st.Ahead)
					}
					if m := behindRe.FindStringSubmatch(rest); m != nil {
						fmt.Sscan(m[1], &st.Behind)
					}
				}
			}
			continue
		}
		if len(line) < 4 {
			continue
		}
		if len(st.Changes) >= 200 {
			st.More++
			continue
		}
		st.Changes = append(st.Changes, FileChange{Status: strings.TrimSpace(line[:2]), Path: strings.Trim(line[3:], `"`)})
	}
	st.Clean = len(st.Changes) == 0 && st.More == 0
	if out, err := r.git(ctx, env, time.Minute, "remote", "-v"); err == nil {
		seen := map[string]bool{}
		for _, l := range strings.Split(out, "\n") {
			l = hideCredentials(strings.TrimSpace(l))
			if l != "" && !seen[l] {
				seen[l] = true
				st.Remotes = append(st.Remotes, l)
			}
		}
	}
	if out, err := r.git(ctx, env, time.Minute, "for-each-ref", "--count=200", "--sort=-committerdate", "--format=%(HEAD)%09%(refname)%09%(objectname:short)%09%(committerdate:iso-strict)%09%(contents:subject)", "refs/heads", "refs/remotes"); err == nil {
		for _, l := range strings.Split(out, "\n") {
			f := strings.SplitN(l, "\t", 5)
			if len(f) < 5 {
				continue
			}
			b := Branch{Current: f[0] == "*", Hash: f[2], Date: f[3], Subject: clipRunes(f[4], 200)}
			switch {
			case strings.HasPrefix(f[1], "refs/heads/"):
				b.Name = strings.TrimPrefix(f[1], "refs/heads/")
			case strings.HasPrefix(f[1], "refs/remotes/"):
				b.Name, b.Remote = strings.TrimPrefix(f[1], "refs/remotes/"), true
				if strings.HasSuffix(b.Name, "/HEAD") {
					continue
				}
			default:
				continue
			}
			st.Branches = append(st.Branches, b)
		}
	}
	if out, err := r.git(ctx, env, time.Minute, "log", "-n", "15", "--format=%H%x09%an%x09%aI%x09%s"); err == nil {
		for _, l := range strings.Split(out, "\n") {
			f := strings.SplitN(l, "\t", 4)
			if len(f) == 4 {
				st.Log = append(st.Log, Commit{Hash: f[0], Author: clipRunes(f[1], 80), Date: f[2], Subject: clipRunes(f[3], 200)})
			}
		}
	}
	return st, nil
}

func clipRunes(s string, n int) string {
	r := []rune(s)
	if len(r) > n {
		return string(r[:n]) + "…"
	}
	return s
}

// Fetch brings the remote's branches up to date (nothing in the working files changes).
func Fetch(ctx context.Context, env *host.Env, in RepoRequest) (*RepoStatus, error) {
	r, err := openRepo(env, in)
	if err != nil {
		return nil, err
	}
	if _, err := r.git(ctx, env, 3*time.Minute, "fetch", "--prune", "origin"); err != nil {
		return nil, actions.Failed("git fetch failed. Check that the repository is reachable and that its deploy key still has access.", "")
	}
	return Status(ctx, env, in)
}

// dirty reports whether the working files have changes that switching branches could lose.
func (r *repo) dirty(ctx context.Context, env *host.Env) (bool, error) {
	out, err := r.git(ctx, env, time.Minute, "status", "--porcelain=v1", "--untracked-files=no")
	return out != "", err
}

// Checkout switches the checkout to a branch that exists (locally or on origin). It refuses while tracked files have
// changes, unless Force is set; the next deployment returns to the deployment branch.
func Checkout(ctx context.Context, env *host.Env, in RepoRequest) (*RepoStatus, error) {
	if in.Branch == "" {
		return nil, actions.InvalidParams("branch: choose a branch")
	}
	r, err := openRepo(env, in)
	if err != nil {
		return nil, err
	}
	if d, err := r.dirty(ctx, env); err != nil {
		return nil, actions.Failed("The checkout could not be read.", "")
	} else if d && !in.Force {
		return nil, actions.Conflict("The checkout has uncommitted changes that switching would lose. Commit or discard them first, or confirm that they may be discarded.")
	}
	local, _ := r.git(ctx, env, time.Minute, "rev-parse", "--verify", "--quiet", "refs/heads/"+in.Branch)
	remote, _ := r.git(ctx, env, time.Minute, "rev-parse", "--verify", "--quiet", "refs/remotes/origin/"+in.Branch)
	args := []string{"checkout"}
	if in.Force {
		args = append(args, "--force")
	}
	switch {
	case local != "":
		args = append(args, in.Branch, "--")
	case remote != "":
		args = append(args, "-B", in.Branch, "--track", "origin/"+in.Branch, "--")
	default:
		return nil, actions.NotFound("There is no branch " + in.Branch + ". Fetch first if it is new on the remote.")
	}
	if _, err := r.git(ctx, env, 5*time.Minute, args...); err != nil {
		return nil, actions.Failed("git could not switch to "+in.Branch+".", "")
	}
	return Status(ctx, env, in)
}

// Pull fast-forwards the current branch to its upstream (never a merge or rebase).
func Pull(ctx context.Context, env *host.Env, in RepoRequest) (*RepoStatus, error) {
	r, err := openRepo(env, in)
	if err != nil {
		return nil, err
	}
	if d, err := r.dirty(ctx, env); err != nil {
		return nil, actions.Failed("The checkout could not be read.", "")
	} else if d {
		return nil, actions.Conflict("The checkout has uncommitted changes. Commit or discard them before pulling.")
	}
	if _, err := r.git(ctx, env, 3*time.Minute, "fetch", "--prune", "origin"); err != nil {
		return nil, actions.Failed("git fetch failed. Check that the repository is reachable and that its deploy key still has access.", "")
	}
	if _, err := r.git(ctx, env, 5*time.Minute, "merge", "--ff-only", "@{upstream}"); err != nil {
		return nil, actions.Conflict("The branch cannot be fast-forwarded: it has commits of its own, or no upstream. Nothing was changed.")
	}
	return Status(ctx, env, in)
}

func registerGitOps(r *actions.Registry, env *host.Env) {
	dec := func(raw json.RawMessage) (RepoRequest, error) {
		var in RepoRequest
		return in, host.Decode(raw, &in)
	}
	r.Register(actions.Action{Name: "git.status", Timeout: 3 * time.Minute, Description: "The state of a website's Git checkout without changing it: current branch, ahead and behind, changed files, remotes (credentials hidden), branches and recent commits.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		in, err := dec(raw)
		if err != nil {
			return nil, err
		}
		return Status(ctx, env, in)
	}})
	r.Register(actions.Action{Name: "git.fetch", Mutating: true, Timeout: 5 * time.Minute, Description: "Fetch the remote's branches into a website's Git checkout, as the website's account. The working files do not change.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		in, err := dec(raw)
		if err != nil {
			return nil, err
		}
		return Fetch(ctx, env, in)
	}})
	r.Register(actions.Action{Name: "git.checkout", Mutating: true, Timeout: 10 * time.Minute, Description: "Switch a website's Git checkout to an existing branch. Refused while tracked files have uncommitted changes unless forced. The next deployment returns to the deployment branch.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		in, err := dec(raw)
		if err != nil {
			return nil, err
		}
		return Checkout(ctx, env, in)
	}})
	r.Register(actions.Action{Name: "git.pull", Mutating: true, Timeout: 10 * time.Minute, Description: "Fast-forward a website's current branch to its upstream (fetch, then a fast-forward only merge). Refused with uncommitted changes or when the branch has diverged; nothing is merged or rebased.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		in, err := dec(raw)
		if err != nil {
			return nil, err
		}
		return Pull(ctx, env, in)
	}})
}
