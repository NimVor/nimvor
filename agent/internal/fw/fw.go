// Package fw opens and closes ports for services NimVor sets up (mail, DNS,
// FTP, SSH) in whichever firewall is active: UFW on Debian and Ubuntu,
// firewalld on AlmaLinux, Rocky Linux and RHEL. When neither is active it
// changes nothing and says which ports to allow. Rules for other purposes
// are managed in package security.
package fw

import (
	"context"
	"fmt"
	"net/netip"
	"regexp"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/host"
)

// Backend names the active firewall ("ufw", "firewalld" or "").
func Backend(ctx context.Context, env *host.Env) string {
	if env.Runner.Available("ufw") {
		if out, err := env.Runner.Run(ctx, "ufw", "status"); err == nil && strings.Contains(string(out), "Status: active") {
			return "ufw"
		}
	}
	if env.Runner.Available("firewall-cmd") {
		if out, err := env.Runner.Run(ctx, "firewall-cmd", "--state"); err == nil && strings.TrimSpace(string(out)) == "running" {
			return "firewalld"
		}
	}
	return ""
}

// Port is a port or range with a protocol: "25/tcp", "30000:30100/tcp",
// "53/udp".
type Port string

var portRe = regexp.MustCompile(`^([0-9]{1,5})(:[0-9]{1,5})?/(tcp|udp)$`)

func (p Port) valid() bool { return portRe.MatchString(string(p)) }

// firewalld writes ranges with a dash.
func (p Port) firewalld() string { return strings.Replace(string(p), ":", "-", 1) }

// Open allows the ports from anywhere; purpose labels UFW rules. It
// returns a note for the administrator.
func Open(ctx context.Context, env *host.Env, purpose string, ports ...Port) string {
	list := describe(ports)
	for _, p := range ports {
		if !p.valid() {
			return "Invalid port " + string(p) + "."
		}
	}
	var failed []string
	switch Backend(ctx, env) {
	case "ufw":
		for _, p := range ports {
			if out, err := env.Runner.Run(ctx, "ufw", "allow", string(p), "comment", "nimvor: "+purpose); err != nil {
				failed = append(failed, string(p)+": "+host.Output(out))
			}
		}
	case "firewalld":
		for _, p := range ports {
			// Runtime (now) and permanent (after a restart).
			for _, perm := range []bool{false, true} {
				if out, err := env.Runner.Run(ctx, "firewall-cmd", firewalldArgs(perm, "--add-port="+p.firewalld())...); err != nil {
					failed = append(failed, string(p)+": "+host.Output(out))
				}
			}
		}
	default:
		return "If a firewall protects this server, allow " + list + "."
	}
	if len(failed) > 0 {
		return "Firewall: some ports could not be opened (" + strings.Join(failed, "; ") + "); allow " + list + " yourself."
	}
	return "Firewall: opened " + list + "."
}

// Close removes rules added by Open (errors are ignored: the rule may be
// gone already).
func Close(ctx context.Context, env *host.Env, ports ...Port) {
	switch Backend(ctx, env) {
	case "ufw":
		for _, p := range ports {
			if p.valid() {
				env.Runner.Run(ctx, "ufw", "delete", "allow", string(p))
			}
		}
	case "firewalld":
		for _, p := range ports {
			if p.valid() {
				for _, perm := range []bool{false, true} {
					env.Runner.Run(ctx, "firewall-cmd", firewalldArgs(perm, "--remove-port="+p.firewalld())...)
				}
			}
		}
	}
}

func firewalldArgs(permanent bool, arg string) []string {
	if permanent {
		return []string{"--permanent", arg}
	}
	return []string{arg}
}

func describe(ports []Port) string {
	s := make([]string, len(ports))
	for i, p := range ports {
		s[i] = string(p)
	}
	if len(s) > 1 {
		return strings.Join(s[:len(s)-1], ", ") + " and " + s[len(s)-1]
	}
	return fmt.Sprint(strings.Join(s, ""))
}

// Allowance describes how a TCP port is allowed in the active firewall.
type Allowance struct {
	Backend  string   `json:"backend"`  // "ufw", "firewalld" or "" (no active firewall)
	Anywhere bool     `json:"anywhere"` // allowed from every address
	From     []string `json:"from"`     // networks it is allowed from
}

// PortAllowance reads how a TCP port is allowed. It changes nothing.
func PortAllowance(ctx context.Context, env *host.Env, port int) Allowance {
	a := Allowance{Backend: Backend(ctx, env), From: []string{}}
	spec := fmt.Sprintf("%d/tcp", port)
	switch a.Backend {
	case "ufw":
		out, err := env.Runner.Run(ctx, "ufw", "status")
		if err != nil {
			return a
		}
		for _, line := range strings.Split(string(out), "\n") {
			f := strings.Fields(line)
			if len(f) < 3 || f[0] != spec && f[0] != fmt.Sprint(port) {
				continue
			}
			if f[1] != "ALLOW" {
				continue
			}
			if f[2] == "Anywhere" {
				a.Anywhere = true
			} else if strings.Contains(f[2], "/") || strings.Contains(f[2], ".") {
				a.From = append(a.From, f[2])
			}
		}
	case "firewalld":
		if out, err := env.Runner.Run(ctx, "firewall-cmd", "--list-ports"); err == nil {
			for _, p := range strings.Fields(string(out)) {
				if p == spec {
					a.Anywhere = true
				}
			}
		}
		if out, err := env.Runner.Run(ctx, "firewall-cmd", "--list-rich-rules"); err == nil {
			for _, line := range strings.Split(string(out), "\n") {
				if !strings.Contains(line, fmt.Sprintf(`port="%d"`, port)) || !strings.Contains(line, "accept") {
					continue
				}
				if m := richSourceRe.FindStringSubmatch(line); m != nil {
					a.From = append(a.From, m[1])
				}
			}
		}
	}
	return a
}

var richSourceRe = regexp.MustCompile(`source address="([^"]+)"`)

func richRule(cidr string, port int) string {
	return fmt.Sprintf(`rule family="ipv4" source address="%s" port port="%d" protocol="tcp" accept`, cidr, port)
}

func validSource(cidr string) bool {
	p, err := netip.ParsePrefix(cidr)
	return err == nil && p.Addr().Is4() && p.Masked() == p
}

// OpenFrom allows a TCP port from one IPv4 network only (a LAN), never from anywhere. cidr must be a masked
// IPv4 network such as "192.168.1.0/24". It adds one rule of its own and changes nothing else; the note says what happened.
func OpenFrom(ctx context.Context, env *host.Env, purpose, cidr string, port int) (note string, err error) {
	if !validSource(cidr) || port < 1 || port > 65535 {
		return "", fmt.Errorf("invalid network or port")
	}
	switch Backend(ctx, env) {
	case "ufw":
		if out, e := env.Runner.Run(ctx, "ufw", "allow", "from", cidr, "to", "any", "port", fmt.Sprint(port), "proto", "tcp", "comment", "nimvor: "+purpose); e != nil {
			return "", fmt.Errorf("ufw: %s", host.Output(out))
		}
	case "firewalld":
		for _, perm := range []bool{false, true} {
			if out, e := env.Runner.Run(ctx, "firewall-cmd", firewalldArgs(perm, "--add-rich-rule="+richRule(cidr, port))...); e != nil {
				return "", fmt.Errorf("firewalld: %s", host.Output(out))
			}
		}
	default:
		return fmt.Sprintf("No firewall is active: nothing was opened. If you start one, allow %d/tcp from %s only.", port, cidr), nil
	}
	return fmt.Sprintf("Firewall: %d/tcp allowed from %s only.", port, cidr), nil
}

// CloseFrom removes a rule added by OpenFrom (errors are ignored: it may be gone already).
func CloseFrom(ctx context.Context, env *host.Env, cidr string, port int) {
	if !validSource(cidr) {
		return
	}
	switch Backend(ctx, env) {
	case "ufw":
		env.Runner.Run(ctx, "ufw", "delete", "allow", "from", cidr, "to", "any", "port", fmt.Sprint(port), "proto", "tcp")
	case "firewalld":
		for _, perm := range []bool{false, true} {
			env.Runner.Run(ctx, "firewall-cmd", firewalldArgs(perm, "--remove-rich-rule="+richRule(cidr, port))...)
		}
	}
}
