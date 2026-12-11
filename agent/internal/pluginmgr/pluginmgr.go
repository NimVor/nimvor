// Package pluginmgr puts plugins from the plugin store on disk. A plugin is PHP code that runs inside the panel, so what is installed here is
// treated as untrusted until proven otherwise: the panel (which has already checked the catalog's signature and the archive's checksum) leaves
// the archive in a staging folder that only it can write; the agent, which runs as root, checks the checksum again, unpacks only plain files and
// folders into a fresh folder, checks the manifest and moves it into place as root's own, so the panel account cannot alter an installed plugin.
package pluginmgr

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"context"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path"
	"path/filepath"
	"regexp"
	"strings"
	"syscall"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
)

const (
	// PluginsDir holds the installed plugins (the panel reads them from here); StagingDir is where the panel leaves a downloaded archive.
	PluginsDir = "/opt/nimvor/plugins"
	StagingDir = "/var/lib/nimvor/plugin-staging"
	// Marker is written into plugins installed by the store; only those are replaced or removed by it, never a plugin put there by hand.
	Marker = ".nimvor-store"

	maxArchive  = 8 << 20
	maxUnpacked = 20 << 20
	maxEntries  = 500
)

var (
	nameRe   = regexp.MustCompile(`^[a-z][a-z0-9-]{1,39}$`)
	sha256Re = regexp.MustCompile(`^[0-9a-f]{64}$`)
	verRe    = regexp.MustCompile(`^[0-9]+\.[0-9]+\.[0-9]+([-+][0-9A-Za-z.-]{1,30})?$`)
)

func rnd() string {
	b := make([]byte, 6)
	rand.Read(b)
	return hex.EncodeToString(b)
}

// readStaged reads the archive the panel left, refusing anything but a plain file of a sane size, and checks its checksum.
func readStaged(env *host.Env, name, want string) ([]byte, error) {
	real, err := env.Root.Path(filepath.Join(StagingDir, name+".tar.gz"))
	if err != nil {
		return nil, err
	}
	fi, err := os.Lstat(real)
	if err != nil {
		return nil, errors.New("the downloaded archive is not there")
	}
	if !fi.Mode().IsRegular() {
		return nil, errors.New("the downloaded archive is not a plain file")
	}
	if fi.Size() > maxArchive {
		return nil, fmt.Errorf("the archive is larger than %d MB", maxArchive>>20)
	}
	f, err := os.OpenFile(real, os.O_RDONLY|syscall.O_NOFOLLOW, 0)
	if err != nil {
		return nil, err
	}
	defer f.Close()
	b, err := io.ReadAll(io.LimitReader(f, maxArchive+1))
	if err != nil || len(b) > maxArchive {
		return nil, errors.New("the archive could not be read")
	}
	sum := sha256.Sum256(b)
	if hex.EncodeToString(sum[:]) != want {
		return nil, errors.New("the archive does not match its checksum")
	}
	return b, nil
}

// cleanName turns an archive entry name into a path inside the plugin, or "" for the archive's own top folder.
func cleanName(n, plugin string) (string, error) {
	if n == "" || strings.ContainsRune(n, 0) || strings.HasPrefix(n, "/") {
		return "", fmt.Errorf("unsafe name %q", n)
	}
	n = strings.TrimPrefix(path.Clean(n), "./")
	for _, part := range strings.Split(n, "/") {
		if part == ".." {
			return "", fmt.Errorf("unsafe name %q", n)
		}
	}
	// GitHub's release archives hold everything in one folder (named after the plugin or the plugin and its version).
	if n == "." {
		return "", nil
	}
	return n, nil
}

// unpack writes the archive's files and folders under dest: nothing else (no links, devices or special files), nothing hidden, nothing
// outside dest, within the limits above. A single top folder shared by every entry is dropped.
func unpack(b []byte, dest, plugin string) error {
	zr, err := gzip.NewReader(bytes.NewReader(b))
	if err != nil {
		return errors.New("the archive is not a .tar.gz")
	}
	tr := tar.NewReader(io.LimitReader(zr, maxUnpacked+1))
	type ent struct {
		name string
		dir  bool
		data []byte
	}
	var ents []ent
	var total int64
	for {
		h, err := tr.Next()
		if err == io.EOF {
			break
		}
		if err != nil {
			return fmt.Errorf("the archive is damaged: %v", err)
		}
		if len(ents) >= maxEntries {
			return fmt.Errorf("the archive has more than %d entries", maxEntries)
		}
		if h.Typeflag == tar.TypeXGlobalHeader {
			continue
		}
		if h.Typeflag != tar.TypeReg && h.Typeflag != tar.TypeDir {
			return fmt.Errorf("%q is a link or special file; plugins hold only files and folders", h.Name)
		}
		n, err := cleanName(h.Name, plugin)
		if err != nil {
			return err
		}
		if h.Typeflag == tar.TypeDir {
			ents = append(ents, ent{name: n, dir: true})
			continue
		}
		total += h.Size
		if total > maxUnpacked {
			return fmt.Errorf("the plugin is larger than %d MB unpacked", maxUnpacked>>20)
		}
		data, err := io.ReadAll(io.LimitReader(tr, h.Size+1))
		if err != nil || int64(len(data)) != h.Size {
			return fmt.Errorf("%q could not be read", h.Name)
		}
		ents = append(ents, ent{name: n, data: data})
	}
	// A shared top folder is dropped (a file at the top means there is none).
	top := ""
	shared := len(ents) > 0
	for _, e := range ents {
		if e.name == "" {
			continue
		}
		first, _, found := strings.Cut(e.name, "/")
		if !found && !e.dir {
			shared = false
			break
		}
		if top == "" {
			top = first
		} else if top != first {
			shared = false
			break
		}
	}
	for _, e := range ents {
		n := e.name
		if shared {
			n = strings.TrimPrefix(strings.TrimPrefix(n, top), "/")
		}
		if n == "" {
			continue
		}
		for _, part := range strings.Split(n, "/") {
			if strings.HasPrefix(part, ".") {
				return fmt.Errorf("%q is hidden; plugins hold no hidden files", n)
			}
		}
		p := filepath.Join(dest, filepath.FromSlash(n))
		if rel, err := filepath.Rel(dest, p); err != nil || strings.HasPrefix(rel, "..") {
			return fmt.Errorf("unsafe name %q", n)
		}
		if e.dir {
			if err := os.MkdirAll(p, 0o755); err != nil {
				return err
			}
			continue
		}
		if err := os.MkdirAll(filepath.Dir(p), 0o755); err != nil {
			return err
		}
		if err := os.WriteFile(p, e.data, 0o644); err != nil {
			return err
		}
	}
	return nil
}

// Manifest is the part of plugin.json the store checks.
type Manifest struct {
	Name    string `json:"name"`
	Title   string `json:"title"`
	Version string `json:"version"`
}

func check(dir, name string) (*Manifest, error) {
	b, err := os.ReadFile(filepath.Join(dir, "plugin.json"))
	if err != nil {
		return nil, errors.New("the plugin has no plugin.json")
	}
	var m Manifest
	if json.Unmarshal(b, &m) != nil {
		return nil, errors.New("plugin.json is not valid JSON")
	}
	if m.Name != name {
		return nil, fmt.Errorf("plugin.json names the plugin %q, not %q", m.Name, name)
	}
	if !verRe.MatchString(m.Version) {
		return nil, errors.New("plugin.json has no valid version")
	}
	if fi, err := os.Stat(filepath.Join(dir, "plugin.php")); err != nil || !fi.Mode().IsRegular() {
		return nil, errors.New("the plugin has no plugin.php")
	}
	return &m, nil
}

// Install unpacks the staged archive of the plugin, whose checksum must be sha, as the plugin's folder.
func Install(env *host.Env, name, sha string) (*Manifest, error) {
	b, err := readStaged(env, name, sha)
	if err != nil {
		return nil, err
	}
	root, err := env.Root.Path(PluginsDir)
	if err != nil {
		return nil, err
	}
	if err := os.MkdirAll(root, 0o755); err != nil {
		return nil, err
	}
	tmp := filepath.Join(root, ".new-"+name+"-"+rnd())
	if err := os.Mkdir(tmp, 0o755); err != nil {
		return nil, err
	}
	defer os.RemoveAll(tmp)
	if err := unpack(b, tmp, name); err != nil {
		return nil, err
	}
	m, err := check(tmp, name)
	if err != nil {
		return nil, err
	}
	rec, _ := json.Marshal(map[string]string{"sha256": sha, "version": m.Version, "installed_at": time.Now().UTC().Format(time.RFC3339)})
	if err := os.WriteFile(filepath.Join(tmp, Marker), rec, 0o644); err != nil {
		return nil, err
	}
	target := filepath.Join(root, name)
	var old string
	if _, err := os.Lstat(target); err == nil {
		if _, err := os.Lstat(filepath.Join(target, Marker)); err != nil {
			return nil, fmt.Errorf("the plugin %q was installed by hand in %s, and the store does not replace what it did not install. To use the store's copy, disable the plugin, remove that folder as root (sudo rm -rf %s) and install it from the store", name, target, target)
		}
		old = filepath.Join(root, ".old-"+name+"-"+rnd())
		if err := os.Rename(target, old); err != nil {
			return nil, err
		}
	}
	if err := os.Rename(tmp, target); err != nil {
		if old != "" {
			os.Rename(old, target)
		}
		return nil, err
	}
	if old != "" {
		os.RemoveAll(old)
	}
	if sp, err := env.Root.Path(filepath.Join(StagingDir, name+".tar.gz")); err == nil {
		os.Remove(sp)
	}
	return m, nil
}

// Remove deletes a plugin the store installed.
func Remove(env *host.Env, name string) error {
	root, err := env.Root.Path(PluginsDir)
	if err != nil {
		return err
	}
	target := filepath.Join(root, name)
	fi, err := os.Lstat(target)
	if err != nil || !fi.IsDir() {
		return errors.New("that plugin is not installed")
	}
	if _, err := os.Lstat(filepath.Join(target, Marker)); err != nil {
		return fmt.Errorf("that plugin was installed by hand, so the store does not remove it. Remove its folder as root if you want it gone (sudo rm -rf %s)", target)
	}
	return os.RemoveAll(target)
}

// Register adds the actions.
func Register(r *actions.Registry, env *host.Env) {
	type in struct {
		Name   string `json:"name"`
		SHA256 string `json:"sha256"`
	}
	r.Register(actions.Action{Name: "plugins.install", Mutating: true, Description: "Install a plugin from the plugin store: unpack the archive the panel left in the staging folder (checksum checked again, only files and folders, no hidden files, no links) as /opt/nimvor/plugins/<name>, owned by root. A plugin installed by hand is never replaced.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var p in
		if err := host.Decode(raw, &p); err != nil {
			return nil, err
		}
		if !nameRe.MatchString(p.Name) {
			return nil, actions.InvalidParams("name: use 2 to 40 lowercase letters, digits or dashes")
		}
		if !sha256Re.MatchString(p.SHA256) {
			return nil, actions.InvalidParams("sha256: not a SHA-256 checksum")
		}
		m, err := Install(env, p.Name, p.SHA256)
		if err != nil {
			return nil, actions.Failed("The plugin could not be installed: "+err.Error(), err.Error())
		}
		return map[string]any{"name": m.Name, "version": m.Version}, nil
	}})
	r.Register(actions.Action{Name: "plugins.remove", Mutating: true, Description: "Remove a plugin that the plugin store installed (one put there by hand is never touched).", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var p in
		if err := host.Decode(raw, &p); err != nil {
			return nil, err
		}
		if !nameRe.MatchString(p.Name) {
			return nil, actions.InvalidParams("name: use 2 to 40 lowercase letters, digits or dashes")
		}
		if err := Remove(env, p.Name); err != nil {
			return nil, actions.Failed("The plugin could not be removed: "+err.Error(), err.Error())
		}
		return map[string]any{"removed": p.Name}, nil
	}})
}
