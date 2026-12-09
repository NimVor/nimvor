package deploy

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

func TestDeployRunsGitAsUserWithSafeConfig(t *testing.T) {
	h := testhost.New(t)
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	a, _ := r.Lookup("deploy.run")
	res, err := a.Handler(context.Background(), json.RawMessage(`{"domain":"a.test","user":"example","repo":"git@github.com:acme/app.git","branch":"main","path":"app","hooks":["composer install --no-dev"]}`))
	if err != nil {
		t.Fatal(err)
	}
	j, _ := h.Env.Jobs.Wait(context.Background(), res.(map[string]any)["job_id"].(string))
	if j.Status != "succeeded" {
		l, _, _ := h.Env.Jobs.Log(j.ID, 0)
		t.Fatalf("%+v\n%s", j, l)
	}
	var clone string
	for i, c := range h.Runner.Calls {
		if strings.HasPrefix(c, "git ") && strings.Contains(c, " clone ") {
			clone = c
			o := h.Runner.Opts[i]
			if o.As == nil || o.As.UID < 1000 {
				t.Error("git must run as the site user")
			}
			env := strings.Join(o.Env, " ")
			if !strings.Contains(env, "GIT_ALLOW_PROTOCOL=https:ssh") || !strings.Contains(env, "nimvor_deploy_ed25519") {
				t.Errorf("git env = %s", env)
			}
		}
	}
	if !strings.Contains(clone, "protocol.ext.allow=never") || !strings.Contains(clone, "-- git@github.com:acme/app.git app") {
		t.Errorf("clone = %q", clone)
	}
	if !h.Runner.Called("sh -c composer install --no-dev") {
		t.Errorf("hook not run: %v", h.Runner.Calls)
	}
}

func TestDeployValidation(t *testing.T) {
	h := testhost.New(t)
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	a, _ := r.Lookup("deploy.run")
	for _, bad := range []string{
		`{"domain":"a.test","user":"example","repo":"file:///etc","branch":"main","path":"app"}`,
		`{"domain":"a.test","user":"example","repo":"ext::sh -c id","branch":"main","path":"app"}`,
		`{"domain":"a.test","user":"example","repo":"https://x.test/a.git","branch":"--upload-pack=id","path":"app"}`,
		`{"domain":"a.test","user":"example","repo":"https://x.test/a.git","branch":"main","path":"../other"}`,
		`{"domain":"a.test","user":"example","repo":"https://x.test/a.git","branch":"main","path":"logs"}`,
		`{"domain":"a.test","user":"root","repo":"https://x.test/a.git","branch":"main","path":"app"}`,
	} {
		if _, err := a.Handler(context.Background(), json.RawMessage(bad)); err == nil {
			t.Errorf("accepted %s", bad)
		}
	}
}

func TestRollbackChecksOutAnEarlierCommitWithoutMovingTheBranchAndRerunsTheHooks(t *testing.T) {
	h := testhost.New(t)
	os.MkdirAll(filepath.Join(h.Base, "home/nimvor/a.test/app/.git"), 0o755)
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	a, _ := r.Lookup("deploy.rollback")
	commit := strings.Repeat("ab", 20)
	res, err := a.Handler(context.Background(), json.RawMessage(`{"domain":"a.test","user":"example","repo":"git@github.com:acme/app.git","branch":"main","path":"app","hooks":["composer install --no-dev"],"commit":"`+commit+`"}`))
	if err != nil {
		t.Fatal(err)
	}
	j, _ := h.Env.Jobs.Wait(context.Background(), res.(map[string]any)["job_id"].(string))
	if j.Status != "succeeded" {
		l, _, _ := h.Env.Jobs.Log(j.ID, 0)
		t.Fatalf("%+v\n%s", j, l)
	}
	has := func(sub string) bool {
		for _, c := range h.Runner.Calls {
			if strings.Contains(c, sub) {
				return true
			}
		}
		return false
	}
	if !has("cat-file -e "+commit+"^{commit}") || !has("checkout --force --detach "+commit) {
		t.Errorf("calls: %v", h.Runner.Calls)
	}
	for _, c := range h.Runner.Calls {
		if strings.Contains(c, "reset --hard") || strings.Contains(c, "checkout -B") {
			t.Errorf("a rollback must not move the branch: %q", c)
		}
	}
	if !h.Runner.Called("sh -c composer install --no-dev") {
		t.Errorf("the post-deploy command did not run again: %v", h.Runner.Calls)
	}
}

func TestRollbackRefusesAnythingButAFullCommitHashAndANonCheckout(t *testing.T) {
	h := testhost.New(t)
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	a, _ := r.Lookup("deploy.rollback")
	base := `{"domain":"a.test","user":"example","repo":"git@github.com:acme/app.git","branch":"main","path":"app","commit":"%s"}`
	for _, bad := range []string{"main", "HEAD~1", "abc123", "--force", strings.Repeat("g", 40), strings.Repeat("A", 40)} {
		if _, err := a.Handler(context.Background(), json.RawMessage(fmt.Sprintf(base, bad))); err == nil {
			t.Errorf("commit %q was accepted", bad)
		}
	}
	// Valid hash, but the folder is not a Git checkout: the job fails and runs nothing.
	res, err := a.Handler(context.Background(), json.RawMessage(fmt.Sprintf(base, strings.Repeat("ab", 20))))
	if err != nil {
		t.Fatal(err)
	}
	j, _ := h.Env.Jobs.Wait(context.Background(), res.(map[string]any)["job_id"].(string))
	if j.Status != "failed" || h.Runner.Called("checkout") {
		t.Errorf("status %s, calls %v", j.Status, h.Runner.Calls)
	}
}
