package netmode

import (
	"context"
	"crypto/tls"
	"fmt"
	"net"
	"net/http"
	"regexp"
	"strconv"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/changeset"
	"github.com/NimVor/nimvor/agent/internal/fw"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/localca"
)

// Listener is a process listening on a TCP port.
type Listener struct {
	Address string `json:"address"`
	Port    int    `json:"port"`
	Process string `json:"process,omitempty"`
}

var ssProcRe = regexp.MustCompile(`\(\("([^"]+)"`)

// Listeners lists what listens on TCP ports (ss -ltnp).
func Listeners(ctx context.Context, env *host.Env) []Listener {
	out, err := env.Runner.Run(ctx, "ss", "-ltnpH")
	if err != nil {
		return nil
	}
	var ls []Listener
	for _, line := range strings.Split(string(out), "\n") {
		f := strings.Fields(line)
		if len(f) < 4 || f[0] != "LISTEN" {
			continue
		}
		i := strings.LastIndex(f[3], ":")
		if i < 0 {
			continue
		}
		port, err := strconv.Atoi(f[3][i+1:])
		if err != nil {
			continue
		}
		l := Listener{Address: strings.Trim(f[3][:i], "[]"), Port: port}
		if m := ssProcRe.FindStringSubmatch(line); m != nil {
			l.Process = m[1]
		}
		ls = append(ls, l)
	}
	return ls
}

// portConflict names the process that holds a port NimVor would need, or "". own is true when the panel's Nginx
// already serves this port (its own listeners are not a conflict).
func portConflict(ctx context.Context, env *host.Env, port int, own bool) string {
	for _, l := range Listeners(ctx, env) {
		if l.Port != port {
			continue
		}
		// The panel's own Nginx (an agent in a sandbox may not be shown the program's name at all).
		if (l.Process == "nginx" || l.Process == "") && own {
			continue
		}
		if l.Process == "" {
			return "another program"
		}
		return l.Process
	}
	return ""
}

// Check is one probe of the result.
type Check struct {
	Name   string `json:"name"`
	Expect string `json:"expect"` // "answers" or "refuses"
	Addr   string `json:"address"`
	OK     bool   `json:"ok"`
	Detail string `json:"detail,omitempty"`
}

// probes are replaceable in tests.
var (
	// fetch dials addr, completes a TLS handshake and requests "/": it returns the HTTP status and the server's leaf
	// certificate (DER). The certificate is not checked here (reachability and the guard are); it is compared with the
	// chosen one by the caller.
	fetch = func(ctx context.Context, addr string) (int, []byte, error) {
		var der []byte
		tr := &http.Transport{
			Proxy:             nil,
			DisableKeepAlives: true,
			DialContext:       (&net.Dialer{Timeout: 3 * time.Second}).DialContext,
			TLSClientConfig:   &tls.Config{InsecureSkipVerify: true, VerifyConnection: func(cs tls.ConnectionState) error { der = cs.PeerCertificates[0].Raw; return nil }},
		}
		cl := &http.Client{Transport: tr, Timeout: 5 * time.Second, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
		req, err := http.NewRequestWithContext(ctx, "GET", "https://"+addr+"/", nil)
		if err != nil {
			return 0, nil, err
		}
		resp, err := cl.Do(req)
		if err != nil {
			return 0, der, err
		}
		resp.Body.Close()
		return resp.StatusCode, der, nil
	}
	// reachable reports whether a TCP connection to addr is accepted.
	reachable = func(ctx context.Context, addr string) bool {
		c, err := (&net.Dialer{Timeout: 2 * time.Second}).DialContext(ctx, "tcp", addr)
		if err != nil {
			return false
		}
		c.Close()
		return true
	}
)

func hostPort(a string, port int) string { return net.JoinHostPort(a, strconv.Itoa(port)) }

// settle repeats a probe for a few seconds: after a reload the old worker processes close their sockets when their
// last connection ends, so the old binding can answer for a moment longer.
func settle(ctx context.Context, probe func() bool) bool {
	deadline := time.Now().Add(settleTime)
	for {
		if probe() {
			return true
		}
		if time.Now().After(deadline) || ctx.Err() != nil {
			return false
		}
		time.Sleep(settleStep)
	}
}

var (
	settleTime = 6 * time.Second
	settleStep = 200 * time.Millisecond
)

// verify checks, from this server, that the panel answers where it should and not where it should not.
func verify(ctx context.Context, env *host.Env, p *Plan, wantCert []byte) []Check {
	port := p.req.Port
	var cs []Check
	// answers: the panel itself (anything but the guard's 403) with the chosen certificate.
	answers := func(name, addr string) Check {
		c := Check{Name: name, Expect: "answers", Addr: hostPort(addr, port)}
		settle(ctx, func() bool {
			status, der, err := fetch(ctx, c.Addr)
			switch {
			case err != nil:
				c.Detail = err.Error()
			case status == 403 && p.Mode == LAN:
				c.Detail = "the guard refused this computer's own request"
			case wantCert != nil && string(der) != string(wantCert):
				c.Detail = "it answers with a different certificate than the one chosen"
			default:
				c.OK, c.Detail = true, ""
			}
			return c.OK
		})
		return c
	}
	cs = append(cs, answers("The panel answers on 127.0.0.1", "127.0.0.1"))
	if p.d.ipv6 && p.Mode == Localhost {
		cs = append(cs, answers("The panel answers on ::1", "::1"))
	}
	switch p.Mode {
	case Public:
		return append(cs, wildcardCheck(ctx, p)...)
	case LAN:
		if a := p.addressFor(); a != "" {
			cs = append(cs, answers("The panel answers on "+a+" (the chosen network)", a))
		}
	}
	// Everything else must refuse: no connection at all in localhost mode, "403 Forbidden" in LAN mode.
	seen := map[string]bool{}
	for _, addr := range p.d.allV4 {
		if seen[addr] || (p.Mode == LAN && addr == p.addressFor()) {
			continue
		}
		seen[addr] = true
		c := Check{Expect: "refuses", Addr: hostPort(addr, port)}
		if p.Mode == Localhost {
			c.Name = "The panel does not answer on " + addr
			c.OK = settle(ctx, func() bool { return !reachable(ctx, c.Addr) })
			if !c.OK {
				c.Detail = "it still accepts connections there"
			}
		} else {
			c.Name = "The panel refuses " + addr + " (not on the chosen network)"
			c.OK = settle(ctx, func() bool {
				status, _, err := fetch(ctx, c.Addr)
				return err != nil || status == 403
			})
			if !c.OK {
				c.Detail = "it serves the panel there"
			}
		}
		cs = append(cs, c)
	}
	return cs
}

func wildcardCheck(ctx context.Context, p *Plan) []Check {
	var cs []Check
	for _, addr := range p.d.allV4 {
		c := Check{Name: "The panel answers on " + addr, Expect: "answers", Addr: hostPort(addr, p.req.Port)}
		c.OK = settle(ctx, func() bool { return reachable(ctx, c.Addr) })
		if !c.OK {
			c.Detail = "no connection (a firewall may be in the way)"
		}
		return append(cs, c)
	}
	return cs
}

func (p *Plan) addressFor() string {
	if p.Mode != LAN {
		return ""
	}
	_, a, _ := pickAddress(p.d.ifaces, p.req.Interface, p.req.Address)
	return a.Address
}

func allOK(cs []Check) bool {
	for _, c := range cs {
		if !c.OK {
			return false
		}
	}
	return true
}

// Result is what Apply returns.
type Result struct {
	Mode       string   `json:"mode"`
	Changed    bool     `json:"changed"`
	Verified   bool     `json:"verified"`
	Checks     []Check  `json:"checks"`
	Notes      []string `json:"notes"`
	URLs       []string `json:"urls"`
	RolledBack bool     `json:"rolled_back"`
}

// Apply changes the panel's network mode: detect, back up, validate, apply, verify, and put everything back when
// verification fails.
func Apply(ctx context.Context, env *host.Env, req Request) (*Result, error) {
	defer env.LockWebConfig()()
	// 1. Detect.
	p, err := buildPlan(ctx, env, req)
	if err != nil {
		return nil, err
	}
	if len(p.Blockers) > 0 {
		return nil, actions.Conflict(strings.Join(p.Blockers, " "))
	}
	if p.NeedsAcknowledgement && !req.AcknowledgeExposure {
		return nil, actions.InvalidParams("acknowledge_exposure: confirm that other computers may reach the panel's sign-in page")
	}
	if err := env.PrecheckNginx(ctx); err != nil {
		return nil, err
	}
	res := &Result{Mode: p.Mode, URLs: p.URLs, Notes: []string{}}
	want := wantListens(p.Mode, p.req.Port, p.d.ipv6)
	nothing := sameListens(p.d.listens, want) && p.d.binding.Subnet == p.subnet && p.req.Certificate == "keep" && !firewallWork(p)
	if nothing && p.d.managed && p.d.state.Mode == p.Mode {
		res.Verified, res.Notes = true, []string{"Nothing to change: the panel is already served this way."}
		return res, nil
	}

	// Certificate: from the local CA when asked (this writes the CA's own files, never the panel's site).
	conf := p.d.conf
	certID := ""
	var leaf *localca.LeafFiles
	var wantCert []byte
	if p.req.Certificate == "local_ca" {
		leaf, err = localca.EnsureLeaf(env, "panel", p.names, p.req.CreateCA)
		if err != nil {
			return nil, err
		}
		certID = leaf.ID
		conf = certDirectiveRe.ReplaceAllString(conf, "    ssl_certificate     "+leaf.CertFile+";")
		conf = keyDirectiveRe.ReplaceAllString(conf, "    ssl_certificate_key "+leaf.KeyFile+";")
		if c := readCert(env, leaf.CertFile); c != nil {
			wantCert = c.Raw
		}
	}
	next, err := rewriteListens(conf, want)
	if err != nil {
		return nil, actions.Conflict(err.Error())
	}
	next = withLANGuard(next, p.subnet, p.d.indent)

	// 2. Back up (the change set keeps the old file) and 3. validate (nginx -t; the old file is restored when it fails).
	nginxUp := env.UnitActive(ctx, env.M.NginxUnit)
	var released *changeset.Applied
	if nginxUp && needsRelease(p.d.listens, want) {
		// Give the port up first: a reload that only narrows or widens the binding would keep the old one.
		rs := env.Changes("netmode-release")
		rs.Write(panelSitePath(env), []byte(releaseStub), 0o644, agentfs.Keep)
		released, err = rs.Commit(func() error { return env.NginxTest(ctx) })
		if err != nil {
			if leaf != nil && leaf.Issued {
				localca.DeleteLeaf(env, leaf.ID)
			}
			return nil, host.FailWithValidation("The network mode was not changed", err)
		}
		if err := env.ReloadNginx(ctx); err != nil {
			released.Rollback()
			env.ReloadNginx(ctx)
			if leaf != nil && leaf.Issued {
				localca.DeleteLeaf(env, leaf.ID)
			}
			return nil, host.FailWithValidation("Nginx did not reload; the panel's site was restored", err)
		}
		// The old worker processes close their sockets a moment after the reload; the port can only be bound again
		// when the last of them has.
		if !settle(ctx, func() bool { return !reachable(ctx, hostPort("127.0.0.1", p.req.Port)) }) {
			released.Rollback()
			env.ReloadNginx(ctx)
			if leaf != nil && leaf.Issued {
				localca.DeleteLeaf(env, leaf.ID)
			}
			return nil, actions.Failed("The panel's port was not released by Nginx in time, so nothing was changed.", "Port "+strconv.Itoa(p.req.Port)+" is still open after reloading Nginx without the panel's site.")
		}
		res.Notes = append(res.Notes, "The panel's port was released and bound again (Nginx cannot switch between all addresses and one address in a single reload); the panel was unreachable for a moment. The websites were not affected.")
	}
	set := env.Changes("netmode")
	set.Write(panelSitePath(env), []byte(next), 0o644, agentfs.Keep)
	applied, err := set.Commit(func() error { return env.NginxTest(ctx) })
	if err != nil {
		if released != nil {
			released.Rollback()
			env.ReloadNginx(ctx)
		}
		if leaf != nil && leaf.Issued {
			localca.DeleteLeaf(env, leaf.ID)
		}
		return nil, host.FailWithValidation("The network mode was not changed", err)
	}
	prevState, hadState := p.d.state, p.d.managed

	// 4. Apply: the firewall, the new state and the reload.
	var added []FirewallRule
	undo := func(why error) (*Result, error) {
		applied.Rollback()
		if released != nil {
			released.Rollback() // back to the site as it was before anything
		}
		env.ReloadNginx(ctx)
		for _, r := range added {
			closeRule(ctx, env, r)
		}
		if hadState {
			saveState(env, prevState)
		} else {
			env.Writer.Remove(statePath(env))
		}
		if leaf != nil && leaf.Issued {
			localca.DeleteLeaf(env, leaf.ID)
		}
		res.RolledBack = true
		return res, why
	}
	if p.req.ManageFirewall && p.Mode != Localhost {
		for _, r := range p.rules {
			note, ferr := openRule(ctx, env, r)
			if ferr != nil {
				res.Notes = append(res.Notes, "The firewall rule could not be added ("+ferr.Error()+"); the change was undone.")
				return undo(actions.Failed("The firewall rule for the panel could not be added. Nothing was changed.", ferr.Error()))
			}
			added = append(added, r)
			if note != "" {
				res.Notes = append(res.Notes, note)
			}
		}
	}
	// "keep" keeps whatever certificate the site has, which may be the local CA's certificate from an earlier change.
	if certID == "" && hadState && prevState.CertID != "" && strings.Contains(p.d.certFile, prevState.CertID) {
		certID = prevState.CertID
	}
	st := State{Mode: p.Mode, Interface: p.req.Interface, Address: p.addressFor(), Subnet: p.subnet, Port: p.req.Port, CertMode: p.req.Certificate,
		CertID: certID, ManageFirewall: p.req.ManageFirewall, CreateCA: p.req.CreateCA, Changed: env.Now().UTC(),
		Firewall: mergeRules(prevState.Firewall, added, p), Previous: &Previous{Mode: p.Current.Kind}}
	for _, l := range p.d.listens {
		st.Previous.Listens = append(st.Previous.Listens, l.String())
	}
	if err := saveState(env, st); err != nil {
		return undo(err)
	}
	if err := env.ReloadNginx(ctx); err != nil {
		res.Notes = append(res.Notes, "Nginx did not reload; the previous configuration was restored.")
		return undo(host.FailWithValidation("Nginx did not reload", err))
	}

	// 5. Verify.
	if !nginxUp {
		res.Notes = append(res.Notes, "Nginx is not running: the new configuration is saved and takes effect when it starts. It could not be checked.")
		res.Changed = true
		return res, nil
	}
	time.Sleep(200 * time.Millisecond)
	res.Checks = verify(ctx, env, p, wantCert)
	if !allOK(res.Checks) {
		res.Notes = append(res.Notes, "The result did not match what was asked, so the previous configuration was restored.")
		out, e := undo(actions.Failed("The new network mode did not work as expected, so the previous configuration was restored.", failedChecks(res.Checks)))
		return out, e
	}
	res.Verified, res.Changed = true, true

	// Earlier rules and certificates that are no longer used go only now that the new state works.
	for _, r := range prevState.Firewall {
		if !hasRule(st.Firewall, r) {
			closeRule(ctx, env, r)
		}
	}
	if leaf != nil {
		for _, id := range leaf.Superseded {
			localca.DeleteLeaf(env, id)
		}
	}
	if hadState && prevState.CertID != "" && prevState.CertID != certID && (leaf == nil || !contains(leaf.Superseded, prevState.CertID)) {
		localca.DeleteLeaf(env, prevState.CertID)
	}
	return res, nil
}

// conflicts reports whether two listen lines cannot be bound at the same time by one Nginx during a reload: the same
// port, one of them an address of a family and the other every address of that family.
func conflicts(a, b Listen) bool {
	if a.Port != b.Port || a == b || a.IPv6 != b.IPv6 {
		return false
	}
	return (a.Address == "") != (b.Address == "")
}

// needsRelease: Nginx opens the new listening sockets before it closes the old ones, so a reload that replaces "every
// address" with one address (or the reverse) on the same port fails to bind and Nginx silently keeps the old binding.
// The port must be given up first.
func needsRelease(old, want []Listen) bool {
	for _, o := range old {
		for _, n := range want {
			if conflicts(o, n) {
				return true
			}
		}
	}
	return false
}

const releaseStub = "# NimVor is changing the network mode of the panel: this file is rewritten in a moment.\n"

func failedChecks(cs []Check) string {
	var out []string
	for _, c := range cs {
		if !c.OK {
			out = append(out, c.Name+": "+c.Detail)
		}
	}
	return strings.Join(out, "; ")
}

func contains(l []string, s string) bool {
	for _, x := range l {
		if x == s {
			return true
		}
	}
	return false
}

func openRule(ctx context.Context, env *host.Env, r FirewallRule) (string, error) {
	if r.Kind == "from" {
		return fw.OpenFrom(ctx, env, "panel (LAN)", r.CIDR, r.Port)
	}
	return fw.Open(ctx, env, "panel", fw.Port(fmt.Sprintf("%d/tcp", r.Port))), nil
}

func closeRule(ctx context.Context, env *host.Env, r FirewallRule) {
	if r.Kind == "from" {
		fw.CloseFrom(ctx, env, r.CIDR, r.Port)
		return
	}
	fw.Close(ctx, env, fw.Port(fmt.Sprintf("%d/tcp", r.Port)))
}

func hasRule(l []FirewallRule, r FirewallRule) bool {
	for _, x := range l {
		if x == r {
			return true
		}
	}
	return false
}

// mergeRules keeps the rules NimVor recorded earlier only when they are still wanted, and adds the new ones.
func mergeRules(prev, added []FirewallRule, p *Plan) []FirewallRule {
	var out []FirewallRule
	for _, r := range added {
		out = append(out, r)
	}
	if !p.req.ManageFirewall {
		// The administrator turned NimVor's own rules off: they stay recorded so they can still be removed later.
		for _, r := range prev {
			if !hasRule(out, r) {
				out = append(out, r)
			}
		}
	}
	return out
}
