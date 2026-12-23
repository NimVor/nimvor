// Package recovery notices that the computer slept and woke up, and puts NimVor's own surroundings back in order: the
// panel's address after a network change (DHCP), and the services NimVor manages that crashed.
//
// Sleep is detected without the desktop's help: the agent's monotonic clock does not run while the computer is
// suspended and the wall clock does, so a gap between them is the time asleep. Noticing a resume is always on and only
// records it. Acting is off until the administrator turns it on, and then it is deliberately narrow:
//
//   - only units in the "failed" state (a crash or too many failed starts; a service somebody stopped is "inactive" and is
//     left alone), that are enabled at boot, in NimVor's own list of manageable services (web server, PHP-FPM, databases,
//     caches), never SSH, never the panel, never a website's worker, never anything else;
//   - at most three restarts per unit per hour, then it gives up and says so;
//   - the web server only when its configuration passes its test.
//
// Every decision is recorded and shown to the administrator.
package recovery

import (
	"context"
	"encoding/json"
	"path"
	"path/filepath"
	"sync"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/netmode"
	"github.com/NimVor/nimvor/agent/internal/systemd"
)

// tickEvery is how often the clocks are compared (a test makes it short).
var tickEvery = 15 * time.Second

const (
	checkEvery    = 4 // ticks: a check each minute
	resumeGap     = 30 * time.Second
	maxPerHour    = 3
	maxEvents     = 100
	networkSettle = 15 * time.Second
)

// recoverable are the units recovery may restart (patterns). Nothing else is ever touched.
var recoverable = []string{"nginx.service", "apache2.service", "httpd.service", "php*-fpm.service", "php*-php-fpm.service", "mariadb.service", "mysql.service", "mysqld.service", "redis-server.service", "redis.service", "valkey.service", "memcached.service", "mongod.service", "postgresql.service", "postgresql@*.service"}

func isRecoverable(unit string) bool {
	for _, p := range recoverable {
		if ok, _ := path.Match(p, unit); ok {
			return true
		}
	}
	return false
}

// Event is one thing that happened.
type Event struct {
	At     time.Time `json:"at"`
	Kind   string    `json:"kind"` // "resume", "restarted", "gave_up", "skipped", "address"
	Unit   string    `json:"unit,omitempty"`
	Detail string    `json:"detail"`
}

// State is kept in the state folder.
type State struct {
	Enabled bool    `json:"enabled"`
	Resumes int     `json:"resumes"`
	Events  []Event `json:"events"`
}

func statePath(env *host.Env) string { return filepath.Join(env.Cfg.StateDir, "recovery.json") }

// Watcher watches the clock and the services.
type Watcher struct {
	env      *host.Env
	mu       sync.Mutex
	st       State
	ticks    int
	attempts map[string][]time.Time
	gaveUp   map[string]bool
	// settle is how long to wait for the network after a resume (tests make it short).
	settle time.Duration
}

var (
	theMu sync.Mutex
	the   *Watcher
)

// For returns the one watcher of this agent.
func For(env *host.Env) *Watcher {
	theMu.Lock()
	defer theMu.Unlock()
	if the == nil || the.env != env {
		w := &Watcher{env: env, attempts: map[string][]time.Time{}, gaveUp: map[string]bool{}, settle: networkSettle}
		if b, err := env.Root.ReadFile(statePath(env)); err == nil {
			json.Unmarshal(b, &w.st)
		}
		the = w
	}
	return the
}

func (w *Watcher) save() {
	b, _ := json.MarshalIndent(w.st, "", "  ")
	w.env.Writer.EnsureDir(w.env.Cfg.StateDir, 0o700, agentfs.RootOwner)
	w.env.Writer.WriteFile(statePath(w.env), b, 0o600, agentfs.RootOwner)
}

func (w *Watcher) record(kind, unit, detail string) {
	w.st.Events = append(w.st.Events, Event{At: w.env.Now().UTC(), Kind: kind, Unit: unit, Detail: detail})
	if len(w.st.Events) > maxEvents {
		w.st.Events = w.st.Events[len(w.st.Events)-maxEvents:]
	}
	w.save()
}

// Run watches until ctx ends.
func (w *Watcher) Run(ctx context.Context) {
	t := time.NewTicker(tickEvery)
	defer t.Stop()
	last := time.Now()
	for {
		select {
		case <-ctx.Done():
			return
		case <-t.C:
			now := time.Now()
			// Round(0) drops the monotonic reading: the first is the wall clock, the second the monotonic one.
			w.tick(ctx, now.Round(0).Sub(last.Round(0)), now.Sub(last))
			last = now
		}
	}
}

// tick is one step of Run, with the elapsed wall-clock and monotonic time since the previous one.
func (w *Watcher) tick(ctx context.Context, wall, mono time.Duration) {
	if asleep := wall - mono; asleep >= resumeGap {
		w.resumed(ctx, asleep)
		return
	}
	w.mu.Lock()
	w.ticks++
	due := w.ticks%checkEvery == 0
	w.mu.Unlock()
	if due {
		w.Check(ctx, false)
	}
}

func (w *Watcher) resumed(ctx context.Context, asleep time.Duration) {
	w.mu.Lock()
	w.st.Resumes++
	w.record("resume", "", "The computer woke up after about "+asleep.Round(time.Second).String()+" asleep.")
	enabled := w.st.Enabled
	w.mu.Unlock()
	if !enabled {
		return
	}
	// Give the network a moment (DHCP), then follow the address and look at the services.
	select {
	case <-ctx.Done():
		return
	case <-time.After(w.settle):
	}
	if res, err := netmode.Reconcile(ctx, w.env); err == nil && res != nil {
		if changed, _ := res["changed"].(bool); changed {
			w.mu.Lock()
			w.record("address", "", "The panel's network address was updated after waking up.")
			w.mu.Unlock()
		}
	}
	w.Check(ctx, false)
}

// Failed is a unit in the failed state that recovery may act on.
type Failed struct {
	Unit      string `json:"unit"`
	Enabled   bool   `json:"enabled"`
	GaveUp    bool   `json:"gave_up"`
	Restarts  int    `json:"restarts_last_hour"`
	WillTry   bool   `json:"will_restart"`
	WhyNot    string `json:"why_not,omitempty"`
	SubState  string `json:"sub_state"`
	Recovered bool   `json:"recovered,omitempty"`
}

func (w *Watcher) candidates() []string {
	var out []string
	for _, u := range w.env.Discovery.ServiceUnits() {
		if isRecoverable(u) {
			out = append(out, u)
		}
	}
	return out
}

func (w *Watcher) recent(unit string) int {
	cut := w.env.Now().Add(-time.Hour)
	var keep []time.Time
	for _, t := range w.attempts[unit] {
		if t.After(cut) {
			keep = append(keep, t)
		}
	}
	w.attempts[unit] = keep
	return len(keep)
}

// Check looks at the units and, when act is true and recovery is on, restarts the failed ones that qualify. It returns
// what it found.
func (w *Watcher) Check(ctx context.Context, force bool) []Failed {
	w.mu.Lock()
	defer w.mu.Unlock()
	act := w.st.Enabled || force
	units := w.candidates()
	var found []Failed
	if len(units) == 0 {
		return found
	}
	sts, err := (systemd.Client{Runner: w.env.Runner}).Status(ctx, units)
	if err != nil {
		return found
	}
	for _, s := range sts {
		if s.LoadState != "loaded" {
			continue
		}
		if s.ActiveState == "active" || s.ActiveState == "activating" {
			delete(w.gaveUp, s.Unit)
			continue
		}
		if s.ActiveState != "failed" {
			continue // stopped on purpose (inactive): not ours to start
		}
		f := Failed{Unit: s.Unit, Enabled: s.UnitFileState == "enabled", SubState: s.SubState, GaveUp: w.gaveUp[s.Unit], Restarts: w.recent(s.Unit)}
		switch {
		case !f.Enabled:
			f.WhyNot = "it is not enabled at boot, so it is left alone"
		case f.GaveUp || f.Restarts >= maxPerHour:
			f.WhyNot = "it failed again after being restarted three times this hour; look at its log"
		default:
			f.WillTry = true
		}
		if f.WillTry && act {
			w.restart(ctx, &f)
		} else if f.WhyNot != "" && act && !w.gaveUp[s.Unit] && f.Enabled {
			w.gaveUp[s.Unit] = true
			w.record("gave_up", s.Unit, s.Unit+" keeps failing; recovery stopped restarting it. "+f.WhyNot)
		}
		found = append(found, f)
	}
	return found
}

func (w *Watcher) restart(ctx context.Context, f *Failed) {
	env := w.env
	if f.Unit == env.WebUnit() {
		if err := env.WebTest(ctx); err != nil {
			f.WillTry, f.WhyNot = false, "its configuration does not pass the test, so it was not restarted"
			w.record("skipped", f.Unit, "Nginx failed and its configuration does not pass the test; it was not restarted.")
			return
		}
	}
	w.attempts[f.Unit] = append(w.attempts[f.Unit], env.Now())
	if err := env.Systemctl(ctx, "restart", f.Unit); err != nil {
		f.WhyNot = "restarting it failed"
		w.record("skipped", f.Unit, "Restarting "+f.Unit+" failed.")
		return
	}
	f.Recovered = env.UnitActive(ctx, f.Unit)
	if f.Recovered {
		w.record("restarted", f.Unit, f.Unit+" had failed and was restarted.")
	} else {
		w.record("skipped", f.Unit, f.Unit+" was restarted but is not running.")
	}
}

// Snapshot is what the page shows.
func (w *Watcher) Snapshot(ctx context.Context) map[string]any {
	failed := w.Check(ctx, false)
	w.mu.Lock()
	defer w.mu.Unlock()
	if failed == nil {
		failed = []Failed{}
	}
	ev := append([]Event{}, w.st.Events...)
	for i, j := 0, len(ev)-1; i < j; i, j = i+1, j-1 {
		ev[i], ev[j] = ev[j], ev[i]
	}
	var last *Event
	for i := len(w.st.Events) - 1; i >= 0; i-- {
		if w.st.Events[i].Kind == "resume" {
			e := w.st.Events[i]
			last = &e
			break
		}
	}
	return map[string]any{"enabled": w.st.Enabled, "resumes": w.st.Resumes, "last_resume": last, "failed": failed, "events": ev, "max_restarts_per_hour": maxPerHour}
}

// Register adds the actions.
func Register(r *actions.Registry, env *host.Env) {
	w := For(env)
	r.Register(actions.Action{Name: "recovery.status", Timeout: 60 * time.Second, Description: "Whether automatic recovery is on, how often the computer woke up from sleep (noticed by the clock), the managed services that are failed right now and whether recovery would restart them, and what recovery did. Changes nothing.", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		return w.Snapshot(ctx), nil
	}})
	r.Register(actions.Action{Name: "recovery.configure", Mutating: true, Description: "Turn automatic recovery on or off. On, NimVor restarts only managed services in the failed state that are enabled at boot (web server, PHP-FPM, databases, caches), at most three times an hour each, and follows the panel's address after waking from sleep. Off by default.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			Enabled bool `json:"enabled"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		w.mu.Lock()
		w.st.Enabled = in.Enabled
		w.save()
		w.mu.Unlock()
		return w.Snapshot(ctx), nil
	}})
	r.Register(actions.Action{Name: "recovery.run", Mutating: true, Timeout: 5 * time.Minute, Description: "Look at the managed services now and restart the failed ones that qualify (same rules as automatic recovery), even when automatic recovery is off.", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		w.Check(ctx, true)
		return w.Snapshot(ctx), nil
	}})
}
