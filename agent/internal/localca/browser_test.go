//go:build realhost

package localca

import (
	"context"
	"crypto/tls"
	"encoding/json"
	"io"
	"log/slog"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/config"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/filesystem"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/jobs"
	"github.com/NimVor/nimvor/agent/internal/platform"
)

type visit struct {
	URL   string `json:"url"`
	OK    bool   `json:"ok"`
	Error string `json:"error"`
	Body  string `json:"body"`
}

// TestBrowserTrustChromium checks what a real browser does with the local
// CA, separately from the system trust store. It is not part of the
// real-host run (it needs Node, Playwright's Chromium and certutil):
//
//	NIMVOR_BROWSER_TEST=1 go test -tags realhost -run TestBrowserTrustChromium -v ./internal/localca
func TestBrowserTrustChromium(t *testing.T) {
	if os.Getenv("NIMVOR_BROWSER_TEST") != "1" {
		t.Skip("set NIMVOR_BROWSER_TEST=1 (needs node, playwright, certutil)")
	}
	root := filesystem.Host()
	cfg := config.Default()
	cfg.StateDir = t.TempDir()
	cfg.AllowWriteActions = true
	log := slog.New(slog.NewTextHandler(io.Discard, nil))
	jm, _ := jobs.NewManager(t.TempDir(), 1, time.Minute, log)
	env := host.New(cfg, root, platform.Detect(root), execx.NewSystemRunner(2*time.Minute), jm, log)
	r := actions.NewRegistry(true)
	Register(r, env)
	call := func(name, params string) map[string]any {
		a, _ := r.Lookup(name)
		res, err := a.Handler(context.Background(), json.RawMessage(params))
		if err != nil {
			t.Fatalf("%s: %v", name, err)
		}
		b, _ := json.Marshal(res)
		var m map[string]any
		json.Unmarshal(b, &m)
		return m
	}
	call("localca.create", `{}`)
	t.Cleanup(func() { call("localca.destroy", `{"confirm":"delete"}`) })
	id := call("localca.issue", `{"names":["localhost","127.0.0.1","project.test","api.project.test"]}`)["id"].(string)
	caPEM := call("localca.export", "")["certificate"].(string)
	caFile := filepath.Join(t.TempDir(), "nimvor-local-ca.crt")
	os.WriteFile(caFile, []byte(caPEM), 0o644)

	certPath, keyPath, _ := LeafPaths(env, id)
	pair, err := tls.LoadX509KeyPair(certPath, keyPath)
	if err != nil {
		t.Fatal(err)
	}
	srv := &http.Server{Addr: "127.0.0.1:18443", TLSConfig: &tls.Config{Certificates: []tls.Certificate{pair}},
		Handler: http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { io.WriteString(w, "nimvor-ok") })}
	go srv.ListenAndServeTLS("", "")
	t.Cleanup(func() { srv.Close() })
	time.Sleep(500 * time.Millisecond)

	home := t.TempDir()
	nss := "sql:" + filepath.Join(home, ".pki/nssdb")
	os.MkdirAll(filepath.Join(home, ".pki/nssdb"), 0o755)
	if out, err := exec.Command("certutil", "-N", "-d", nss, "--empty-password").CombinedOutput(); err != nil {
		t.Fatalf("certutil -N: %v %s", err, out)
	}
	urls := []string{"https://localhost:18443/", "https://127.0.0.1:18443/", "https://project.test:18443/", "https://api.project.test:18443/", "https://other.test:18443/"}
	run := func(label string) map[string]visit {
		args := append([]string{"tests/localca/browser-visit.js", "MAP *.test 127.0.0.1"}, urls...)
		cmd := exec.Command("node", args...)
		cmd.Dir = repoRoot(t)
		cmd.Env = append(os.Environ(), "HOME="+home, "NODE_PATH="+os.Getenv("NODE_PATH"))
		out, err := cmd.Output()
		if err != nil {
			t.Fatalf("%s: node: %v", label, err)
		}
		res := map[string]visit{}
		for _, l := range strings.Split(strings.TrimSpace(string(out)), "\n") {
			var v visit
			if json.Unmarshal([]byte(l), &v) == nil {
				res[v.URL] = v
				t.Logf("%-28s %-34s ok=%v error=%q", label, v.URL, v.OK, v.Error)
			}
		}
		return res
	}

	// 1. The system trust store has the CA; the browser still refuses.
	if _, err := os.Stat(env.M.Trust.UpdateCommand); err == nil || env.Runner.Available(env.M.Trust.UpdateCommand) {
		call("localca.trust_install", `{"confirm":true}`)
		t.Cleanup(func() { call("localca.trust_remove", ``) })
	}
	sys := run("system store only")
	for _, u := range urls {
		if sys[u].OK {
			t.Errorf("system trust alone made Chromium accept %s; this test assumed it does not", u)
		}
	}

	// 2. The CA in the browser's own database.
	if out, err := exec.Command("certutil", "-A", "-d", nss, "-t", "C,,", "-n", "NimVor Local CA", "-i", caFile).CombinedOutput(); err != nil {
		t.Fatalf("certutil -A: %v %s", err, out)
	}
	with := run("CA imported in NSS")
	for _, u := range urls[:4] {
		if !with[u].OK || with[u].Body != "nimvor-ok" {
			t.Errorf("Chromium must accept %s after the CA is in its database: %+v", u, with[u])
		}
	}
	if with[urls[4]].OK {
		t.Error("a name outside the certificate must still be refused")
	}

	// 3. Removing it from the browser's database undoes it.
	if out, err := exec.Command("certutil", "-D", "-d", nss, "-n", "NimVor Local CA").CombinedOutput(); err != nil {
		t.Fatalf("certutil -D: %v %s", err, out)
	}
	gone := run("CA removed from NSS")
	for _, u := range urls {
		if gone[u].OK {
			t.Errorf("Chromium still accepts %s after the CA was removed", u)
		}
	}
}

// TestBrowserTrustFirefox is the same check for Firefox, which keeps its own certificate database in the profile
// (cert9.db). It also records whether Firefox's "use the system's certificates" option reaches the CA in the system
// store (logged, not asserted: it depends on the Firefox build). Needs PLAYWRIGHT_BROWSERS_PATH to hold Playwright's Firefox.
func TestBrowserTrustFirefox(t *testing.T) {
	if os.Getenv("NIMVOR_BROWSER_TEST") != "1" {
		t.Skip("set NIMVOR_BROWSER_TEST=1 (needs node, playwright with firefox, certutil)")
	}
	root := filesystem.Host()
	cfg := config.Default()
	cfg.StateDir = t.TempDir()
	cfg.AllowWriteActions = true
	log := slog.New(slog.NewTextHandler(io.Discard, nil))
	jm, _ := jobs.NewManager(t.TempDir(), 1, time.Minute, log)
	env := host.New(cfg, root, platform.Detect(root), execx.NewSystemRunner(2*time.Minute), jm, log)
	r := actions.NewRegistry(true)
	Register(r, env)
	call := func(name, params string) map[string]any {
		a, _ := r.Lookup(name)
		res, err := a.Handler(context.Background(), json.RawMessage(params))
		if err != nil {
			t.Fatalf("%s: %v", name, err)
		}
		b, _ := json.Marshal(res)
		var m map[string]any
		json.Unmarshal(b, &m)
		return m
	}
	call("localca.create", `{}`)
	t.Cleanup(func() { call("localca.destroy", `{"confirm":"delete"}`) })
	id := call("localca.issue", `{"names":["localhost","127.0.0.1","project.test","api.project.test"]}`)["id"].(string)
	caFile := filepath.Join(t.TempDir(), "nimvor-local-ca.crt")
	os.WriteFile(caFile, []byte(call("localca.export", "")["certificate"].(string)), 0o644)
	certPath, keyPath, _ := LeafPaths(env, id)
	pair, err := tls.LoadX509KeyPair(certPath, keyPath)
	if err != nil {
		t.Fatal(err)
	}
	srv := &http.Server{Addr: "127.0.0.1:18444", TLSConfig: &tls.Config{Certificates: []tls.Certificate{pair}},
		Handler: http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { io.WriteString(w, "nimvor-ok") })}
	go srv.ListenAndServeTLS("", "")
	t.Cleanup(func() { srv.Close() })
	time.Sleep(500 * time.Millisecond)

	profile := t.TempDir()
	nss := "sql:" + profile
	if out, err := exec.Command("certutil", "-N", "-d", nss, "--empty-password").CombinedOutput(); err != nil {
		t.Fatalf("certutil -N: %v %s", err, out)
	}
	urls := []string{"https://localhost:18444/", "https://127.0.0.1:18444/", "https://project.test:18444/", "https://api.project.test:18444/", "https://other.test:18444/"}
	run := func(label string, enterprise bool) map[string]visit {
		args := append([]string{"tests/localca/browser-visit-firefox.js", "project.test,api.project.test,other.test"}, urls...)
		cmd := exec.Command("node", args...)
		cmd.Dir = repoRoot(t)
		cmd.Env = append(os.Environ(), "PROFILE_DIR="+profile)
		if enterprise {
			cmd.Env = append(cmd.Env, "ENTERPRISE_ROOTS=1")
		}
		out, err := cmd.Output()
		if err != nil {
			t.Fatalf("%s: node: %v", label, err)
		}
		res := map[string]visit{}
		for _, l := range strings.Split(strings.TrimSpace(string(out)), "\n") {
			var v visit
			if json.Unmarshal([]byte(l), &v) == nil {
				res[v.URL] = v
				t.Logf("%-30s %-34s ok=%v error=%q", label, v.URL, v.OK, v.Error)
			}
		}
		return res
	}

	call("localca.trust_install", `{"confirm":true}`)
	t.Cleanup(func() { call("localca.trust_remove", ``) })
	sys := run("system store only", false)
	for _, u := range urls {
		if sys[u].OK {
			t.Errorf("system trust alone made Firefox accept %s", u)
		}
	}
	// Informational: does Firefox's enterprise-roots option pick up the system store on this build?
	ent := run("system store + enterprise roots", true)
	t.Logf("enterprise roots reach the system store: %v", ent[urls[0]].OK)

	if out, err := exec.Command("certutil", "-A", "-d", nss, "-t", "C,,", "-n", "NimVor Local CA", "-i", caFile).CombinedOutput(); err != nil {
		t.Fatalf("certutil -A: %v %s", err, out)
	}
	with := run("CA imported in the profile", false)
	for _, u := range urls[:4] {
		if !with[u].OK || with[u].Body != "nimvor-ok" {
			t.Errorf("Firefox must accept %s after the CA is in its database: %+v", u, with[u])
		}
	}
	if with[urls[4]].OK {
		t.Error("a name outside the certificate must still be refused")
	}
	if out, err := exec.Command("certutil", "-D", "-d", nss, "-n", "NimVor Local CA").CombinedOutput(); err != nil {
		t.Fatalf("certutil -D: %v %s", err, out)
	}
	gone := run("CA removed from the profile", false)
	for _, u := range urls {
		if gone[u].OK {
			t.Errorf("Firefox still accepts %s after the CA was removed", u)
		}
	}
}

func repoRoot(t *testing.T) string {
	d, _ := os.Getwd()
	for i := 0; i < 6; i++ {
		if _, err := os.Stat(filepath.Join(d, "tests/localca/browser-visit.js")); err == nil {
			return d
		}
		d = filepath.Dir(d)
	}
	t.Fatal("repository root not found")
	return ""
}
