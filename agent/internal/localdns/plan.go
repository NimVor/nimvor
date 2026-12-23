package localdns

import (
	"context"
	"path/filepath"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// Plan is what adding a name would do, worked out without changing anything.
type Plan struct {
	Name     string   `json:"name"`
	Address  string   `json:"address"`
	Wildcard bool     `json:"wildcard"`
	Method   string   `json:"method"`
	Exists   bool     `json:"exists"`
	Blockers []string `json:"blockers"`
	Warnings []string `json:"warnings"`
	Stack    Stack    `json:"stack"`
}

// hostsLines splits /etc/hosts into what is outside NimVor's block and the lines inside it.
func hostsParts(content string) (outside []string, inside []string, found bool) {
	in := false
	for _, line := range strings.Split(content, "\n") {
		t := strings.TrimSpace(line)
		switch {
		case t == hostsBegin:
			in, found = true, true
		case t == hostsEnd:
			in = false
		case in:
			inside = append(inside, line)
		default:
			outside = append(outside, line)
		}
	}
	return
}

// foreignHostsMapping finds a line outside NimVor's block that gives name an address.
func foreignHostsMapping(content, name string) string {
	outside, _, _ := hostsParts(content)
	for _, line := range outside {
		t := strings.TrimSpace(line)
		if t == "" || strings.HasPrefix(t, "#") {
			continue
		}
		if i := strings.IndexByte(t, '#'); i >= 0 {
			t = strings.TrimSpace(t[:i])
		}
		f := strings.Fields(t)
		for _, n := range f[min(1, len(f)):] {
			if strings.EqualFold(n, name) {
				return t
			}
		}
	}
	return ""
}

func readHosts(env *host.Env) string {
	b, _ := env.Root.ReadFile(hostsFile)
	return string(b)
}

func ownNames(env *host.Env) map[string]bool {
	names := map[string]bool{}
	if b, err := env.Root.ReadFile(filepath.Join(env.Cfg.ProcDir, "sys/kernel/hostname")); err == nil {
		names[strings.ToLower(strings.TrimSpace(string(b)))] = true
	}
	if b, err := env.Root.ReadFile("/etc/hostname"); err == nil {
		names[strings.ToLower(strings.TrimSpace(string(b)))] = true
	}
	return names
}

// buildPlan checks a request against this computer's resolver, the hosts file and the names already managed.
func buildPlan(ctx context.Context, env *host.Env, in Request) (*Plan, error) {
	name, wc, err := Normalize(in.Name)
	if err != nil {
		return nil, err
	}
	wc = wc || in.Wildcard
	addr := strings.TrimSpace(in.Address)
	if addr == "" {
		addr = "127.0.0.1"
	}
	ip, err := checkAddress(addr)
	if err != nil {
		return nil, err
	}
	p := &Plan{Name: name, Address: ip.String(), Wildcard: wc, Method: "hosts", Blockers: []string{}, Warnings: []string{}, Stack: detect(ctx, env)}
	if wc {
		p.Method = "dnsmasq"
		if !p.Stack.Wildcard {
			p.Blockers = append(p.Blockers, p.Stack.WildcardReason)
		}
	}
	st := load(env)
	if len(st.Entries) >= maxEntries {
		p.Blockers = append(p.Blockers, "NimVor manages at most 200 local names. Remove ones you no longer use.")
	}
	for _, e := range st.Entries {
		if e.Name == name {
			p.Exists = true
			if e.Wildcard != wc || e.Address != p.Address {
				p.Warnings = append(p.Warnings, "This replaces the existing entry for "+name+" ("+e.Address+").")
			}
		}
	}
	if !isReserved(name) {
		if !in.AllowCustom {
			p.Blockers = append(p.Blockers, "\""+name+"\" is not under a suffix reserved for local use (.test, .localhost, .internal, .lan, .example, .home.arpa). Use one of those, or confirm that you want this name to point at this computer instead of the real one.")
		} else {
			p.Warnings = append(p.Warnings, "This hides the real "+name+" on this computer (and, with a wildcard, everything below it). Other computers are not affected.")
		}
	}
	if tld(name) == "local" {
		p.Warnings = append(p.Warnings, ".local names are used by mDNS (Avahi) and may not resolve the way configured here.")
	}
	if tld(name) == "localhost" {
		p.Warnings = append(p.Warnings, "Names under .localhost already resolve to this computer in most systems and browsers without any entry. An entry is only needed for another address.")
	}
	if ownNames(env)[name] {
		p.Blockers = append(p.Blockers, name+" is this computer's own host name; changing how it resolves could break mail and other services.")
	}
	if line := foreignHostsMapping(readHosts(env), name); line != "" {
		p.Blockers = append(p.Blockers, name+" is already set in /etc/hosts by something other than NimVor (\""+line+"\"). Remove that line yourself, or choose another name.")
	}
	if !wc {
		p.Warnings = append(p.Warnings, "Only this computer sees this name (the hosts file). Other devices on the network need their own DNS entry or a wildcard resolver.")
	}
	return p, nil
}

func conflictError(p *Plan) error {
	return actions.Conflict("The local domain was not added: " + strings.Join(p.Blockers, " "))
}
