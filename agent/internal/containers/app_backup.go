package containers

import (
	"archive/tar"
	"compress/gzip"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"maps"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strings"
	"sync"
	"syscall"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// A tenant application's backup is one archive (the compose file, the settings and every volume's files) with a small
// record beside it. The application is stopped while it is copied, so a database is copied whole.

const appBackupRoot = execx.ContainerRoot + "/app-backups"

// The kinds of backup. The two "pre-" kinds are safety copies NimVor takes itself: one of each is kept and they do not
// count against the plan.
const (
	backupManual     = "manual"
	backupScheduled  = "scheduled"
	backupPreUpdate  = "pre-update"
	backupPreRestore = "pre-restore"
)

var appBackupRe = regexp.MustCompile(`^[0-9]{8}-[0-9]{6}-[0-9a-f]{4}-(manual|scheduled|pre-update|pre-restore)\.tar\.gz$`)

// AppBackup is the record beside an archive.
type AppBackup struct {
	App    string   `json:"app"`
	File   string   `json:"file"`
	Kind   string   `json:"kind"`
	At     string   `json:"at"`
	Owner  string   `json:"owner"`
	Bytes  int64    `json:"bytes"`
	Volume []string `json:"volumes"`
	// SHA256 is of the archive, to prove a copy brought back from elsewhere is the one that was made.
	SHA256 string `json:"sha256,omitempty"`
	// Meta is what the panel needs to take the application back after losing its own records.
	Meta   map[string]string `json:"meta,omitempty"`
	Copies []BackupCopy      `json:"copies,omitempty"`
	// Fetched marks a copy brought back from a storage: it does not count against the plan.
	Fetched bool `json:"fetched,omitempty"`
}

// BackupCap is one plan's backup space and the accounts it is shared by.
type BackupCap struct {
	MB     int64    `json:"mb"`
	Owners []string `json:"owners"`
}

// quotaMu makes "does it still fit?" and keeping the file one step.
var quotaMu sync.Mutex

func appBackupDir(env *host.Env, name string) string {
	return realPath(env, filepath.Join(appBackupRoot, name))
}

// ListAppBackups returns the records of one application, or of all, newest first. With an owner, only theirs: after a
// transfer nothing of the previous owner's is shown to the next.
func ListAppBackups(env *host.Env, name, owner string) []AppBackup {
	names := []string{name}
	if name == "" {
		names = nil
		entries, _ := os.ReadDir(realPath(env, appBackupRoot))
		for _, e := range entries {
			if e.IsDir() && projectRe.MatchString(e.Name()) {
				names = append(names, e.Name())
			}
		}
	}
	out := []AppBackup{}
	for _, n := range names {
		entries, _ := os.ReadDir(appBackupDir(env, n))
		for _, e := range entries {
			file, ok := strings.CutSuffix(e.Name(), ".json")
			if !ok || !appBackupRe.MatchString(file) {
				continue
			}
			raw, err := os.ReadFile(filepath.Join(appBackupDir(env, n), e.Name()))
			var b AppBackup
			if err != nil || json.Unmarshal(raw, &b) != nil || b.File != file || (owner != "" && b.Owner != owner) {
				continue
			}
			b.App = n
			out = append(out, b)
		}
	}
	slices.SortFunc(out, func(a, b AppBackup) int { return strings.Compare(b.File, a.File) })
	return out
}

func deleteAppBackup(env *host.Env, name, file string) {
	_, _ = env.Writer.Remove(filepath.Join(appBackupRoot, name, file))
	_, _ = env.Writer.Remove(filepath.Join(appBackupRoot, name, file+".json"))
}

// RemoveAppBackup deletes one backup of an application.
func RemoveAppBackup(env *host.Env, name, owner, file string) error {
	for _, b := range ListAppBackups(env, name, owner) {
		if b.File == file {
			deleteAppBackup(env, name, file)
			return nil
		}
	}
	return actions.NotFound("That backup no longer exists.")
}

// appVolumes is the application's volume keys (from its file) and the image a helper can be made from.
func appVolumes(ctx context.Context, env *host.Env, e Engine, name string) (keys []string, image string, err error) {
	out, err := env.Runner.RunWith(ctx, e.ID, execx.Opts{}, composeArgs(name, false, true, "config", "--format", "json", "--no-env-resolution")...)
	var cfg struct {
		Services map[string]struct {
			Image string `json:"image"`
		} `json:"services"`
		Volumes map[string]struct {
			Name     string `json:"name"`
			External bool   `json:"external"`
		} `json:"volumes"`
	}
	if err != nil || json.Unmarshal(out, &cfg) != nil {
		return nil, "", friendly("Could not read the application's volumes.", host.Output(out), err)
	}
	for _, s := range slices.Sorted(maps.Keys(cfg.Services)) {
		if checkRef(cfg.Services[s].Image) == nil {
			image = cfg.Services[s].Image
			break
		}
	}
	for _, k := range slices.Sorted(maps.Keys(cfg.Volumes)) {
		v := cfg.Volumes[k]
		if v.External || v.Name != name+"_"+k || !volumeRe.MatchString(v.Name) {
			return nil, "", actions.Failed("The application uses a volume NimVor cannot back up.", k)
		}
		keys = append(keys, k)
	}
	return keys, image, nil
}

// pause stops the application if anything of it runs, and returns how to start it again.
func pause(ctx context.Context, env *host.Env, e Engine, name string, log io.Writer) (func() error, error) {
	svcs, err := psServices(ctx, env, e, name, true)
	if err != nil {
		return nil, friendly("Could not see whether the application is running.", "", err)
	}
	if !slices.ContainsFunc(svcs, func(s ComposeService) bool { return s.State == "running" || s.State == "restarting" }) {
		return func() error { return nil }, nil
	}
	fmt.Fprintf(log, "Stopping the application so its files are copied whole\n")
	if out, err := env.Runner.RunWith(ctx, e.ID, execx.Opts{Output: log, Timeout: -1}, composeArgs(name, false, true, "stop")...); err != nil {
		return nil, friendly("The application could not be stopped.", host.Output(out), err)
	}
	return func() error {
		fmt.Fprintf(log, "Starting the application again\n")
		out, err := env.Runner.RunWith(context.Background(), e.ID, execx.Opts{Output: log, Timeout: -1}, composeArgs(name, false, true, "start")...)
		if err != nil {
			return friendly("The application could not be started again.", host.Output(out), err)
		}
		return nil
	}, nil
}

// BackupApp copies a tenant application (a job). caps bound manual and scheduled backups; keep is how many scheduled
// ones stay.
func BackupApp(ctx context.Context, env *host.Env, name, tenant, kind string, keep int, caps []BackupCap, log io.Writer) (AppBackup, error) {
	return backupApp(ctx, env, name, tenant, kind, keep, caps, nil, log)
}

func backupApp(ctx context.Context, env *host.Env, name, tenant, kind string, keep int, caps []BackupCap, meta map[string]string, log io.Writer) (AppBackup, error) {
	none := AppBackup{}
	m, err := ownedBy(env, name, tenant)
	if err != nil {
		return none, err
	}
	if m == nil {
		return none, actions.NotFound("There is no tenant application named " + name + ".")
	}
	e, err := composeEngine(ctx, env)
	if err != nil {
		return none, err
	}
	yaml, ok := readProjectFile(env, name, "compose.yaml")
	if !ok {
		return none, actions.NotFound("There is no application named " + name + ".")
	}
	settings, _ := readProjectFile(env, name, ".env")
	keys, _, err := appVolumes(ctx, env, e, name)
	if err != nil {
		return none, err
	}
	if _, err := env.Writer.MkdirAll(filepath.Join(appBackupRoot, name), 0o700, agentfs.RootOwner); err != nil {
		return none, actions.Failed("The backup folder could not be prepared.", err.Error())
	}
	dst := appBackupDir(env, name)

	resume, err := pause(ctx, env, e, name, log)
	if err != nil {
		return none, err
	}
	resumed := false
	defer func() {
		if !resumed {
			_ = resume()
		}
	}()

	dirs := map[string]string{}
	var need int64
	for _, k := range keys {
		// A volume that does not exist yet holds nothing.
		if found, _ := readVolumes(ctx, env, e, []string{name + "_" + k}); len(found) == 0 {
			continue
		}
		dir, err := dataDir(ctx, env, e, name+"_"+k)
		if err != nil {
			return none, err
		}
		sz, _ := dirSize(ctx, dir)
		need, dirs[k] = need+sz, dir
	}
	var st syscall.Statfs_t
	if syscall.Statfs(dst, &st) == nil && need > int64(st.Bavail)*int64(st.Bsize) {
		return none, actions.Failed("There is not enough free disk space for the backup.", "")
	}

	now := env.Now().UTC()
	b := AppBackup{App: name, File: fmt.Sprintf("%s-%s-%s.tar.gz", now.Format("20060102-150405"), randHex(2), kind), Kind: kind, At: now.Format("2006-01-02 15:04:05"), Owner: m.Owner, Volume: slices.Sorted(maps.Keys(dirs)), Meta: meta}
	tmp := filepath.Join(dst, b.File+".part")
	defer os.Remove(tmp)
	out, err := os.OpenFile(tmp, os.O_WRONLY|os.O_CREATE|os.O_EXCL|syscall.O_NOFOLLOW, 0o600)
	if err != nil {
		return none, actions.Failed("The backup file could not be created.", err.Error())
	}
	write := func() error {
		gz := gzip.NewWriter(out)
		tw := tar.NewWriter(gz)
		for _, f := range [][2]string{{"compose.yaml", yaml}, {"env", settings}} {
			if err := tw.WriteHeader(&tar.Header{Typeflag: tar.TypeReg, Name: f[0], Mode: 0o600, Size: int64(len(f[1])), ModTime: now}); err != nil {
				return err
			}
			if _, err := io.WriteString(tw, f[1]); err != nil {
				return err
			}
		}
		for _, k := range b.Volume {
			// The volume's own folder first, so its owner and mode come back too.
			fi, err := os.Lstat(dirs[k])
			if err != nil {
				return err
			}
			h, err := tar.FileInfoHeader(fi, "")
			if err != nil {
				return err
			}
			h.Name, h.Uname, h.Gname = "volumes/"+k+"/", "", ""
			if err := tw.WriteHeader(h); err != nil {
				return err
			}
			if _, err := tarTree(ctx, tw, dirs[k], h.Name); err != nil {
				return err
			}
		}
		if err := tw.Close(); err != nil {
			return err
		}
		return gz.Close()
	}
	werr := write()
	if cerr := out.Close(); werr == nil {
		werr = cerr
	}
	if werr != nil {
		return none, actions.Failed("The backup could not be written. Nothing was kept.", werr.Error())
	}
	resumed = true
	if err := resume(); err != nil {
		return none, err
	}
	if b.SHA256, b.Bytes, err = sumFile(tmp); err != nil {
		return none, actions.Failed("The backup could not be read back. Nothing was kept.", err.Error())
	}
	if err := keepBackup(env, b, tmp, keep, caps); err != nil {
		return none, err
	}
	fmt.Fprintf(log, "Backup kept: %s (%d MB)\n", b.File, b.Bytes>>20)
	return b, nil
}

// keepBackup checks the plan's space, puts the finished archive in place and removes the ones it replaces.
func keepBackup(env *host.Env, b AppBackup, tmp string, keep int, caps []BackupCap) error {
	quotaMu.Lock()
	defer quotaMu.Unlock()
	// What this one replaces: all but the newest keep-1 scheduled ones, or the previous safety copy of its kind.
	var drop []string
	if b.Kind != backupManual {
		n := 0
		if b.Kind == backupScheduled {
			n = max(keep, 1) - 1
		}
		for _, old := range ListAppBackups(env, b.App, "") {
			if old.Kind != b.Kind {
				continue
			}
			if n > 0 {
				n--
				continue
			}
			drop = append(drop, old.File)
		}
	}
	if b.Kind == backupManual || b.Kind == backupScheduled {
		all := ListAppBackups(env, "", "")
		for _, c := range caps {
			used := b.Bytes
			for _, old := range all {
				counted := (old.Kind == backupManual || old.Kind == backupScheduled) && slices.Contains(c.Owners, old.Owner)
				if counted && !old.Fetched && !(old.App == b.App && slices.Contains(drop, old.File)) {
					used += old.Bytes
				}
			}
			if used > c.MB<<20 {
				return actions.Conflict(fmt.Sprintf("The plan's backup space of %d MB is full. Delete a backup, or ask your provider for more.", c.MB))
			}
		}
	}
	path := filepath.Join(filepath.Dir(tmp), b.File)
	if err := os.Rename(tmp, path); err != nil {
		return actions.Failed("The backup could not be kept.", err.Error())
	}
	raw, _ := json.Marshal(b)
	if err := writePrivate(env, filepath.Join(appBackupRoot, b.App, b.File+".json"), raw); err != nil {
		os.Remove(path)
		return actions.Failed("The backup could not be recorded.", err.Error())
	}
	for _, f := range drop {
		deleteAppBackup(env, b.App, f)
	}
	return nil
}

// openBackup is a backup's compose file and settings, and the archive, held open so it can be read even after it is
// pruned.
type openBackup struct {
	f              *os.File
	record         AppBackup
	yaml, settings string
}

func openAppBackup(env *host.Env, name, owner, file string) (*openBackup, error) {
	var found *AppBackup
	for _, b := range ListAppBackups(env, name, owner) {
		if b.File == file {
			found = &b
			break
		}
	}
	if found == nil {
		return nil, actions.NotFound("That backup no longer exists.")
	}
	path := filepath.Join(appBackupDir(env, name), file)
	// The whole archive is read once before anything is touched.
	if _, err := checkArchive(path); err != nil {
		return nil, err
	}
	f, err := os.Open(path)
	if err != nil {
		return nil, actions.NotFound("That backup no longer exists.")
	}
	o := &openBackup{f: f, record: *found}
	err = o.walk(func(h *tar.Header, r io.Reader) error {
		if h.Name != "compose.yaml" && h.Name != "env" {
			return nil
		}
		raw, err := io.ReadAll(io.LimitReader(r, 1<<20))
		if h.Name == "env" {
			o.settings = string(raw)
		} else {
			o.yaml = string(raw)
		}
		return err
	})
	if err != nil || o.yaml == "" {
		f.Close()
		return nil, actions.Failed("The backup is incomplete.", "")
	}
	return o, nil
}

func (o *openBackup) walk(fn func(*tar.Header, io.Reader) error) error {
	if _, err := o.f.Seek(0, io.SeekStart); err != nil {
		return err
	}
	gz, err := gzip.NewReader(o.f)
	if err != nil {
		return err
	}
	tr := tar.NewReader(gz)
	for {
		h, err := tr.Next()
		if err == io.EOF {
			return nil
		}
		if err != nil {
			return err
		}
		if err := fn(h, tr); err != nil {
			return err
		}
	}
}

// volumeStream is one volume's files as a tar of their own, under restore/: the folder the helper has the volume at, so
// that folder's owner and mode are put back too.
func (o *openBackup) volumeStream(key string) io.ReadCloser {
	pr, pw := io.Pipe()
	prefix := "volumes/" + key + "/"
	go func() {
		tw := tar.NewWriter(pw)
		err := o.walk(func(h *tar.Header, r io.Reader) error {
			rel, ok := strings.CutPrefix(h.Name, prefix)
			if !ok {
				return nil
			}
			c := *h
			c.Name = "restore/" + rel
			if err := tw.WriteHeader(&c); err != nil {
				return err
			}
			_, err := io.Copy(tw, r)
			return err
		})
		if err == nil {
			err = tw.Close()
		}
		pw.CloseWithError(err)
	}()
	return pr
}

// putBack replaces the application's volumes with a backup's and deploys the backup's file and settings.
func putBack(ctx context.Context, env *host.Env, e Engine, name string, o *openBackup, log io.Writer) error {
	_, image, err := appVolumes(ctx, env, e, name)
	if err != nil || image == "" {
		return actions.Failed("The application has no image to copy the files in with.", "")
	}
	fmt.Fprintf(log, "Removing the current data\n")
	if out, err := env.Runner.RunWith(ctx, e.ID, execx.Opts{Output: log, Timeout: -1}, composeArgs(name, false, true, "down", "--remove-orphans", "--volumes")...); err != nil {
		return friendly("The current application could not be taken down.", host.Output(out), err)
	}
	for _, k := range o.record.Volume {
		if !ctrKeyRe.MatchString(k) {
			return actions.Failed("The backup names a volume NimVor does not use.", "")
		}
		vol := name + "_" + k
		fmt.Fprintf(log, "Restoring the volume %s\n", k)
		if out, err := env.Runner.Run(ctx, e.ID, "volume", "create", "--label", execx.ManagedLabel, "--label", "com.docker.compose.project="+name, "--label", "com.docker.compose.volume="+k, "--", vol); err != nil {
			return friendly("A volume could not be created.", host.Output(out), err)
		}
		if err := fillVolume(ctx, env, e, vol, image, o.volumeStream(k), log); err != nil {
			return err
		}
	}
	_, err = DeployCompose(ctx, env, ComposeRequest{Name: name, YAML: o.yaml, Env: o.settings}, log)
	return err
}

var ctrKeyRe = regexp.MustCompile(`^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$`)

// fillVolume copies a tar stream into an empty volume through a helper container that is never started.
func fillVolume(ctx context.Context, env *host.Env, e Engine, vol, image string, files io.ReadCloser, log io.Writer) error {
	defer files.Close()
	helper := "nimvor-restore-" + randHex(4)
	defer env.Runner.Run(context.Background(), e.ID, "rm", "-f", "--", helper)
	if out, err := env.Runner.RunWith(ctx, e.ID, execx.Opts{Output: log, Timeout: -1}, "create", "--name", helper, "--label", execx.ManagedLabel, "-v", vol+":/restore", "--", image); err != nil {
		return friendly("The restore helper could not be created.", host.Output(out), err)
	}
	if out, err := env.Runner.RunWith(ctx, e.ID, execx.Opts{Stdin: files, Timeout: -1}, "cp", "-", helper+":/"); err != nil {
		return friendly("The files could not be copied into the volume.", host.Output(out), err)
	}
	return nil
}

// RestoreApp puts an application back as a backup has it (a job). A safety copy is taken first and put back if the
// restore does not come up.
func RestoreApp(ctx context.Context, env *host.Env, name, tenant, file string, log io.Writer) (any, error) {
	m, err := ownedBy(env, name, tenant)
	if err != nil {
		return nil, err
	}
	if m == nil {
		return nil, actions.NotFound("There is no tenant application named " + name + ".")
	}
	if m.Suspended {
		return nil, actions.Conflict("The application is suspended.")
	}
	e, err := composeEngine(ctx, env)
	if err != nil {
		return nil, err
	}
	// Opened before the safety copy, which may replace the file being restored.
	src, err := openAppBackup(env, name, tenant, file)
	if err != nil {
		return nil, err
	}
	defer src.f.Close()
	safety, err := BackupApp(ctx, env, name, tenant, backupPreRestore, 1, nil, log)
	if err != nil {
		return nil, err
	}
	if err := putBack(ctx, env, e, name, src, log); err != nil {
		return nil, undo(ctx, env, e, name, safety, "The backup could not be restored", err, log)
	}
	return map[string]any{"restored": file}, nil
}

// undo restores the safety copy after something failed.
func undo(ctx context.Context, env *host.Env, e Engine, name string, safety AppBackup, what string, cause error, log io.Writer) error {
	fmt.Fprintf(log, "%s. Putting back the application and its data as they were\n", what)
	bg := context.WithoutCancel(ctx)
	prev, err := openAppBackup(env, name, "", safety.File)
	if err == nil {
		defer prev.f.Close()
		err = putBack(bg, env, e, name, prev, log)
	}
	if err != nil {
		return actions.Failed(what+", and putting things back failed too. The safety backup "+safety.File+" is kept.", cause.Error()+" | "+err.Error())
	}
	return actions.Failed(what+"; the application and its data are as before. "+cause.Error(), "")
}

// UpgradeApp deploys a new compose file for a tenant application, keeping its settings (a job). If it does not come up,
// the files and the data are put back: a newer version may already have changed its database.
func UpgradeApp(ctx context.Context, env *host.Env, name, tenant, yaml string, log io.Writer) (any, error) {
	m, err := ownedBy(env, name, tenant)
	if err != nil {
		return nil, err
	}
	if m == nil {
		return nil, actions.NotFound("There is no tenant application named " + name + ".")
	}
	if m.Suspended {
		return nil, actions.Conflict("The application is suspended.")
	}
	e, err := composeEngine(ctx, env)
	if err != nil {
		return nil, err
	}
	stored, _ := readProjectFile(env, name, ".env")
	safety, err := BackupApp(ctx, env, name, tenant, backupPreUpdate, 1, nil, log)
	if err != nil {
		return nil, err
	}
	var settings strings.Builder
	for _, n := range envNames(stored) {
		settings.WriteString(n + "=" + keepMarker + "\n")
	}
	res, err := DeployCompose(ctx, env, ComposeRequest{Name: name, YAML: yaml, Env: settings.String()}, log)
	if err != nil {
		return nil, undo(ctx, env, e, name, safety, "The update was not applied", err, log)
	}
	return res, nil
}

func sumFile(p string) (string, int64, error) {
	f, err := os.Open(p)
	if err != nil {
		return "", 0, err
	}
	defer f.Close()
	h := sha256.New()
	n, err := io.Copy(h, f)
	return hex.EncodeToString(h.Sum(nil)), n, err
}
