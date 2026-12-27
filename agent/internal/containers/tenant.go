package containers

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/logging"
)

// A tenant application is a Compose project deployed for a hosting account. What makes it one is tenant.json in its
// folder, written by NimVor. While that file exists, whoever acts on the project:
//   - only the recorded owner may act when the request names a tenant,
//   - the file may not set limits or ask for anything beyond its own containers,
//   - every service gets the recorded limits and hardening, and
//   - its local ports are reachable by the web server and root only.

// TenantLimits are what each service of a tenant application may use.
type TenantLimits struct {
	CPUPercent int `json:"cpu_percent"`
	MemoryMB   int `json:"memory_mb"`
}

func (l TenantLimits) check() error {
	if l.CPUPercent < 5 || l.CPUPercent > 6400 || l.MemoryMB < 64 || l.MemoryMB > 262144 {
		return invalid("A tenant application needs a CPU limit of 5-6400%% and a memory limit of 64-262144 MB per service.")
	}
	return nil
}

type tenantMarker struct {
	Owner     string       `json:"owner"`
	Limits    TenantLimits `json:"limits"`
	Ports     []int        `json:"ports"`
	Suspended bool         `json:"suspended"`
}

const tenantFile = "tenant.json"

// ownerRe: accounts are the panel's user numbers.
var ownerRe = regexp.MustCompile(`^[1-9][0-9]{0,17}$`)

func readTenant(env *host.Env, project string) (*tenantMarker, error) {
	s, ok := readProjectFile(env, project, tenantFile)
	if !ok {
		return nil, nil
	}
	var m tenantMarker
	if json.Unmarshal([]byte(s), &m) != nil || m.Owner == "" {
		// A marker that cannot be read must not turn a tenant's application into an unrestricted one.
		return nil, actions.Failed("The application's ownership record is damaged, so nothing was done.", "")
	}
	return &m, nil
}

func writeTenant(env *host.Env, project string, m tenantMarker) error {
	b, _ := json.MarshalIndent(m, "", "  ")
	return writePrivate(env, filepath.Join(projectDir(project), tenantFile), b)
}

// ownedBy refuses a tenant's request for an application that is not theirs, without saying whether it exists. An empty
// tenant is an administrator's request.
func ownedBy(env *host.Env, project, tenant string) (*tenantMarker, error) {
	m, err := readTenant(env, project)
	if err != nil {
		return nil, err
	}
	if tenant != "" && (m == nil || m.Owner != tenant) {
		return nil, actions.NotFound("There is no application named " + project + ".")
	}
	return m, nil
}

// reservedKeys are service settings NimVor sets for tenants, or that would let an application grow past its limits.
var reservedKeys = []string{"cpus", "cpu_shares", "cpu_quota", "cpu_period", "cpuset", "mem_limit", "memswap_limit", "mem_reservation", "pids_limit", "ulimits", "oom_score_adj", "deploy", "scale", "logging", "shm_size", "security_opt", "extra_hosts", "mac_address"}

// checkTenant adds to the ordinary check of a resolved file what a tenant's application may not do, and returns the
// local ports it publishes.
func checkTenant(cfg map[string]any, res *ComposeCheck) []int {
	var ports []int
	services := asMap(cfg["services"])
	for _, name := range sortedKeys(services) {
		svc := asMap(services[name])
		for _, k := range reservedKeys {
			if svc[k] != nil {
				res.Errors = append(res.Errors, fmt.Sprintf("Service %s: %q is set by NimVor and may not be in the file.", name, k))
			}
		}
		for _, pv := range asList(svc["ports"]) {
			p := asMap(pv)
			n, err := strconv.Atoi(fmt.Sprintf("%v", p["published"]))
			if str(p["host_ip"]) != "127.0.0.1" || err != nil || n < 1024 || n > 65535 || (str(p["protocol"]) != "" && str(p["protocol"]) != "tcp") {
				res.Errors = append(res.Errors, fmt.Sprintf("Service %s: a tenant application publishes only fixed TCP ports from 1024 on 127.0.0.1.", name))
				continue
			}
			ports = append(ports, n)
		}
	}
	if len(res.ExternalNetwork)+len(res.ExternalVolume) > 0 {
		res.Errors = append(res.Errors, "A tenant application cannot use networks or volumes from outside its own file.")
	}
	sort.Ints(ports)
	return ports
}

// tenantService is what the override file adds to every service of a tenant application.
func tenantService(l TenantLimits) map[string]any {
	return map[string]any{
		"cpus":         float64(l.CPUPercent) / 100,
		"mem_limit":    fmt.Sprintf("%dm", l.MemoryMB),
		"pids_limit":   512,
		"security_opt": []string{"no-new-privileges:true"},
		"logging":      map[string]any{"driver": "json-file", "options": map[string]string{"max-size": "10m", "max-file": "3"}},
	}
}

// portMu keeps two deployments from taking the same local port.
var portMu sync.Mutex

// portTaken is the first of ports another tenant application already publishes, or 0.
func portTaken(env *host.Env, project string, ports []int) int {
	entries, _ := os.ReadDir(realPath(env, execx.ComposeDir))
	for _, d := range entries {
		if !d.IsDir() || d.Name() == project || !projectRe.MatchString(d.Name()) {
			continue
		}
		if m, err := readTenant(env, d.Name()); err == nil && m != nil {
			for _, p := range m.Ports {
				if slices.Contains(ports, p) {
					return p
				}
			}
		}
	}
	return 0
}

// ---- What a tenant application's logs show ---------------------------------

var secretName = regexp.MustCompile(`(?i)(pass|secret|key|token)`)

// redactSecrets removes the application's own secrets (the values of .env names that look like one) and anything that
// reads as a credential.
func redactSecrets(text, dotenv string) string {
	for _, line := range strings.Split(dotenv, "\n") {
		name, value, ok := strings.Cut(line, "=")
		value = strings.Trim(strings.TrimSpace(value), `"'`)
		if ok && len(value) >= 6 && secretName.MatchString(name) {
			text = strings.ReplaceAll(text, value, logging.Redacted)
		}
	}
	return logging.Redact(text)
}

func redactTenantLogs(env *host.Env, project string, res any) any {
	m, ok := res.(map[string]any)
	if !ok {
		// An answer of a shape that cannot be redacted is not passed on.
		return map[string]any{"log": ""}
	}
	dotenv, _ := readProjectFile(env, project, ".env")
	if s, ok := m["log"].(string); ok {
		m["log"] = redactSecrets(s, dotenv)
	}
	return m
}

// ---- The port guard ------------------------------------------------------

// guardMu keeps two deployments from writing the rules at once.
var guardMu sync.Mutex

// guardAccounts are the accounts that may connect to a tenant's local port: root and the web server.
func guardAccounts(env *host.Env) []int {
	ids := []int{0}
	p, err := env.Root.Path("/etc/passwd")
	if err != nil {
		return ids
	}
	b, err := os.ReadFile(p)
	if err != nil {
		return ids
	}
	for _, l := range strings.Split(string(b), "\n") {
		f := strings.Split(l, ":")
		if len(f) > 2 && (f[0] == "www-data" || f[0] == "nginx" || f[0] == "apache") {
			if n, err := strconv.Atoi(f[2]); err == nil && n > 0 {
				ids = append(ids, n)
			}
		}
	}
	sort.Ints(ids)
	return ids
}

func tenantPorts(env *host.Env) []int {
	seen := map[int]bool{}
	entries, _ := os.ReadDir(realPath(env, execx.ComposeDir))
	for _, d := range entries {
		if !d.IsDir() || !projectRe.MatchString(d.Name()) {
			continue
		}
		if m, err := readTenant(env, d.Name()); err == nil && m != nil {
			for _, p := range m.Ports {
				seen[p] = true
			}
		}
	}
	out := make([]int, 0, len(seen))
	for p := range seen {
		out = append(out, p)
	}
	sort.Ints(out)
	return out
}

func joinInts(n []int) string {
	s := make([]string, len(n))
	for i, v := range n {
		s[i] = strconv.Itoa(v)
	}
	return strings.Join(s, ", ")
}

// guardRules matches the connection's original destination, so it also holds where the runtime rewrites the address of a
// local port before the packet is filtered.
func guardRules(accounts, ports []int) string {
	return "# Written by NimVor: tenant applications' local ports are for the web server only.\n" +
		"table inet nimvor_tenants\ndelete table inet nimvor_tenants\n" +
		"table inet nimvor_tenants {\n\tchain output {\n\t\ttype filter hook output priority 0; policy accept;\n" +
		"\t\tct original ip daddr 127.0.0.0/8 meta l4proto tcp ct original proto-dst { " + joinInts(ports) + " } meta skuid != { " + joinInts(accounts) + " } reject with tcp reset\n" +
		"\t}\n}\n"
}

// applyGuard writes and loads the rules for every tenant port, or removes them when there is none.
func applyGuard(ctx context.Context, env *host.Env) error {
	guardMu.Lock()
	defer guardMu.Unlock()
	ports := tenantPorts(env)
	if !env.Runner.Available("nft") {
		if len(ports) == 0 {
			return nil
		}
		return actions.Failed("nftables (nft) is needed to keep tenant applications' ports private, and is not installed.", "")
	}
	if len(ports) == 0 {
		// Nothing to protect; a table that is not there is fine.
		_, _ = env.Runner.Run(ctx, "nft", "delete", "table", "inet", "nimvor_tenants")
		return nil
	}
	if _, err := env.Writer.MkdirAll("/etc/nimvor", 0o755, agentfs.RootOwner); err != nil {
		return actions.Failed("Could not write the port rules.", err.Error())
	}
	if _, err := env.Writer.WriteFile(execx.NftTenantFile, []byte(guardRules(guardAccounts(env), ports)), 0o600, agentfs.RootOwner); err != nil {
		return actions.Failed("Could not write the port rules.", err.Error())
	}
	for _, args := range [][]string{{"-c", "-f", execx.NftTenantFile}, {"-f", execx.NftTenantFile}} {
		if out, err := env.Runner.Run(ctx, "nft", args...); err != nil {
			return actions.Failed("The rules that keep tenant applications' ports private could not be loaded, so nothing was started.", shorten(host.Output(out), err))
		}
	}
	return nil
}

// restoreGuard reloads the rules when they are gone (after a reboot, or a firewall reload that flushed every table).
func restoreGuard(ctx context.Context, env *host.Env) error {
	if len(tenantPorts(env)) == 0 || !env.Runner.Available("nft") {
		return nil
	}
	if _, err := env.Runner.Run(ctx, "nft", "list", "table", "inet", "nimvor_tenants"); err == nil {
		return nil
	}
	return applyGuard(ctx, env)
}

// GuardTenantPorts keeps the rules in place for as long as the agent runs.
func GuardTenantPorts(ctx context.Context, env *host.Env, every time.Duration) {
	for {
		if err := restoreGuard(ctx, env); err != nil {
			env.Log.Warn("tenant port rules could not be restored", "error", err.Error())
		}
		select {
		case <-ctx.Done():
			return
		case <-time.After(every):
		}
	}
}

// ---- Suspension ------------------------------------------------------------

// SuspendCompose stops a tenant application and keeps its owner from starting it until it is resumed.
func SuspendCompose(ctx context.Context, env *host.Env, name string, suspend bool, log io.Writer) (any, error) {
	if err := projectOK(name); err != nil {
		return nil, err
	}
	m, err := readTenant(env, name)
	if err != nil {
		return nil, err
	}
	if m == nil {
		return nil, actions.NotFound("There is no tenant application named " + name + ".")
	}
	m.Suspended = suspend
	// The mark is written first when suspending, and last when resuming: a failure in between leaves it suspended.
	if suspend {
		if err := writeTenant(env, name, *m); err != nil {
			return nil, actions.Failed("Could not record the suspension.", err.Error())
		}
		return ControlCompose(ctx, env, name, "stop", "", log)
	}
	if err := writeTenant(env, name, *m); err != nil {
		return nil, actions.Failed("Could not lift the suspension.", err.Error())
	}
	res, err := ControlCompose(ctx, env, name, "start", "", log)
	if err != nil {
		m.Suspended = true
		_ = writeTenant(env, name, *m)
	}
	return res, err
}

// TransferCompose gives a tenant application to another account. Only the record changes: what runs keeps running. The
// labels file is rewritten so the next start carries the new owner.
func TransferCompose(env *host.Env, name, owner string) (any, error) {
	if err := projectOK(name); err != nil {
		return nil, err
	}
	if !ownerRe.MatchString(owner) {
		return nil, invalid("That is not an account.")
	}
	m, err := readTenant(env, name)
	if err != nil {
		return nil, err
	}
	if m == nil {
		return nil, actions.NotFound("There is no tenant application named " + name + ".")
	}
	for _, j := range env.Jobs.Active() {
		if j.Target == "compose:"+name {
			return nil, actions.Conflict("Something is still being done to " + name + ". Wait for it to finish.")
		}
	}
	m.Owner = owner
	// The backups hold the previous owner's data, and count against their plan.
	defer os.RemoveAll(appBackupDir(env, name))
	var o struct {
		Services map[string]any `json:"services"`
	}
	text, _ := readProjectFile(env, name, "nimvor-override.yaml")
	if json.Unmarshal([]byte(text), &o) != nil || len(o.Services) == 0 {
		return nil, actions.Failed("The application's labels file is damaged, so nothing was changed.", "")
	}
	if err := writeTenant(env, name, *m); err != nil {
		return nil, actions.Failed("Could not record the new owner.", err.Error())
	}
	if err := writeOverride(env, name, owner, sortedKeys(o.Services), m); err != nil {
		return nil, actions.Failed("Could not write the labels file.", err.Error())
	}
	return map[string]any{"name": name, "owner": owner}, nil
}
