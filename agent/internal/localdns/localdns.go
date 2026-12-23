// Package localdns manages the names that resolve on this computer for local development (project.test and so on).
//
// Two mechanisms, each used only for what it can really do:
//
//   - Exact names go into a marked block of /etc/hosts. /etc/hosts has no wildcards, so it is never used for them.
//   - A wildcard (*.shop.test) needs a resolver that understands one. NimVor supports a dnsmasq that already runs
//     on this computer and answers its resolver (the machine's first nameserver is 127.0.0.1): a drop-in file in
//     /etc/dnsmasq.d holds an address=/zone/ip line, which dnsmasq applies to the zone and everything below it.
//     NimVor never installs a resolver and never edits resolv.conf, systemd-resolved or NetworkManager.
//
// Only the entries NimVor recorded are ever changed or removed. Every change is backed up, validated, applied and
// verified by looking the name up again; a failure restores the previous files.
package localdns

import (
	"context"
	"encoding/json"
	"net/netip"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/host"
)

const (
	hostsFile  = "/etc/hosts"
	hostsBegin = "# BEGIN NimVor local domains"
	hostsEnd   = "# END NimVor local domains"
	dropinName = "nimvor-local.conf"
	dropinDir  = "/etc/dnsmasq.d"
	maxEntries = 200
)

// Entry is a name NimVor makes resolve.
type Entry struct {
	Name     string    `json:"name"`
	Address  string    `json:"address"`
	Wildcard bool      `json:"wildcard"`
	Added    time.Time `json:"added"`
}

// Method is how the entry is resolved.
func (e Entry) Method() string {
	if e.Wildcard {
		return "dnsmasq"
	}
	return "hosts"
}

type state struct {
	Entries []Entry `json:"entries"`
}

func statePath(env *host.Env) string { return filepath.Join(env.Cfg.StateDir, "localdns.json") }

func load(env *host.Env) state {
	var s state
	if b, err := env.Root.ReadFile(statePath(env)); err == nil {
		json.Unmarshal(b, &s)
	}
	sort.Slice(s.Entries, func(i, j int) bool { return s.Entries[i].Name < s.Entries[j].Name })
	return s
}

func save(env *host.Env, s state) error {
	b, _ := json.MarshalIndent(s, "", "  ")
	if _, err := env.Writer.EnsureDir(env.Cfg.StateDir, 0o700, agentfs.RootOwner); err != nil {
		return actions.Failed("The local domains could not be saved.", err.Error())
	}
	if _, err := env.Writer.WriteFile(statePath(env), b, 0o600, agentfs.RootOwner); err != nil {
		return actions.Failed("The local domains could not be saved.", err.Error())
	}
	return nil
}

var labelRe = regexp.MustCompile(`^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$`)

// reserved are the top-level names meant for local use (RFC 2606, RFC 6761, RFC 8375 and common practice).
var reserved = map[string]bool{"test": true, "localhost": true, "example": true, "invalid": true, "internal": true, "lan": true, "localdomain": true, "arpa": false}

// Normalize lowercases and validates a name: at least two labels (or a single "localhost"-style label is refused),
// letters, digits and hyphens. The wildcard flag is separate; "*." in the name is accepted and stripped.
func Normalize(in string) (name string, wildcard bool, err error) {
	n := strings.ToLower(strings.TrimSpace(in))
	n = strings.TrimSuffix(n, ".")
	if strings.HasPrefix(n, "*.") {
		wildcard = true
		n = n[2:]
	}
	if len(n) == 0 || len(n) > 253 {
		return "", false, actions.InvalidParams("name: give a name such as project.test")
	}
	labels := strings.Split(n, ".")
	if len(labels) < 2 {
		return "", false, actions.InvalidParams("name: use at least two parts, such as project.test (a single word is not a domain)")
	}
	for _, l := range labels {
		if !labelRe.MatchString(l) {
			return "", false, actions.InvalidParams("name: " + trunc(in) + " is not a valid host name (lowercase letters, digits and hyphens; parts separated by dots)")
		}
	}
	return n, wildcard, nil
}

func trunc(s string) string {
	if len(s) > 60 {
		return s[:60] + "…"
	}
	return s
}

// tld is the last label.
func tld(n string) string { return n[strings.LastIndexByte(n, '.')+1:] }

// isReserved reports whether the name sits under a top-level name meant for local use.
func isReserved(n string) bool {
	return reserved[tld(n)] || strings.HasSuffix(n, ".home.arpa")
}

// checkAddress accepts loopback and private addresses only: a local name must never point at the internet.
func checkAddress(a string) (netip.Addr, error) {
	ip, err := netip.ParseAddr(strings.TrimSpace(a))
	if err != nil {
		return ip, actions.InvalidParams("address: not an IP address")
	}
	ip = ip.Unmap()
	cgnat := netip.MustParsePrefix("100.64.0.0/10")
	if ip.IsLoopback() || ip.IsPrivate() || cgnat.Contains(ip) {
		return ip, nil
	}
	return ip, actions.InvalidParams("address: a local name can only point at this computer or a private network address, not " + ip.String())
}

// Request is a name to add.
type Request struct {
	Name        string `json:"name"`
	Address     string `json:"address,omitempty"` // default 127.0.0.1
	Wildcard    bool   `json:"wildcard,omitempty"`
	AllowCustom bool   `json:"allow_custom,omitempty"` // a name outside the reserved local suffixes
}

// Stack describes how this computer resolves names.
type Stack struct {
	Resolver        string   `json:"resolver"` // "systemd-resolved", "dnsmasq", "other" or "plain"
	Nameservers     []string `json:"nameservers"`
	DnsmasqPresent  bool     `json:"dnsmasq_present"`
	DnsmasqActive   bool     `json:"dnsmasq_active"`
	Wildcard        bool     `json:"wildcard_supported"`
	WildcardReason  string   `json:"wildcard_reason"`
	DropinDir       string   `json:"dropin_dir,omitempty"`
	ResolvedStub    bool     `json:"resolved_stub"`
	BuiltinSuffixes []string `json:"builtin_suffixes"`
}

// detect is replaceable in tests.
var detect = detectStack

func detectStack(ctx context.Context, env *host.Env) Stack {
	st := Stack{Resolver: "plain", Nameservers: []string{}, BuiltinSuffixes: []string{"localhost"}}
	if b, err := env.Root.ReadFile("/etc/resolv.conf"); err == nil {
		for _, line := range strings.Split(string(b), "\n") {
			f := strings.Fields(line)
			if len(f) >= 2 && f[0] == "nameserver" {
				st.Nameservers = append(st.Nameservers, f[1])
			}
		}
	}
	first := ""
	if len(st.Nameservers) > 0 {
		first = st.Nameservers[0]
	}
	st.DnsmasqPresent = env.Runner.Available("dnsmasq")
	st.DnsmasqActive = env.UnitActive(ctx, "dnsmasq.service") || env.UnitActive(ctx, "dnsmasq")
	switch {
	case first == "127.0.0.53":
		st.Resolver, st.ResolvedStub = "systemd-resolved", true
	case first == "127.0.0.1" && st.DnsmasqActive:
		st.Resolver = "dnsmasq"
	case first != "":
		st.Resolver = "other"
	}
	if st.Resolver == "dnsmasq" && st.DnsmasqPresent {
		if fi, err := env.Root.Stat(dropinDir); err == nil && fi.IsDir() {
			st.Wildcard, st.DropinDir = true, dropinDir
		} else {
			st.WildcardReason = "dnsmasq runs here but has no " + dropinDir + " folder to read extra settings from."
		}
	} else {
		switch st.Resolver {
		case "systemd-resolved":
			st.WildcardReason = "This computer resolves names with systemd-resolved, which cannot answer for a wildcard such as *.shop.test. Install and run dnsmasq as the local resolver, or add each name (api.shop.test, admin.shop.test) separately. NimVor does not change the resolver by itself."
		default:
			st.WildcardReason = "No local wildcard-capable resolver is running. Wildcard names need dnsmasq answering this computer's name lookups; until then add each name separately. NimVor does not install a resolver by itself."
		}
	}
	return st
}
