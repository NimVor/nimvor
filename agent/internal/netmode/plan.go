package netmode

import (
	"context"
	"crypto/x509"
	"fmt"
	"net"
	"path/filepath"
	"regexp"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/fw"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/localca"
	"github.com/NimVor/nimvor/agent/internal/netmgr"
)

// Request is a wish to change the panel's network mode.
type Request struct {
	Mode      string `json:"mode"`
	Interface string `json:"interface"` // LAN: the interface to serve
	Address   string `json:"address"`   // LAN: one of its private addresses (default: the first)
	Port      int    `json:"port"`      // default: the port in use
	// Certificate is "keep" (the one in the panel's site) or "local_ca" (a certificate from the local CA).
	Certificate string `json:"certificate"`
	CreateCA    bool   `json:"create_ca"`
	// ManageFirewall lets NimVor add its own rule for the port (from the LAN only, or from anywhere in public mode).
	ManageFirewall bool `json:"manage_firewall"`
	// AcknowledgeExposure is the administrator's explicit "yes, other computers may reach the panel's login".
	AcknowledgeExposure bool `json:"acknowledge_exposure"`
}

// Plan is what a change would do, worked out without changing anything.
type Plan struct {
	Mode     string   `json:"mode"`
	Current  Binding  `json:"current"`
	Target   Binding  `json:"target"`
	Listen   []string `json:"listen"`
	Changes  []string `json:"changes"`
	Warnings []string `json:"warnings"`
	// Blockers make the change impossible as asked.
	Blockers []string `json:"blockers"`
	URLs     []string `json:"urls"`
	// NeedsAcknowledgement: the change makes the panel reachable from other computers.
	NeedsAcknowledgement bool `json:"needs_acknowledgement"`

	req   Request
	d     *detected
	names []string // names the local CA certificate must cover
	rules []FirewallRule
	// subnet is the network LAN mode accepts connections from.
	subnet string
}

// detected is what was found on this server.
type detected struct {
	conf     string
	listens  []Listen
	indent   string
	binding  Binding
	port     int
	ifaces   []Iface
	allV4    []string // every non-loopback IPv4 address, virtual interfaces included
	ipv6     bool
	hostname string
	mdns     MDNS
	state    State
	managed  bool
	certFile string
	keyFile  string
}

// MDNS is what is known about local name discovery (Avahi).
type MDNS struct {
	Installed bool   `json:"installed"`
	Active    bool   `json:"active"`
	Name      string `json:"name,omitempty"` // "<host>.local" when active
}

var (
	certDirectiveRe = regexp.MustCompile(`(?m)^[ \t]*ssl_certificate[ \t]+([^;\n]+);`)
	keyDirectiveRe  = regexp.MustCompile(`(?m)^[ \t]*ssl_certificate_key[ \t]+([^;\n]+);`)
	labelOnly       = regexp.MustCompile(`^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$`)
)

func detect(ctx context.Context, env *host.Env) (*detected, error) {
	if env.Web != nil && env.Web.ID() != "nginx" {
		return nil, actions.Conflict("The panel is served by " + env.Web.ID() + " on this server. Network modes support the Nginx web server for now.")
	}
	b, err := env.Root.ReadFile(panelSitePath(env))
	if err != nil {
		return nil, actions.Conflict("The panel is not served over HTTPS by Nginx on this server (it was installed without --public-https), so there is no address to change. Run the installer with --public-https first.")
	}
	d := &detected{conf: string(b)}
	d.listens, d.indent, err = parseListens(d.conf)
	if err != nil {
		return nil, actions.Conflict("The panel's Nginx site was not understood: " + err.Error() + ". NimVor changed nothing.")
	}
	d.binding = classifyConf(d.conf, d.listens)
	d.port = d.binding.Port
	if m := certDirectiveRe.FindStringSubmatch(d.conf); m != nil {
		d.certFile = strings.TrimSpace(m[1])
	}
	if m := keyDirectiveRe.FindStringSubmatch(d.conf); m != nil {
		d.keyFile = strings.TrimSpace(m[1])
	}
	d.ifaces, _ = Interfaces(ctx, env)
	d.allV4 = allIPv4(ctx, env)
	d.ipv6 = env.Root.Exists(filepath.Join(env.Cfg.ProcDir, "net/if_inet6"))
	if hb, err := env.Root.ReadFile(filepath.Join(env.Cfg.ProcDir, "sys/kernel/hostname")); err == nil {
		d.hostname = strings.ToLower(strings.TrimSpace(string(hb)))
	}
	d.mdns = mdnsStatus(ctx, env, d.hostname)
	d.state, d.managed = loadState(env)
	return d, nil
}

func mdnsStatus(ctx context.Context, env *host.Env, hostname string) MDNS {
	m := MDNS{}
	for _, f := range []string{"/usr/sbin/avahi-daemon", "/usr/bin/avahi-daemon", "/usr/lib/systemd/system/avahi-daemon.service", "/lib/systemd/system/avahi-daemon.service"} {
		if env.Root.Exists(f) {
			m.Installed = true
			break
		}
	}
	if m.Installed && env.UnitActive(ctx, "avahi-daemon.service") {
		m.Active = true
		short, _, _ := strings.Cut(hostname, ".")
		if labelOnly.MatchString(short) {
			m.Name = short + ".local"
		}
	}
	return m
}

// Plan works out what changing to the requested mode would do.
func buildPlan(ctx context.Context, env *host.Env, req Request) (*Plan, error) {
	d, err := detect(ctx, env)
	if err != nil {
		return nil, err
	}
	p := &Plan{Mode: req.Mode, Current: d.binding, req: req, d: d, Changes: []string{}, Warnings: []string{}, Blockers: []string{}, URLs: []string{}}
	block := func(f string, a ...any) { p.Blockers = append(p.Blockers, fmt.Sprintf(f, a...)) }
	warn := func(f string, a ...any) { p.Warnings = append(p.Warnings, fmt.Sprintf(f, a...)) }

	switch req.Mode {
	case Localhost, LAN, Public:
	default:
		return nil, actions.InvalidParams("mode: localhost, lan or public")
	}
	port := d.port
	if req.Port != 0 {
		port = req.Port
	}
	if port < 1024 || port > 65535 {
		return nil, actions.InvalidParams("port: 1024 to 65535")
	}
	if req.Certificate == "" {
		req.Certificate = "keep"
	}
	if req.Certificate != "keep" && req.Certificate != "local_ca" {
		return nil, actions.InvalidParams("certificate: keep or local_ca")
	}
	p.req = req

	// The address LAN mode serves.
	address := ""
	if req.Mode == LAN {
		if req.Interface == "" {
			block("Choose the network interface to serve.")
		} else if _, a, ok := pickAddress(d.ifaces, req.Interface, req.Address); !ok {
			block("The interface %s has no private (LAN) IPv4 address%s.", req.Interface, ifThen(req.Address != "", " "+req.Address, ""))
		} else {
			address = a.Address
			p.subnet = a.Subnet
			p.rules = append(p.rules, FirewallRule{Kind: "from", CIDR: a.Subnet, Port: port})
		}
	}
	if req.Mode == Public {
		p.rules = append(p.rules, FirewallRule{Kind: "any", Port: port})
	}
	p.Listen = []string{}
	for _, l := range wantListens(req.Mode, port, d.ipv6) {
		p.Listen = append(p.Listen, l.String())
	}
	p.Target = classify(wantListens(req.Mode, port, d.ipv6))
	if req.Mode == LAN {
		p.Target.Kind, p.Target.Subnet = "lan", p.subnet
	}

	// Ports in use by something else.
	if c := portConflict(ctx, env, port, d.binding.Port == port); c != "" {
		block("Port %d is in use by %s.", port, c)
	}
	if port == 80 || port == 443 {
		block("Port %d belongs to the websites.", port)
	}

	// Exposure.
	if req.Mode != Localhost {
		p.NeedsAcknowledgement = true
		if !req.AcknowledgeExposure {
			warn("Other computers will be able to reach the panel's sign-in page. Confirm that you want this.")
		}
	}

	// Firewall.
	allow := fw.PortAllowance(ctx, env, port)
	switch {
	case req.Mode == Localhost:
		if allow.Anywhere || len(allow.From) > 0 {
			warn("The firewall still allows %d/tcp (a rule added earlier). Nothing listens on it from outside any more; you can remove the rule on the Firewall page.", port)
		}
	case allow.Backend == "":
		warn("No firewall is active on this server: nothing but the binding limits who can reach port %d.", port)
	case req.ManageFirewall:
		for _, r := range p.rules {
			if r.Kind == "from" {
				p.Changes = append(p.Changes, fmt.Sprintf("Firewall (%s): allow %d/tcp from %s only.", allow.Backend, port, r.CIDR))
			} else {
				p.Changes = append(p.Changes, fmt.Sprintf("Firewall (%s): allow %d/tcp from anywhere.", allow.Backend, port))
			}
		}
	default:
		if !allow.Anywhere && len(allow.From) == 0 {
			warn("The firewall (%s) does not allow %d/tcp: other computers cannot connect until you allow it, or let NimVor add its own rule.", allow.Backend, port)
		}
	}
	if req.Mode == LAN && allow.Anywhere {
		warn("The firewall allows %d/tcp from anywhere, not only from the LAN. Remove that rule to keep the panel on the LAN.", port)
	}

	// Certificate.
	p.names = certNames(req.Mode, address, d)
	switch req.Certificate {
	case "local_ca":
		if req.Mode == Public {
			block("The local CA signs only local names. Use a public certificate (Let's Encrypt) in public mode: SSL/TLS → Services.")
		}
		ci := localca.Status(env)
		switch {
		case !ci.Exists && !req.CreateCA:
			block("There is no local CA yet. Create it first (SSL/TLS → Local CA), or let this change create it.")
		case !ci.Exists:
			p.Changes = append(p.Changes, "Create the local CA.")
			warn("The new CA is not trusted yet: browsers warn about the panel's certificate until you trust it (SSL/TLS → Local CA).")
		case !ci.Trusted:
			warn("The local CA is not trusted by this computer's system store yet, and browsers keep their own lists: the panel's certificate shows a warning until the CA is trusted (SSL/TLS → Local CA).")
		}
		p.Changes = append(p.Changes, "Use a certificate from the local CA for "+strings.Join(p.names, ", ")+".")
	default:
		for _, miss := range missingNames(env, d.certFile, p.names) {
			warn("The panel's current certificate does not cover %s: browsers will warn when you use that address.", miss)
		}
	}
	if req.Mode == Public && req.Certificate == "keep" && selfSigned(env, d.certFile) {
		warn("The panel uses a self-signed certificate. For a public server use a Let's Encrypt certificate (SSL/TLS → Services).")
	}

	// LAN conveniences.
	if req.Mode == LAN && !d.mdns.Active {
		if d.mdns.Installed {
			warn("Avahi is installed but not running: this computer's .local name will not resolve on the network. Use the IP address, or start Avahi.")
		} else {
			warn("Avahi (mDNS) is not installed: other computers must use the IP address. NimVor does not install it for you.")
		}
	}
	if req.Mode == LAN {
		warn("Only this computer and the network %s may reach the panel. If the router gives this computer an address in another network, the panel follows it once you run the change again (or when NimVor checks the address); until then other computers get \"403 Forbidden\".", p.subnet)
	}

	if req.Mode == LAN {
		p.Changes = append([]string{fmt.Sprintf("Nginx refuses every client that is not this computer or on %s.", p.subnet)}, p.Changes...)
	}
	p.Changes = append([]string{fmt.Sprintf("Nginx listens for the panel on: %s (it did on: %s).", strings.Join(p.Listen, ", "), joinListens(d.listens))}, p.Changes...)
	if sameListens(d.listens, wantListens(req.Mode, port, d.ipv6)) && d.binding.Subnet == p.subnet && req.Certificate == "keep" && !firewallWork(p) {
		p.Changes = []string{"Nothing to change: the panel is already served this way."}
	}
	p.URLs = accessURLs(req.Mode, address, port, d, p.names)
	p.d, p.req = d, req
	p.req.Port = port
	return p, nil
}

func ifThen(c bool, a, b string) string {
	if c {
		return a
	}
	return b
}

func firewallWork(p *Plan) bool { return p.req.ManageFirewall && len(p.rules) > 0 }

func joinListens(ls []Listen) string {
	s := make([]string, len(ls))
	for i, l := range ls {
		s[i] = l.String()
	}
	return strings.Join(s, ", ")
}

func sameListens(a, b []Listen) bool {
	if len(a) != len(b) {
		return false
	}
	set := map[string]bool{}
	for _, l := range a {
		set[l.String()] = true
	}
	for _, l := range b {
		if !set[l.String()] {
			return false
		}
	}
	return true
}

// certNames are the names the panel's certificate should cover in a mode (what the local CA may sign).
func certNames(mode, address string, d *detected) []string {
	names := []string{"localhost", "127.0.0.1"}
	if d.ipv6 {
		names = append(names, "::1")
	}
	if mode == LAN {
		names = append(names, address)
		short, _, _ := strings.Cut(d.hostname, ".")
		if labelOnly.MatchString(short) {
			names = append(names, short+".local")
		}
	}
	return names
}

func accessURLs(mode, address string, port int, d *detected, names []string) []string {
	u := func(h string) string {
		if strings.Contains(h, ":") {
			h = "[" + h + "]"
		}
		return fmt.Sprintf("https://%s:%d", h, port)
	}
	switch mode {
	case Localhost:
		return []string{u("localhost"), u("127.0.0.1")}
	case LAN:
		out := []string{u(address)}
		short, _, _ := strings.Cut(d.hostname, ".")
		if d.mdns.Active && labelOnly.MatchString(short) {
			out = append(out, u(short+".local"))
		}
		return append(out, u("localhost"))
	}
	var out []string
	if d.hostname != "" && strings.Contains(d.hostname, ".") {
		out = append(out, u(d.hostname))
	}
	for _, i := range d.ifaces {
		for _, a := range i.Addresses {
			out = append(out, u(a.Address))
		}
	}
	return append(out, u("localhost"))
}

// missingNames lists the names a certificate file does not cover.
func missingNames(env *host.Env, certFile string, names []string) []string {
	c := readCert(env, certFile)
	if c == nil {
		return nil
	}
	var miss []string
	for _, n := range names {
		if ip := net.ParseIP(n); ip != nil {
			if err := c.VerifyHostname(n); err != nil {
				miss = append(miss, n)
			}
			continue
		}
		if err := c.VerifyHostname(n); err != nil {
			miss = append(miss, n)
		}
	}
	return miss
}

func readCert(env *host.Env, file string) *x509.Certificate {
	if file == "" {
		return nil
	}
	b, err := env.Root.ReadFile(file)
	if err != nil {
		return nil
	}
	c, err := localca.ParseCertPEM(b)
	if err != nil {
		return nil
	}
	return c
}

func selfSigned(env *host.Env, file string) bool {
	c := readCert(env, file)
	return c != nil && c.CheckSignatureFrom(c) == nil && c.Subject.String() == c.Issuer.String()
}

// allIPv4 lists every non-loopback IPv4 address of the server (the interfaces a person would not choose included):
// the panel must refuse on all of them in localhost mode.
func allIPv4(ctx context.Context, env *host.Env) []string {
	addrs, err := netmgr.Addresses(ctx, env)
	if err != nil {
		return nil
	}
	var out []string
	for _, a := range addrs {
		if a.Family == 4 && !isLoopback(a.Address) {
			out = append(out, a.Address)
		}
	}
	return out
}
