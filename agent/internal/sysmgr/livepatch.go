package sysmgr

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"regexp"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// Live kernel patching: KernelCare (TuxCare), Canonical Livepatch (Ubuntu) and kpatch (RHEL family). A kernel update
// installed on disk only takes effect after a restart; a live patch closes the same security holes in the running kernel
// without one. NimVor detects which service is in charge and whether it covers the running kernel (so the "restart
// needed" notice can say a restart is optional), and can switch Livepatch on with a token and give KernelCare a key.
// It does not install KernelCare: that is TuxCare's installer, a licence decision, and a script from the internet that
// the agent will not pipe into a shell.

// LiveProvider is one live patching service.
type LiveProvider struct {
	ID        string `json:"id"`        // kernelcare, livepatch or kpatch
	Label     string `json:"label"`     // for people
	Installed bool   `json:"installed"` // the client is on this server
	Active    bool   `json:"active"`    // patches are being applied for the running kernel
	State     string `json:"state"`     // what the service itself says
	Kernel    string `json:"kernel"`    // the kernel the patches are built for
	Detail    string `json:"detail"`
	CanSetUp  bool   `json:"can_set_up"` // the client is installed, so NimVor can hand it a token or key. NimVor never installs one.
	SetUpHint string `json:"set_up_hint,omitempty"`
	// Installing and removing the client is the administrator's job. When it is missing the page says so and links the
	// provider's own documentation (DocsURL: the vendor's site; the exact page and its instructions are the vendor's).
	DocsURL string `json:"docs_url,omitempty"`
	// CanUpdate: KernelCare only. The client is installed and reported a patch state, which is how NimVor tells that a key is
	// registered (an unregistered client reports none). The "update now" action is offered only then.
	CanUpdate bool `json:"can_update"`

	// The provider's status in the nine-state model (empty: installed, but nothing was confirmed) and what was read from it.
	// Anything that is empty was not reported: NimVor's provider-specific reading of these is not implemented or not yet
	// verified against the vendor's documentation (see Unverified), so an empty field never means "none".
	// How a token or key reaches this provider's client. Verified is false unless the way was confirmed by the vendor's
	// documentation or the client's real behaviour: nothing is claimed about a safer way (standard input, a file).
	Credential CredentialMethod `json:"credential"`

	StateCode     LiveState `json:"state_code"`
	StateLabel    string    `json:"state_label"`
	StateExplain  string    `json:"state_explain"`
	ClientVersion string    `json:"client_version,omitempty"`
	Connection    string    `json:"connection,omitempty"`
	LastCheck     string    `json:"last_check,omitempty"`
	LastPatch     string    `json:"last_patch,omitempty"`
	CVEs          []string  `json:"cves,omitempty"`
	Unapplied     []string  `json:"unapplied,omitempty"`
	Unverified    []string  `json:"unverified"`
}

// CredentialMethod says how NimVor hands a credential to a provider's own client, and how far that is verified.
type CredentialMethod struct {
	Method   string `json:"method"`   // argument, or none
	Verified bool   `json:"verified"` // confirmed by the vendor's documentation or by the client's own behaviour
	Detail   string `json:"detail"`
}

// credentialMethods: what the code does, and what is not known. Nothing here claims a safer mechanism exists.
var credentialMethods = map[string]CredentialMethod{
	"livepatch":  {Method: "argument", Verified: false, Detail: "NimVor passes the token as the argument of the client's enable command. That command shape comes from NimVor's own implementation and has not been checked against Canonical's documentation or a real client in this review, and whether the client can read the token from standard input or a file is not verified."},
	"kernelcare": {Method: "argument", Verified: false, Detail: "NimVor passes the key as the argument of the client's register option. That command shape has not been checked against TuxCare's documentation or a real client in this review, and whether the client can read the key from standard input or a file is not verified."},
	"kpatch":     {Method: "none", Verified: true, Detail: "NimVor handles no credential for kpatch: patch modules come from the distribution's own subscription, which is managed outside NimVor."},
}

// CredentialExposure is what NimVor can say about who could read a credential while a provider's client runs.
type CredentialExposure struct {
	// ProcessListHidden: /proc is mounted so that other accounts cannot read command lines (hidepid). nil: it could not be read.
	ProcessListHidden *bool    `json:"process_list_hidden"`
	Notes             []string `json:"notes"`
}

// ProcessListHidden reads /proc/mounts: true when the /proc mount in effect hides other accounts' processes.
func ProcessListHidden(mounts string) *bool {
	var opts []string
	found := false
	for _, line := range strings.Split(mounts, "\n") {
		f := strings.Fields(line)
		if len(f) >= 4 && f[1] == "/proc" && f[2] == "proc" {
			opts, found = strings.Split(f[3], ","), true // the last /proc entry is the one in effect
		}
	}
	if !found {
		return nil
	}
	for _, o := range opts {
		switch o {
		case "hidepid=1", "hidepid=2", "hidepid=4", "hidepid=noaccess", "hidepid=invisible", "hidepid=ptraceable":
			return True()
		}
	}
	return False()
}

// readCredentialExposure states, without overclaiming, where a token is visible while the client runs.
func readCredentialExposure(env *host.Env) CredentialExposure {
	ce := CredentialExposure{Notes: []string{}}
	b, _ := env.Root.ReadFile("/proc/mounts")
	ce.ProcessListHidden = ProcessListHidden(string(b))
	switch {
	case ce.ProcessListHidden == nil:
		ce.Notes = append(ce.Notes, "Whether other accounts can read command lines (hidepid) could not be determined.")
	case *ce.ProcessListHidden:
		ce.Notes = append(ce.Notes, "/proc hides other accounts' processes (hidepid), except for any group allowed to see all of them. This does not hide a command line from root.")
	default:
		ce.Notes = append(ce.Notes, "/proc is not mounted with hidepid: while a provider's client runs (usually a few seconds) every account on this server can read its command line, which holds the token or key. The Security page can hide other accounts' processes.")
	}
	ce.Notes = append(ce.Notes, "Root can always read a running command's arguments. The unit that runs the command carries them too, readable through systemd. NimVor does not claim a credential is protected from root-level inspection.")
	return ce
}

// unverifiedFields are what a provider's client could tell us that NimVor does not read yet. They are listed per provider so
// the page can say so, instead of showing blanks that look like "nothing".
var unverifiedFields = []string{"enabled", "registered", "connection", "client_version", "last_check", "last_patch", "cves", "unapplied_updates", "kernel_support"}

// finalize derives the nine-state status from what the existing provider code established (installed; patches applied for
// the running kernel) and marks the rest as not read. It adds nothing a provider did not confirm.
func (p *LiveProvider) finalize() {
	o := Observation{Installed: p.Installed}
	if p.Active {
		o.PatchApplied = True()
	}
	p.Credential = credentialMethods[p.ID]
	p.StateCode = Classify(o)
	p.StateLabel, p.StateExplain = p.StateCode.Label(), p.StateCode.Explain()
	p.Unverified = append([]string{}, unverifiedFields...)
}

// LivePatch is the state of live patching on this server.
type LivePatch struct {
	Running   string         `json:"running_kernel"`
	Covered   bool           `json:"covered"`  // a service is applying patches for the running kernel
	Provider  string         `json:"provider"` // the one that is
	Providers []LiveProvider `json:"providers"`
	// Kernel is the kernel and restart picture: running and installed kernels, kernel updates waiting, and whether a restart
	// is required, optional or not needed.
	Kernel *KernelStatus `json:"kernel,omitempty"`
	// Credentials says who could read a token while a provider's client runs.
	Credentials *CredentialExposure `json:"credentials,omitempty"`
}

var (
	kcareKV     = regexp.MustCompile(`(?m)^\s*([a-z-]+):\s*(.*?)\s*$`)
	lpLine      = regexp.MustCompile(`(?mi)^\s*([a-z ]+?):\s*(.*?)\s*$`)
	kernelWords = regexp.MustCompile(`^(linux-image|linux-modules|linux-headers|linux-base|linux-generic|linux-signed|linux-meta|kernel|kernel-core|kernel-modules)`)
)

// ParseKernelCare reads `kcarectl --info`: "kpatch-state: patch is applied", "kpatch-for: Linux version 5.15.0-91-generic ...".
func ParseKernelCare(out string) (active bool, state, kernel string) {
	for _, m := range kcareKV.FindAllStringSubmatch(out, -1) {
		switch m[1] {
		case "kpatch-state":
			state = m[2]
		case "kpatch-for":
			kernel = strings.TrimSpace(strings.TrimPrefix(m[2], "Linux version"))
			if f := strings.Fields(kernel); len(f) > 0 {
				kernel = f[0]
			}
		}
	}
	l := strings.ToLower(state)
	return strings.Contains(l, "applied") && !strings.Contains(l, "not "), state, kernel
}

// ParseLivepatch reads `canonical-livepatch status`: "kernel: 6.8.0-45.45-generic", "patch state: ✓ all applicable
// livepatch modules inserted", "client is not enabled" when it is installed but not set up.
func ParseLivepatch(out string) (active bool, state, kernel string) {
	low := strings.ToLower(out)
	if strings.Contains(low, "not enabled") || strings.Contains(low, "not registered") || strings.Contains(low, "machine-token") && strings.Contains(low, "not") {
		return false, "not set up (no token yet)", ""
	}
	for _, m := range lpLine.FindAllStringSubmatch(out, -1) {
		switch strings.ToLower(strings.TrimSpace(m[1])) {
		case "kernel":
			kernel = strings.TrimSpace(m[2])
		case "patch state":
			state = strings.TrimSpace(strings.TrimLeft(m[2], "✓✗ "))
		}
	}
	l := strings.ToLower(state)
	// "all applicable livepatch modules inserted", "nothing to apply" (no fix is needed yet), "applied" all mean covered.
	return kernel != "" && (strings.Contains(l, "inserted") || strings.Contains(l, "applied") || strings.Contains(l, "nothing to apply")), state, kernel
}

// ParseKpatch reads `kpatch list`: modules under "Loaded patch modules:" that are enabled.
func ParseKpatch(out string) (active bool, state string) {
	in := false
	n := 0
	for _, l := range strings.Split(out, "\n") {
		l = strings.TrimSpace(l)
		switch {
		case strings.HasPrefix(strings.ToLower(l), "loaded patch modules"):
			in = true
		case strings.HasPrefix(strings.ToLower(l), "installed patch modules"):
			in = false
		case in && strings.Contains(l, "[enabled]"):
			n++
		}
	}
	if n > 0 {
		return true, fmt.Sprintf("%d patch module(s) loaded", n)
	}
	return false, "no patch module is loaded"
}

// KernelOnly reports whether every package that asked for a restart is a kernel package.
func KernelOnly(pkgs []string) bool {
	if len(pkgs) == 0 {
		return false
	}
	for _, p := range pkgs {
		if !kernelWords.MatchString(p) {
			return false
		}
	}
	return true
}

func sameKernel(a, b string) bool {
	a, b = strings.TrimSpace(a), strings.TrimSpace(b)
	if a == "" || b == "" {
		return false
	}
	// Red Hat family kernels differ in the whole release ("5.14.0-427.13.1.el9_4" is not "5.14.0-427.20.1.el9_4"): compare it all,
	// without the architecture.
	if strings.Contains(a, ".el") || strings.Contains(b, ".el") {
		trim := func(v string) string {
			v = strings.TrimPrefix(v, "kernel-")
			for _, arch := range []string{".x86_64", ".aarch64", ".ppc64le", ".s390x"} {
				v = strings.TrimSuffix(v, arch)
			}
			return v
		}
		return trim(a) == trim(b)
	}
	// "6.8.0-45.45-generic" (Livepatch) and "6.8.0-45-generic" (uname -r) are the same kernel.
	re := regexp.MustCompile(`^([0-9]+\.[0-9]+\.[0-9]+)-([0-9]+)`)
	x, y := re.FindStringSubmatch(a), re.FindStringSubmatch(b)
	if x == nil || y == nil {
		return a == b || strings.Contains(a, b) || strings.Contains(b, a)
	}
	return x[1] == y[1] && x[2] == y[2]
}

func isUbuntu(env *host.Env) bool {
	b, _ := env.Root.ReadFile("/etc/os-release")
	return strings.Contains(strings.ToLower(string(b)), "id=ubuntu")
}

// ReadLivePatch looks at each service that is installed. Nothing is run for a service that is not.
func ReadLivePatch(ctx context.Context, env *host.Env) LivePatch {
	lp := LivePatch{Providers: []LiveProvider{}}
	if b, err := env.Root.ReadFile("/proc/sys/kernel/osrelease"); err == nil {
		lp.Running = strings.TrimSpace(string(b))
	}
	add := func(p LiveProvider) {
		p.finalize()
		lp.Providers = append(lp.Providers, p)
		if p.Active && !lp.Covered {
			lp.Covered, lp.Provider = true, p.ID
		}
	}
	// KernelCare
	kc := LiveProvider{ID: "kernelcare", Label: "KernelCare (TuxCare)", Installed: env.Runner.Available("kcarectl")}
	if kc.Installed {
		kc.CanSetUp = true
		ks := readKernelCare(ctx, env, lp.Running)
		kc.Active, kc.State, kc.Kernel, kc.CanUpdate = ks.Active, ks.State, ks.Kernel, ks.Registered
	} else {
		kc.SetUpHint = "KernelCare is not installed. NimVor does not install or remove it: follow TuxCare's official instructions to install it, then come back here to register the key."
		kc.DocsURL = docsKernelCare
	}
	add(kc)
	// Canonical Livepatch
	cl := LiveProvider{ID: "livepatch", Label: "Canonical Livepatch (Ubuntu)", Installed: env.Runner.Available("canonical-livepatch")}
	switch {
	case cl.Installed:
		cl.CanSetUp = true
		out, _ := env.Runner.Run(ctx, "canonical-livepatch", "status")
		act, st, k := ParseLivepatch(string(out))
		cl.Active, cl.State, cl.Kernel = act && sameKernel(k, lp.Running), st, k
		if st == "" {
			cl.State = "not set up (no token yet)"
		}
	case isUbuntu(env):
		cl.SetUpHint = "The Canonical Livepatch client is not installed. NimVor does not install or remove it: follow Canonical's official instructions to install it, then come back here to enable it with your Ubuntu Pro token."
		cl.DocsURL = docsLivepatch
	default:
		cl.SetUpHint = "Canonical Livepatch is for Ubuntu."
		cl.DocsURL = docsLivepatch
	}
	add(cl)
	// kpatch
	kp := LiveProvider{ID: "kpatch", Label: "kpatch (Red Hat family)", Installed: env.Runner.Available("kpatch")}
	if kp.Installed {
		out, _ := env.Runner.Run(ctx, "kpatch", "list")
		kp.Active, kp.State = ParseKpatch(string(out))
		kp.Detail = "Patch modules come from your distribution's subscription; NimVor only reports them. It does not install, update or remove them."
	} else {
		kp.SetUpHint = "kpatch is not installed. NimVor does not install or remove it: follow your distribution's official documentation if you want it."
		kp.DocsURL = docsKpatch
	}
	add(kp)
	return lp
}

// ReadLivePatchWithKernel is ReadLivePatch plus the kernel and restart picture. A restart is only ever "optional" when a
// provider is in the patch_applied state for the running kernel.
func ReadLivePatchWithKernel(ctx context.Context, env *host.Env) LivePatch {
	lp := ReadLivePatch(ctx, env)
	protecting := false
	for _, p := range lp.Providers {
		if p.StateCode.Protecting() && p.ID == lp.Provider {
			protecting = true
		}
	}
	ks := ReadKernelStatus(ctx, env, lp.Running, protecting, lp.Provider)
	lp.Kernel = &ks
	ce := readCredentialExposure(env)
	lp.Credentials = &ce
	return lp
}

// kcareStatus is what `kcarectl --info` said.
type kcareStatus struct {
	Answered   bool   // the client printed something or exited cleanly
	Registered bool   // it reported a patch state (an unregistered client reports none; not verified against TuxCare's documentation)
	Active     bool   // patches applied for the running kernel
	State      string // the client's own words, or a note from NimVor
	Kernel     string
}

func readKernelCare(ctx context.Context, env *host.Env, running string) kcareStatus {
	out, err := env.Runner.Run(ctx, "kcarectl", "--info")
	if err != nil && len(out) == 0 {
		return kcareStatus{State: "not answering"}
	}
	act, st, k := ParseKernelCare(string(out))
	ks := kcareStatus{Answered: true, Registered: st != "", Active: act && (k == "" || sameKernel(k, running)), State: st, Kernel: k}
	if st == "" {
		ks.State = "not set up (no licence key yet)"
	}
	return ks
}

// LivePatchUpdate is the answer of server.livepatch_update: the live patching picture (unchanged fields) plus what the update
// really did.
type LivePatchUpdate struct {
	LivePatch
	Update KernelCareUpdate `json:"update"`
}

// KernelCareUpdate reports the provider's actual result. Confirmed is true only when KernelCare itself, asked again after the
// update, says patches are applied for the running kernel; a command that exited cleanly proves nothing more than that.
type KernelCareUpdate struct {
	CommandSucceeded bool   `json:"command_succeeded"`
	Output           string `json:"output"`       // what the client printed (secrets removed), as it said it
	StateBefore      string `json:"state_before"` // the client's own words
	StateAfter       string `json:"state_after"`
	Confirmed        bool   `json:"confirmed"`
	Kernel           string `json:"kernel,omitempty"` // the kernel the client says its patches are for
}

// The vendors' own documentation. These point at the vendors' sites; NimVor does not copy their instructions (they change),
// and the exact pages were not fetched from this review environment.
const (
	docsLivepatch  = "https://ubuntu.com/security/livepatch"
	docsKernelCare = "https://docs.tuxcare.com/"
	docsKpatch     = "https://docs.redhat.com/"
)

func registerLivePatch(r *actions.Registry, env *host.Env) {
	r.Register(actions.Action{Name: "server.livepatch", Description: "Live kernel patching: which service (KernelCare, Canonical Livepatch, kpatch) is installed, its status in nine states, whether it covers the running kernel, what can be set up, and the kernel and restart picture (running and installed kernels, kernel updates waiting, restart required / optional / not needed and why).", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		return ReadLivePatchWithKernel(ctx, env), nil
	}})
	r.Register(actions.Action{Name: "server.livepatch_enable", Mutating: true, Description: "Switch live kernel patching on (a job): hand the Ubuntu Pro token to the installed Canonical Livepatch client, or the licence key to the installed KernelCare client. NimVor never installs, downloads or removes a provider client; it refuses when the client is missing. The token or key is never logged.", Handler: func(ctx context.Context, p json.RawMessage) (any, error) {
		var in struct {
			Provider string `json:"provider"`
			Token    string `json:"token"`
		}
		if err := host.Decode(p, &in); err != nil {
			return nil, err
		}
		tok := strings.TrimSpace(in.Token)
		if !regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9_-]{7,127}$`).MatchString(tok) {
			return nil, actions.InvalidParams("token: letters, digits, - and _ only (8–128 characters)")
		}
		switch in.Provider {
		case "livepatch":
			if !isUbuntu(env) {
				return nil, actions.Conflict("Canonical Livepatch is for Ubuntu.")
			}
			if !env.Runner.Available("canonical-livepatch") {
				return nil, actions.Conflict("The Canonical Livepatch client is not installed. NimVor does not install it: install it by following Canonical's official instructions (" + docsLivepatch + "), then enable it here.")
			}
		case "kernelcare":
			if !env.Runner.Available("kcarectl") {
				return nil, actions.Conflict("KernelCare is not installed on this server. NimVor does not install it: follow TuxCare's official instructions (" + docsKernelCare + "), then register the key here.")
			}
		default:
			return nil, actions.InvalidParams("provider: kernelcare or livepatch")
		}
		j := env.Jobs.Start("server.livepatch_enable", "server:livepatch", func(ctx context.Context, log io.Writer) (any, error) {
			return nil, enableLivePatch(ctx, env, log, in.Provider, tok)
		})
		return map[string]any{"job_id": j.ID}, nil
	}})
	r.Register(actions.Action{Name: "server.livepatch_update", Mutating: true, Description: "Ask the installed, registered KernelCare client to fetch its newest patches now (they are also applied by KernelCare's own timer). Reports what the client printed and, asked again afterwards, whether KernelCare confirms patches applied for the running kernel. Refuses when KernelCare is not installed or not registered.", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		if !env.Runner.Available("kcarectl") {
			return nil, actions.Conflict("KernelCare is not installed on this server. NimVor does not install it: follow TuxCare's official instructions (" + docsKernelCare + ").")
		}
		running := ""
		if b, err := env.Root.ReadFile("/proc/sys/kernel/osrelease"); err == nil {
			running = strings.TrimSpace(string(b))
		}
		before := readKernelCare(ctx, env, running)
		if !before.Answered {
			return nil, actions.Conflict("KernelCare is installed but is not answering, so patches were not fetched.")
		}
		if !before.Registered {
			return nil, actions.Conflict("KernelCare is installed but no licence key is registered yet. Register the key first, then fetch patches.")
		}
		// The command has a fixed shape and no credential; its output is still filtered before it is shown or stored.
		out, err := env.Runner.Run(ctx, "kcarectl", "--update")
		if err != nil {
			return nil, actions.Failed("KernelCare reported an error while fetching its patches; nothing is assumed to have been applied.", host.Why(out, err))
		}
		after := readKernelCare(ctx, env, running)
		res := LivePatchUpdate{LivePatch: ReadLivePatch(ctx, env), Update: KernelCareUpdate{CommandSucceeded: true, Output: host.Output(out), StateBefore: before.State, StateAfter: after.State, Confirmed: after.Active, Kernel: after.Kernel}}
		return res, nil
	}})
}

func enableLivePatch(ctx context.Context, env *host.Env, log io.Writer, provider, token string) error {
	switch provider {
	case "livepatch":
		if !env.Runner.Available("canonical-livepatch") {
			return actions.Conflict("The Canonical Livepatch client is not installed; NimVor does not install it.")
		}
		fmt.Fprintln(log, "Enabling Livepatch with the token…")
		// The token is handed to the provider's own client as its argument and goes nowhere else: RunRedacted removes it from
		// everything that comes back (output, streamed output, errors), so it can reach neither the job log nor a log line.
		if out, err := execx.RunRedacted(ctx, env.Runner, "canonical-livepatch", []string{token}, execx.Opts{}, "enable", token); err != nil {
			fmt.Fprint(log, host.Output(out))
			return actions.Failed("Livepatch did not accept the token. Check it at https://ubuntu.com/pro/dashboard.", "")
		}
	case "kernelcare":
		fmt.Fprintln(log, "Registering the KernelCare key…")
		if out, err := execx.RunRedacted(ctx, env.Runner, "kcarectl", []string{token}, execx.Opts{}, "--register", token); err != nil {
			fmt.Fprint(log, host.Output(out))
			return actions.Failed("KernelCare did not accept the key.", "")
		}
		env.Runner.Run(ctx, "kcarectl", "--update")
	}
	st := ReadLivePatch(ctx, env)
	for _, p := range st.Providers {
		if p.ID == provider {
			fmt.Fprintf(log, "%s: %s (%s)\n", p.Label, p.State, p.StateLabel)
		}
	}
	fmt.Fprintln(log, "Done.")
	return nil
}
