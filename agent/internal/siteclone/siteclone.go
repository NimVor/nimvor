// Package siteclone copies the files of one website into another (a staging copy, and the way back).
//
// Only the files are copied. A website that keeps database credentials in its files is refused: a copy of it would go on using the
// live database and change production data. Files are streamed by tar running as the source account on one side and as the target
// account on the other, so root never reads or writes website files for the copy. Before files of an existing website are overwritten a
// restore point of them is saved in the backup directory.
package siteclone

import (
	"compress/gzip"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"sort"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/validate"
)

// Site is one end of a copy: a website and the folder inside it (its document root), relative to the website's folder.
type Site struct {
	Domain string `json:"domain"`
	User   string `json:"user"`
	Root   string `json:"root"`
	Dir    string `json:"dir"`
}

// Request is a sites.clone_files call.
type Request struct {
	Source Site `json:"source"`
	Dest   Site `json:"target"`
	// Replace allows the target folder to hold files already (they are overwritten by same-named files; others stay); a restore point of
	// it is saved first. Without it the target folder must be empty.
	Replace bool `json:"replace"`
}

const keepRestorePoints = 5

func (s *Site) validate(env *host.Env, field string) error {
	if err := validate.Domain(field+".domain", s.Domain); err != nil {
		return err
	}
	if err := validate.Username(field+".user", s.User); err != nil {
		return err
	}
	if err := validate.Within(field+".root", env.Cfg.SitesRoot, s.Root); err != nil {
		return err
	}
	if filepath.Clean(s.Root) == filepath.Clean(env.Cfg.SitesRoot) {
		return &validate.Error{Field: field + ".root", Message: "must be a website folder"}
	}
	for _, seg := range strings.Split(s.Dir, "/") {
		if seg == ".." {
			return &validate.Error{Field: field + ".dir", Message: "must stay inside the website"}
		}
	}
	s.Dir = strings.Trim(filepath.Clean("/"+s.Dir), "/")
	if s.Dir == "" {
		return &validate.Error{Field: field + ".dir", Message: "choose the folder the website serves, e.g. public_html"}
	}
	if err := validate.RelPath(field+".dir", s.Dir); err != nil {
		return err
	}
	switch strings.Split(s.Dir, "/")[0] {
	case "logs", "tmp", "backups", ".ssh":
		return &validate.Error{Field: field + ".dir", Message: "cannot be " + s.Dir}
	}
	return nil
}

func (r *Request) validate(env *host.Env) error {
	if err := r.Source.validate(env, "source"); err != nil {
		return err
	}
	if err := r.Dest.validate(env, "target"); err != nil {
		return err
	}
	src, dst := filepath.Join(r.Source.Root, r.Source.Dir), filepath.Join(r.Dest.Root, r.Dest.Dir)
	if src == dst || strings.HasPrefix(src+"/", dst+"/") || strings.HasPrefix(dst+"/", src+"/") {
		return &validate.Error{Field: "target", Message: "cannot be the same folder as the source, or inside it or around it"}
	}
	return nil
}

// credentialFiles are the file names applications keep their database settings in.
var credentialFiles = map[string]bool{
	"wp-config.php": true, ".env": true, "configuration.php": true, "settings.php": true, "config.php": true,
	"parameters.yml": true, "database.php": true, "local.xml": true, "env.php": true, "settings.inc.php": true, "app.php": true,
}

var dbWords = regexp.MustCompile(`(?i)(mysqli?\b|pdo|pgsql|mongodb|dbtype|dbprefix|DB_(HOST|NAME|USER|PASS|DATABASE|CONNECTION)|database_(host|name|user|password)|dbhost|dbname|dbpass)`)

// FindCredentials returns the files of dir that look like they hold database settings (at most three folders deep, ignoring vendor and
// node_modules, which hold other people's code).
func FindCredentials(env *host.Env, dir string) []string {
	var found []string
	var walk func(rel string, depth int)
	walk = func(rel string, depth int) {
		entries, err := env.Root.ReadDir(filepath.Join(dir, rel))
		if err != nil {
			return
		}
		for _, e := range entries {
			name := e.Name()
			if e.IsDir() {
				if depth < 3 && name != "vendor" && name != "node_modules" && name != ".git" {
					walk(filepath.Join(rel, name), depth+1)
				}
				continue
			}
			if !credentialFiles[name] {
				continue
			}
			b, err := env.Root.ReadFile(filepath.Join(dir, rel, name))
			if err != nil {
				continue
			}
			if len(b) > 256<<10 {
				b = b[:256<<10]
			}
			if dbWords.Match(b) {
				found = append(found, filepath.Join(rel, name))
			}
		}
	}
	walk("", 0)
	sort.Strings(found)
	return found
}

// Register adds the action.
func Register(r *actions.Registry, env *host.Env) {
	r.Register(actions.Action{Name: "sites.clone_files", Mutating: true, Description: "Copy the files of one website into another (staging copy and the way back). Refused for a website that keeps database settings in its files; a restore point of the target is saved before its files are overwritten (job).", Handler: func(ctx context.Context, p json.RawMessage) (any, error) {
		var in Request
		if err := host.Decode(p, &in); err != nil {
			return nil, err
		}
		if err := in.validate(env); err != nil {
			return nil, host.Invalid(err)
		}
		src, _, err := env.Credential(in.Source.User)
		if err != nil {
			return nil, actions.InvalidParams("source.user: " + err.Error())
		}
		dst, _, err := env.Credential(in.Dest.User)
		if err != nil {
			return nil, actions.InvalidParams("target.user: " + err.Error())
		}
		if found := FindCredentials(env, filepath.Join(in.Source.Root, in.Source.Dir)); len(found) > 0 {
			return nil, actions.Failed("This website keeps database settings in its files ("+strings.Join(found, ", ")+"), so a files-only copy would keep using the live database.", "Use the application's own staging tool (for WordPress, the WordPress page), or copy it by hand with a database of its own.")
		}
		j := env.Jobs.Start("sites.clone_files", "site:"+in.Dest.Domain, func(ctx context.Context, log io.Writer) (any, error) {
			return run(ctx, env, in, src, dst, log)
		})
		return map[string]any{"job_id": j.ID}, nil
	}})
}

func run(ctx context.Context, env *host.Env, in Request, src, dst *execx.Credential, log io.Writer) (any, error) {
	srcDir := filepath.Join(in.Source.Root, in.Source.Dir)
	dstDir := filepath.Join(in.Dest.Root, in.Dest.Dir)
	srcReal, err := env.Root.Path(srcDir)
	if err != nil {
		return nil, err
	}
	dstReal, err := env.Root.Path(dstDir)
	if err != nil {
		return nil, err
	}
	if !env.Root.IsDir(srcDir) {
		return nil, fmt.Errorf("the source folder %s does not exist", in.Source.Dir)
	}
	entries, _ := env.Root.ReadDir(dstDir)
	existing := 0
	for _, e := range entries {
		if e.Name() != ".nimvor-trash" {
			existing++
		}
	}
	point := ""
	if existing > 0 {
		if !in.Replace {
			return nil, fmt.Errorf("the target folder %s already has files; choose to replace them (a restore point is saved first)", in.Dest.Dir)
		}
		if point, err = savePoint(ctx, env, in.Dest, dst, dstReal, log); err != nil {
			return nil, err
		}
	}
	fmt.Fprintf(log, "Copying %s of %s to %s of %s…\n", in.Source.Dir, in.Source.Domain, in.Dest.Dir, in.Dest.Domain)
	if err := tarPipe(ctx, env, src, srcReal, dst, dstReal, log); err != nil {
		return nil, err
	}
	fmt.Fprintln(log, "Done.")
	return map[string]any{"restore_point": point, "replaced": existing > 0}, nil
}

func pointDir(env *host.Env, domain string) string {
	return filepath.Join(env.Cfg.BackupDir, "clones", domain)
}

// savePoint saves the target's files as a gzip archive (as the target's own account) and keeps the newest few.
func savePoint(ctx context.Context, env *host.Env, t Site, cred *execx.Credential, dir string, log io.Writer) (string, error) {
	id := env.Now().UTC().Format("20060102T150405Z")
	base := pointDir(env, t.Domain)
	if _, err := env.Writer.MkdirAll(base, 0o700, agentfs.RootOwner); err != nil {
		return "", err
	}
	realBase, err := env.Root.Path(base)
	if err != nil {
		return "", err
	}
	fmt.Fprintf(log, "Saving a restore point of %s (%s)…\n", t.Domain, id)
	path := filepath.Join(realBase, id+".tar.gz")
	f, err := os.OpenFile(path, os.O_CREATE|os.O_EXCL|os.O_WRONLY, 0o600)
	if err != nil {
		return "", err
	}
	gz := gzip.NewWriter(f)
	out, terr := env.Runner.RunWith(ctx, "tar", execx.Opts{As: cred, Dir: "/", Stdout: gz, Timeout: -1}, "-C", dir, "--exclude=./.nimvor-trash", "-cf", "-", ".")
	var ee *exec.ExitError
	if errors.As(terr, &ee) && ee.ExitCode() == 1 {
		terr = nil // files changed while being read: still a valid archive
	}
	gz.Close()
	f.Close()
	if terr != nil {
		os.Remove(path)
		return "", fmt.Errorf("the restore point could not be saved: %s", host.Output(out))
	}
	names, _ := filepath.Glob(filepath.Join(realBase, "*.tar.gz"))
	sort.Strings(names)
	for len(names) > keepRestorePoints {
		os.Remove(names[0])
		names = names[1:]
	}
	return id, nil
}

// tarPipe streams dir of one account into dir of another.
func tarPipe(ctx context.Context, env *host.Env, from *execx.Credential, fromDir string, to *execx.Credential, toDir string, log io.Writer) error {
	pr, pw := io.Pipe()
	errc := make(chan error, 1)
	go func() {
		out, err := env.Runner.RunWith(ctx, "tar", execx.Opts{As: from, Dir: "/", Stdout: pw, Timeout: -1}, "-C", fromDir, "--exclude=./.nimvor-trash", "--exclude=./nimvor-login-*.php", "-cf", "-", ".")
		var ee *exec.ExitError
		if errors.As(err, &ee) && ee.ExitCode() == 1 {
			err = nil
		}
		if err != nil {
			err = fmt.Errorf("reading the files failed: %s", host.Output(out))
		}
		pw.CloseWithError(err)
		errc <- err
	}()
	out, err := env.Runner.RunWith(ctx, "tar", execx.Opts{As: to, Dir: "/", Stdin: pr, Output: log, Timeout: -1}, "-C", toDir, "--no-same-owner", "-xf", "-")
	pr.CloseWithError(io.EOF)
	if rerr := <-errc; rerr != nil {
		return rerr
	}
	if err != nil {
		return fmt.Errorf("writing the files failed: %s", host.Output(out))
	}
	return nil
}
