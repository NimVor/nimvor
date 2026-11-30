package sysmgr

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"regexp"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/actions"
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
	CanSetUp  bool   `json:"can_set_up"` // NimVor can switch it on here (Livepatch on Ubuntu with snapd; KernelCare once installed)
	SetUpHint string `json:"set_up_hint,omitempty"`
}

// LivePatch is the state of live patching on this server.
type LivePatch struct {
	Running   string         `json:"running_kernel"`
	Covered   bool           `json:"covered"`  // a service is applying patches for the running kernel
	Provider  string         `json:"provider"` // the one that is
	Providers []LiveProvider `json:"providers"`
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
		lp.Providers = append(lp.Providers, p)
		if p.Active && !lp.Covered {
			lp.Covered, lp.Provider = true, p.ID
		}
	}
	// KernelCare
	kc := LiveProvider{ID: "kernelcare", Label: "KernelCare (TuxCare)", Installed: env.Runner.Available("kcarectl")}
	if kc.Installed {
		out, err := env.Runner.Run(ctx, "kcarectl", "--info")
		kc.CanSetUp = true
		if err != nil && len(out) == 0 {
			kc.State = "not answering"
		} else {
			act, st, k := ParseKernelCare(string(out))
			kc.Active, kc.State, kc.Kernel = act && (k == "" || sameKernel(k, lp.Running)), st, k
			if st == "" {
				kc.State = "not set up (no licence key yet)"
			}
		}
	} else {
		kc.SetUpHint = "Install KernelCare with TuxCare's installer (see their documentation), then come back here to register the key."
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
	case isUbuntu(env) && env.Runner.Available("snap"):
		cl.CanSetUp = true
		cl.SetUpHint = "Needs an Ubuntu Pro token (free for personal use on up to five machines): https://ubuntu.com/pro"
	default:
		cl.SetUpHint = "Only on Ubuntu with snapd."
	}
	add(cl)
	// kpatch
	kp := LiveProvider{ID: "kpatch", Label: "kpatch (Red Hat family)", Installed: env.Runner.Available("kpatch")}
	if kp.Installed {
		out, _ := env.Runner.Run(ctx, "kpatch", "list")
		kp.Active, kp.State = ParseKpatch(string(out))
		kp.Detail = "Patch modules come from your distribution's subscription; NimVor only reports them."
	}
	add(kp)
	return lp
}

func registerLivePatch(r *actions.Registry, env *host.Env) {
	r.Register(actions.Action{Name: "server.livepatch", Description: "Live kernel patching: which service (KernelCare, Canonical Livepatch, kpatch) is installed, whether it covers the running kernel, and what can be set up.", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		return ReadLivePatch(ctx, env), nil
	}})
	r.Register(actions.Action{Name: "server.livepatch_enable", Mutating: true, Description: "Switch live kernel patching on (a job): Canonical Livepatch is installed (snap) and enabled with the Ubuntu Pro token; for KernelCare the licence key is registered. The token or key is never logged.", Handler: func(ctx context.Context, p json.RawMessage) (any, error) {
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
			if !env.Runner.Available("canonical-livepatch") && !env.Runner.Available("snap") {
				return nil, actions.Conflict("snapd is not installed, so Canonical's Livepatch client cannot be installed.")
			}
		case "kernelcare":
			if !env.Runner.Available("kcarectl") {
				return nil, actions.Conflict("KernelCare is not installed on this server. Install it with TuxCare's installer first.")
			}
		default:
			return nil, actions.InvalidParams("provider: kernelcare or livepatch")
		}
		j := env.Jobs.Start("server.livepatch_enable", "server:livepatch", func(ctx context.Context, log io.Writer) (any, error) {
			return nil, enableLivePatch(ctx, env, log, in.Provider, tok)
		})
		return map[string]any{"job_id": j.ID}, nil
	}})
	r.Register(actions.Action{Name: "server.livepatch_update", Mutating: true, Description: "Fetch and apply the newest KernelCare patches now (they are also applied by KernelCare's own timer).", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		if !env.Runner.Available("kcarectl") {
			return nil, actions.Conflict("KernelCare is not installed on this server.")
		}
		out, err := env.Runner.Run(ctx, "kcarectl", "--update")
		if err != nil {
			return nil, actions.Failed("KernelCare could not update its patches.", host.Output(out))
		}
		return ReadLivePatch(ctx, env), nil
	}})
}

func enableLivePatch(ctx context.Context, env *host.Env, log io.Writer, provider, token string) error {
	switch provider {
	case "livepatch":
		if !env.Runner.Available("canonical-livepatch") {
			fmt.Fprintln(log, "Installing Canonical's Livepatch client (snap install canonical-livepatch)…")
			if out, err := env.Runner.Run(ctx, "snap", "install", "canonical-livepatch"); err != nil {
				fmt.Fprint(log, host.Output(out))
				return actions.Failed("The Livepatch client could not be installed.", "")
			}
		}
		fmt.Fprintln(log, "Enabling Livepatch with the token…")
		if out, err := env.Runner.Run(ctx, "canonical-livepatch", "enable", token); err != nil {
			// The token is never in the output we keep.
			fmt.Fprint(log, strings.ReplaceAll(host.Output(out), token, "[token]"))
			return actions.Failed("Livepatch did not accept the token. Check it at https://ubuntu.com/pro/dashboard.", "")
		}
	case "kernelcare":
		fmt.Fprintln(log, "Registering the KernelCare key…")
		if out, err := env.Runner.Run(ctx, "kcarectl", "--register", token); err != nil {
			fmt.Fprint(log, strings.ReplaceAll(host.Output(out), token, "[key]"))
			return actions.Failed("KernelCare did not accept the key.", "")
		}
		env.Runner.Run(ctx, "kcarectl", "--update")
	}
	st := ReadLivePatch(ctx, env)
	for _, p := range st.Providers {
		if p.ID == provider {
			fmt.Fprintf(log, "%s: %s\n", p.Label, p.State)
		}
	}
	fmt.Fprintln(log, "Done.")
	return nil
}
