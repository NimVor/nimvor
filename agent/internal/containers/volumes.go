package containers

import (
	"context"
	"encoding/json"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/host"
)

var volumeRe = regexp.MustCompile(`^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,127}$`)

// Volume is a named volume NimVor created (or created for a container). The runtime refuses to remove a volume any
// container still uses.
type Volume struct {
	Engine     string   `json:"engine"`
	Name       string   `json:"name"`
	Driver     string   `json:"driver"`
	Mountpoint string   `json:"mountpoint"`
	Created    string   `json:"created"`
	UsedBy     []string `json:"used_by"`
	SizeMB     float64  `json:"size_mb"`
	SizeKnown  bool     `json:"size_known"`
	Backups    int      `json:"backups"`
}

type volumeJSON struct {
	Name       string            `json:"Name"`
	Driver     string            `json:"Driver"`
	Mountpoint string            `json:"Mountpoint"`
	CreatedAt  string            `json:"CreatedAt"`
	Labels     map[string]string `json:"Labels"`
}

func (j volumeJSON) managed() bool { return j.Labels["nimvor.managed"] == "true" }

// ours is a volume NimVor lists, backs up, restores into and removes: one with its label, or one Compose made for an
// application NimVor keeps (Compose labels those with the project only). Mounting a volume by name, in a new container
// or as "external" in a file, still takes NimVor's own label.
func (j volumeJSON) ours(env *host.Env) bool {
	if j.managed() {
		return true
	}
	project := j.Labels[composeProjectLabel]
	if !projectRe.MatchString(project) || !strings.HasPrefix(j.Name, project+"_") {
		return false
	}
	_, ok := readProjectFile(env, project, "compose.yaml")
	return ok
}

const composeProjectLabel = "com.docker.compose.project"

func readVolumes(ctx context.Context, env *host.Env, e Engine, names []string) ([]volumeJSON, error) {
	var out []volumeJSON
	for len(names) > 0 {
		n := len(names)
		if n > 100 {
			n = 100
		}
		args := append([]string{"volume", "inspect", "--format", "{{json .}}", "--"}, names[:n]...)
		names = names[n:]
		b, err := env.Runner.Run(ctx, e.ID, args...)
		if err != nil && len(b) == 0 {
			return nil, friendly("Could not read the volumes.", host.Output(b), err)
		}
		for _, l := range lines(b) {
			var v volumeJSON
			if json.Unmarshal([]byte(l), &v) == nil && v.Name != "" {
				out = append(out, v)
			}
		}
	}
	return out, nil
}

// volumeUse maps a volume name to the NimVor containers that mount it.
func volumeUse(ctx context.Context, env *host.Env, e Engine) map[string][]string {
	use := map[string][]string{}
	cs, err := List(ctx, env, e)
	if err != nil {
		return use
	}
	for _, c := range cs {
		for _, m := range c.Mounts {
			if volumeRe.MatchString(m.Source) {
				use[m.Source] = append(use[m.Source], c.Name)
			}
		}
	}
	return use
}

// ListVolumes returns NimVor's volumes (see ours), by name.
func ListVolumes(ctx context.Context, env *host.Env, e Engine) ([]Volume, error) {
	if err := ready(ctx, env, e); err != nil {
		return nil, err
	}
	out, err := env.Runner.Run(ctx, e.ID, "volume", "ls", "--filter", "label="+execx.ManagedLabel, "--format", "{{.Name}}")
	if err != nil {
		return nil, friendly("Could not list the volumes.", host.Output(out), err)
	}
	compose, err := env.Runner.Run(ctx, e.ID, "volume", "ls", "--filter", "label="+composeProjectLabel, "--format", "{{.Name}}")
	if err != nil {
		return nil, friendly("Could not list the volumes.", host.Output(compose), err)
	}
	var names []string
	for _, n := range append(lines(out), lines(compose)...) {
		if volumeRe.MatchString(n) && !contains(names, n) {
			names = append(names, n)
		}
	}
	raw, err := readVolumes(ctx, env, e, names)
	if err != nil {
		return nil, err
	}
	use := volumeUse(ctx, env, e)
	counts := backupCounts(env)
	list := []Volume{}
	for _, v := range raw {
		if !v.ours(env) {
			continue
		}
		u := use[v.Name]
		sort.Strings(u)
		if u == nil {
			u = []string{}
		}
		list = append(list, Volume{Engine: e.ID, Name: v.Name, Driver: v.Driver, Mountpoint: v.Mountpoint, Created: v.CreatedAt, UsedBy: u, Backups: counts[v.Name]})
	}
	sort.Slice(list, func(a, b int) bool { return list[a].Name < list[b].Name })
	return list, nil
}

// volumeRoot is the folder the runtime keeps volumes in; a volume's data is only ever read from <root>/<name>/_data.
func volumeRoot(ctx context.Context, env *host.Env, e Engine) (string, error) {
	out, err := env.Runner.Run(ctx, e.ID, "info", "--format", "{{json .}}")
	if err != nil {
		return "", friendly("Could not ask the runtime where it keeps volumes.", host.Output(out), err)
	}
	var info infoJSON
	if json.Unmarshal(out, &info) != nil {
		return "", actions.Failed("The runtime's answer was not understood.", "")
	}
	root := ""
	if e.ID == Docker && info.DockerRootDir != "" {
		root = filepath.Join(info.DockerRootDir, "volumes")
	} else if info.Store.VolumePath != "" {
		root = info.Store.VolumePath
	}
	if root == "" || !filepath.IsAbs(root) {
		return "", actions.Failed("The runtime did not say where it keeps volumes (rootless runtimes are not supported for backups yet).", "")
	}
	return root, nil
}

// dataDir validates and resolves a volume's data folder inside the root, with symbolic links refused.
func dataDir(ctx context.Context, env *host.Env, e Engine, name string) (string, error) {
	root, err := volumeRoot(ctx, env, e)
	if err != nil {
		return "", err
	}
	logical := filepath.Join(root, name, "_data")
	real, err := env.Root.Path(logical)
	if err != nil {
		return "", actions.Failed("The volume's folder is not where the runtime says.", err.Error())
	}
	if fi, err := os.Lstat(real); err != nil || !fi.IsDir() || fi.Mode()&os.ModeSymlink != 0 {
		return "", actions.NotFound("The volume has no data folder yet.")
	}
	return real, nil
}

func dirSize(ctx context.Context, dir string) (int64, bool) {
	cctx, cancel := context.WithTimeout(ctx, 20*time.Second)
	defer cancel()
	var total int64
	complete := true
	filepath.WalkDir(dir, func(p string, d fs.DirEntry, err error) error {
		if cctx.Err() != nil {
			complete = false
			return filepath.SkipAll
		}
		if err != nil {
			return nil
		}
		if d.Type().IsRegular() {
			if fi, err := d.Info(); err == nil {
				total += fi.Size()
			}
		}
		return nil
	})
	return total, complete
}

func managedVolume(ctx context.Context, env *host.Env, e Engine, name string) (volumeJSON, error) {
	if !volumeRe.MatchString(name) {
		return volumeJSON{}, invalid("The volume name may use letters, digits, dots, dashes and underscores.")
	}
	list, err := readVolumes(ctx, env, e, []string{name})
	if err != nil {
		return volumeJSON{}, err
	}
	if len(list) == 0 || !list[0].managed() {
		return volumeJSON{}, actions.NotFound("There is no volume " + name + " that NimVor manages.")
	}
	return list[0], nil
}

// ownVolume is managedVolume widened to the volumes of NimVor's Compose applications (see ours).
func ownVolume(ctx context.Context, env *host.Env, e Engine, name string) (volumeJSON, error) {
	if !volumeRe.MatchString(name) {
		return volumeJSON{}, invalid("The volume name may use letters, digits, dots, dashes and underscores.")
	}
	list, err := readVolumes(ctx, env, e, []string{name})
	if err != nil {
		return volumeJSON{}, err
	}
	if len(list) == 0 || !list[0].ours(env) {
		return volumeJSON{}, actions.NotFound("There is no volume " + name + " that NimVor manages.")
	}
	return list[0], nil
}

// InspectVolume reads one volume with its size (counted by walking its folder, at most 20 seconds).
func InspectVolume(ctx context.Context, env *host.Env, e Engine, name string) (Volume, error) {
	if err := ready(ctx, env, e); err != nil {
		return Volume{}, err
	}
	v, err := ownVolume(ctx, env, e, name)
	if err != nil {
		return Volume{}, err
	}
	u := volumeUse(ctx, env, e)[name]
	if u == nil {
		u = []string{}
	}
	sort.Strings(u)
	res := Volume{Engine: e.ID, Name: v.Name, Driver: v.Driver, Mountpoint: v.Mountpoint, Created: v.CreatedAt, UsedBy: u, Backups: backupCounts(env)[name]}
	if dir, err := dataDir(ctx, env, e, name); err == nil {
		sz, ok := dirSize(ctx, dir)
		res.SizeMB, res.SizeKnown = float64(int(float64(sz)/(1<<20)*10+0.5))/10, ok
	}
	return res, nil
}

// CreateVolume makes an empty volume that carries NimVor's label.
func CreateVolume(ctx context.Context, env *host.Env, e Engine, name string) (Volume, error) {
	if err := ready(ctx, env, e); err != nil {
		return Volume{}, err
	}
	if !volumeRe.MatchString(name) {
		return Volume{}, invalid("The volume name may use letters, digits, dots, dashes and underscores.")
	}
	if existing, _ := readVolumes(ctx, env, e, []string{name}); len(existing) > 0 {
		return Volume{}, actions.Conflict("A volume named " + name + " already exists.")
	}
	if out, err := env.Runner.Run(ctx, e.ID, "volume", "create", "--label", execx.ManagedLabel, "--", name); err != nil {
		return Volume{}, friendly("The volume could not be created.", host.Output(out), err)
	}
	return InspectVolume(ctx, env, e, name)
}

// RemoveVolume deletes a volume and its data. Only a volume NimVor created, and only when no container uses it.
func RemoveVolume(ctx context.Context, env *host.Env, e Engine, name string) (any, error) {
	v, err := InspectVolume(ctx, env, e, name)
	if err != nil {
		return nil, err
	}
	if len(v.UsedBy) > 0 {
		return nil, actions.Conflict("The volume is used by " + strings.Join(v.UsedBy, ", ") + ". Remove those containers first.")
	}
	if out, err := env.Runner.Run(ctx, e.ID, "volume", "rm", "--", name); err != nil {
		low := strings.ToLower(host.Output(out))
		if strings.Contains(low, "in use") || strings.Contains(low, "being used") {
			return nil, actions.Conflict("A container on this server (not necessarily one NimVor created) still uses this volume, so it was not removed.")
		}
		return nil, friendly("The volume could not be removed.", host.Output(out), err)
	}
	return map[string]any{"removed": name}, nil
}

// ensureVolumes makes the named volumes a new container mounts: missing ones are created with NimVor's label, and a
// volume that exists but is not NimVor's is refused (it belongs to something else).
func ensureVolumes(ctx context.Context, env *host.Env, e Engine, r CreateRequest) error {
	return checkVolumes(ctx, env, e, r, false)
}

// checkVolumes is ensureVolumes, or with dry set only the checks (nothing is created).
func checkVolumes(ctx context.Context, env *host.Env, e Engine, r CreateRequest, dry bool) error {
	for _, m := range r.Mounts {
		if strings.HasPrefix(m.Source, "data:") {
			continue
		}
		existing, err := readVolumes(ctx, env, e, []string{m.Source})
		if err != nil {
			return err
		}
		switch {
		case len(existing) > 0 && !existing[0].managed():
			return actions.Conflict("The volume " + m.Source + " exists but was not created by NimVor, so it is not used. Choose another name.")
		case len(existing) == 0 && dry:
		case len(existing) == 0:
			if out, err := env.Runner.Run(ctx, e.ID, "volume", "create", "--label", execx.ManagedLabel, "--", m.Source); err != nil {
				return friendly("The volume "+m.Source+" could not be created.", host.Output(out), err)
			}
		}
	}
	return nil
}
