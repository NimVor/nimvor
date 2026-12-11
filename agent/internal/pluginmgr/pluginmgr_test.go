package pluginmgr

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

type entry struct {
	name string
	body string
	typ  byte
	link string
}

func archive(t *testing.T, es []entry) []byte {
	t.Helper()
	var buf bytes.Buffer
	gz := gzip.NewWriter(&buf)
	tw := tar.NewWriter(gz)
	for _, e := range es {
		typ := e.typ
		if typ == 0 {
			typ = tar.TypeReg
		}
		h := &tar.Header{Name: e.name, Mode: 0o777, Typeflag: typ, Linkname: e.link}
		if typ == tar.TypeReg {
			h.Size = int64(len(e.body))
		}
		if err := tw.WriteHeader(h); err != nil {
			t.Fatal(err)
		}
		if typ == tar.TypeReg {
			tw.Write([]byte(e.body))
		}
	}
	tw.Close()
	gz.Close()
	return buf.Bytes()
}

func good(version string) []entry {
	return []entry{
		{name: "hello-1.0/", typ: tar.TypeDir},
		{name: "hello-1.0/plugin.json", body: `{"name":"hello","title":"Hello","version":"` + version + `"}`},
		{name: "hello-1.0/plugin.php", body: "<?php return function () {};"},
		{name: "hello-1.0/views/index.php", body: "<p>hi</p>"},
	}
}

func stage(t *testing.T, h *testhost.Host, name string, b []byte) string {
	t.Helper()
	dir := filepath.Join(h.Base, StagingDir)
	os.MkdirAll(dir, 0o700)
	os.WriteFile(filepath.Join(dir, name+".tar.gz"), b, 0o600)
	s := sha256.Sum256(b)
	return hex.EncodeToString(s[:])
}

func call(t *testing.T, h *testhost.Host, action string, in any) (any, error) {
	t.Helper()
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	a, err := r.Lookup(action)
	if err != nil {
		t.Fatalf("no action %s: %v", action, err)
	}
	raw, _ := json.Marshal(in)
	return a.Handler(context.Background(), raw)
}

func TestInstallUnpacksOnlyWhatIsSafeAndReplacesItsOwnUpdates(t *testing.T) {
	h := testhost.New(t)
	sum := stage(t, h, "hello", archive(t, good("1.0.0")))
	if _, err := call(t, h, "plugins.install", map[string]string{"name": "hello", "sha256": sum}); err != nil {
		t.Fatal(err)
	}
	root := filepath.Join(h.Base, PluginsDir, "hello")
	for _, f := range []string{"plugin.json", "plugin.php", "views/index.php", Marker} {
		fi, err := os.Stat(filepath.Join(root, f))
		if err != nil {
			t.Fatalf("%s: %v", f, err)
		}
		if fi.Mode().Perm()&0o022 != 0 {
			t.Fatalf("%s is writable by others: %v", f, fi.Mode())
		}
	}
	if _, err := os.Stat(filepath.Join(h.Base, StagingDir, "hello.tar.gz")); err == nil {
		t.Fatal("the staged archive was left behind")
	}
	// An update replaces it (and leaves no scratch folders).
	sum = stage(t, h, "hello", archive(t, good("1.1.0")))
	if _, err := call(t, h, "plugins.install", map[string]string{"name": "hello", "sha256": sum}); err != nil {
		t.Fatal(err)
	}
	b, _ := os.ReadFile(filepath.Join(root, "plugin.json"))
	if !strings.Contains(string(b), "1.1.0") {
		t.Fatalf("not updated: %s", b)
	}
	left, _ := filepath.Glob(filepath.Join(h.Base, PluginsDir, ".*"))
	if len(left) != 0 {
		t.Fatalf("scratch folders left: %v", left)
	}
	// Removing.
	if _, err := call(t, h, "plugins.remove", map[string]string{"name": "hello"}); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(root); err == nil {
		t.Fatal("still there")
	}
}

func TestRefusals(t *testing.T) {
	h := testhost.New(t)
	cases := map[string]struct {
		es   []entry
		want string
	}{
		"a symbolic link":  {append(good("1.0.0"), entry{name: "hello-1.0/l", typ: tar.TypeSymlink, link: "/etc/passwd"}), "link or special"},
		"a hard link":      {append(good("1.0.0"), entry{name: "hello-1.0/l", typ: tar.TypeLink, link: "plugin.php"}), "link or special"},
		"a way out":        {append(good("1.0.0"), entry{name: "hello-1.0/../../evil.php", body: "x"}), "unsafe"},
		"an absolute name": {append(good("1.0.0"), entry{name: "/etc/cron.d/x", body: "x"}), "unsafe"},
		"a hidden file":    {append(good("1.0.0"), entry{name: "hello-1.0/.htaccess", body: "x"}), "hidden"},
		"the wrong name":   {[]entry{{name: "plugin.json", body: `{"name":"other","version":"1.0.0"}`}, {name: "plugin.php", body: "x"}}, "names the plugin"},
		"no version":       {[]entry{{name: "plugin.json", body: `{"name":"hello"}`}, {name: "plugin.php", body: "x"}}, "valid version"},
		"no plugin.php":    {[]entry{{name: "plugin.json", body: `{"name":"hello","version":"1.0.0"}`}}, "plugin.php"},
		"no manifest":      {[]entry{{name: "plugin.php", body: "x"}}, "plugin.json"},
	}
	for label, c := range cases {
		sum := stage(t, h, "hello", archive(t, c.es))
		_, err := call(t, h, "plugins.install", map[string]string{"name": "hello", "sha256": sum})
		if err == nil || !strings.Contains(err.Error(), c.want) {
			t.Errorf("%s: %v (want %q)", label, err, c.want)
		}
		if _, err := os.Stat(filepath.Join(h.Base, PluginsDir, "hello")); err == nil {
			t.Errorf("%s: something was installed", label)
		}
		left, _ := filepath.Glob(filepath.Join(h.Base, PluginsDir, ".*"))
		if len(left) != 0 {
			t.Errorf("%s: scratch left: %v", label, left)
		}
	}
	// A checksum that does not match, a name that is not valid, and an archive that is not there.
	stage(t, h, "hello", archive(t, good("1.0.0")))
	if _, err := call(t, h, "plugins.install", map[string]string{"name": "hello", "sha256": strings.Repeat("0", 64)}); err == nil || !strings.Contains(err.Error(), "checksum") {
		t.Errorf("wrong checksum: %v", err)
	}
	if _, err := call(t, h, "plugins.install", map[string]string{"name": "../x", "sha256": strings.Repeat("0", 64)}); err == nil {
		t.Error("bad name accepted")
	}
	if _, err := call(t, h, "plugins.install", map[string]string{"name": "nothere", "sha256": strings.Repeat("0", 64)}); err == nil {
		t.Error("missing archive accepted")
	}
}

func TestAHandInstalledPluginIsNeverReplacedOrRemoved(t *testing.T) {
	h := testhost.New(t)
	dir := filepath.Join(h.Base, PluginsDir, "hello")
	os.MkdirAll(dir, 0o755)
	os.WriteFile(filepath.Join(dir, "plugin.json"), []byte(`{"name":"hello","version":"0.1.0"}`), 0o644)
	sum := stage(t, h, "hello", archive(t, good("1.0.0")))
	if _, err := call(t, h, "plugins.install", map[string]string{"name": "hello", "sha256": sum}); err == nil || !strings.Contains(err.Error(), "by hand") || !strings.Contains(err.Error(), "sudo rm -rf "+dir) {
		t.Fatalf("replaced a hand-installed plugin, or did not say what to do: %v", err)
	}
	if _, err := call(t, h, "plugins.remove", map[string]string{"name": "hello"}); err == nil || !strings.Contains(err.Error(), "sudo rm -rf "+dir) {
		t.Fatalf("removed a hand-installed plugin, or did not say how: %v", err)
	}
	b, _ := os.ReadFile(filepath.Join(dir, "plugin.json"))
	if !strings.Contains(string(b), "0.1.0") {
		t.Fatal("it was changed")
	}
}

func TestAStagedLinkIsNotFollowed(t *testing.T) {
	h := testhost.New(t)
	b := archive(t, good("1.0.0"))
	s := sha256.Sum256(b)
	dir := filepath.Join(h.Base, StagingDir)
	os.MkdirAll(dir, 0o700)
	os.WriteFile(filepath.Join(h.Base, "elsewhere"), b, 0o600)
	os.Symlink(filepath.Join(h.Base, "elsewhere"), filepath.Join(dir, "hello.tar.gz"))
	if _, err := call(t, h, "plugins.install", map[string]string{"name": "hello", "sha256": hex.EncodeToString(s[:])}); err == nil {
		t.Fatal("a symbolic link as the archive was accepted")
	}
}

func TestAnArchiveThatUnpacksToTooMuchIsRefused(t *testing.T) {
	h := testhost.New(t)
	big := strings.Repeat("a", 1<<20)
	es := good("1.0.0")
	for i := 0; i < 25; i++ {
		es = append(es, entry{name: "hello-1.0/f" + string(rune('a'+i)) + ".txt", body: big})
	}
	sum := stage(t, h, "hello", archive(t, es))
	if _, err := call(t, h, "plugins.install", map[string]string{"name": "hello", "sha256": sum}); err == nil || !strings.Contains(err.Error(), "larger") {
		t.Fatalf("too large: %v", err)
	}
}
