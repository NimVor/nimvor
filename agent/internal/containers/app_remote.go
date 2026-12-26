package containers

import (
	"context"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"syscall"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/backup"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// Copies of application backups kept off this server. A storage holds two objects for each backup, both encrypted with
// the server's backup key: the archive, and its record. The record is what proves the archive is unchanged and what a
// new server reads to bring the application back.

// RemoteTarget is one storage that receives copies.
type RemoteTarget struct {
	// ID and Name are the panel's, kept with the record so it can say where the copies are.
	ID     string         `json:"id"`
	Name   string         `json:"name"`
	Remote *backup.Remote `json:"remote"`
	// Keep is how many copies of one application the storage keeps; 0 keeps them all.
	Keep int `json:"keep"`
}

// BackupCopy is how one storage's copy of a backup went.
type BackupCopy struct {
	ID    string `json:"id"`
	Name  string `json:"name"`
	At    string `json:"at"`
	Error string `json:"error,omitempty"`
}

const (
	remoteFolder    = "apps"
	remoteData      = ".enc"
	remoteRecord    = ".meta"
	remoteTries     = 3
	remoteRecordCap = 1 << 20
)

// retryWait is the pause before another try; tests shorten it.
var retryWait = 5 * time.Second

func (t RemoteTarget) check() error {
	if t.Remote == nil {
		return invalid("A backup storage is missing its settings.")
	}
	if t.Keep < 0 || t.Keep > 365 || len(t.ID) > 20 || len(t.Name) > 60 {
		return invalid("A backup storage's settings are out of range.")
	}
	if err := t.Remote.Validate(); err != nil {
		return invalid("Backup storage: %s.", err.Error())
	}
	return nil
}

// remoteKey is flat, one folder for every application, so a new server can list what there is.
func remoteKey(r *backup.Remote, app, file, suffix string) string {
	return r.Key(remoteFolder, app+"__"+file+suffix)
}

// parseRemoteKey is the application and file a record object belongs to.
func parseRemoteKey(key string) (app, file string, ok bool) {
	base, ok := strings.CutSuffix(key[strings.LastIndex(key, "/")+1:], remoteRecord)
	if !ok {
		return "", "", false
	}
	app, file, ok = strings.Cut(base, "__")
	return app, file, ok && projectRe.MatchString(app) && appBackupRe.MatchString(file)
}

// encryptTo writes src, encrypted, to a new private file in dir.
func encryptTo(dir string, src io.Reader, key []byte) (string, error) {
	f, err := os.CreateTemp(dir, ".copy-*.part")
	if err != nil {
		return "", err
	}
	w, err := backup.NewEncryptWriter(f, key)
	if err == nil {
		if _, err = io.Copy(w, src); err == nil {
			err = w.Close()
		}
	}
	if cerr := f.Close(); err == nil {
		err = cerr
	}
	if err != nil {
		os.Remove(f.Name())
		return "", err
	}
	return f.Name(), nil
}

func retry(ctx context.Context, log io.Writer, fn func() error) error {
	var err error
	for i := 1; ; i++ {
		if err = fn(); err == nil || i == remoteTries {
			return err
		}
		fmt.Fprintf(log, "That did not work (%s). Trying again\n", shorten(err.Error(), nil))
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(time.Duration(i) * retryWait):
		}
	}
}

// fetchInto downloads one encrypted object and writes what it holds to w.
func fetchInto(ctx context.Context, st backup.Storage, objKey string, key []byte, w io.Writer) error {
	pr, pw := io.Pipe()
	go func() { pw.CloseWithError(st.Get(ctx, objKey, pw)) }()
	defer pr.Close()
	dec, err := backup.NewDecryptReader(pr, key)
	if err != nil {
		return err
	}
	_, err = io.Copy(w, dec)
	return err
}

// pushOne uploads a backup to one storage and reads it back to prove the copy is whole.
func pushOne(ctx context.Context, env *host.Env, t RemoteTarget, b AppBackup, key []byte, sealed string, log io.Writer) error {
	st := t.Remote.Open(env)
	data := remoteKey(t.Remote, b.App, b.File, remoteData)
	fmt.Fprintf(log, "Uploading %d MB to %s\n", b.Bytes>>20, t.Name)
	if err := retry(ctx, log, func() error { return st.Put(ctx, data, sealed) }); err != nil {
		return fmt.Errorf("upload: %w", err)
	}
	fmt.Fprintf(log, "Reading the copy on %s back to check it\n", t.Name)
	if err := retry(ctx, log, func() error {
		h := sha256.New()
		if err := fetchInto(ctx, st, data, key, h); err != nil {
			return err
		}
		if got := hex.EncodeToString(h.Sum(nil)); got != b.SHA256 {
			return fmt.Errorf("the copy is not the same as the backup")
		}
		return nil
	}); err != nil {
		_ = st.Delete(context.WithoutCancel(ctx), data)
		return fmt.Errorf("check: %w", err)
	}
	// The record goes last: a copy exists only once it is complete and checked.
	plain := b
	plain.Copies, plain.Fetched = nil, false
	raw, _ := json.Marshal(plain)
	rec, err := encryptTo(appBackupDir(env, b.App), strings.NewReader(string(raw)), key)
	if err != nil {
		return err
	}
	defer os.Remove(rec)
	if err := retry(ctx, log, func() error { return st.Put(ctx, remoteKey(t.Remote, b.App, b.File, remoteRecord), rec) }); err != nil {
		return fmt.Errorf("upload of the record: %w", err)
	}
	return nil
}

// pruneRemote keeps the newest copies of one application in a storage.
func pruneRemote(ctx context.Context, env *host.Env, t RemoteTarget, app string, log io.Writer) {
	if t.Keep <= 0 {
		return
	}
	st := t.Remote.Open(env)
	keys, err := st.List(ctx, t.Remote.Key(remoteFolder)+"/")
	if err != nil {
		fmt.Fprintf(log, "Old copies on %s could not be listed, so none were removed\n", t.Name)
		return
	}
	var files []string
	for _, k := range keys {
		if a, f, ok := parseRemoteKey(k); ok && a == app {
			files = append(files, f)
		}
	}
	// File names start with the time they were made.
	slices.Sort(files)
	for _, f := range files[:max(0, len(files)-t.Keep)] {
		if err := removeRemote(ctx, env, t, app, f); err != nil {
			fmt.Fprintf(log, "An old copy on %s could not be removed: %s\n", t.Name, shorten(err.Error(), nil))
		}
	}
}

func removeRemote(ctx context.Context, env *host.Env, t RemoteTarget, app, file string) error {
	st := t.Remote.Open(env)
	// The record first: a copy without one is not offered for restore.
	if err := st.Delete(ctx, remoteKey(t.Remote, app, file, remoteRecord)); err != nil {
		return err
	}
	return st.Delete(ctx, remoteKey(t.Remote, app, file, remoteData))
}

// PushBackup copies one local backup to each storage (a job) and records how each went. It fails if any did.
func PushBackup(ctx context.Context, env *host.Env, name, tenant, file string, targets []RemoteTarget, log io.Writer) (AppBackup, error) {
	none := AppBackup{}
	var b *AppBackup
	for _, x := range ListAppBackups(env, name, tenant) {
		if x.File == file {
			b = &x
			break
		}
	}
	if b == nil {
		return none, actions.NotFound("That backup no longer exists.")
	}
	key, err := backup.ServerKey(env)
	if err != nil {
		return *b, actions.Failed("The backup key could not be read, so nothing left this server.", err.Error())
	}
	f, err := os.Open(filepath.Join(appBackupDir(env, name), file))
	if err != nil {
		return *b, actions.NotFound("That backup no longer exists.")
	}
	defer f.Close()
	if b.SHA256 == "" {
		// Made before copies existed.
		if b.SHA256, b.Bytes, err = sumFile(f.Name()); err != nil {
			return *b, actions.Failed("The backup could not be read.", err.Error())
		}
	}
	var st syscall.Statfs_t
	if syscall.Statfs(appBackupDir(env, name), &st) == nil && b.Bytes > int64(st.Bavail)*int64(st.Bsize) {
		return *b, actions.Failed("There is not enough free disk space to encrypt the backup before sending it.", "")
	}
	sealed, err := encryptTo(appBackupDir(env, name), f, key)
	if err != nil {
		return *b, actions.Failed("The backup could not be encrypted, so nothing left this server.", err.Error())
	}
	defer os.Remove(sealed)
	var failed []string
	for _, t := range targets {
		c := BackupCopy{ID: t.ID, Name: t.Name, At: env.Now().UTC().Format("2006-01-02 15:04:05")}
		if err := pushOne(ctx, env, t, *b, key, sealed, log); err != nil {
			c.Error = shorten(err.Error(), nil)
			failed = append(failed, t.Name+": "+c.Error)
			fmt.Fprintf(log, "No copy on %s: %s\n", t.Name, c.Error)
		} else {
			fmt.Fprintf(log, "Copy on %s checked\n", t.Name)
			pruneRemote(ctx, env, t, name, log)
		}
		b.Copies = append(slices.DeleteFunc(b.Copies, func(x BackupCopy) bool { return x.ID == c.ID }), c)
		if err := writeRecord(env, *b); err != nil {
			return *b, actions.Failed("The result could not be recorded.", err.Error())
		}
	}
	if len(failed) > 0 {
		return *b, actions.Failed("The backup is kept on this server, but it was not copied to every storage. "+strings.Join(failed, "; "), "")
	}
	return *b, nil
}

func writeRecord(env *host.Env, b AppBackup) error {
	raw, _ := json.Marshal(b)
	return writePrivate(env, filepath.Join(appBackupRoot, b.App, b.File+".json"), raw)
}

// readRemoteRecord is a copy's record. It opens only with the server's key, so it cannot have been written or changed
// by whoever holds the storage.
func readRemoteRecord(ctx context.Context, env *host.Env, t RemoteTarget, app, file string, key []byte) (AppBackup, error) {
	var sb strings.Builder
	var b AppBackup
	if err := fetchInto(ctx, t.Remote.Open(env), remoteKey(t.Remote, app, file, remoteRecord), key, &capped{w: &sb, left: remoteRecordCap}); err != nil {
		return b, err
	}
	if json.Unmarshal([]byte(sb.String()), &b) != nil || b.File != file || b.App != app || b.SHA256 == "" || !ownerRe.MatchString(b.Owner) {
		return b, fmt.Errorf("the record does not belong to this backup")
	}
	return b, nil
}

type capped struct {
	w    io.Writer
	left int
}

func (c *capped) Write(p []byte) (int, error) {
	if len(p) > c.left {
		return 0, fmt.Errorf("too large")
	}
	c.left -= len(p)
	return c.w.Write(p)
}

// RemoteBackups lists a storage's copies, newest first: one application's, or all. With an owner, only theirs. Copies
// made with another server's key cannot be read and are counted.
func RemoteBackups(ctx context.Context, env *host.Env, t RemoteTarget, name, owner string) (list []AppBackup, unreadable int, err error) {
	key, err := backup.ServerKey(env)
	if err != nil {
		return nil, 0, err
	}
	keys, err := t.Remote.Open(env).List(ctx, t.Remote.Key(remoteFolder)+"/")
	if err != nil {
		return nil, 0, err
	}
	list = []AppBackup{}
	for _, k := range keys {
		app, file, ok := parseRemoteKey(k)
		if !ok || (name != "" && app != name) {
			continue
		}
		b, err := readRemoteRecord(ctx, env, t, app, file, key)
		if err != nil {
			unreadable++
			continue
		}
		if owner == "" || b.Owner == owner {
			list = append(list, b)
		}
	}
	slices.SortFunc(list, func(a, b AppBackup) int { return strings.Compare(b.File, a.File) })
	return list, unreadable, nil
}

// FetchBackup brings a copy back to this server, checked against its record. One already here is left as it is.
func FetchBackup(ctx context.Context, env *host.Env, t RemoteTarget, name, owner, file string, log io.Writer) (AppBackup, error) {
	none := AppBackup{}
	for _, b := range ListAppBackups(env, name, owner) {
		if b.File == file {
			return b, nil
		}
	}
	key, err := backup.ServerKey(env)
	if err != nil {
		return none, actions.Failed("The backup key could not be read.", err.Error())
	}
	b, err := readRemoteRecord(ctx, env, t, name, file, key)
	if err != nil || (owner != "" && b.Owner != owner) {
		detail := ""
		if err != nil {
			detail = err.Error()
		}
		return none, actions.Failed("The storage has no copy of that backup which this server can read.", detail)
	}
	if _, err := env.Writer.MkdirAll(filepath.Join(appBackupRoot, name), 0o700, agentfs.RootOwner); err != nil {
		return none, actions.Failed("The backup folder could not be prepared.", err.Error())
	}
	var st syscall.Statfs_t
	if syscall.Statfs(appBackupDir(env, name), &st) == nil && b.Bytes > int64(st.Bavail)*int64(st.Bsize) {
		return none, actions.Failed("There is not enough free disk space to bring the backup back.", "")
	}
	fmt.Fprintf(log, "Downloading %d MB from %s\n", b.Bytes>>20, t.Name)
	tmp := filepath.Join(appBackupDir(env, name), "."+file+".fetch")
	defer os.Remove(tmp)
	if err := retry(ctx, log, func() error {
		out, err := os.OpenFile(tmp, os.O_WRONLY|os.O_CREATE|os.O_TRUNC|syscall.O_NOFOLLOW, 0o600)
		if err != nil {
			return err
		}
		defer out.Close()
		h := sha256.New()
		if err := fetchInto(ctx, t.Remote.Open(env), remoteKey(t.Remote, name, file, remoteData), key, io.MultiWriter(out, h)); err != nil {
			return err
		}
		if hex.EncodeToString(h.Sum(nil)) != b.SHA256 {
			return fmt.Errorf("the download is not the backup that was made")
		}
		return nil
	}); err != nil {
		return none, actions.Failed("The copy could not be downloaded. Nothing was changed.", err.Error())
	}
	// Only the one being worked with is kept.
	for _, old := range ListAppBackups(env, name, "") {
		if old.Fetched {
			deleteAppBackup(env, name, old.File)
		}
	}
	if err := os.Rename(tmp, filepath.Join(appBackupDir(env, name), file)); err != nil {
		return none, actions.Failed("The downloaded backup could not be kept.", err.Error())
	}
	b.Fetched, b.Copies = true, []BackupCopy{{ID: t.ID, Name: t.Name, At: b.At}}
	if err := writeRecord(env, b); err != nil {
		return none, actions.Failed("The downloaded backup could not be recorded.", err.Error())
	}
	return b, nil
}

// RecoverApp creates an application that this server does not have from a copy in a storage (a job): the files and
// settings are deployed with the given limits for the given account, then the data is put back. If it fails, nothing
// is left.
func RecoverApp(ctx context.Context, env *host.Env, t RemoteTarget, name, file, owner string, limits TenantLimits, log io.Writer) (any, error) {
	if err := limits.check(); err != nil {
		return nil, err
	}
	if _, exists := readProjectFile(env, name, "compose.yaml"); exists {
		return nil, actions.Conflict("An application named " + name + " is already on this server. Restore it instead.")
	}
	e, err := composeEngine(ctx, env)
	if err != nil {
		return nil, err
	}
	if _, err := FetchBackup(ctx, env, t, name, "", file, log); err != nil {
		return nil, err
	}
	src, err := openAppBackup(env, name, "", file)
	if err != nil {
		return nil, err
	}
	defer src.f.Close()
	if _, err := DeployCompose(ctx, env, ComposeRequest{Name: name, YAML: src.yaml, Env: src.settings, Owner: owner, Tenant: &limits}, log); err != nil {
		return nil, err
	}
	if err := putBack(ctx, env, e, name, src, log); err != nil {
		// The data did not come back: an application without it would pass for the recovered one.
		bg := context.WithoutCancel(ctx)
		if _, rerr := RemoveCompose(bg, env, name, true, "", log); rerr != nil {
			return nil, actions.Failed("The application could not be recovered, and what was created could not be removed. "+err.Error(), rerr.Error())
		}
		return nil, actions.Failed("The application could not be recovered; nothing was left on this server. "+err.Error(), "")
	}
	// The record of who holds it follows the account it was given to.
	b, _ := FetchBackup(ctx, env, t, name, "", file, log)
	if b.File != "" && b.Owner != owner {
		b.Owner = owner
		if err := writeRecord(env, b); err != nil {
			fmt.Fprintf(log, "The backup record could not be given to the new owner\n")
		}
	}
	return map[string]any{"recovered": name}, nil
}

// removeOwnCopy removes a storage's copy, if it is the named account's (any account's for an administrator).
func removeOwnCopy(ctx context.Context, env *host.Env, t RemoteTarget, app, owner, file string) error {
	if !appBackupRe.MatchString(file) {
		return fmt.Errorf("not a backup file name")
	}
	if owner != "" {
		key, err := backup.ServerKey(env)
		if err != nil {
			return err
		}
		b, err := readRemoteRecord(ctx, env, t, app, file, key)
		if err != nil {
			// Nothing there that can be shown to be theirs.
			return nil
		}
		if b.Owner != owner {
			return fmt.Errorf("not this account's copy")
		}
	}
	return removeRemote(ctx, env, t, app, file)
}

// ReadAppBackup is one chunk of a backup, for a download.
func ReadAppBackup(env *host.Env, name, owner, file string, offset int64) (any, error) {
	if offset < 0 || !slices.ContainsFunc(ListAppBackups(env, name, owner), func(b AppBackup) bool { return b.File == file }) {
		return nil, actions.NotFound("That backup no longer exists.")
	}
	f, err := os.Open(filepath.Join(appBackupDir(env, name), file))
	if err != nil {
		return nil, actions.NotFound("That backup no longer exists.")
	}
	defer f.Close()
	info, err := f.Stat()
	if err != nil {
		return nil, actions.Failed("The backup could not be read.", err.Error())
	}
	buf := make([]byte, 512<<10)
	n, err := f.ReadAt(buf, offset)
	if err != nil && err != io.EOF {
		return nil, actions.Failed("The backup could not be read.", err.Error())
	}
	return map[string]any{"data": base64.StdEncoding.EncodeToString(buf[:n]), "size": info.Size(), "eof": offset+int64(n) >= info.Size()}, nil
}
