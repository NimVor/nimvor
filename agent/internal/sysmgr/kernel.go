package sysmgr

import (
	"context"
	"errors"
	"fmt"
	"os/exec"
	"regexp"
	"sort"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/pkgs"
)

// Kernel and restart intelligence. Nothing here depends on a live patching provider, and nothing here restarts the server:
// it only reads the running kernel, the kernels installed, the updates waiting and the restart indicators of the operating
// system, and says whether a restart is required, optional or not needed, and why.

// kernelPkg matches the packages whose update installs a new kernel (not linux-base, which only holds tools).
var kernelPkg = regexp.MustCompile(`^(linux-image|linux-modules|linux-generic|linux-signed|linux-meta|kernel-core|kernel-modules|kernel-uek|kernel$|kernel-[0-9])`)

// IsKernelPackage reports whether a package is a kernel package.
func IsKernelPackage(name string) bool { return kernelPkg.MatchString(name) }

var (
	verToken   = regexp.MustCompile(`[0-9]+|[A-Za-z]+`)
	flavorTail = regexp.MustCompile(`^[0-9]+\.[0-9]+\.[0-9]+-[0-9]+(?:\.[0-9]+)*`)
	elTag      = regexp.MustCompile(`\.el[0-9]+(?:_[0-9]+)*`)
)

// CompareKernels orders kernel versions the way people read them: digit runs by value, letter runs by text, separators
// ignored ("6.8.0-60-generic" < "6.8.0-151-generic"; "5.14.0-427.13.1.el9_4" < "5.14.0-503.11.1.el9_5").
func CompareKernels(a, b string) int {
	x, y := verToken.FindAllString(a, -1), verToken.FindAllString(b, -1)
	for i := 0; i < len(x) && i < len(y); i++ {
		xn, yn := x[i][0] >= '0' && x[i][0] <= '9', y[i][0] >= '0' && y[i][0] <= '9'
		switch {
		case xn && yn:
			xs, ys := strings.TrimLeft(x[i], "0"), strings.TrimLeft(y[i], "0")
			if len(xs) != len(ys) {
				if len(xs) < len(ys) {
					return -1
				}
				return 1
			}
			if c := strings.Compare(xs, ys); c != 0 {
				return c
			}
		case xn != yn:
			if xn { // a number sorts after text at the same place
				return 1
			}
			return -1
		default:
			if c := strings.Compare(x[i], y[i]); c != 0 {
				return c
			}
		}
	}
	switch {
	case len(x) < len(y):
		return -1
	case len(x) > len(y):
		return 1
	}
	return 0
}

// KernelFlavor is what distinguishes kinds of kernel installed side by side ("-generic", "-aws", ".x86_64", "+debug"),
// without the release counter: only kernels of the running one's kind are compared with it.
func KernelFlavor(version string) string {
	rest := flavorTail.ReplaceAllString(version, "")
	return elTag.ReplaceAllString(rest, "")
}

// InstalledKernels lists the kernels in /boot (vmlinuz-<version>), the same place on Debian and Red Hat families.
func InstalledKernels(env *host.Env) []string {
	entries, err := env.Root.ReadDir("/boot")
	if err != nil {
		return nil
	}
	var out []string
	for _, e := range entries {
		n := e.Name()
		if !strings.HasPrefix(n, "vmlinuz-") || strings.Contains(n, "rescue") || strings.HasSuffix(n, ".hmac") {
			continue
		}
		out = append(out, strings.TrimPrefix(n, "vmlinuz-"))
	}
	sort.Slice(out, func(i, j int) bool { return CompareKernels(out[i], out[j]) < 0 })
	return out
}

// NewestOfKind is the newest installed kernel of the same kind as the running one (the newest of all when the running one
// is not among a known kind).
func NewestOfKind(installed []string, running string) string {
	flavor := KernelFlavor(running)
	best := ""
	for _, v := range installed {
		if running != "" && KernelFlavor(v) != flavor {
			continue
		}
		if best == "" || CompareKernels(v, best) > 0 {
			best = v
		}
	}
	return best
}

// KernelUpdate is a kernel package with an update waiting (downloaded from the repositories, not installed yet).
type KernelUpdate struct {
	Name     string `json:"name"`
	Current  string `json:"current"`
	New      string `json:"new"`
	Security bool   `json:"security"`
}

// KernelUpdates picks the kernel packages out of the pending updates.
func KernelUpdates(ups []pkgs.Upgrade) []KernelUpdate {
	out := []KernelUpdate{}
	for _, u := range ups {
		if IsKernelPackage(u.Name) {
			out = append(out, KernelUpdate{Name: u.Name, Current: u.Current, New: u.New, Security: u.Security})
		}
	}
	return out
}

// ---- restart indicators ------------------------------------------------------------------------------------------

// RebootIndicators are the signs the operating system itself gives that a restart is needed.
type RebootIndicators struct {
	FlagFile        bool     `json:"flag_file"`                  // Debian family: /run/reboot-required exists
	FlagPackages    []string `json:"flag_packages,omitempty"`    // ... and the packages that asked for it
	NeedsRestarting *bool    `json:"needs_restarting,omitempty"` // Red Hat family: `needs-restarting -r` (exit status 1: restart needed); nil when not read
}

// ReadRebootIndicators reads the indicators that suit this operating system. Nothing is assumed when an indicator cannot
// be read: it stays false or nil.
func ReadRebootIndicators(ctx context.Context, env *host.Env) RebootIndicators {
	var ind RebootIndicators
	for _, p := range []string{"/run/reboot-required", "/var/run/reboot-required"} {
		if env.Root.Exists(p) {
			ind.FlagFile = true
			if b, err := env.Root.ReadFile(p + ".pkgs"); err == nil {
				ind.FlagPackages = strings.Fields(string(b))
			}
			break
		}
	}
	if env.Platform.PackageManager() == "dnf" && env.Runner.Available("needs-restarting") {
		_, err := env.Runner.Run(ctx, "needs-restarting", "-r")
		var exit *exec.ExitError
		switch {
		case err == nil:
			ind.NeedsRestarting = False()
		case errors.As(err, &exit) && exit.ExitCode() == 1:
			ind.NeedsRestarting = True()
		}
	}
	return ind
}

// ---- the assessment ----------------------------------------------------------------------------------------------

// RebootReason is one reason a restart is wanted.
type RebootReason struct {
	Code string `json:"code"`
	Text string `json:"text"`
	// Kernel is true when the reason is the kernel alone (the only kind live patching can make optional).
	Kernel bool `json:"kernel"`
}

// RebootInput is everything the assessment is made from.
type RebootInput struct {
	Running         string
	NewestInstalled string
	Indicators      RebootIndicators
	PendingKernel   []KernelUpdate
	// LiveConfirmed: a live patching provider reports patches applied for the running kernel (patch_applied). Never a guess.
	LiveConfirmed bool
	Provider      string
}

// RebootAssessment says whether a restart is required, optional or not needed, and why.
type RebootAssessment struct {
	Level   string         `json:"level"` // none, optional or required
	Reasons []RebootReason `json:"reasons"`
	Info    []string       `json:"info,omitempty"`
	// KernelBehind: a newer kernel of the running one's kind is installed than the one running.
	KernelBehind       bool             `json:"kernel_behind"`
	LivePatchConfirmed bool             `json:"live_patch_confirmed"`
	Provider           string           `json:"provider,omitempty"`
	Indicators         RebootIndicators `json:"indicators"`
}

// Restart levels.
const (
	RebootNone     = "none"
	RebootOptional = "optional"
	RebootRequired = "required"
)

// AssessReboot decides. A restart is only "optional" when every reason is the kernel and a live patching provider has
// confirmed patches for the running kernel. Any other reason, and any reason whose cause is not known, makes it required:
// live patching closes kernel security holes, it does not replace a restart.
func AssessReboot(in RebootInput) RebootAssessment {
	a := RebootAssessment{Reasons: []RebootReason{}, Indicators: in.Indicators, LivePatchConfirmed: in.LiveConfirmed, Provider: in.Provider}
	a.KernelBehind = in.Running != "" && in.NewestInstalled != "" && CompareKernels(in.NewestInstalled, in.Running) > 0
	if a.KernelBehind {
		a.Reasons = append(a.Reasons, RebootReason{Code: "kernel_not_running", Kernel: true, Text: fmt.Sprintf("A newer kernel (%s) is installed; the server is still running %s.", in.NewestInstalled, in.Running)})
	}
	if in.Indicators.FlagFile {
		var other []string
		kernelFlag := false
		for _, p := range in.Indicators.FlagPackages {
			if IsKernelPackage(p) || p == "linux-base" {
				kernelFlag = true
			} else {
				other = append(other, p)
			}
		}
		switch {
		case len(in.Indicators.FlagPackages) == 0:
			a.Reasons = append(a.Reasons, RebootReason{Code: "unknown_cause", Text: "The system asks for a restart but does not say which package needs it, so it cannot be treated as the kernel alone."})
		case len(other) > 0:
			a.Reasons = append(a.Reasons, RebootReason{Code: "package_restart", Text: "These packages were updated and need a restart: " + strings.Join(other, ", ") + "."})
		}
		if kernelFlag && !a.KernelBehind {
			a.Reasons = append(a.Reasons, RebootReason{Code: "kernel_package_updated", Kernel: true, Text: "A kernel package was updated and the system flags a restart."})
		}
	}
	if is(in.Indicators.NeedsRestarting, true) {
		// needs-restarting -r reports only that core packages changed; the exit status does not say which, so the kernel
		// being behind is not enough to call it the only reason.
		a.Reasons = append(a.Reasons, RebootReason{Code: "needs_restarting", Text: "needs-restarting reports that core components were updated and a restart is required."})
	}
	for _, r := range a.Reasons {
		if !r.Kernel {
			a.Level = RebootRequired
		}
	}
	switch {
	case len(a.Reasons) == 0:
		a.Level = RebootNone
	case a.Level == RebootRequired:
	case in.LiveConfirmed:
		a.Level = RebootOptional
	default:
		a.Level = RebootRequired
	}
	if in.LiveConfirmed {
		a.Info = append(a.Info, "Live patching applies the security fixes of kernel updates to the running kernel. It does not replace a restart: the new kernel, and any other update that needs one, is only used after one.")
	}
	if len(in.PendingKernel) > 0 {
		names := make([]string, 0, len(in.PendingKernel))
		for _, u := range in.PendingKernel {
			names = append(names, u.Name)
		}
		a.Info = append(a.Info, "Kernel updates are waiting to be installed ("+strings.Join(names, ", ")+"); installing them will make a restart necessary to use them.")
	}
	return a
}

// KernelStatus is the kernel and restart picture of the server.
type KernelStatus struct {
	Running         string           `json:"running"`
	Installed       []string         `json:"installed"`
	NewestInstalled string           `json:"newest_installed"`
	PendingUpdates  []KernelUpdate   `json:"pending_updates"`
	UpdatesKnown    bool             `json:"updates_known"` // false when the update list could not be read
	Reboot          RebootAssessment `json:"reboot"`
}

// ReadKernelStatus gathers it. confirmed and provider come from the live patching state (patch_applied only).
func ReadKernelStatus(ctx context.Context, env *host.Env, running string, confirmed bool, provider string) KernelStatus {
	ks := KernelStatus{Running: running, Installed: InstalledKernels(env), PendingUpdates: []KernelUpdate{}}
	if ks.Installed == nil {
		ks.Installed = []string{}
	}
	ks.NewestInstalled = NewestOfKind(ks.Installed, running)
	if pkgs.Available(env) {
		if ups, err := pkgs.Updates(ctx, env); err == nil {
			ks.PendingUpdates, ks.UpdatesKnown = KernelUpdates(ups), true
		}
	}
	ks.Reboot = AssessReboot(RebootInput{Running: running, NewestInstalled: ks.NewestInstalled, Indicators: ReadRebootIndicators(ctx, env), PendingKernel: ks.PendingUpdates, LiveConfirmed: confirmed, Provider: provider})
	return ks
}
