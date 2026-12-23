package netmode

import (
	"context"
	"encoding/json"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/fw"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/localca"
)

// CertInfo describes the certificate in the panel's site.
type CertInfo struct {
	File       string   `json:"file"`
	Names      []string `json:"names"`
	NotAfter   string   `json:"not_after,omitempty"`
	DaysLeft   int      `json:"days_left"`
	SelfSigned bool     `json:"self_signed"`
	LocalCA    bool     `json:"local_ca"`
}

func certInfo(env *host.Env, file string) CertInfo {
	ci := CertInfo{File: file, Names: []string{}}
	c := readCert(env, file)
	if c == nil {
		return ci
	}
	ci.Names = localca.SANs(c)
	ci.NotAfter = c.NotAfter.UTC().Format(time.RFC3339)
	ci.DaysLeft = int(c.NotAfter.Sub(env.Now()).Hours() / 24)
	ci.SelfSigned = c.CheckSignatureFrom(c) == nil && c.Subject.String() == c.Issuer.String()
	ci.LocalCA = strings.HasPrefix(c.Issuer.CommonName, "NimVor Local CA")
	return ci
}

// installProfile reads what the installer recorded (/etc/nimvor/install-profile): which installation profile was chosen.
func installProfile(env *host.Env) map[string]string {
	b, err := env.Root.ReadFile("/etc/nimvor/install-profile")
	if err != nil {
		return nil
	}
	out := map[string]string{}
	for _, line := range strings.Split(string(b), "\n") {
		if k, v, ok := strings.Cut(line, "="); ok && len(v) < 100 {
			switch k {
			case "profile", "bind", "subnet", "installed":
				out[k] = v
			}
		}
	}
	if out["profile"] == "" {
		return nil
	}
	return out
}

// Status is what the administrator sees: how the panel is reached now and how this computer is connected.
func Status(ctx context.Context, env *host.Env) (map[string]any, error) {
	out := map[string]any{"supported": true, "install_profile": installProfile(env)}
	d, err := detect(ctx, env)
	if err != nil {
		out["supported"] = false
		out["reason"] = err.Error()
		out["interfaces"] = []Iface{}
		ifs, _ := Interfaces(ctx, env)
		if ifs != nil {
			out["interfaces"] = ifs
		}
		return out, nil
	}
	out["detected"] = d.binding
	out["listens"] = func() []string {
		s := []string{}
		for _, l := range d.listens {
			s = append(s, l.String())
		}
		return s
	}()
	out["port"] = d.port
	out["interfaces"] = nonNil(d.ifaces)
	out["hostname"] = d.hostname
	out["mdns"] = d.mdns
	out["ipv6"] = d.ipv6
	out["certificate"] = certInfo(env, d.certFile)
	out["local_ca"] = localca.Status(env)
	out["firewall"] = fw.PortAllowance(ctx, env, d.port)
	out["listeners"] = panelPortUsers(ctx, env, d.port)
	if d.managed {
		out["configured"] = d.state
		if d.state.Mode != d.binding.Kind && !(d.state.Mode == Public && d.binding.Kind == "all") {
			out["drift"] = "The panel's Nginx site no longer matches the mode NimVor applied (" + d.state.Mode + "): it was changed by hand or by another tool."
		}
	} else {
		out["configured"] = nil
		out["note"] = "No mode has been chosen: this server keeps the way the panel was installed and NimVor changes nothing until you choose one."
	}
	mode := d.binding.Kind
	if d.managed {
		mode = d.state.Mode
	}
	addr := ""
	if d.managed {
		addr = d.state.Address
	}
	out["urls"] = accessURLs(strings.Replace(mode, "all", Public, 1), addr, d.port, d, nil)
	return out, nil
}

func nonNil(i []Iface) []Iface {
	if i == nil {
		return []Iface{}
	}
	return i
}

func panelPortUsers(ctx context.Context, env *host.Env, port int) []Listener {
	var out []Listener
	for _, l := range Listeners(ctx, env) {
		if l.Port == port {
			out = append(out, l)
		}
	}
	if out == nil {
		out = []Listener{}
	}
	return out
}

// Reconcile follows a LAN address that changed (DHCP): the panel stays bound to the interface's current private
// address. Other modes are left alone.
func Reconcile(ctx context.Context, env *host.Env) (map[string]any, error) {
	st, ok := loadState(env)
	if !ok || st.Mode != LAN {
		return map[string]any{"changed": false, "reason": "The panel is not in LAN mode."}, nil
	}
	ifs, err := Interfaces(ctx, env)
	if err != nil {
		return nil, actions.Failed("The network interfaces could not be read.", err.Error())
	}
	var iface *Iface
	for i := range ifs {
		if ifs[i].Name == st.Interface {
			iface = &ifs[i]
		}
	}
	if iface == nil {
		return map[string]any{"changed": false, "waiting": true, "reason": "The interface " + st.Interface + " is not up; the panel stays as it is."}, nil
	}
	// The panel follows the address that replaced the old one: the same network first, else the only private
	// address. An interface with several private addresses and none in the chosen network is ambiguous: moving the
	// panel to an arbitrary one could expose it on a network nobody chose, so it stays as it is.
	var private, sameNet []string
	for _, a := range iface.Addresses {
		if a.Class != "private" {
			continue
		}
		if a.Address == st.Address {
			return map[string]any{"changed": false, "reason": "The address is unchanged (" + st.Address + ")."}, nil
		}
		private = append(private, a.Address)
		if st.Subnet != "" && a.Subnet == st.Subnet {
			sameNet = append(sameNet, a.Address)
		}
	}
	cur := ""
	switch {
	case len(private) == 0:
		return map[string]any{"changed": false, "waiting": true, "reason": "The interface " + st.Interface + " has no private address now; the panel stays as it is."}, nil
	case len(sameNet) > 0:
		cur = sameNet[0]
	case len(private) == 1:
		cur = private[0]
	default:
		return map[string]any{"changed": false, "waiting": true, "reason": "The interface " + st.Interface + " has several private addresses and none in the chosen network (" + st.Subnet + "); the panel stays as it is. Choose the address in the network settings."}, nil
	}
	res, err := Apply(ctx, env, Request{Mode: LAN, Interface: st.Interface, Address: cur, Port: st.Port, Certificate: st.CertMode,
		CreateCA: st.CreateCA, ManageFirewall: st.ManageFirewall, AcknowledgeExposure: true})
	if err != nil {
		return nil, err
	}
	return map[string]any{"changed": res.Changed, "from": st.Address, "to": cur, "result": res}, nil
}

// Register adds the network mode actions.
func Register(r *actions.Registry, env *host.Env) {
	r.Register(actions.Action{Name: "netmode.status", Description: "How the panel is reached: the mode in force and what Nginx really listens on, the network interfaces and their private addresses, mDNS (Avahi) availability, the certificate's names, the firewall's rule for the panel's port, anything else using that port, the local CA's state and the addresses to open the panel at. Changes nothing.", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		return Status(ctx, env)
	}})

	r.Register(actions.Action{Name: "netmode.plan", Description: "What switching the panel to localhost, LAN or public mode would do, worked out without changing anything: the Nginx listen lines, firewall rule, certificate, the addresses to use afterwards, warnings and anything that blocks the change.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in Request
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		p, err := buildPlan(ctx, env, in)
		if err != nil {
			return nil, err
		}
		return map[string]any{"mode": p.Mode, "current": p.Current, "target": p.Target, "listen": p.Listen, "changes": p.Changes,
			"warnings": p.Warnings, "blockers": p.Blockers, "urls": p.URLs, "needs_acknowledgement": p.NeedsAcknowledgement, "names": p.names}, nil
	}})

	r.Register(actions.Action{Name: "netmode.apply", Mutating: true, Timeout: 3 * time.Minute, Description: "Switch the panel to localhost mode (Nginx listens on loopback only), LAN mode (loopback and one private address of a chosen interface, with a firewall rule for that network only) or public mode (every address, as installed). Detect, back up, validate (nginx -t), apply, then verify from this server that the panel answers where it should and refuses everywhere else; if anything fails, the previous configuration, firewall rules and certificate choice are restored. LAN and public need acknowledge_exposure. The panel's own PHP server always stays on 127.0.0.1.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in Request
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		return Apply(ctx, env, in)
	}})

	r.Register(actions.Action{Name: "netmode.reconcile", Mutating: true, Timeout: 3 * time.Minute, Description: "In LAN mode, follow a changed address of the chosen interface (DHCP): bind the panel to the interface's current private address through the same checked change. Does nothing in other modes, when the address is unchanged, or while the interface has no private address.", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		return Reconcile(ctx, env)
	}})
}
