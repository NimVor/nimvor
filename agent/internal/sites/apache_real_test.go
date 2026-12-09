package sites

import (
	"fmt"
	"net"
	"net/http/fcgi"
	"os"
	"os/exec"
	"path/filepath"
	"sort"
	"strings"
	"testing"
	"time"
)

// A real Apache (Event MPM, mod_proxy_fcgi) running the virtual host the agent renders, in front of a FastCGI backend: what the preview
// promises about .htaccess and the page cache must hold when Apache really serves the website.

func startApache(t *testing.T, s Spec, be *backend, files map[string]string) (addr, dir string) {
	t.Helper()
	bin, err := exec.LookPath("apache2")
	if err != nil {
		t.Skip("apache2 is not installed")
	}
	modDir := "/usr/lib/apache2/modules"
	if _, err := os.Stat(modDir); err != nil {
		t.Skip("apache modules not found")
	}
	dir, err = os.MkdirTemp("", "nimvor-apc-")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { os.RemoveAll(dir) })
	os.Chmod(dir, 0o755)
	for _, d := range []string{"logs", "docroot", "run"} {
		os.MkdirAll(filepath.Join(dir, d), 0o755)
	}
	for name, body := range files {
		p := filepath.Join(dir, "docroot", name)
		os.MkdirAll(filepath.Dir(p), 0o755)
		os.WriteFile(p, []byte(body), 0o644)
	}
	sock := filepath.Join(dir, "php.sock")
	ln, err := net.Listen("unix", sock)
	if err != nil {
		t.Fatal(err)
	}
	os.Chmod(sock, 0o777)
	go fcgi.Serve(ln, be)
	t.Cleanup(func() { ln.Close() })

	pl, _ := net.Listen("tcp", "127.0.0.1:0")
	port := pl.Addr().(*net.TCPAddr).Port
	pl.Close()

	s.DocumentRoot = filepath.Join(dir, "docroot")
	l := Layout{Socket: sock, LogDir: filepath.Join(dir, "logs"), ACMERoot: filepath.Join(dir, "run"), ApacheAddr: "127.0.0.1", ApacheHTTPPort: fmt.Sprint(port), ApacheDir: dir}
	p := RenderApache(s, l)
	vhost := strings.ReplaceAll(p.Conf, apachePageCacheDir(s.Domain), filepath.Join(dir, "cache"))

	mods := map[string]bool{"mpm_event": true, "authz_core": true, "authz_host": true, "dir": true, "mime": true, "unixd": false, "log_config": false}
	for _, m := range p.Modules {
		mods[m] = true
	}
	var names []string
	for m, on := range mods {
		if on {
			names = append(names, m)
		}
	}
	sort.Strings(names) // as the agent loads them: cache before cache_disk
	var load strings.Builder
	for _, m := range names {
		if _, err := os.Stat(filepath.Join(modDir, "mod_"+m+".so")); err != nil {
			t.Skipf("module %s missing", m)
		}
		fmt.Fprintf(&load, "LoadModule %s_module %s/mod_%s.so\n", m, modDir, m)
	}
	lock := ""
	if mods["cache"] {
		lock = "CacheLockPath " + dir + "/run/cache-lock\n"
	}
	conf := fmt.Sprintf("ServerRoot %s\nPidFile %s/run/apache.pid\nErrorLog %s/logs/error.log\nLogLevel warn\nUser nobody\nGroup nogroup\nServerName localhost\nListen 127.0.0.1:%d\nDefaultRuntimeDir %s/run\n%sTypesConfig /etc/mime.types\n<Directory />\n    AllowOverride None\n    Require all denied\n</Directory>\n%s\n%s\n",
		dir, dir, dir, port, dir, lock, load.String(), vhost)
	os.WriteFile(filepath.Join(dir, "httpd.conf"), []byte(conf), 0o644)
	os.Chmod(filepath.Join(dir, "run"), 0o777)
	os.MkdirAll(filepath.Join(dir, "cache"), 0o777)
	os.Chmod(filepath.Join(dir, "cache"), 0o777)
	if out, err := exec.Command(bin, "-t", "-f", filepath.Join(dir, "httpd.conf")).CombinedOutput(); err != nil {
		t.Fatalf("apache2 -t: %v\n%s\n%s", err, out, conf)
	}
	cmd := exec.Command(bin, "-f", filepath.Join(dir, "httpd.conf"), "-DFOREGROUND")
	if err := cmd.Start(); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { cmd.Process.Kill(); cmd.Wait() })
	addr = fmt.Sprintf("127.0.0.1:%d", port)
	for i := 0; i < 50; i++ {
		if c, err := net.Dial("tcp", addr); err == nil {
			c.Close()
			return addr, dir
		}
		time.Sleep(100 * time.Millisecond)
	}
	logs, _ := os.ReadFile(filepath.Join(dir, "logs/error.log"))
	t.Fatalf("apache did not start:\n%s", logs)
	return "", ""
}

// .htaccess is read only where the website allows it: "common" carries rewrites and headers, and still ignores what it must not
// carry (Require, which would replace NimVor's access lists); the default never reads it.
func TestHtaccessWithARealApache(t *testing.T) {
	files := map[string]string{
		"index.php":        "<?php",
		"new.html":         "the new page",
		"secret/x.html":    "secret",
		".htaccess":        "Header set X-From-Htaccess yes\nRewriteEngine On\nRewriteRule ^old$ /new.html [R=301,L]\n",
		"secret/.htaccess": "Require all denied\n",
	}
	for _, mode := range []string{"", "common"} {
		t.Run("mode="+mode, func(t *testing.T) {
			s := pageCacheSpec(600, "")
			s.Cache = nil
			s.Htaccess = mode
			if err := s.Normalize(testRoot, testState); err != nil {
				t.Fatal(err)
			}
			addr, dir := startApache(t, s, &backend{}, files)
			os.WriteFile(filepath.Join(dir, "docroot", "secret", ".htaccess"), []byte("Require all denied\n"), 0o644)
			hdr := get(t, addr, s.Domain, "GET", "/new.html", nil)
			redir := get(t, addr, s.Domain, "GET", "/old", nil)
			secret := get(t, addr, s.Domain, "GET", "/secret/x.html", nil)
			if mode == "" {
				if hdr.header.Get("X-From-Htaccess") != "" || redir.status == 301 {
					t.Errorf("an .htaccess was read although the website does not allow it: %d %v", redir.status, hdr.header)
				}
				return
			}
			if hdr.header.Get("X-From-Htaccess") != "yes" {
				t.Errorf("the header from .htaccess is missing: %v", hdr.header)
			}
			if redir.status != 301 || !strings.HasSuffix(redir.header.Get("Location"), "/new.html") {
				t.Errorf("the rewrite from .htaccess did not redirect: %d %q", redir.status, redir.header.Get("Location"))
			}
			// Apache answers 500 for a folder whose .htaccess uses a directive the website may not use: the folder is closed, never
			// opened (a Require in that file cannot replace NimVor's access lists, and nothing is served as if it were absent).
			if secret.status != 500 {
				t.Errorf("an .htaccess with Require: want 500 (refused), got %d", secret.status)
			}
			if logs, _ := os.ReadFile(filepath.Join(dir, "logs/error.log")); strings.Contains(string(logs), "not allowed here") {
				t.Logf("apache says: %s", logs)
			}
		})
	}
}

// The page cache on Apache: a plain page is stored and served, a personal or sensitive one never is.
func TestPageCacheBehaviourWithARealApache(t *testing.T) {
	be := &backend{}
	s := pageCacheSpec(600, "/members")
	if err := s.Normalize(testRoot, testState); err != nil {
		t.Fatal(err)
	}
	addr, _ := startApache(t, s, be, map[string]string{"index.php": "<?php", "wp-login.php": "<?php"})
	x := func(r reply) string { return r.header.Get("X-Cache") }

	r1 := get(t, addr, s.Domain, "GET", "/about", nil)
	r2 := get(t, addr, s.Domain, "GET", "/about", nil)
	if r1.status != 200 || r2.body != r1.body || x(r2) == "" || strings.Contains(strings.ToUpper(x(r2)), "MISS") {
		t.Fatalf("plain page not cached: %d %q/%q body %q/%q", r1.status, x(r1), x(r2), r1.body, r2.body)
	}
	if be.hits.Load() != 1 {
		t.Errorf("PHP reached %d times for a cached page", be.hits.Load())
	}
	before := be.hits.Load()
	for name, c := range map[string]struct {
		path string
		hdr  map[string]string
	}{
		"query string":   {"/about?x=1", nil},
		"listed path":    {"/members/area", nil},
		"sensitive path": {"/wp-login.php", nil},
		"session cookie": {"/about", map[string]string{"Cookie": "wordpress_logged_in_abc=1"}},
		"authorization":  {"/about", map[string]string{"Authorization": "Basic eDp5"}},
	} {
		get(t, addr, s.Domain, "GET", c.path, c.hdr)
		get(t, addr, s.Domain, "GET", c.path, c.hdr)
		if got := be.hits.Load() - before; got < 2 {
			t.Errorf("%s was served from the cache (PHP reached %d times for two requests)", name, got)
		}
		before = be.hits.Load()
	}
	if r := get(t, addr, s.Domain, "GET", "/about", nil); r.body != r1.body {
		t.Errorf("a signed-in request replaced the cached public page: %q", r.body)
	}
}
