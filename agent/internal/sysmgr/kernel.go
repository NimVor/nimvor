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

// ---- the kernel inventory ----------------------------------------------------------------------------------------

// A kernel counts as installed and bootable only when the package database says it is installed AND its image (and its
// initial ramdisk) is in /boot. Neither source alone is enough: /boot can hold a leftover image of a removed kernel (an older
// one, or an unrelated one copied there), and the package database can list a kernel whose image is gone. When the package
// database cannot be used the /boot files are shown, marked as unconfirmed, and nothing built on them is called confirmed.

// BootKernel is one kernel found.
type BootKernel struct {
	Version string `json:"version"`
	Package bool   `json:"package"` // the package database lists it as installed
	Image   bool   `json:"image"`   // vmlinuz-<version> is in /boot
	Initrd  bool   `json:"initrd"`  // initrd.img-<version> (Debian family) or initramfs-<version>.img (Red Hat family) is in /boot
	// Bootable: it can be started: installed (or, with no package database, present) with its image and ramdisk.
	Bootable bool `json:"bootable"`
}

// KernelInventory is what was found.
type KernelInventory struct {
	Kernels []BootKernel `json:"kernels"`
	// Source: "packages+boot" (confirmed by the package database), "boot_only" (the package database could not be used, so the
	// /boot files are unconfirmed) or "none".
	Source    string   `json:"source"`
	Confirmed bool     `json:"confirmed"`
	Notes     []string `json:"notes"`
}

// Bootable lists the versions that can be started.
func (k KernelInventory) Bootable() []string {
	var out []string
	for _, c := range k.Kernels {
		if c.Bootable {
			out = append(out, c.Version)
		}
	}
	return out
}

var (
	// kernelVersionName is what a kernel version looks like in a file name ("6.8.0-151-generic", "5.14.0-427.13.1.el9_4.x86_64").
	kernelVersionName = regexp.MustCompile(`^[0-9]+\.[0-9]+(?:\.[0-9]+)?[-.+_0-9A-Za-z]*$`)
	// junkSuffix marks files that sit next to a kernel image but are not one.
	junkSuffix = regexp.MustCompile(`\.(hmac|old|bak|orig|sig|signed|efi|rpmsave|rpmnew|rpmorig|dpkg-[a-z]+|ucf-[a-z]+|swp|tmp)$`)
)

// bootImages reads /boot: version -> (image, initrd). Rescue images, signature and checksum files and anything whose name is not
// a kernel version are skipped.
func bootImages(env *host.Env) map[string]*BootKernel {
	out := map[string]*BootKernel{}
	entries, err := env.Root.ReadDir("/boot")
	if err != nil {
		return out
	}
	get := func(v string) *BootKernel {
		if out[v] == nil {
			out[v] = &BootKernel{Version: v}
		}
		return out[v]
	}
	for _, e := range entries {
		n := e.Name()
		if strings.HasPrefix(n, ".") || strings.Contains(n, "rescue") || junkSuffix.MatchString(n) {
			continue
		}
		switch {
		case strings.HasPrefix(n, "vmlinuz-"):
			if v := strings.TrimPrefix(n, "vmlinuz-"); kernelVersionName.MatchString(v) {
				get(v).Image = true
			}
		case strings.HasPrefix(n, "initrd.img-"):
			if v := strings.TrimPrefix(n, "initrd.img-"); kernelVersionName.MatchString(v) {
				get(v).Initrd = true
			}
		case strings.HasPrefix(n, "initramfs-") && strings.HasSuffix(n, ".img"):
			if v := strings.TrimSuffix(strings.TrimPrefix(n, "initramfs-"), ".img"); kernelVersionName.MatchString(v) {
				get(v).Initrd = true
			}
		}
	}
	return out
}

// ParseDpkgKernels reads `dpkg-query -W -f='${Package}\t${db:Status-Abbrev}\t${Version}\n'` for the kernel image packages. Only
// packages in the installed state ("ii") count: "rc" (removed, configuration left) and "iU" (unpacked, not configured) are listed
// by dpkg-query too and are not kernels that can be booted. The version is the package name's, which is what `uname -r` shows.
func ParseDpkgKernels(out string) []string {
	var vs []string
	seen := map[string]bool{}
	for _, line := range strings.Split(out, "\n") {
		f := strings.Split(line, "\t")
		if len(f) < 2 || strings.TrimSpace(f[1]) != "ii" {
			continue
		}
		name := f[0]
		v := ""
		switch {
		case strings.HasPrefix(name, "linux-image-unsigned-"):
			v = strings.TrimPrefix(name, "linux-image-unsigned-")
		case strings.HasPrefix(name, "linux-image-"):
			v = strings.TrimPrefix(name, "linux-image-")
		}
		if v != "" && kernelVersionName.MatchString(v) && !seen[v] {
			seen[v] = true
			vs = append(vs, v)
		}
	}
	return vs
}

// ParseRPMKernels reads `rpm -q kernel-core kernel --qf '%{VERSION}-%{RELEASE}.%{ARCH}\n'`. A package that is not installed is
// reported by rpm as a sentence, which is not a version and is skipped. (Format of the version string: not verified on a Red Hat
// family host in this review.)
func ParseRPMKernels(out string) []string {
	var vs []string
	seen := map[string]bool{}
	for _, line := range strings.Split(out, "\n") {
		v := strings.TrimSpace(line)
		if v != "" && !strings.Contains(v, " ") && kernelVersionName.MatchString(v) && !seen[v] {
			seen[v] = true
			vs = append(vs, v)
		}
	}
	return vs
}

// kernelPackages asks the package database. known is false when it could not be used or listed no kernel at all (a kernel that
// is not a package, or a kernel package this code does not recognise): then the /boot files stand alone, unconfirmed.
func kernelPackages(ctx context.Context, env *host.Env) (versions []string, known bool) {
	switch env.Platform.PackageManager() {
	case "apt":
		if !env.Runner.Available("dpkg-query") {
			return nil, false
		}
		// dpkg-query exits 1 when one of the patterns matches nothing, but still prints the ones that do: read the output either way.
		out, _ := env.Runner.Run(ctx, "dpkg-query", "-W", `-f=${Package}\t${db:Status-Abbrev}\t${Version}\n`, "--", "linux-image-[0-9]*", "linux-image-unsigned-[0-9]*")
		versions = ParseDpkgKernels(string(out))
	case "dnf":
		if !env.Runner.Available("rpm") {
			return nil, false
		}
		out, _ := env.Runner.Run(ctx, "rpm", "-q", "kernel-core", "kernel", "--qf", `%{VERSION}-%{RELEASE}.%{ARCH}\n`)
		versions = ParseRPMKernels(string(out))
	default:
		return nil, false
	}
	return versions, len(versions) > 0
}

// ReadKernelInventory combines /boot and the package database.
func ReadKernelInventory(ctx context.Context, env *host.Env) KernelInventory {
	inv := KernelInventory{Kernels: []BootKernel{}, Notes: []string{}}
	boot := bootImages(env)
	pkgv, known := kernelPackages(ctx, env)
	pkg := map[string]bool{}
	for _, v := range pkgv {
		pkg[v] = true
	}
	all := map[string]*BootKernel{}
	for v, k := range boot {
		c := *k
		all[v] = &c
	}
	for v := range pkg {
		if all[v] == nil {
			all[v] = &BootKernel{Version: v}
		}
		all[v].Package = true
	}
	switch {
	case known:
		inv.Source, inv.Confirmed = "packages+boot", true
	case len(boot) > 0:
		inv.Source = "boot_only"
		inv.Notes = append(inv.Notes, "The package database could not confirm any kernel, so the kernel files in /boot are shown unconfirmed: one of them may be a leftover of a removed kernel.")
	default:
		inv.Source = "none"
	}
	for _, k := range all {
		switch {
		case known:
			k.Bootable = k.Package && k.Image && k.Initrd
			switch {
			case k.Package && !k.Image:
				inv.Notes = append(inv.Notes, fmt.Sprintf("Kernel %s is installed as a package but its image is missing from /boot, so it is not counted as the newest bootable kernel.", k.Version))
			case k.Package && k.Image && !k.Initrd:
				inv.Notes = append(inv.Notes, fmt.Sprintf("Kernel %s has no initial ramdisk in /boot, so it is not counted as bootable.", k.Version))
			case !k.Package && k.Image:
				inv.Notes = append(inv.Notes, fmt.Sprintf("/boot holds an image for kernel %s that no installed package provides (a leftover, or a kernel installed by hand); it is ignored.", k.Version))
			}
		default:
			k.Bootable = k.Image && k.Initrd
		}
		inv.Kernels = append(inv.Kernels, *k)
	}
	sort.Slice(inv.Kernels, func(i, j int) bool { return CompareKernels(inv.Kernels[i].Version, inv.Kernels[j].Version) < 0 })
	sort.Strings(inv.Notes)
	return inv
}

// NewestOfKind is the newest bootable kernel of the same kind as the running one. When the running kernel is unknown, all kinds
// are compared; when no bootable kernel of its kind exists the result is empty, never another kind's.
func NewestOfKind(versions []string, running string) string {
	flavor := KernelFlavor(running)
	best := ""
	for _, v := range versions {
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
	// Sources says, for the operating system's own signs, whether each could be read, so that "nothing flagged" is never
	// mistaken for "checked and nothing needed" when the sign does not exist on this server.
	Sources []IndicatorSource `json:"sources"`
	// OtherCausesChecked: at least one sign that covers causes other than the kernel (libraries, the init system, firmware...)
	// could be read. When false, a kernel-only picture cannot be called complete.
	OtherCausesChecked bool `json:"other_causes_checked"`
}

// IndicatorSource is one sign of a needed restart and whether it could be read here.
type IndicatorSource struct {
	Name    string `json:"name"`
	Checked bool   `json:"checked"`
	Caveat  string `json:"caveat,omitempty"`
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
	ind.Sources = []IndicatorSource{}
	switch env.Platform.PackageManager() {
	case "dnf":
		src := IndicatorSource{Name: "needs-restarting -r"}
		switch {
		case !env.Runner.Available("needs-restarting"):
			src.Caveat = "needs-restarting is not installed (it comes with dnf-utils / yum-utils), so restarts needed for reasons other than the kernel cannot be detected on this server."
		default:
			_, err := env.Runner.Run(ctx, "needs-restarting", "-r")
			var exit *exec.ExitError
			switch {
			case err == nil:
				ind.NeedsRestarting, src.Checked = False(), true
			case errors.As(err, &exit) && exit.ExitCode() == 1:
				ind.NeedsRestarting, src.Checked = True(), true
			default:
				src.Caveat = "needs-restarting could not be run or gave an answer that is not understood, so restarts needed for reasons other than the kernel are unknown."
			}
		}
		ind.Sources = append(ind.Sources, src)
		ind.OtherCausesChecked = src.Checked
	default:
		src := IndicatorSource{Name: "/run/reboot-required"}
		switch {
		case ind.FlagFile:
			src.Checked = true
		case !env.Runner.Available("dpkg-query"):
			src.Caveat = "The package tools could not be read, so it is not known whether this server writes /run/reboot-required."
		default:
			// The file is written by update-notifier-common's hooks; a server without it never creates the file, so a missing
			// file proves nothing there (plain Debian and minimal images).
			out, _ := env.Runner.Run(ctx, "dpkg-query", "-W", `-f=${db:Status-Abbrev}`, "--", "update-notifier-common")
			if strings.TrimSpace(string(out)) == "ii" {
				src.Checked = true
			} else {
				src.Caveat = "update-notifier-common is not installed, so this server never writes /run/reboot-required and restarts needed for reasons other than the kernel cannot be detected."
			}
		}
		ind.Sources = append(ind.Sources, src)
		ind.OtherCausesChecked = src.Checked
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
	// Caveats: signs of a needed restart that could not be read here, so the picture may be incomplete.
	Caveats []string `json:"caveats"`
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
	a := RebootAssessment{Reasons: []RebootReason{}, Caveats: []string{}, Indicators: in.Indicators, LivePatchConfirmed: in.LiveConfirmed, Provider: in.Provider}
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
	allKernel := len(a.Reasons) > 0
	for _, r := range a.Reasons {
		if !r.Kernel {
			allKernel = false
		}
	}
	if allKernel && !in.Indicators.OtherCausesChecked {
		// A kernel-only picture is only trusted when something able to see the other causes was read. Otherwise the cause of the
		// restart is not fully known, and an unknown cause is never classed as optional.
		a.Reasons = append(a.Reasons, RebootReason{Code: "other_causes_unknown", Text: "Restarts needed for reasons other than the kernel cannot be detected on this server, so the kernel cannot be assumed to be the only reason."})
	}
	for _, c := range in.Indicators.Sources {
		if !c.Checked && c.Caveat != "" {
			a.Caveats = append(a.Caveats, c.Caveat)
		}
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
	Installed       []string         `json:"installed"` // bootable kernels
	Inventory       KernelInventory  `json:"inventory"`
	NewestInstalled string           `json:"newest_installed"`
	PendingUpdates  []KernelUpdate   `json:"pending_updates"`
	UpdatesKnown    bool             `json:"updates_known"` // false when the update list could not be read
	Reboot          RebootAssessment `json:"reboot"`
}

// ReadKernelStatus gathers it. confirmed and provider come from the live patching state (patch_applied only).
func ReadKernelStatus(ctx context.Context, env *host.Env, running string, confirmed bool, provider string) KernelStatus {
	inv := ReadKernelInventory(ctx, env)
	ks := KernelStatus{Running: running, Inventory: inv, Installed: inv.Bootable(), PendingUpdates: []KernelUpdate{}}
	if ks.Installed == nil {
		ks.Installed = []string{}
	}
	if running != "" && inv.Confirmed {
		found := false
		for _, c := range inv.Kernels {
			if c.Version == running && c.Package {
				found = true
			}
		}
		if !found {
			ks.Inventory.Notes = append(ks.Inventory.Notes, "The running kernel "+running+" is not provided by an installed package (removed, or installed by hand).")
		}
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
