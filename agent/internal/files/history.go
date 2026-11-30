package files

import (
	"bytes"
	"crypto/sha256"
	"encoding/hex"
	"io"
	"io/fs"
	"os"
	"path"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"
	"unicode/utf8"

	"github.com/NimVor/nimvor/agent/internal/actions"
)

// File history: before a file is overwritten from the editor (or by a replace in files, or a restore) its previous
// content is kept under <website root>/.nimvor-history/<key>/<id>.v, outside the document root (so it is never
// served) and under the reserved .nimvor- prefix (so the file manager never lists, opens or writes it). Versions are
// owned by the website's account and mode 0600. Retention is a count and an age; both are passed by the panel
// (administrators set them) and bounded here.
const (
	historyDir         = ".nimvor-history"
	DefaultHistoryKeep = 10
	DefaultHistoryDays = 7
	maxHistoryKeep     = 100
	maxHistoryDays     = 365
)

var versionID = regexp.MustCompile(`^[0-9]{10,20}$`)

// Retention bounds how much history is kept per file.
type Retention struct {
	Keep int `json:"history_keep"`
	Days int `json:"history_days"`
}

func (r Retention) norm() Retention {
	if r.Keep <= 0 {
		r.Keep = DefaultHistoryKeep
	}
	if r.Keep > maxHistoryKeep {
		r.Keep = maxHistoryKeep
	}
	if r.Days <= 0 {
		r.Days = DefaultHistoryDays
	}
	if r.Days > maxHistoryDays {
		r.Days = maxHistoryDays
	}
	return r
}

// Version is one saved copy of a file.
type Version struct {
	ID   string    `json:"id"`
	Size int64     `json:"size"`
	Time time.Time `json:"time"`
}

func historyKey(p string) string {
	h := sha256.Sum256([]byte(p))
	return hex.EncodeToString(h[:10])
}

// ensureDir creates one directory level owned by the website's account.
func (s *Site) ensureDir(p string) error {
	if info, err := s.root.Lstat(p); err == nil {
		if !info.IsDir() {
			return actions.Failed("A file is in the way of the file history folder.", "")
		}
		return nil
	}
	if err := s.root.Mkdir(p, 0o700); err != nil && !os.IsExist(err) {
		return err
	}
	d, err := s.root.Open(p)
	if err != nil {
		return err
	}
	defer d.Close()
	return d.Chown(s.uid, s.gid)
}

// snapshot keeps the current content of p (when it is a regular text-sized file) as a new version, unless the newest
// version already holds exactly that, then prunes by retention. A file that cannot be kept (too big, unreadable) is
// not a reason to refuse the save: the caller decides; it returns false then.
func (s *Site) snapshot(p string, ret Retention, now time.Time) (bool, error) {
	info, err := s.root.Lstat(p)
	if err != nil || !info.Mode().IsRegular() || info.Size() > maxEditable*4 {
		return false, nil
	}
	f, err := s.root.Open(p)
	if err != nil {
		return false, nil
	}
	b, err := io.ReadAll(io.LimitReader(f, maxEditable*4+1))
	f.Close()
	if err != nil || len(b) > maxEditable*4 {
		return false, nil
	}
	dir := path.Join(historyDir, historyKey(p))
	if err := s.ensureDir(historyDir); err != nil {
		return false, friendly(err)
	}
	if err := s.ensureDir(dir); err != nil {
		return false, friendly(err)
	}
	if vs := s.versions(dir); len(vs) > 0 {
		last, err := s.readVersion(dir, vs[0].ID)
		if err == nil && bytes.Equal(last, b) {
			return false, nil
		}
	}
	id := strconv.FormatInt(now.UnixNano(), 10)
	if err := s.atomicWrite(path.Join(dir, id+".v"), bytes.NewReader(b), 0o600); err != nil {
		return false, friendly(err)
	}
	s.prune(dir, ret, now)
	return true, nil
}

// versions lists the saved versions in dir, newest first.
func (s *Site) versions(dir string) []Version {
	d, err := s.root.Open(dir)
	if err != nil {
		return nil
	}
	items, _ := d.ReadDir(-1)
	d.Close()
	var out []Version
	for _, it := range items {
		name := it.Name()
		if !strings.HasSuffix(name, ".v") || it.Type()&fs.ModeSymlink != 0 {
			continue
		}
		id := strings.TrimSuffix(name, ".v")
		ns, err := strconv.ParseInt(id, 10, 64)
		if err != nil || !versionID.MatchString(id) {
			continue
		}
		info, err := it.Info()
		if err != nil {
			continue
		}
		out = append(out, Version{ID: id, Size: info.Size(), Time: time.Unix(0, ns).UTC()})
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Time.After(out[j].Time) })
	return out
}

func (s *Site) readVersion(dir, id string) ([]byte, error) {
	f, err := s.root.Open(path.Join(dir, id+".v"))
	if err != nil {
		return nil, err
	}
	defer f.Close()
	return io.ReadAll(io.LimitReader(f, maxEditable*4+1))
}

// prune removes versions beyond the count and older than the age, always keeping the newest one.
func (s *Site) prune(dir string, ret Retention, now time.Time) {
	ret = ret.norm()
	cut := now.Add(-time.Duration(ret.Days) * 24 * time.Hour)
	for i, v := range s.versions(dir) {
		if i == 0 {
			continue
		}
		if i >= ret.Keep || v.Time.Before(cut) {
			s.root.Remove(path.Join(dir, v.ID+".v"))
		}
	}
}

// History lists the saved versions of a file, newest first.
func (s *Site) History(p string) ([]Version, error) {
	p, err := clean(p)
	if err != nil {
		return nil, err
	}
	if p == "." {
		return nil, actions.InvalidParams("path: a file is needed")
	}
	vs := s.versions(path.Join(historyDir, historyKey(p)))
	if vs == nil {
		vs = []Version{}
	}
	return vs, nil
}

// HistoryContent is one saved version, as text (binary content is not offered).
type HistoryContent struct {
	Version
	Content string `json:"content"`
	Binary  bool   `json:"binary"`
}

// HistoryRead returns the content of one saved version of p.
func (s *Site) HistoryRead(p, id string) (*HistoryContent, error) {
	p, err := clean(p)
	if err != nil {
		return nil, err
	}
	if !versionID.MatchString(id) {
		return nil, actions.InvalidParams("id: not a version")
	}
	dir := path.Join(historyDir, historyKey(p))
	b, err := s.readVersion(dir, id)
	if err != nil {
		return nil, actions.NotFound("That version no longer exists.")
	}
	ns, _ := strconv.ParseInt(id, 10, 64)
	out := &HistoryContent{Version: Version{ID: id, Size: int64(len(b)), Time: time.Unix(0, ns).UTC()}}
	if !utf8.Valid(b) || bytes.IndexByte(b, 0) >= 0 {
		out.Binary = true
		return out, nil
	}
	out.Content = string(b)
	return out, nil
}

// HistoryRestore puts a saved version back: the file as it is now becomes a version first (so a restore can itself be
// undone), then the saved content replaces it atomically, keeping the file's permissions.
func (s *Site) HistoryRestore(p, id string, ret Retention, now time.Time) (*ReadResult, error) {
	p, err := clean(p)
	if err != nil {
		return nil, err
	}
	if !versionID.MatchString(id) {
		return nil, actions.InvalidParams("id: not a version")
	}
	dir := path.Join(historyDir, historyKey(p))
	b, err := s.readVersion(dir, id)
	if err != nil {
		return nil, actions.NotFound("That version no longer exists.")
	}
	mode := fs.FileMode(0o644)
	if info, err := s.root.Lstat(p); err == nil {
		if !info.Mode().IsRegular() {
			return nil, actions.InvalidParams("path: not a regular file")
		}
		mode = info.Mode().Perm()
		if _, err := s.snapshot(p, ret, now); err != nil {
			return nil, err
		}
	}
	if err := s.atomicWrite(p, bytes.NewReader(b), mode); err != nil {
		return nil, friendly(err)
	}
	info, err := s.root.Stat(p)
	if err != nil {
		return &ReadResult{Path: p, Size: int64(len(b))}, nil
	}
	return &ReadResult{Path: p, Size: info.Size(), ModTime: info.ModTime().UTC()}, nil
}
