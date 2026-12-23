package localdns

import (
	"context"
	"fmt"
	"net"
	"sort"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// Probes, replaceable in tests. lookup uses the system's resolver; ask queries the local dnsmasq directly.
var (
	lookup = func(ctx context.Context, name string) ([]string, error) {
		return net.DefaultResolver.LookupHost(ctx, name)
	}
	ask = func(ctx context.Context, name string) ([]string, error) {
		r := &net.Resolver{PreferGo: true, Dial: func(ctx context.Context, _, _ string) (net.Conn, error) {
			return (&net.Dialer{Timeout: 2 * time.Second}).DialContext(ctx, "udp", dnsmasqAddr)
		}}
		return r.LookupHost(ctx, name)
	}
)

// dnsmasqAddr is where the local dnsmasq answers (a test points it at a private instance).
var dnsmasqAddr = "127.0.0.1:53"

func dropinPath() string { return dropinDir + "/" + dropinName }

// renderHosts puts the exact names in NimVor's block and leaves every other line as it was.
func renderHosts(existing string, entries []Entry) string {
	outside, _, found := hostsParts(existing)
	for len(outside) > 0 && strings.TrimSpace(outside[len(outside)-1]) == "" {
		outside = outside[:len(outside)-1]
	}
	var block []string
	for _, e := range entries {
		if !e.Wildcard {
			block = append(block, e.Address+"\t"+e.Name)
		}
	}
	sort.Strings(block)
	if len(block) == 0 {
		if !found {
			return existing
		}
		return strings.Join(outside, "\n") + "\n"
	}
	out := append(outside, hostsBegin)
	out = append(out, block...)
	out = append(out, hostsEnd)
	return strings.Join(out, "\n") + "\n"
}

func renderDropin(entries []Entry) string {
	var lines []string
	for _, e := range entries {
		if e.Wildcard {
			lines = append(lines, "address=/"+e.Name+"/"+e.Address)
		}
	}
	if len(lines) == 0 {
		return ""
	}
	sort.Strings(lines)
	return "# Managed by NimVor (Server → Local domains). Each line answers the name and everything below it.\n" + strings.Join(lines, "\n") + "\n"
}

// Result of a change.
type Result struct {
	Entry    Entry    `json:"entry"`
	Notes    []string `json:"notes"`
	Warnings []string `json:"warnings"`
}

// write stores the new set of entries: backup, validate, apply. It returns an undo for later failures.
func write(ctx context.Context, env *host.Env, entries []Entry, wildcardTouched bool) (undo func(), err error) {
	set := env.Changes("localdns")
	existing := readHosts(env)
	newHosts := renderHosts(existing, entries)
	if newHosts != existing {
		set.Write(hostsFile, []byte(newHosts), 0o644, agentfs.RootOwner)
	}
	dropin := renderDropin(entries)
	if wildcardTouched {
		if dropin == "" {
			if _, e := env.Root.Stat(dropinPath()); e == nil {
				set.Remove(dropinPath())
			}
		} else {
			set.Write(dropinPath(), []byte(dropin), 0o644, agentfs.RootOwner)
		}
	}
	applied, err := set.Commit(func() error {
		if !strings.Contains(newHosts, "127.0.0.1") && !strings.Contains(newHosts, "::1") {
			return fmt.Errorf("the hosts file would lose its localhost line")
		}
		if wildcardTouched && dropin != "" {
			if out, e := env.Runner.Run(ctx, "dnsmasq", "--test"); e != nil {
				return fmt.Errorf("dnsmasq does not accept the configuration: %s", host.Output(out))
			}
		}
		return nil
	})
	if err != nil {
		return nil, actions.Failed("The local domain was not changed; nothing was modified.", err.Error())
	}
	undo = func() {
		applied.Rollback()
		if wildcardTouched {
			env.Systemctl(ctx, "restart", "dnsmasq.service")
		}
	}
	if wildcardTouched {
		if e := env.Systemctl(ctx, "restart", "dnsmasq.service"); e != nil {
			undo()
			return nil, actions.Failed("dnsmasq did not restart with the new names; the previous configuration was restored.", e.Error())
		}
	}
	return undo, nil
}

func hasAddr(got []string, want string) bool {
	for _, g := range got {
		if ip := net.ParseIP(g); ip != nil && ip.Equal(net.ParseIP(want)) {
			return true
		}
	}
	return false
}

// verify looks the name up again: through the system resolver for an exact name; through dnsmasq itself (a name
// below the zone as well) for a wildcard.
func verify(ctx context.Context, env *host.Env, e Entry) error {
	ctx, cancel := context.WithTimeout(ctx, 6*time.Second)
	defer cancel()
	probe := func(f func(context.Context, string) ([]string, error), n string) error {
		var last error
		for i := 0; i < 5; i++ {
			got, err := f(ctx, n)
			if err == nil && hasAddr(got, e.Address) {
				return nil
			}
			if err != nil {
				last = err
			} else {
				last = fmt.Errorf("%s answered %v, not %s", n, got, e.Address)
			}
			select {
			case <-ctx.Done():
				return last
			case <-time.After(300 * time.Millisecond):
			}
		}
		return last
	}
	if e.Wildcard {
		if err := probe(ask, e.Name); err != nil {
			return err
		}
		return probe(ask, "nimvor-check."+e.Name)
	}
	return probe(func(ctx context.Context, n string) ([]string, error) { return systemLookup(ctx, env, n) }, e.Name)
}

// systemLookup asks the system the way other programs do (getent: the hosts file, then DNS). Go's own resolver keeps
// a copy of /etc/hosts for five seconds, so it would not see a change made a moment ago.
func systemLookup(ctx context.Context, env *host.Env, name string) ([]string, error) {
	if env.Runner.Available("getent") {
		out, err := env.Runner.Run(ctx, "getent", "ahosts", name)
		if err != nil {
			return nil, fmt.Errorf("no such host")
		}
		var got []string
		for _, l := range strings.Split(string(out), "\n") {
			if f := strings.Fields(l); len(f) > 0 {
				got = append(got, f[0])
			}
		}
		return got, nil
	}
	return lookup(ctx, name)
}

// Add makes a name resolve (or changes it).
func Add(ctx context.Context, env *host.Env, in Request) (*Result, error) {
	p, err := buildPlan(ctx, env, in)
	if err != nil {
		return nil, err
	}
	if len(p.Blockers) > 0 {
		return nil, conflictError(p)
	}
	st := load(env)
	e := Entry{Name: p.Name, Address: p.Address, Wildcard: p.Wildcard, Added: env.Now().UTC()}
	var entries []Entry
	wild := e.Wildcard
	for _, o := range st.Entries {
		if o.Name == e.Name {
			wild = wild || o.Wildcard
			continue
		}
		entries = append(entries, o)
	}
	entries = append(entries, e)
	undo, err := write(ctx, env, entries, wild)
	if err != nil {
		return nil, err
	}
	if verr := verify(ctx, env, e); verr != nil {
		undo()
		return nil, actions.Failed("The name was written but does not resolve as expected, so the previous configuration was restored.", verr.Error())
	}
	if err := save(env, state{Entries: entries}); err != nil {
		undo()
		return nil, err
	}
	res := &Result{Entry: e, Warnings: p.Warnings, Notes: []string{e.Name + " now resolves to " + e.Address + " on this computer."}}
	if e.Wildcard {
		res.Notes = append(res.Notes, "Everything below "+e.Name+" resolves too.")
	}
	return res, nil
}

// Remove takes a name NimVor added away again, and nothing else.
func Remove(ctx context.Context, env *host.Env, name string) (*Result, error) {
	n, _, err := Normalize(name)
	if err != nil {
		return nil, err
	}
	st := load(env)
	var entries []Entry
	var gone *Entry
	for i, o := range st.Entries {
		if o.Name == n {
			gone = &st.Entries[i]
			continue
		}
		entries = append(entries, o)
	}
	if gone == nil {
		return nil, actions.NotFound("NimVor did not add " + n + ", so it does not remove it.")
	}
	if _, err := write(ctx, env, entries, gone.Wildcard); err != nil {
		return nil, err
	}
	if err := save(env, state{Entries: entries}); err != nil {
		return nil, err
	}
	return &Result{Entry: *gone, Notes: []string{n + " was removed. Other names were not touched."}, Warnings: []string{}}, nil
}
