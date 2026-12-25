package containers

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// A replacement sets the old container aside as "<name>-old" and removes it only once the new one has stayed up. If the
// agent stops in between, both (or only the old one) are left. Recover settles that: the person says which to keep.

// Recover keeps either the container now called name ("current") or the one set aside ("old") and removes the other.
func Recover(ctx context.Context, env *host.Env, e Engine, name, keep string) (any, error) {
	if keep != "current" && keep != "old" {
		return nil, invalid("Choose which container to keep: the current one or the old one.")
	}
	if err := ready(ctx, env, e); err != nil {
		return nil, err
	}
	for _, j := range env.Jobs.Active() {
		if j.Target == "container:"+name {
			return nil, actions.Conflict("Something is still being done to " + name + ". Wait for it to finish.")
		}
	}
	backup := name + "-old"
	old, err := Inspect(ctx, env, e, backup)
	if err != nil {
		return nil, actions.NotFound("There is no " + backup + " to settle.")
	}
	current, curErr := Inspect(ctx, env, e, name)
	have := curErr == nil
	if !have {
		// Only a missing container may be replaced: any other failure (including a container of that name that is not
		// NimVor's) stops here.
		if out, err := env.Runner.Run(ctx, e.ID, "inspect", "--format", "{{json .}}", "--", name); err == nil || !noSuch(host.Output(out)) {
			return nil, curErr
		}
	}
	run := func(what string, args ...string) error {
		if out, err := env.Runner.Run(ctx, e.ID, args...); err != nil {
			return friendly(what, host.Output(out), err)
		}
		return nil
	}
	if keep == "current" {
		if !have {
			return nil, actions.Conflict("There is no container called " + name + " to keep. Choose the old one.")
		}
		verb := []string{"rm", "--", backup}
		if old.Running {
			verb = []string{"rm", "-f", "--", backup}
		}
		if err := run("The old container could not be removed.", verb...); err != nil {
			return nil, err
		}
		return current, nil
	}
	if have {
		if err := run("The current container could not be removed.", "rm", "-f", "--", name); err != nil {
			return nil, err
		}
	}
	if err := run("The old container could not be given its name back; it is still there as "+backup+".", "rename", "--", backup, name); err != nil {
		return nil, err
	}
	if old.Restart != "no" && !old.Running {
		if err := run("The old container is back under its name but did not start.", "start", "--", name); err != nil {
			return nil, err
		}
	}
	return Inspect(ctx, env, e, name)
}

// noSuch says whether the runtime's answer means the container is simply not there.
func noSuch(out string) bool {
	low := strings.ToLower(out)
	return strings.Contains(low, "no such container") || strings.Contains(low, "no such object") || strings.Contains(low, "no container with name")
}

// sweepEnvFiles removes environment files that an interrupted creation left behind (they hold secrets). Files in use are
// never this old: each is removed as soon as its container is created.
func sweepEnvFiles(env *host.Env) {
	dir, err := env.Root.Path(execx.ContainerEnvDir)
	if err != nil {
		return
	}
	entries, err := os.ReadDir(dir)
	if err != nil {
		return
	}
	for _, f := range entries {
		info, err := f.Info()
		if err != nil || !info.Mode().IsRegular() || filepath.Ext(f.Name()) != ".env" || time.Since(info.ModTime()) < time.Hour {
			continue
		}
		_, _ = env.Writer.Remove(filepath.Join(execx.ContainerEnvDir, f.Name()))
	}
}
