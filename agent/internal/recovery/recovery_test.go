package recovery

import (
	"context"
	"encoding/json"
	"fmt"
	"sort"
	"strings"
	"testing"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

type fx struct {
	t      *testing.T
	h      *testhost.Host
	r      *actions.Registry
	w      *Watcher
	states map[string][3]string // unit → active, sub, unit file state
}

func setup(t *testing.T) *fx {
	h := testhost.New(t)
	theMu.Lock()
	the = nil
	theMu.Unlock()
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	f := &fx{t: t, h: h, r: r, w: For(h.Env), states: map[string][3]string{}}
	f.w.settle = time.Millisecond
	h.Respond = func(id string, args []string) (string, error, bool) {
		line := strings.Join(args, " ")
		switch {
		case id == "systemctl" && len(args) > 0 && args[0] == "show":
			var b strings.Builder
			for _, a := range args {
				if !strings.HasSuffix(a, ".service") {
					continue
				}
				st, ok := f.states[a]
				load := "loaded"
				if !ok {
					load, st = "not-found", [3]string{"inactive", "dead", "enabled"}
				}
				fmt.Fprintf(&b, "Id=%s\nDescription=x\nLoadState=%s\nActiveState=%s\nSubState=%s\nUnitFileState=%s\nMainPID=0\nMemoryCurrent=[not set]\nActiveEnterTimestamp=\n\n", a, load, st[0], st[1], st[2])
			}
			return b.String(), nil, true
		case id == "systemctl" && strings.HasPrefix(line, "restart -- "):
			u := strings.TrimPrefix(line, "restart -- ")
			if st, ok := f.states[u]; ok && !strings.Contains(h.Fail["restart"], u) {
				f.states[u] = [3]string{"active", "running", st[2]}
			}
			return "", nil, true
		case id == "systemctl" && len(args) > 0 && args[0] == "is-active":
			u := args[len(args)-1]
			return f.states[u][0], nil, true
		}
		return "", nil, false
	}
	return f
}

func (f *fx) call(name string, in any) map[string]any {
	a, _ := f.r.Lookup(name)
	raw, _ := json.Marshal(in)
	res, err := a.Handler(context.Background(), raw)
	if err != nil {
		f.t.Fatalf("%s: %v", name, err)
	}
	b, _ := json.Marshal(res)
	var m map[string]any
	json.Unmarshal(b, &m)
	return m
}

func (f *fx) restarts() int {
	n := 0
	for _, c := range f.h.Runner.Calls {
		if strings.HasPrefix(c, "systemctl restart") {
			n++
		}
	}
	return n
}

func TestSleepIsNoticedFromTheClockGapAndOnlyRecordedWhenOff(t *testing.T) {
	f := setup(t)
	ctx := context.Background()
	f.w.tick(ctx, 15*time.Second, 15*time.Second) // a normal tick
	if len(f.w.st.Events) != 0 {
		t.Fatal("a normal tick recorded something")
	}
	f.w.tick(ctx, 2*time.Hour+15*time.Second, 15*time.Second) // woke up after two hours
	st := f.call("recovery.status", nil)
	if st["resumes"].(float64) != 1 || st["last_resume"] == nil {
		t.Fatalf("%v", st)
	}
	if !strings.Contains(st["last_resume"].(map[string]any)["detail"].(string), "2h0m0s") {
		t.Fatalf("%v", st["last_resume"])
	}
	// A short stall (a busy computer) is not a sleep.
	f.w.tick(ctx, 40*time.Second, 38*time.Second)
	if f.call("recovery.status", nil)["resumes"].(float64) != 1 {
		t.Fatal("a stall was taken for a sleep")
	}
	if f.restarts() != 0 {
		t.Fatal("recovery acted while off")
	}
}

func TestOnlyFailedEnabledManagedUnitsAreRestarted(t *testing.T) {
	f := setup(t)
	f.states["nginx.service"] = [3]string{"failed", "failed", "enabled"}
	f.states["mariadb.service"] = [3]string{"inactive", "dead", "enabled"}       // stopped on purpose
	f.states["redis-server.service"] = [3]string{"failed", "failed", "disabled"} // not enabled at boot
	f.states["php8.3-fpm.service"] = [3]string{"active", "running", "enabled"}
	f.states["ssh.service"] = [3]string{"failed", "failed", "enabled"} // never ours
	f.states["cron.service"] = [3]string{"failed", "failed", "enabled"}
	f.call("recovery.configure", map[string]any{"enabled": true})
	f.w.tick(context.Background(), 4*time.Hour, 15*time.Second)
	if f.states["nginx.service"][0] != "active" {
		t.Fatalf("nginx was not restarted: %v", f.h.Runner.Calls)
	}
	for _, u := range []string{"mariadb.service", "redis-server.service", "ssh.service", "cron.service"} {
		if f.states[u][0] == "active" {
			t.Errorf("%s was started", u)
		}
	}
	if f.restarts() != 1 {
		t.Fatalf("restarts: %d %v", f.restarts(), f.h.Runner.Calls)
	}
	ev := f.call("recovery.status", nil)["events"].([]any)
	kinds := []string{}
	for _, e := range ev {
		kinds = append(kinds, e.(map[string]any)["kind"].(string))
	}
	sort.Strings(kinds)
	if strings.Join(kinds, ",") != "restarted,resume" {
		t.Fatalf("%v", kinds)
	}
}

func TestAUnitThatKeepsFailingIsGivenUpOnAfterThreeRestarts(t *testing.T) {
	f := setup(t)
	f.call("recovery.configure", map[string]any{"enabled": true})
	for i := 0; i < 6; i++ {
		f.states["mariadb.service"] = [3]string{"failed", "failed", "enabled"}
		f.w.Check(context.Background(), false)
	}
	if f.restarts() != maxPerHour {
		t.Fatalf("restarts: %d", f.restarts())
	}
	gave := 0
	for _, e := range f.w.st.Events {
		if e.Kind == "gave_up" {
			gave++
		}
	}
	if gave != 1 {
		t.Fatalf("gave up recorded %d times", gave)
	}
	// An hour later it may be tried again.
	f.h.Env.Now = func() time.Time { return time.Date(2026, 9, 1, 14, 0, 0, 0, time.UTC) }
	f.w.gaveUp = map[string]bool{}
	f.states["mariadb.service"] = [3]string{"failed", "failed", "enabled"}
	f.w.Check(context.Background(), false)
	if f.restarts() != maxPerHour+1 {
		t.Fatalf("not retried after an hour: %d", f.restarts())
	}
}

func TestNginxWithABrokenConfigurationIsNotRestarted(t *testing.T) {
	f := setup(t)
	f.states["nginx.service"] = [3]string{"failed", "failed", "enabled"}
	f.h.Fail["nginx -t"] = "nginx: [emerg] bad"
	f.call("recovery.configure", map[string]any{"enabled": true})
	f.w.Check(context.Background(), false)
	if f.restarts() != 0 {
		t.Fatalf("restarted with a broken configuration: %v", f.h.Runner.Calls)
	}
	if ev := f.w.st.Events; len(ev) == 0 || ev[len(ev)-1].Kind != "skipped" {
		t.Fatalf("%v", ev)
	}
}

func TestRunNowWorksEvenWhenAutomaticRecoveryIsOff(t *testing.T) {
	f := setup(t)
	f.states["mariadb.service"] = [3]string{"failed", "failed", "enabled"}
	st := f.call("recovery.status", nil)
	fl := st["failed"].([]any)
	if len(fl) != 1 || fl[0].(map[string]any)["will_restart"] != true || f.restarts() != 0 {
		t.Fatalf("status must only report: %v %d", st, f.restarts())
	}
	f.call("recovery.run", nil)
	if f.states["mariadb.service"][0] != "active" {
		t.Fatal("run did not restart")
	}
}

func TestSettingsSurviveARestart(t *testing.T) {
	f := setup(t)
	f.call("recovery.configure", map[string]any{"enabled": true})
	f.w.tick(context.Background(), time.Hour, time.Second)
	theMu.Lock()
	the = nil
	theMu.Unlock()
	w := For(f.h.Env)
	if !w.st.Enabled || w.st.Resumes != 1 || len(w.st.Events) == 0 {
		t.Fatalf("%+v", w.st)
	}
}
