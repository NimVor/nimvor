package sites

import (
	"context"
	"encoding/json"
	"path/filepath"
	"sort"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/validate"
)

// Response times. The access log has no request time and its format feeds the
// statistics and report parsers, so it is left alone. When an administrator
// switches this on, every website gets one more, tiny log
// ("<msec> <status> <request_time>", about 30 bytes a request, buffered) that
// only the resource monitor reads, with a log format defined once in an
// http-level file and a logrotate rule that keeps it small.
const (
	TimingLog    = "timing.log"
	TimingFormat = "nimvor_rt"
	// TimingFile defines the log format. It sorts before the websites' files, which use it.
	TimingFile = "nimvor-00-timing.conf"
	// TimingRotate is logrotate's rule for the timing logs.
	TimingRotate = "/etc/logrotate.d/nimvor-timing"
)

func timingStateFile(e *host.Env) string { return filepath.Join(e.Cfg.StateDir, "response-times.json") }

func timingConfPath(e *host.Env) string { return filepath.Join(e.M.NginxEnabled, TimingFile) }

// TimingEnabled reports whether the timing logs are switched on.
func TimingEnabled(e *host.Env) bool {
	b, err := e.Root.ReadFile(timingStateFile(e))
	if err != nil {
		return false
	}
	var st struct {
		Enabled bool `json:"enabled"`
	}
	return json.Unmarshal(b, &st) == nil && st.Enabled
}

// RenderTimingConf is the http-level log format.
func RenderTimingConf() string {
	return "# " + header + "\n# Response-time log format of the resource monitor (Resource usage → Response times).\nlog_format " + TimingFormat + " '$msec $status $request_time';\n"
}

// RenderTimingRotate keeps each timing log small: rotated daily or at 20 MB, two old copies. copytruncate needs no
// signal to Nginx; the monitor notices a shorter file and starts it again.
func RenderTimingRotate(sitesRoot string) string {
	return "# " + header + "\n" + filepath.Join(sitesRoot, "*", "logs", TimingLog) + " {\n    daily\n    maxsize 20M\n    rotate 2\n    missingok\n    notifempty\n    copytruncate\n    nocompress\n}\n"
}

// TimingReport is what sites.timing answers.
type TimingReport struct {
	Enabled bool     `json:"enabled"`
	Sites   int      `json:"sites"`    // enabled websites NimVor has a record of
	WithLog int      `json:"with_log"` // ... whose Nginx file writes the timing log now
	Skipped []string `json:"skipped,omitempty"`
}

func (m *Manager) enabledSpecs() []Spec {
	e := m.Env
	matches, _ := e.Root.Glob(filepath.Join(e.Cfg.StateDir, specDir, "*.json"))
	sort.Strings(matches)
	var out []Spec
	for _, f := range matches {
		domain := strings.TrimSuffix(filepath.Base(f), ".json")
		if validate.Domain("domain", domain) != nil {
			continue
		}
		if s, ok := m.loadSpec(domain); ok && s.Enabled {
			out = append(out, s)
		}
	}
	return out
}

func (m *Manager) timingReport() TimingReport {
	r := TimingReport{Enabled: TimingEnabled(m.Env)}
	for _, s := range m.enabledSpecs() {
		r.Sites++
		l := m.layout(s)
		if cur, err := m.Env.Root.ReadFile(l.NginxFile); err == nil && strings.Contains(string(cur), TimingLog) {
			r.WithLog++
		}
	}
	return r
}

// setTiming switches the timing logs on or off: the format file, the rotation rule and every website's Nginx
// file Nginx wrote itself and nobody changed by hand, in one change set checked with nginx -t before the reload;
// a refusal or a failed reload puts every file back. Files changed by hand are left alone and listed.
func (m *Manager) setTiming(ctx context.Context, enable bool) (TimingReport, error) {
	defer m.Env.LockWebConfig()()
	e := m.Env
	old := TimingEnabled(e)
	if enable && !e.Root.Exists(filepath.Dir(TimingRotate)) {
		return TimingReport{}, actions.Failed("logrotate is not installed, and the timing logs need it to stay small. Install logrotate first; nothing was changed.", "")
	}
	cfg := e.Changes("response-times")
	var skipped []string
	for _, s := range m.enabledSpecs() {
		l := m.nginxLayout(ctx, s)
		cur, err := e.Root.ReadFile(l.NginxFile)
		if err != nil {
			skipped = append(skipped, s.Domain+" (no Nginx file)")
			continue
		}
		was, want := l, l
		was.Timing, want.Timing = old, enable
		switch string(cur) {
		case RenderNginx(s, want):
			continue
		case RenderNginx(s, was):
			cfg.Write(l.NginxFile, []byte(RenderNginx(s, want)), ConfigMode, agentfs.RootOwner)
		default:
			skipped = append(skipped, s.Domain+" (Nginx file was changed by hand)")
		}
	}
	if enable {
		cfg.Write(timingConfPath(e), []byte(RenderTimingConf()), ConfigMode, agentfs.RootOwner)
		cfg.Write(TimingRotate, []byte(RenderTimingRotate(e.Cfg.SitesRoot)), 0o644, agentfs.RootOwner)
	} else {
		cfg.Remove(timingConfPath(e))
		cfg.Remove(TimingRotate)
	}
	applied, err := cfg.Commit(func() error { return e.NginxTest(ctx) })
	if err != nil {
		return TimingReport{}, actions.Failed("Nginx did not accept the change; no website was changed.", errText(err))
	}
	if len(applied.Changed) > 0 {
		if err := e.ReloadNginx(ctx); err != nil {
			_ = applied.Rollback()
			_ = e.ReloadNginx(ctx)
			return TimingReport{}, actions.Failed("Nginx did not accept the new configuration; every file was put back.", errText(err))
		}
	}
	b, _ := json.Marshal(map[string]bool{"enabled": enable})
	if err := m.writeState(timingStateFile(e), json.RawMessage(b)); err != nil {
		_ = applied.Rollback()
		_ = e.ReloadNginx(ctx)
		return TimingReport{}, actions.Failed("The setting could not be saved; every file was put back.", err.Error())
	}
	e.Log.Info("response-time logs switched", "enabled", enable, "files", len(applied.Changed))
	r := m.timingReport()
	r.Skipped = skipped
	return r, nil
}

func (m *Manager) registerTiming(r *actions.Registry) {
	r.Register(actions.Action{Name: "sites.timing", Description: "Whether the response-time logs (a second, small access log per website with the request time, read by the resource monitor) are switched on, and for how many websites. Read-only.", Handler: func(ctx context.Context, p json.RawMessage) (any, error) {
		return m.timingReport(), nil
	}})
	r.Register(actions.Action{Name: "sites.timing_set", Mutating: true, Description: "Switch the response-time logs on or off: one log format file, one logrotate rule and one added access_log line per website's Nginx file. Checked with nginx -t before the reload; files changed by hand are left alone; everything is put back if a step fails. The access logs and their format are not changed.", Handler: func(ctx context.Context, p json.RawMessage) (any, error) {
		var in struct {
			Enabled bool `json:"enabled"`
		}
		if err := host.Decode(p, &in); err != nil {
			return nil, err
		}
		return m.setTiming(ctx, in.Enabled)
	}})
}
