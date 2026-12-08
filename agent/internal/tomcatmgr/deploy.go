package tomcatmgr

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"os"
	"os/user"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// maxWar is the largest web archive accepted (a Java application with its libraries is often 100 MB or more).
const maxWar = 1 << 30

var contextRe = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._-]{0,62}$|^ROOT$`)

// webappsDir is the directory Tomcat deploys from ("" when Tomcat is not installed).
func webappsDir(env *host.Env) string {
	for _, pat := range []string{"/var/lib/tomcat*/webapps", "/usr/share/tomcat*/webapps"} {
		p, err := env.Root.Path(pat)
		if err != nil {
			continue
		}
		if m, _ := filepath.Glob(p); len(m) > 0 {
			return m[0]
		}
	}
	return ""
}

// warInSites resolves a web archive given by the website's owner and proves it is a regular .war file inside the sites folder
// (symlinks followed first, so a link cannot lead out of it).
func warInSites(env *host.Env, p, siteRoot string) (string, error) {
	if !strings.HasSuffix(strings.ToLower(p), ".war") {
		return "", actions.InvalidParams("war: a .war file")
	}
	real, err := env.Root.Resolve(p)
	if err != nil {
		return "", actions.InvalidParams("war: that file was not found")
	}
	// The archive must belong to the website that asks: inside that website's folder, which itself is directly inside the websites folder.
	sites := filepath.Clean(env.Cfg.SitesRoot)
	root := filepath.Clean(siteRoot)
	if filepath.Dir(root) != sites || !strings.HasPrefix(real, root+"/") {
		return "", actions.InvalidParams("war: the file must be inside the website's own folder")
	}
	info, err := env.Root.Stat(real)
	if err != nil || !info.Mode().IsRegular() {
		return "", actions.InvalidParams("war: not a regular file")
	}
	if info.Size() > maxWar {
		return "", actions.InvalidParams("war: larger than 1 GB")
	}
	rp, err := env.Root.Path(real)
	if err != nil {
		return "", actions.InvalidParams("war: invalid path")
	}
	return rp, nil
}

func tomcatOwner() (uid, gid int, ok bool) {
	for _, n := range []string{"tomcat", "tomcat10", "tomcat9"} {
		u, err := user.Lookup(n)
		if err != nil {
			continue
		}
		a, e1 := strconv.Atoi(u.Uid)
		b, e2 := strconv.Atoi(u.Gid)
		if e1 == nil && e2 == nil {
			return a, b, true
		}
	}
	return 0, 0, false
}

// Deploy copies a web archive into Tomcat's webapps directory under the context's name; Tomcat unpacks and starts it by itself.
// An application already deployed under that name is replaced: the archive is written beside it and renamed over the old one.
func Deploy(env *host.Env, siteRoot, war, context string) (map[string]any, error) {
	if !contextRe.MatchString(context) {
		return nil, actions.InvalidParams("context: letters, digits, dot, dash and underscore (or ROOT for the website's root)")
	}
	switch strings.ToLower(context) {
	case "manager", "host-manager", "docs", "examples":
		return nil, actions.InvalidParams("context: that name belongs to Tomcat's own pages")
	}
	dir := webappsDir(env)
	if dir == "" {
		return nil, actions.Failed("Tomcat is not installed", "Install Tomcat first (Server → Web server → Java).")
	}
	src, err := warInSites(env, war, siteRoot)
	if err != nil {
		return nil, err
	}
	in, err := os.Open(src)
	if err != nil {
		return nil, actions.Failed("The web archive could not be read", err.Error())
	}
	defer in.Close()
	tmp, err := os.CreateTemp(dir, ".nimvor-deploy-*")
	if err != nil {
		return nil, actions.Failed("Tomcat's applications folder is not writable", err.Error())
	}
	name := tmp.Name()
	defer os.Remove(name)
	n, err := io.Copy(tmp, io.LimitReader(in, maxWar+1))
	if err == nil && n > maxWar {
		err = fmt.Errorf("larger than 1 GB")
	}
	if cerr := tmp.Close(); err == nil {
		err = cerr
	}
	if err != nil {
		return nil, actions.Failed("The web archive could not be copied", err.Error())
	}
	mode := os.FileMode(0o644)
	if uid, gid, ok := tomcatOwner(); ok {
		if os.Chown(name, uid, gid) == nil {
			mode = 0o640
		}
	}
	if err := os.Chmod(name, mode); err != nil {
		return nil, actions.Failed("The web archive could not be prepared", err.Error())
	}
	dest := filepath.Join(dir, context+".war")
	if err := os.Rename(name, dest); err != nil {
		return nil, actions.Failed("The web archive could not be put in place", err.Error())
	}
	return map[string]any{"context": context, "bytes": n, "path": env.Root.HostPath(dest)}, nil
}

// Undeploy removes an application NimVor deployed (its archive and the folder Tomcat unpacked from it).
func Undeploy(env *host.Env, context string) (map[string]any, error) {
	if !contextRe.MatchString(context) {
		return nil, actions.InvalidParams("context: not a valid application name")
	}
	dir := webappsDir(env)
	if dir == "" {
		return nil, actions.Failed("Tomcat is not installed", "")
	}
	war := filepath.Join(dir, context+".war")
	if _, err := os.Lstat(war); err != nil {
		return nil, actions.InvalidParams("context: no application was deployed under that name from a web archive")
	}
	if err := os.Remove(war); err != nil {
		return nil, actions.Failed("The web archive could not be removed", err.Error())
	}
	// Tomcat removes the unpacked folder itself when the archive disappears (unpackWARs and autoDeploy are on by default); the
	// folder is removed here too in case it does not, but only a real directory directly in webapps.
	folder := filepath.Join(dir, context)
	if fi, err := os.Lstat(folder); err == nil && fi.IsDir() && filepath.Dir(folder) == dir {
		os.RemoveAll(folder)
	}
	return map[string]any{"context": context, "removed": true}, nil
}

func registerDeploy(r *actions.Registry, env *host.Env) {
	r.Register(actions.Action{Name: "tomcat.deploy", Mutating: true, Description: "Deploy a web archive (.war) from a website's own folder into Tomcat under a context name; Tomcat unpacks and starts it. Replaces an application deployed under the same name.", Handler: func(_ context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			Root    string `json:"root"`
			War     string `json:"war"`
			Context string `json:"context"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		return Deploy(env, in.Root, in.War, in.Context)
	}})
	r.Register(actions.Action{Name: "tomcat.undeploy", Mutating: true, Description: "Remove an application that was deployed from a web archive: its .war and the folder Tomcat unpacked from it.", Handler: func(_ context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			Context string `json:"context"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		return Undeploy(env, in.Context)
	}})
}
