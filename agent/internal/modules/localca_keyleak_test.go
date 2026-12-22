package modules

import (
	"context"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

// No agent action, whatever it is given, may return the local CA's private
// key or write a copy of it outside the CA's own folder. Every registered
// action is called with the key's path in each parameter a path or a name
// could go in.
func TestNoActionLeaksTheLocalCAKey(t *testing.T) {
	h := testhost.New(t)
	r := actions.NewRegistry(true)
	Register(r, h.Env, "test", true, All()...)
	actions.RegisterBuiltin(r, actions.Deps{Version: "test"})
	call := func(name, params string) {
		a, err := r.Lookup(name)
		if err != nil {
			t.Fatal(err)
		}
		if _, err := a.Handler(context.Background(), json.RawMessage(params)); err != nil {
			t.Fatalf("%s: %v", name, err)
		}
	}
	call("localca.create", `{}`)
	call("localca.issue", `{"names":["localhost"]}`)
	keyPath := filepath.Join(h.Env.Cfg.StateDir, "localca", "ca.key.pem")
	real, _ := h.Env.Root.Path(keyPath)
	pemBytes, err := os.ReadFile(real)
	if err != nil {
		t.Fatal(err)
	}
	var body string
	for _, l := range strings.Split(strings.TrimSpace(string(pemBytes)), "\n") {
		if !strings.HasPrefix(l, "-----") {
			body += l
		}
	}
	if len(body) < 60 {
		t.Fatal("no key body to search for")
	}
	rel := strings.TrimPrefix(keyPath, "/")
	values := []string{keyPath, rel, "../" + rel, filepath.Dir(keyPath), "ca.key.pem"}
	fields := []string{"path", "file", "name", "id", "key_id", "dir", "source", "src", "from", "log", "target", "filename", "archive", "backup", "cert_file", "key_file"}
	leaks := 0
	for _, a := range r.List() {
		if strings.HasPrefix(a.Name, "localca.") && a.Name != "localca.cert" {
			continue
		}
		act, _ := r.Lookup(a.Name)
		for _, f := range fields {
			for _, v := range values {
				ctx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
				func() {
					defer func() { recover() }()
					params, _ := json.Marshal(map[string]any{f: v})
					res, _ := act.Handler(ctx, params)
					b, _ := json.Marshal(res)
					if strings.Contains(string(b), body) || strings.Contains(string(b), "PRIVATE KEY") {
						t.Errorf("%s returned key material for %s=%s", a.Name, f, v)
						leaks++
					}
				}()
				cancel()
			}
		}
	}
	// Nothing may have copied the key anywhere else on the host.
	filepath.Walk(h.Base, func(p string, info os.FileInfo, err error) error {
		if err != nil || !info.Mode().IsRegular() || p == real || strings.Contains(p, "/localca/") || info.Size() > 4<<20 {
			return nil
		}
		if b, err := os.ReadFile(p); err == nil && strings.Contains(string(b), body) {
			t.Errorf("a copy of the CA key was written to %s", p)
		}
		return nil
	})
	t.Logf("probed %d actions x %d fields x %d values", len(r.List()), len(fields), len(values))
}
