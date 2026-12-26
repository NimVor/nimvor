package containers

import (
	"archive/tar"
	"compress/gzip"
	"context"
	"fmt"
	"io"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"syscall"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// BackupDir holds volume backups (root-only).
const BackupDir = execx.ContainerRoot + "/backups"

var backupRe = regexp.MustCompile(`^([a-zA-Z0-9][a-zA-Z0-9_.-]{0,127})--([0-9]{8}-[0-9]{6})\.tar\.gz$`)

// Backup is one archive of a volume's files.
type Backup struct {
	File   string  `json:"file"`
	Volume string  `json:"volume"`
	At     string  `json:"at"`
	SizeMB float64 `json:"size_mb"`
}

func backupPath(env *host.Env) (string, error) { return env.Root.Path(BackupDir) }

// ListBackups returns the archives, newest first.
func ListBackups(env *host.Env) []Backup {
	dir, err := backupPath(env)
	out := []Backup{}
	if err != nil {
		return out
	}
	entries, _ := os.ReadDir(dir)
	for _, e := range entries {
		m := backupRe.FindStringSubmatch(e.Name())
		fi, err := e.Info()
		if m == nil || err != nil || !fi.Mode().IsRegular() {
			continue
		}
		t := m[2]
		out = append(out, Backup{File: e.Name(), Volume: m[1], At: t[0:4] + "-" + t[4:6] + "-" + t[6:8] + " " + t[9:11] + ":" + t[11:13] + ":" + t[13:15], SizeMB: float64(int(float64(fi.Size())/(1<<20)*10+0.5)) / 10})
	}
	sort.Slice(out, func(a, b int) bool { return out[a].File > out[b].File })
	return out
}

func backupCounts(env *host.Env) map[string]int {
	c := map[string]int{}
	for _, b := range ListBackups(env) {
		c[b.Volume]++
	}
	return c
}

// DeleteBackup removes one archive by its file name.
func DeleteBackup(env *host.Env, file string) error {
	if !backupRe.MatchString(file) {
		return invalid("That is not a backup file name.")
	}
	if _, err := os.Lstat(filepath.Join(mustPath(env), file)); err != nil {
		return actions.NotFound("That backup no longer exists.")
	}
	if _, err := env.Writer.Remove(filepath.Join(BackupDir, file)); err != nil {
		return actions.Failed("The backup could not be removed.", err.Error())
	}
	return nil
}

func mustPath(env *host.Env) string {
	p, _ := backupPath(env)
	return p
}

// BackupVolume archives a volume's files (a job). For a consistent copy of a database, stop the container first:
// NimVor says so but does not stop anything by itself.
func BackupVolume(ctx context.Context, env *host.Env, e Engine, name string, log io.Writer) (any, error) {
	v, err := InspectVolume(ctx, env, e, name)
	if err != nil {
		return nil, err
	}
	dir, err := dataDir(ctx, env, e, name)
	if err != nil {
		return nil, err
	}
	if _, err := env.Writer.MkdirAll(BackupDir, 0o700, agentfs.RootOwner); err != nil {
		return nil, actions.Failed("The backup folder could not be prepared.", err.Error())
	}
	dst, err := backupPath(env)
	if err != nil {
		return nil, actions.Failed("The backup folder is not usable.", err.Error())
	}
	var st syscall.Statfs_t
	if syscall.Statfs(dst, &st) == nil {
		free := int64(st.Bavail) * int64(st.Bsize)
		if need, _ := dirSize(ctx, dir); need > free {
			return nil, actions.Failed(fmt.Sprintf("There is not enough free disk space for the backup (%d MB needed, %d MB free).", need>>20, free>>20), "")
		}
	}
	if len(v.UsedBy) > 0 {
		fmt.Fprintf(log, "Note: %s is in use by %s. Files that change while they are copied may not be consistent; stop the container first for a database.\n", name, strings.Join(v.UsedBy, ", "))
	}
	file := fmt.Sprintf("%s--%s.tar.gz", name, env.Now().UTC().Format("20060102-150405"))
	path := filepath.Join(dst, file)
	out, err := os.OpenFile(path, os.O_WRONLY|os.O_CREATE|os.O_EXCL|syscall.O_NOFOLLOW, 0o600)
	if err != nil {
		return nil, actions.Failed("The backup file could not be created.", err.Error())
	}
	n, werr := writeArchive(ctx, out, dir)
	if cerr := out.Close(); werr == nil {
		werr = cerr
	}
	if werr != nil {
		os.Remove(path)
		return nil, actions.Failed("The backup could not be written. Nothing was kept.", werr.Error())
	}
	fmt.Fprintf(log, "Backed up %d files into %s\n", n, file)
	return map[string]any{"file": file, "files": n}, nil
}

// writeArchive writes the folder as a gzip-compressed tar. Symbolic links are stored as links, never followed; files
// are opened without following links; devices, pipes and sockets are skipped.
func writeArchive(ctx context.Context, w io.Writer, dir string) (int, error) {
	gz := gzip.NewWriter(w)
	tw := tar.NewWriter(gz)
	count, err := tarTree(ctx, tw, dir, "")
	if err != nil {
		return count, err
	}
	if err := tw.Close(); err != nil {
		return count, err
	}
	return count, gz.Close()
}

// tarTree adds a folder's contents to an archive under prefix.
func tarTree(ctx context.Context, tw *tar.Writer, dir, prefix string) (int, error) {
	count := 0
	err := filepath.WalkDir(dir, func(p string, d fs.DirEntry, err error) error {
		if err != nil {
			return err
		}
		if ctx.Err() != nil {
			return ctx.Err()
		}
		rel, _ := filepath.Rel(dir, p)
		if rel == "." {
			return nil
		}
		fi, err := os.Lstat(p)
		if err != nil {
			return err
		}
		link := ""
		switch {
		case fi.Mode()&os.ModeSymlink != 0:
			link, err = os.Readlink(p)
			if err != nil {
				return err
			}
		case fi.IsDir(), fi.Mode().IsRegular():
		default:
			return nil
		}
		h, err := tar.FileInfoHeader(fi, link)
		if err != nil {
			return err
		}
		h.Name = prefix + filepath.ToSlash(rel)
		if fi.IsDir() {
			h.Name += "/"
		}
		h.Uname, h.Gname = "", ""
		if err := tw.WriteHeader(h); err != nil {
			return err
		}
		if fi.Mode().IsRegular() {
			f, err := os.OpenFile(p, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
			if err != nil {
				return err
			}
			defer f.Close()
			if st, err := f.Stat(); err != nil || !st.Mode().IsRegular() || st.Size() != h.Size {
				return fmt.Errorf("%s changed while it was being copied", rel)
			}
			if _, err := io.CopyN(tw, f, h.Size); err != nil {
				return err
			}
		}
		count++
		return nil
	})
	return count, err
}

// checkArchive reads a backup once to make sure it holds only plain files, folders and links inside the volume.
func checkArchive(path string) (int, error) {
	f, err := os.Open(path)
	if err != nil {
		return 0, actions.NotFound("That backup no longer exists.")
	}
	defer f.Close()
	gz, err := gzip.NewReader(f)
	if err != nil {
		return 0, actions.Failed("The backup is not a valid archive.", err.Error())
	}
	tr := tar.NewReader(gz)
	n := 0
	for {
		h, err := tr.Next()
		if err == io.EOF {
			return n, nil
		}
		if err != nil {
			return n, actions.Failed("The backup is damaged.", err.Error())
		}
		clean := filepath.Clean(h.Name)
		if filepath.IsAbs(h.Name) || clean == ".." || strings.HasPrefix(clean, "../") || strings.ContainsRune(h.Name, 0) {
			return n, actions.Failed("The backup contains a file outside the volume and was not restored.", h.Name)
		}
		switch h.Typeflag {
		case tar.TypeReg, tar.TypeDir, tar.TypeSymlink:
		default:
			return n, actions.Failed("The backup contains something other than files, folders and links and was not restored.", h.Name)
		}
		n++
	}
}

// RestoreRequest names a backup and where to put it.
type RestoreRequest struct {
	Engine    string `json:"engine"`
	File      string `json:"file"`
	Volume    string `json:"volume"`
	Overwrite bool   `json:"overwrite"`
	Image     string `json:"image"`
}

// RestoreVolume unpacks a backup into a volume (a new one, or an existing one with Overwrite). Files already in the
// volume stay unless the backup has a file of the same name. It copies through a short-lived helper container that
// has the volume mounted, so the runtime itself does the writing with the right owners.
func RestoreVolume(ctx context.Context, env *host.Env, e Engine, r RestoreRequest, log io.Writer) (any, error) {
	if !backupRe.MatchString(r.File) {
		return nil, invalid("That is not a backup file name.")
	}
	if !volumeRe.MatchString(r.Volume) {
		return nil, invalid("The volume name may use letters, digits, dots, dashes and underscores.")
	}
	src := filepath.Join(mustPath(env), r.File)
	n, err := checkArchive(src)
	if err != nil {
		return nil, err
	}
	existing, err := readVolumes(ctx, env, e, []string{r.Volume})
	if err != nil {
		return nil, err
	}
	created := false
	if len(existing) > 0 {
		if !existing[0].managed() {
			return nil, actions.Conflict("The volume " + r.Volume + " exists but was not created by NimVor.")
		}
		if !r.Overwrite {
			return nil, actions.Conflict("The volume " + r.Volume + " already exists. Restore into a new name, or confirm that files in it may be overwritten.")
		}
		if u := volumeUse(ctx, env, e)[r.Volume]; len(u) > 0 {
			cs, _ := List(ctx, env, e)
			for _, c := range cs {
				if contains(u, c.Name) && c.Running {
					return nil, actions.Conflict("The container " + c.Name + " is running and uses this volume. Stop it before restoring into it.")
				}
			}
		}
	}
	image := r.Image
	if image == "" {
		imgs, err := ListImages(ctx, env, e)
		if err != nil {
			return nil, err
		}
		for i := len(imgs) - 1; i >= 0; i-- {
			if len(imgs[i].Tags) > 0 {
				image = imgs[i].Tags[0]
				break
			}
		}
		if image == "" {
			return nil, actions.Failed("A small image is needed to copy the files in. Download one first (for example alpine:3.20) under Containers → Images.", "")
		}
	} else if err := checkRef(image); err != nil {
		return nil, err
	}
	if len(existing) == 0 {
		if out, err := env.Runner.Run(ctx, e.ID, "volume", "create", "--label", execx.ManagedLabel, "--", r.Volume); err != nil {
			return nil, friendly("The volume could not be created.", host.Output(out), err)
		}
		created = true
	}
	helper := "nimvor-restore-" + randHex(4)
	fail := func(err error) (any, error) {
		env.Runner.Run(context.Background(), e.ID, "rm", "-f", "--", helper)
		if created {
			env.Runner.Run(context.Background(), e.ID, "volume", "rm", "--", r.Volume)
		}
		return nil, err
	}
	fmt.Fprintf(log, "Restoring %d entries of %s into %s\n", n, r.File, r.Volume)
	if out, err := env.Runner.RunWith(ctx, e.ID, execx.Opts{Output: log, Timeout: -1}, "create", "--name", helper, "--label", execx.ManagedLabel, "-v", r.Volume+":/restore", "--", image); err != nil {
		return fail(friendly("The restore helper could not be created.", host.Output(out), err))
	}
	defer env.Runner.Run(context.Background(), e.ID, "rm", "-f", "--", helper)
	f, err := os.Open(src)
	if err != nil {
		return fail(actions.NotFound("That backup no longer exists."))
	}
	defer f.Close()
	gz, err := gzip.NewReader(f)
	if err != nil {
		return fail(actions.Failed("The backup is not a valid archive.", err.Error()))
	}
	if out, err := env.Runner.RunWith(ctx, e.ID, execx.Opts{Stdin: gz, Timeout: -1}, "cp", "-", helper+":/restore"); err != nil {
		return fail(friendly("The files could not be copied into the volume.", host.Output(out), err))
	}
	return map[string]any{"volume": r.Volume, "entries": n, "created": created}, nil
}
