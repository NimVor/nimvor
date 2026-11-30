package sites

import (
	"context"
	"errors"
	"os"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

func TestResponseTimesAreOptInAndReversible(t *testing.T) {
	h := testhost.New(t)
	// A server with IPv6 (and so "listen [::]:80;" in every Nginx file): what the machine running the test has must not matter.
	proc := h.Base + "/fakeproc"
	os.MkdirAll(proc+"/net", 0o755)
	os.WriteFile(proc+"/net/if_inet6", []byte("00000000000000000000000000000001 01 80 10 80       lo\n"), 0o644)
	h.Env.Cfg.ProcDir = proc
	m := &Manager{Env: h.Env}
	m.Env.Writer.Policy.Patterns = append(m.Env.Writer.Policy.Patterns, timingConfPath(h.Env), TimingRotate)
	ctx := context.Background()
	if _, err := m.Apply(ctx, spec()); err != nil {
		t.Fatal(err)
	}
	const nginx = "etc/nginx/sites-available/nimvor-new.test.conf"
	original := h.Read(nginx)
	// Without logrotate the log would grow without bound: refused, nothing changed.
	if _, err := m.setTiming(ctx, true); err == nil || h.Read(nginx) != original || TimingEnabled(h.Env) {
		t.Fatalf("without logrotate the switch must be refused: %v", err)
	}
	os.MkdirAll(h.Base+"/etc/logrotate.d", 0o755)
	if strings.Contains(original, TimingLog) || TimingEnabled(h.Env) {
		t.Fatal("the timing log must be off until an administrator switches it on")
	}

	h.Runner.Calls = nil
	r, err := m.setTiming(ctx, true)
	if err != nil {
		t.Fatal(detail(err))
	}
	if !r.Enabled || r.Sites != 1 || r.WithLog != 1 || len(r.Skipped) != 0 {
		// What the file holds against what NimVor would write, so a difference between machines is visible in the log.
		sp, _ := m.loadSpec("new.test")
		l := m.nginxLayout(ctx, sp)
		t.Fatalf("report %+v\nlayout: %+v\n--- file:\n%s\n--- rendered without the log:\n%s", r, l, h.Read(nginx), RenderNginx(sp, l))
	}
	on := h.Read(nginx)
	line := "    access_log /home/nimvor/new.test/logs/timing.log nimvor_rt buffer=32k flush=10s;\n"
	if !strings.Contains(on, line) || strings.Replace(on, line, "", 1) != original {
		t.Fatalf("exactly one access_log line must be added:\n%s", on)
	}
	if !strings.Contains(on, "access_log /home/nimvor/new.test/logs/access.log;") {
		t.Error("the access log must stay as it was")
	}
	if f := h.Read("etc/nginx/sites-enabled/" + TimingFile); !strings.Contains(f, "log_format nimvor_rt '$msec $status $request_time';") {
		t.Errorf("format file:\n%s", f)
	}
	if rot := h.Read(strings.TrimPrefix(TimingRotate, "/")); !strings.Contains(rot, "/*/logs/timing.log {") || !strings.Contains(rot, "copytruncate") {
		t.Errorf("rotation rule:\n%s", rot)
	}
	for _, c := range []string{"nginx -t", "systemctl reload -- nginx.service"} {
		if !h.Runner.Called(c) {
			t.Errorf("expected %q; calls=%v", c, h.Runner.Calls)
		}
	}
	// A website saved later keeps the line; a repeat changes nothing.
	if _, err := m.Apply(ctx, spec()); err != nil {
		t.Fatal(err)
	}
	if h.Read(nginx) != on {
		t.Error("saving the website dropped the timing log")
	}
	h.Runner.Calls = nil
	if _, err := m.setTiming(ctx, true); err != nil || h.Runner.Called("systemctl reload -- nginx.service") {
		t.Errorf("a repeat must not reload: %v %v", err, h.Runner.Calls)
	}

	// Off: every file back to what it was.
	if r, err = m.setTiming(ctx, false); err != nil || r.Enabled || r.WithLog != 0 {
		t.Fatalf("off: %+v %v", r, err)
	}
	if h.Read(nginx) != original || h.Exists("etc/nginx/sites-enabled/"+TimingFile) || h.Exists(strings.TrimPrefix(TimingRotate, "/")) {
		t.Errorf("turning it off must restore the website's file and remove the others:\n%s", h.Read(nginx))
	}
}

func TestResponseTimesLeaveHandEditedFilesAndRollBack(t *testing.T) {
	h := testhost.New(t)
	m := &Manager{Env: h.Env}
	m.Env.Writer.Policy.Patterns = append(m.Env.Writer.Policy.Patterns, timingConfPath(h.Env), TimingRotate)
	ctx := context.Background()
	if _, err := m.Apply(ctx, spec()); err != nil {
		t.Fatal(err)
	}
	os.MkdirAll(h.Base+"/etc/logrotate.d", 0o755)
	const nginx = "etc/nginx/sites-available/nimvor-new.test.conf"
	original := h.Read(nginx)
	writeFile(t, h, nginx, original+"# edited by hand\n")
	r, err := m.setTiming(ctx, true)
	if err != nil {
		t.Fatal(err)
	}
	if len(r.Skipped) != 1 || !strings.Contains(r.Skipped[0], "changed by hand") || strings.Contains(h.Read(nginx), TimingLog) {
		t.Fatalf("a hand-edited file is left alone and listed: %+v", r)
	}

	// nginx -t refuses: nothing is written, the setting stays off.
	writeFile(t, h, nginx, original)
	removeFile(t, h, timingStateFile(h.Env))
	removeFile(t, h, timingConfPath(h.Env)) // the run above switched it on (leaving the hand-edited file alone); back to "off"
	h.Fail["nginx -t"] = "nginx: [emerg] unknown log format"
	if _, err := m.setTiming(ctx, true); err == nil {
		t.Fatal("a refused configuration must be an error")
	}
	delete(h.Fail, "nginx -t")
	if h.Read(nginx) != original || TimingEnabled(h.Env) || h.Exists("etc/nginx/sites-enabled/"+TimingFile) {
		t.Errorf("a refusal must leave everything as it was:\n%s", h.Read(nginx))
	}
}

func writeFile(t *testing.T, h *testhost.Host, rel, content string) {
	t.Helper()
	if err := osWriteFile(h.Base+"/"+rel, content); err != nil {
		t.Fatal(err)
	}
}

func removeFile(t *testing.T, h *testhost.Host, abs string) {
	t.Helper()
	osRemove(h.Base + abs)
}

func detail(err error) string {
	var ae *actions.Error
	if errors.As(err, &ae) {
		return err.Error() + ": " + ae.Details
	}
	return err.Error()
}
