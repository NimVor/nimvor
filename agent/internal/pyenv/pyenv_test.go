package pyenv

import (
	"context"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

type fx struct {
	t     *testing.T
	h     *testhost.Host
	r     *actions.Registry
	calls []string
}

func setup(t *testing.T) *fx {
	h := testhost.New(t)
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	f := &fx{t: t, h: h, r: r}
	h.Env.Cfg.SitesRoot = "/var/www"
	os.MkdirAll(filepath.Join(h.Base, "var/www/example.com/app"), 0o755)
	os.MkdirAll(filepath.Join(h.Base, "usr/bin"), 0o755)
	os.WriteFile(filepath.Join(h.Base, "usr/bin/python3"), []byte("#!/bin/sh\n"), 0o755)
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "sh" {
			f.calls = append(f.calls, strings.Join(args, " "))
		}
		return "", nil, false
	}
	return f
}

func (f *fx) call(name string, in any) (map[string]any, error) {
	a, err := f.r.Lookup(name)
	if err != nil {
		f.t.Fatalf("no action %s", name)
	}
	raw, _ := json.Marshal(in)
	res, err := a.Handler(context.Background(), raw)
	if err != nil {
		return nil, err
	}
	b, _ := json.Marshal(res)
	var m map[string]any
	json.Unmarshal(b, &m)
	return m, nil
}

func (f *fx) site(extra map[string]any) map[string]any {
	m := map[string]any{"domain": "example.com", "user": "example", "root": "/var/www/example.com", "project": "app"}
	for k, v := range extra {
		m[k] = v
	}
	return m
}

func TestOnlyPlainPackageRequestsAreAccepted(t *testing.T) {
	for _, ok := range []string{"requests", "flask==3.0.0", "Django>=4.2", "uvicorn[standard]", "numpy~=1.26", "a", "my_pkg.sub-1"} {
		if !ValidPackage(ok) {
			t.Errorf("%q refused", ok)
		}
	}
	for _, bad := range []string{"", "-r x", "--index-url=http://evil", "-e .", "git+https://x/y.git", "https://x/y.whl", "./local", "/etc/passwd", "a b", "a;rm -rf", "$(id)", "pkg==1.0 --hook", "a\nb", "requests@https://x", strings.Repeat("a", 90)} {
		if ValidPackage(bad) {
			t.Errorf("%q accepted", bad)
		}
	}
}

func TestInstallRejectsOptionsAndFilesOutsideTheProject(t *testing.T) {
	f := setup(t)
	os.MkdirAll(filepath.Join(f.h.Base, "var/www/example.com/app/.venv/bin"), 0o755)
	os.WriteFile(filepath.Join(f.h.Base, "var/www/example.com/app/.venv/bin/python"), []byte(""), 0o755)
	os.WriteFile(filepath.Join(f.h.Base, "var/www/example.com/app/requirements.txt"), []byte("requests\n"), 0o644)
	bad := []map[string]any{
		{"packages": []string{"--index-url=http://evil/simple", "requests"}},
		{"packages": []string{"-e ."}},
		{"requirements": "../../../etc/passwd"},
		{"requirements": "/etc/passwd"},
		{"requirements": "-r"},
		{"requirements": "missing.txt"},
		{},
		{"packages": make([]string, 51)},
	}
	for i, b := range bad {
		if _, err := f.call("pyenv.install", f.site(b)); err == nil {
			t.Errorf("case %d accepted: %v", i, b)
		}
	}
	if len(f.calls) != 0 {
		t.Fatalf("a command ran for a refused request: %v", f.calls)
	}
	if _, err := f.call("pyenv.install", f.site(map[string]any{"packages": []string{"requests", "flask==3.0.0"}, "requirements": "requirements.txt"})); err != nil {
		t.Fatal(err)
	}
}

func TestProjectAndAccountAreConfined(t *testing.T) {
	f := setup(t)
	for _, b := range []map[string]any{{"project": "../x"}, {"project": "/etc"}, {"root": "/etc"}, {"user": "root"}, {"project": "missing"}, {"domain": "bad domain"}} {
		if _, err := f.call("pyenv.status", f.site(b)); err == nil {
			t.Errorf("%v accepted", b)
		}
	}
}

func TestUninstallRefusesTheEnvironmentsOwnTools(t *testing.T) {
	f := setup(t)
	os.MkdirAll(filepath.Join(f.h.Base, "var/www/example.com/app/.venv/bin"), 0o755)
	os.WriteFile(filepath.Join(f.h.Base, "var/www/example.com/app/.venv/bin/python"), []byte(""), 0o755)
	for _, p := range []string{"pip", "setuptools", "WHEEL", "-y", "a b"} {
		if _, err := f.call("pyenv.uninstall", f.site(map[string]any{"packages": []string{p}})); err == nil {
			t.Errorf("%q accepted", p)
		}
	}
	if _, err := f.call("pyenv.uninstall", f.site(map[string]any{"packages": []string{"requests"}})); err != nil {
		t.Fatal(err)
	}
}

func TestCreateRefusesToReplaceUnlessAsked(t *testing.T) {
	f := setup(t)
	if _, err := f.call("pyenv.create", f.site(nil)); err != nil {
		t.Fatal(err)
	}
	if len(f.calls) == 0 || !strings.Contains(f.calls[len(f.calls)-1], "-m venv") {
		t.Fatalf("%v", f.calls)
	}
	os.MkdirAll(filepath.Join(f.h.Base, "var/www/example.com/app/.venv/bin"), 0o755)
	os.WriteFile(filepath.Join(f.h.Base, "var/www/example.com/app/.venv/bin/python"), []byte(""), 0o755)
	f.calls = nil
	if _, err := f.call("pyenv.create", f.site(nil)); err == nil || len(f.calls) != 0 {
		t.Fatalf("replaced without being asked: %v", f.calls)
	}
	if _, err := f.call("pyenv.create", f.site(map[string]any{"recreate": true})); err != nil {
		t.Fatal(err)
	}
	if _, err := f.call("pyenv.create", f.site(map[string]any{"python": "python:9.9.9", "recreate": true})); err == nil {
		t.Fatal("an unknown runtime was accepted")
	}
}
