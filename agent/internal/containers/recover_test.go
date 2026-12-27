package containers

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/NimVor/nimvor/agent/internal/execx"
)

func TestRecoverKeepsTheChosenContainerAfterAnInterruptedReplacement(t *testing.T) {
	recover := func(f *fx, keep string) error {
		_, err := f.call("container.recover", map[string]any{"engine": "docker", "name": "web", "keep": keep})
		return err
	}
	has := func(d *fakeDaemon, n string) bool { _, ok := d.c[n]; return ok }

	f, d := lifecycle(t)
	d.add("web", true, true)
	d.add("web-old", true, false)
	if err := recover(f, "current"); err != nil {
		t.Fatal(err)
	}
	if !has(d, "web") || has(d, "web-old") {
		t.Fatalf("keep current: %v", f.h.Runner.Calls)
	}

	f, d = lifecycle(t)
	d.add("web-old", true, false)
	if err := recover(f, "current"); err == nil {
		t.Fatal("kept a container that does not exist")
	}
	if !has(d, "web-old") {
		t.Fatal("the only container was removed")
	}
	if err := recover(f, "old"); err != nil {
		t.Fatal(err)
	}
	if !has(d, "web") || has(d, "web-old") || len(f.calls("docker start")) != 1 {
		t.Fatalf("keep old: %v", f.h.Runner.Calls)
	}
}

func TestRecoverNeverTouchesAContainerNimVorDidNotCreate(t *testing.T) {
	f, d := lifecycle(t)
	d.add("web", false, true)
	d.add("web-old", true, false)
	if _, err := f.call("container.recover", map[string]any{"engine": "docker", "name": "web", "keep": "old"}); err == nil {
		t.Fatal("a foreign container of the same name was replaced")
	}
	for _, c := range f.h.Runner.Calls {
		if strings.HasPrefix(c, "docker rm") || strings.HasPrefix(c, "docker rename") {
			t.Fatalf("changed something: %s", c)
		}
	}
	d.add("web2-old", false, false)
	for _, keep := range []string{"old", "both", ""} {
		if _, err := f.call("container.recover", map[string]any{"engine": "docker", "name": "web2", "keep": keep}); err == nil {
			t.Errorf("keep=%q accepted", keep)
		}
	}
}

func TestOldEnvironmentFilesLeftBehindAreSwept(t *testing.T) {
	f, _ := lifecycle(t)
	dir := filepath.Join(f.h.Base, execx.ContainerEnvDir)
	if err := os.MkdirAll(dir, 0o700); err != nil {
		t.Fatal(err)
	}
	old, fresh := filepath.Join(dir, "aaaa.env"), filepath.Join(dir, "bbbb.env")
	for _, p := range []string{old, fresh} {
		if err := os.WriteFile(p, []byte("DB_PASSWORD=x\n"), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	past := time.Now().Add(-2 * time.Hour)
	if err := os.Chtimes(old, past, past); err != nil {
		t.Fatal(err)
	}
	sweepEnvFiles(f.h.Env)
	if _, err := os.Stat(old); !os.IsNotExist(err) {
		t.Error("the old file is still there")
	}
	if _, err := os.Stat(fresh); err != nil {
		t.Error("a file that may be in use was removed")
	}
}
