package sites

import (
	"context"
	"errors"
	"fmt"
	"io"
	"sort"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/pkgs"
	"github.com/NimVor/nimvor/agent/internal/selinux"
	"github.com/NimVor/nimvor/agent/internal/webserver"
)

// The switch is one job that goes through its steps in order, says which step it is on, and stops at the first one that fails.
// Nothing before the step that stops Nginx changes the web server, so a failure up to there leaves Nginx serving as it was.

// stepLog numbers the steps of one switch in the job log.
type stepLog struct {
	log   io.Writer
	n     int
	total int
}

func (s *stepLog) begin(title string) {
	s.n++
	fmt.Fprintf(s.log, "\nStep %d of %d: %s\n", s.n, s.total, title)
}

func (s *stepLog) ok(format string, a ...any) { fmt.Fprintf(s.log, "  ✓ "+format+"\n", a...) }

func (s *stepLog) skip(format string, a ...any) { fmt.Fprintf(s.log, "  – "+format+"\n", a...) }

// step starts the next numbered step when a numbered switch is running, and just prints the title otherwise (tests call the parts alone).
func (m *Manager) step(log io.Writer, title string) {
	if m.sw != nil {
		m.sw.begin(title)
		return
	}
	fmt.Fprintln(log, title)
}

const apacheSteps = 10 // prepare (1–5), conditions, live configuration, archive, cut-over, verification
const nginxSteps = 4

// cutoverGrace is how long the switch waits before it stops the web server that serves the panel: the browser that pressed the button is
// still loading the page with the progress window, and on a server with few websites the whole switch takes about a second (a request cut
// by the cut-over showed "The panel could not be reached"). Tests set it to nothing.
var cutoverGrace = 5 * time.Second

// pauseBeforeCutover gives the panel's page time to arrive before the web server that serves it is stopped.
func (m *Manager) pauseBeforeCutover(ctx context.Context, log io.Writer) {
	if cutoverGrace <= 0 {
		return
	}
	fmt.Fprintf(log, "  Giving the panel a few seconds to finish loading this page before the web server is switched…\n")
	select {
	case <-ctx.Done():
	case <-time.After(cutoverGrace):
	}
}

// stageSettle is how long a freshly started staging Apache is given before it is judged to keep running; tests shorten it.
var stageSettle = 1500 * time.Millisecond

// installApache installs Apache's program and modules (no service is started or enabled) and keeps the distribution's own service off.
func (m *Manager) installApache(ctx context.Context, log io.Writer) (any, error) {
	e := m.Env
	if err := pkgs.InstallNative(ctx, e, log, apachePackages(e)); err != nil {
		return nil, err
	}
	// A distribution's own Apache service must stay off: only one web server may own ports 80 and 443.
	for _, u := range []string{"apache2.service", "httpd.service"} {
		if e.UnitActive(ctx, u) {
			_ = e.Systemctl(ctx, "stop", u)
		}
		_ = e.Systemctl(ctx, "disable", u)
	}
	return map[string]any{"installed": apacheBinary(e) != ""}, nil
}

// apachePorts are the ports Apache listens on besides 80 and 443: the staging copy's, and the ones the websites and the panel use.
func (m *Manager) apachePorts(_ []Spec) []int {
	set := map[int]bool{}
	// Every port the private Apache listens on: a missing one is refused by SELinux and the service exits at once.
	for _, p := range []string{StageHTTP, StageHTTPS, StagePanel} {
		var n int
		fmt.Sscan(p, &n)
		set[n] = true
	}
	if conf, err := m.Env.Root.ReadFile(panelSitePath(m.Env)); err == nil {
		if ps, perr := webserver.ParsePanelSite(string(conf)); perr == nil {
			for _, p := range ps.Ports {
				set[p] = true
			}
		}
	}
	var out []int
	for p := range set {
		if p > 0 && p != 80 && p != 443 {
			out = append(out, p)
		}
	}
	sort.Ints(out)
	return out
}

// prepareSELinux lets Apache (httpd_t, the type Nginx runs as too) listen on the ports it uses and reach the panel and applications
// it proxies to. On a system without SELinux enforcing there is nothing to do.
func (m *Manager) prepareSELinux(ctx context.Context, st *stepLog, specs []Spec) error {
	e := m.Env
	if !selinux.Enabled(ctx, e) {
		st.skip("SELinux is not enforcing here; nothing to prepare.")
		return nil
	}
	for _, p := range m.apachePorts(specs) {
		if err := selinux.Port(ctx, e, "http_port_t", p); err != nil {
			return fmt.Errorf("SELinux does not let Apache use port %d and it could not be allowed: %w", p, err)
		}
		st.ok("SELinux: port %d allowed for web servers", p)
	}
	if err := selinux.Boolean(ctx, e, "httpd_can_network_connect"); err != nil {
		return fmt.Errorf("SELinux does not let Apache connect to the panel and applications and it could not be allowed: %w", err)
	}
	st.ok("SELinux: web servers may connect to the panel and applications")
	return nil
}

// confirmStageRunning waits a moment after a start and reports the service's log when it did not stay up: systemctl start returns as
// soon as the process is launched, so a server that exits at once (a refused port, a bad module) would otherwise look started.
func (m *Manager) confirmStageRunning(ctx context.Context) error {
	e := m.Env
	select {
	case <-ctx.Done():
		return ctx.Err()
	case <-time.After(stageSettle):
	}
	if e.UnitActive(ctx, StageUnit) {
		return nil
	}
	detail := ""
	if e.Runner.Available("journalctl") {
		out, _ := e.Runner.Run(ctx, "journalctl", "-u", StageUnit, "--since", "-1min", "-n", "8", "--no-pager", "-o", "cat")
		detail = strings.TrimSpace(string(out))
	}
	if detail == "" {
		detail = "the service's log is empty"
	}
	return actions.Failed("The private Apache stopped right after it was started.", detail)
}

// prepareApache does everything before the cut-over, in order, and stops at the first step that fails: Apache is installed, SELinux is
// prepared, every website and the panel are written for a private Apache on the loopback address, that Apache is started and must
// stay up, and it and Nginx are asked the same questions. Nginx keeps serving throughout.
func (m *Manager) prepareApache(ctx context.Context, st *stepLog, specs []Spec) (err error) {
	e := m.Env
	var domains []string
	for _, s := range specs {
		if s.Enabled {
			domains = append(domains, s.Domain)
		}
	}
	sort.Strings(domains)
	defer func() {
		// The private copy is only for checking: it does not stay running.
		if e.UnitActive(context.Background(), StageUnit) {
			_ = e.Systemctl(context.Background(), "stop", StageUnit)
		}
		if err != nil {
			err = fmt.Errorf("%s\nNothing was changed: Nginx keeps serving", explain(err))
		}
	}()

	st.begin("Install Apache (the program and its modules; no Apache service takes port 80 or 443)")
	if apacheBinary(e) != "" {
		st.ok("Apache is already installed")
	} else {
		if !pkgs.Available(e) {
			return fmt.Errorf("the package manager is not available on this system")
		}
		if _, ierr := m.installApache(ctx, st.log); ierr != nil {
			return fmt.Errorf("Apache could not be installed: %w", ierr)
		}
		if apacheBinary(e) == "" {
			return fmt.Errorf("Apache was installed but its program was not found")
		}
		st.ok("Apache is installed")
	}

	st.begin("Prepare the system for Apache (SELinux)")
	if err = m.prepareSELinux(ctx, st, specs); err != nil {
		return err
	}

	st.begin("Write every website and the panel for Apache and test the result (a private copy on 127.0.0.1)")
	res, aerr := m.stageApply(ctx, specs)
	if aerr != nil {
		return fmt.Errorf("Apache's configuration was refused: %w", aerr)
	}
	if mp, ok := res.(map[string]any); ok {
		st.ok("%v website(s) written; the panel's own site: %v", mp["staged"], mp["panel_staged"])
	}

	st.begin("Start the private Apache and check that it keeps running")
	if e.UnitActive(ctx, StageUnit) {
		_ = e.Systemctl(ctx, "stop", StageUnit)
	}
	// A service that failed before is held back by systemd ("start request repeated too quickly") until the failure is cleared.
	_, _ = e.Runner.Run(ctx, "systemctl", "reset-failed", "--", StageUnit)
	if busy := m.busyStagePorts(ctx); len(busy) > 0 {
		return fmt.Errorf("the private Apache needs a port that something else already uses: %s", strings.Join(busy, "; "))
	}
	if _, cerr := m.stageControl(ctx, "restart"); cerr != nil {
		return cerr
	}
	if cerr := m.confirmStageRunning(ctx); cerr != nil {
		return cerr
	}
	st.ok("The private Apache is running")

	st.begin("Ask Apache and Nginx the same questions and compare the answers")
	panelStaged := false
	if sm, ok := m.stageStatus(ctx)["panel_staged"].(bool); ok {
		panelStaged = sm
	}
	if len(domains) == 0 && !panelStaged {
		st.skip("There is nothing to compare yet (no website and no HTTPS panel site).")
		webserver.UpdateEvidence(e, func(ev *webserver.Evidence) { ev.ProbedAt, ev.ProbeSites, ev.ProbeSame = webserver.Stamp(e), 0, 0 })
		return nil
	}
	pr, perr := m.stageProbe(ctx, domains, panelStaged)
	if perr != nil {
		return fmt.Errorf("the comparison could not be made: %w", perr)
	}
	var differ []string
	if pm, ok := pr.(map[string]any); ok {
		if rows, ok := pm["results"].([]map[string]any); ok {
			for _, row := range rows {
				ap, _ := row["apache"].(ProbeResult)
				ng, _ := row["nginx"].(ProbeResult)
				if row["same"] == true {
					st.ok("%v: both answer %d", row["domain"], ng.Status)
					continue
				}
				differ = append(differ, fmt.Sprintf("%v (Nginx %s, Apache %s)", row["domain"], describeProbe(ng), describeProbe(ap)))
			}
		}
		if panel, ok := pm["panel"].(map[string]any); ok {
			ap, _ := panel["apache"].(ProbeResult)
			ng, _ := panel["nginx"].(ProbeResult)
			if panel["same"] == true {
				st.ok("the panel: both answer %d", ng.Status)
			} else {
				differ = append(differ, fmt.Sprintf("the panel (Nginx %s, Apache %s)", describeProbe(ng), describeProbe(ap)))
			}
		}
	}
	if len(differ) > 0 {
		return fmt.Errorf("Apache answers differently from Nginx for: %s", strings.Join(differ, "; "))
	}
	return nil
}

// preflight refuses a switch that cannot start before any step runs.
func (m *Manager) preflight(ctx context.Context, _ io.Writer) error {
	e := m.Env
	if webserver.Active(e).ID() != "nginx" {
		return actions.Conflict("Apache is already the web server.")
	}
	if mk, ok := m.readMarker(); ok {
		return actions.Conflict("A switch started at " + mk.Started + " did not finish; it is being undone.")
	}
	if !e.UnitActive(ctx, e.M.NginxUnit) {
		return actions.Conflict("Nginx is not running, so there is nothing to compare Apache with. Start Nginx first.")
	}
	return nil
}

// busyStagePorts names what already listens on the ports the private Apache needs, so the reason is clear before it fails to bind.
func (m *Manager) busyStagePorts(ctx context.Context) []string {
	var ports []int
	for _, p := range []string{StageHTTP, StageHTTPS, StagePanel} {
		var n int
		fmt.Sscan(p, &n)
		ports = append(ports, n)
	}
	ls, err := webserver.ListenersRaw(ctx, m.Env, ports)
	if err != nil {
		return nil // the sockets cannot be read: the start itself will say
	}
	var out []string
	for _, l := range ls {
		who := l.Process
		if who == "" {
			who = "another program"
		}
		out = append(out, fmt.Sprintf("port %d (%s) is used by %s", l.Port, l.Address, who))
	}
	return out
}

// explain turns an error into the text a job log needs: the message and, when the agent kept it, the technical output (a service's log,
// the configuration test's complaint), which says why far better than "failed".
func explain(err error) string {
	var ae *actions.Error
	if errors.As(err, &ae) {
		if ae.Details != "" {
			return ae.Message + "\n" + ae.Details
		}
		return ae.Message
	}
	return err.Error()
}
