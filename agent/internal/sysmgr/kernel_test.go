package sysmgr

import (
	"context"
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/pkgs"
	"github.com/NimVor/nimvor/agent/internal/platform"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

func TestCompareKernelsAndFlavours(t *testing.T) {
	for _, c := range []struct {
		a, b string
		want int
	}{
		{"6.8.0-60-generic", "6.8.0-151-generic", -1},
		{"6.8.0-151-generic", "6.8.0-60-generic", 1},
		{"6.8.0-151-generic", "6.8.0-151-generic", 0},
		{"6.8.0-9-generic", "6.8.0-10-generic", -1},
		{"5.14.0-427.13.1.el9_4.x86_64", "5.14.0-503.11.1.el9_5.x86_64", -1},
		{"5.14.0-503.11.1.el9_5.x86_64", "5.14.0-503.9.1.el9_5.x86_64", 1},
		{"6.1.0-13-amd64", "6.1.0-13-amd64", 0},
	} {
		if got := CompareKernels(c.a, c.b); got != c.want {
			t.Errorf("%s vs %s: %d, want %d", c.a, c.b, got, c.want)
		}
	}
	if KernelFlavor("6.8.0-60-generic") != "-generic" || KernelFlavor("6.8.0-1015-aws") != "-aws" {
		t.Error("Ubuntu flavours")
	}
	if KernelFlavor("5.14.0-427.13.1.el9_4.x86_64") != KernelFlavor("5.14.0-503.11.1.el9_5.x86_64") || KernelFlavor("5.14.0-427.13.1.el9_4.x86_64") != ".x86_64" {
		t.Errorf("a Red Hat z-stream is not a different flavour: %q", KernelFlavor("5.14.0-427.13.1.el9_4.x86_64"))
	}
	if NewestOfKind([]string{"6.8.0-60-generic", "6.8.0-151-generic", "6.8.0-1015-aws", "6.9.0-1-lowlatency"}, "6.8.0-60-generic") != "6.8.0-151-generic" {
		t.Error("only kernels of the running kind are compared")
	}
}

func bootWith(t *testing.T, h *testhost.Host, names ...string) {
	t.Helper()
	os.MkdirAll(filepath.Join(h.Base, "boot"), 0o755)
	for _, n := range names {
		os.WriteFile(filepath.Join(h.Base, "boot", n), nil, 0o644)
	}
}

// dpkgListing is what dpkg-query prints (real format, checked on Ubuntu 24.04): removed-with-config ("rc") and
// unpacked-not-configured ("iU") packages are listed beside installed ("ii") ones.
const dpkgListing = "linux-image-6.8.0-60-generic\tii \t6.8.0-60.63\n" +
	"linux-image-6.8.0-151-generic\tii \t6.8.0-151.161\n" +
	"linux-image-6.8.0-31-generic\trc \t6.8.0-31.31\n" +
	"linux-image-6.9.0-1-generic\tiU \t6.9.0-1\n" +
	"linux-image-unsigned-6.8.0-1015-aws\tii \t6.8.0-1015.16\n"

func inventoryHost(t *testing.T, dpkg string, files ...string) *testhost.Host {
	h := testhost.New(t)
	os.WriteFile(filepath.Join(h.Base, "etc/os-release"), []byte("ID=ubuntu\n"), 0o644)
	h.Respond = func(id string, a []string) (string, error, bool) {
		if id == "dpkg-query" {
			if dpkg == "" {
				return "", errors.New("exit status 1"), true
			}
			// dpkg-query exits 1 when one pattern matches nothing but still prints the others.
			return dpkg, errors.New("exit status 1"), true
		}
		return "", nil, false
	}
	bootWith(t, h, files...)
	return h
}

func versionsOf(inv KernelInventory) string { return strings.Join(inv.Bootable(), ",") }

func TestInventoryNeedsThePackageAndTheImage(t *testing.T) {
	// 151 and 60 installed with images; 31 removed (rc) but its image is left; 9.1 half-installed (iU) with an image;
	// the AWS kernel is installed but its image is missing.
	h := inventoryHost(t, dpkgListing,
		"vmlinuz-6.8.0-60-generic", "initrd.img-6.8.0-60-generic",
		"vmlinuz-6.8.0-151-generic", "initrd.img-6.8.0-151-generic",
		"vmlinuz-6.8.0-31-generic", "initrd.img-6.8.0-31-generic",
		"vmlinuz-6.9.0-1-generic", "initrd.img-6.9.0-1-generic")
	inv := ReadKernelInventory(context.Background(), h.Env)
	if inv.Source != "packages+boot" || !inv.Confirmed {
		t.Fatalf("%+v", inv)
	}
	if got := versionsOf(inv); got != "6.8.0-60-generic,6.8.0-151-generic" {
		t.Errorf("only installed kernels with an image are bootable: %s", got)
	}
	notes := strings.Join(inv.Notes, "\n")
	for _, want := range []string{"6.8.0-1015-aws is installed as a package but its image is missing", "6.8.0-31-generic that no installed package provides", "6.9.0-1-generic that no installed package provides"} {
		if !strings.Contains(notes, want) {
			t.Errorf("missing note %q in:\n%s", want, notes)
		}
	}
}

func TestInventoryMissingImagesAndRamdisks(t *testing.T) {
	h := inventoryHost(t, "linux-image-6.8.0-151-generic\tii \t1\nlinux-image-6.8.0-60-generic\tii \t1\n", "vmlinuz-6.8.0-60-generic", "initrd.img-6.8.0-60-generic", "vmlinuz-6.8.0-151-generic")
	inv := ReadKernelInventory(context.Background(), h.Env)
	if got := versionsOf(inv); got != "6.8.0-60-generic" {
		t.Errorf("a kernel without its ramdisk is not bootable: %s", got)
	}
	if !strings.Contains(strings.Join(inv.Notes, " "), "no initial ramdisk") {
		t.Errorf("%v", inv.Notes)
	}
	ks := ReadKernelStatus(context.Background(), h.Env, "6.8.0-60-generic", false, "")
	if ks.NewestInstalled != "6.8.0-60-generic" || ks.Reboot.KernelBehind {
		t.Errorf("an unbootable newer kernel must not make the running one look old: %+v", ks)
	}
	// Nothing in /boot at all.
	h2 := inventoryHost(t, "linux-image-6.8.0-151-generic\tii \t1\n")
	if len(ReadKernelInventory(context.Background(), h2.Env).Bootable()) != 0 {
		t.Error("an installed package with no image is not bootable")
	}
}

func TestInventoryRescueKernelsAndStrayFilesAreIgnored(t *testing.T) {
	h := inventoryHost(t, "", "vmlinuz-6.8.0-60-generic", "initrd.img-6.8.0-60-generic",
		"vmlinuz-0-rescue-0123456789abcdef", "initramfs-0-rescue-0123456789abcdef.img",
		".vmlinuz-6.8.0-60-generic.hmac", "vmlinuz-6.8.0-60-generic.old", "vmlinuz-6.9.9-1-generic.dpkg-new", "vmlinuz-6.9.9-1-generic.sig",
		"vmlinuz-latest", "vmlinuz", "config-6.8.0-60-generic", "System.map-6.8.0-60-generic")
	inv := ReadKernelInventory(context.Background(), h.Env)
	if got := versionsOf(inv); got != "6.8.0-60-generic" || len(inv.Kernels) != 1 {
		t.Errorf("%s %+v", got, inv.Kernels)
	}
}

func TestInventoryMultipleVersionsAndFlavorsPickTheRunningKind(t *testing.T) {
	listing := "linux-image-6.8.0-60-generic\tii \t1\nlinux-image-6.8.0-151-generic\tii \t1\nlinux-image-6.8.0-1015-aws\tii \t1\nlinux-image-6.9.0-1-lowlatency\tii \t1\n"
	var files []string
	for _, v := range []string{"6.8.0-60-generic", "6.8.0-151-generic", "6.8.0-1015-aws", "6.9.0-1-lowlatency"} {
		files = append(files, "vmlinuz-"+v, "initrd.img-"+v)
	}
	h := inventoryHost(t, listing, files...)
	for running, want := range map[string]string{"6.8.0-60-generic": "6.8.0-151-generic", "6.8.0-1015-aws": "6.8.0-1015-aws", "6.9.0-1-lowlatency": "6.9.0-1-lowlatency"} {
		ks := ReadKernelStatus(context.Background(), h.Env, running, false, "")
		if ks.NewestInstalled != want {
			t.Errorf("running %s: newest of its kind %q, want %q", running, ks.NewestInstalled, want)
		}
	}
	// A kernel of another kind is never reported as the newer one.
	ks := ReadKernelStatus(context.Background(), h.Env, "6.8.0-151-generic", false, "")
	if ks.Reboot.KernelBehind || ks.Reboot.Level != RebootNone {
		t.Errorf("the lowlatency 6.9 kernel must not make the generic 6.8.0-151 look behind: %+v", ks.Reboot)
	}
	// Running a kernel that has no installed package is said, not hidden.
	ks = ReadKernelStatus(context.Background(), h.Env, "6.5.0-9-generic", false, "")
	if !strings.Contains(strings.Join(ks.Inventory.Notes, " "), "running kernel 6.5.0-9-generic is not provided") {
		t.Errorf("%v", ks.Inventory.Notes)
	}
}

func TestInventoryWithoutAPackageListingIsUnconfirmed(t *testing.T) {
	h := inventoryHost(t, "", "vmlinuz-6.8.0-60-generic", "initrd.img-6.8.0-60-generic", "vmlinuz-6.8.0-151-generic", "initrd.img-6.8.0-151-generic")
	inv := ReadKernelInventory(context.Background(), h.Env)
	if inv.Source != "boot_only" || inv.Confirmed || versionsOf(inv) != "6.8.0-60-generic,6.8.0-151-generic" || len(inv.Notes) == 0 {
		t.Errorf("%+v", inv)
	}
	if inv := ReadKernelInventory(context.Background(), testhost.New(t).Env); inv.Source != "none" || len(inv.Kernels) != 0 {
		t.Errorf("nothing is invented: %+v", inv)
	}
}

func TestParseKernelPackageListings(t *testing.T) {
	if got := strings.Join(ParseDpkgKernels(dpkgListing), ","); got != "6.8.0-60-generic,6.8.0-151-generic,6.8.0-1015-aws" {
		t.Errorf("%s", got)
	}
	rpm := "5.14.0-427.13.1.el9_4.x86_64\npackage kernel is not installed\n5.14.0-427.13.1.el9_4.x86_64\n"
	if got := strings.Join(ParseRPMKernels(rpm), ","); got != "5.14.0-427.13.1.el9_4.x86_64" {
		t.Errorf("%s", got)
	}
}

func TestKernelUpdatesAreOnlyKernelPackages(t *testing.T) {
	got := KernelUpdates([]pkgs.Upgrade{{Name: "linux-image-6.8.0-151-generic", Current: "6.8.0-60", New: "6.8.0-151", Security: true}, {Name: "linux-base", New: "4.5"}, {Name: "libc6", New: "2.39"}, {Name: "kernel-core", New: "5.14.0-503"}, {Name: "kernel-tools", New: "5.14.0-503"}, {Name: "linux-modules-extra-6.8.0-151-generic"}})
	var names []string
	for _, u := range got {
		names = append(names, u.Name)
	}
	if strings.Join(names, ",") != "linux-image-6.8.0-151-generic,kernel-core,linux-modules-extra-6.8.0-151-generic" || !got[0].Security {
		t.Errorf("%v", names)
	}
}

func reasons(a RebootAssessment) string {
	var c []string
	for _, r := range a.Reasons {
		c = append(c, r.Code)
	}
	return strings.Join(c, ",")
}

func TestRebootNoneWhenNothingAsksForIt(t *testing.T) {
	a := AssessReboot(RebootInput{Running: "6.8.0-151-generic", NewestInstalled: "6.8.0-151-generic"})
	if a.Level != RebootNone || len(a.Reasons) != 0 || a.KernelBehind {
		t.Errorf("%+v", a)
	}
	// An update waiting is information, not a restart.
	a = AssessReboot(RebootInput{Running: "6.8.0-151-generic", NewestInstalled: "6.8.0-151-generic", PendingKernel: []KernelUpdate{{Name: "linux-image-generic"}}})
	if a.Level != RebootNone || len(a.Info) != 1 || !strings.Contains(a.Info[0], "waiting to be installed") {
		t.Errorf("%+v", a)
	}
}

func TestRebootIsRequiredForAKernelBehindUnlessALivePatchIsConfirmed(t *testing.T) {
	in := RebootInput{Running: "6.8.0-60-generic", NewestInstalled: "6.8.0-151-generic", Indicators: RebootIndicators{FlagFile: true, OtherCausesChecked: true, FlagPackages: []string{"linux-image-6.8.0-151-generic", "linux-base"}}}
	a := AssessReboot(in)
	if a.Level != RebootRequired || !a.KernelBehind || reasons(a) != "kernel_not_running" {
		t.Errorf("no provider confirmed: %s %s", a.Level, reasons(a))
	}
	in.LiveConfirmed, in.Provider = true, "kernelcare"
	a = AssessReboot(in)
	if a.Level != RebootOptional || a.Provider != "kernelcare" || len(a.Info) == 0 || !strings.Contains(a.Info[0], "does not replace a restart") {
		t.Errorf("a confirmed live patch makes a kernel-only restart optional: %+v", a)
	}
}

func TestLivePatchNeverMakesOtherRestartReasonsOptional(t *testing.T) {
	base := RebootInput{Running: "6.8.0-60-generic", NewestInstalled: "6.8.0-151-generic", LiveConfirmed: true, Provider: "livepatch"}
	for name, ind := range map[string]RebootIndicators{
		"another package":      {FlagFile: true, FlagPackages: []string{"linux-image-6.8.0-151-generic", "libc6"}},
		"cause not stated":     {FlagFile: true},
		"needs-restarting yes": {NeedsRestarting: True()},
	} {
		in := base
		in.Indicators = ind
		if a := AssessReboot(in); a.Level != RebootRequired {
			t.Errorf("%s: %s (%s)", name, a.Level, reasons(a))
		}
	}
	// libc alone, with nothing about the kernel: required, and said.
	a := AssessReboot(RebootInput{Running: "6.8.0-151-generic", NewestInstalled: "6.8.0-151-generic", LiveConfirmed: true, Indicators: RebootIndicators{FlagFile: true, FlagPackages: []string{"libc6"}}})
	if a.Level != RebootRequired || reasons(a) != "package_restart" || !strings.Contains(a.Reasons[0].Text, "libc6") {
		t.Errorf("%+v", a)
	}
	// needs-restarting says no: that alone is not a reason.
	if a := AssessReboot(RebootInput{Running: "5.14.0-503.1.el9_5.x86_64", NewestInstalled: "5.14.0-503.1.el9_5.x86_64", Indicators: RebootIndicators{NeedsRestarting: False()}}); a.Level != RebootNone {
		t.Errorf("%+v", a)
	}
}

func TestAKernelPackageFlagWithTheNewKernelAlreadyRunningIsStillReported(t *testing.T) {
	a := AssessReboot(RebootInput{Running: "6.8.0-151-generic", NewestInstalled: "6.8.0-151-generic", Indicators: RebootIndicators{FlagFile: true, OtherCausesChecked: true, FlagPackages: []string{"linux-base"}}})
	if a.Level != RebootRequired || reasons(a) != "kernel_package_updated" {
		t.Errorf("%s %s", a.Level, reasons(a))
	}
}

func TestRebootIndicatorsPerOperatingSystem(t *testing.T) {
	h := testhost.New(t)
	os.MkdirAll(filepath.Join(h.Base, "run"), 0o755)
	os.WriteFile(filepath.Join(h.Base, "run/reboot-required"), []byte("*** System restart required ***\n"), 0o644)
	os.WriteFile(filepath.Join(h.Base, "run/reboot-required.pkgs"), []byte("linux-image-6.8.0-151-generic\nlinux-base\n"), 0o644)
	ind := ReadRebootIndicators(context.Background(), h.Env)
	if !ind.FlagFile || len(ind.FlagPackages) != 2 {
		t.Errorf("%+v", ind)
	}
	if ReadRebootIndicators(context.Background(), testhost.New(t).Env).FlagFile {
		t.Error("no flag file: no flag")
	}
}

func TestKernelStatusWithAFakeHost(t *testing.T) {
	h := testhost.New(t)
	os.MkdirAll(filepath.Join(h.Base, "run"), 0o755)
	os.WriteFile(filepath.Join(h.Base, "run/reboot-required"), nil, 0o644)
	os.WriteFile(filepath.Join(h.Base, "run/reboot-required.pkgs"), []byte("linux-image-6.8.0-151-generic\n"), 0o644)
	bootWith(t, h, "vmlinuz-6.8.0-60-generic", "initrd.img-6.8.0-60-generic", "vmlinuz-6.8.0-151-generic", "initrd.img-6.8.0-151-generic")
	ks := ReadKernelStatus(context.Background(), h.Env, "6.8.0-60-generic", false, "")
	if ks.NewestInstalled != "6.8.0-151-generic" || ks.Reboot.Level != RebootRequired || !ks.Reboot.KernelBehind {
		t.Errorf("%+v", ks)
	}
	ks = ReadKernelStatus(context.Background(), h.Env, "6.8.0-60-generic", true, "livepatch")
	if ks.Reboot.Level != RebootOptional {
		t.Errorf("%+v", ks.Reboot)
	}
}

func TestAKernelOnlyPictureNeedsSomethingThatCanSeeOtherCauses(t *testing.T) {
	// No sign that covers other causes could be read: even with a confirmed live patch the restart is required, and it says why.
	in := RebootInput{Running: "6.8.0-60-generic", NewestInstalled: "6.8.0-151-generic", LiveConfirmed: true, Provider: "livepatch",
		Indicators: RebootIndicators{Sources: []IndicatorSource{{Name: "/run/reboot-required", Caveat: "update-notifier-common is not installed."}}}}
	a := AssessReboot(in)
	if a.Level != RebootRequired || reasons(a) != "kernel_not_running,other_causes_unknown" || len(a.Caveats) != 1 {
		t.Errorf("%s %s %v", a.Level, reasons(a), a.Caveats)
	}
	// When something could see them, and found nothing else, the kernel really is the only reason.
	in.Indicators = RebootIndicators{OtherCausesChecked: true, Sources: []IndicatorSource{{Name: "/run/reboot-required", Checked: true}}}
	if a := AssessReboot(in); a.Level != RebootOptional || len(a.Caveats) != 0 {
		t.Errorf("%s %s", a.Level, reasons(a))
	}
	// Nothing flagged and nothing checkable is "none", but the caveat is carried so it is not read as "checked".
	a = AssessReboot(RebootInput{Running: "6.8.0-151-generic", NewestInstalled: "6.8.0-151-generic", Indicators: RebootIndicators{Sources: []IndicatorSource{{Name: "needs-restarting -r", Caveat: "needs-restarting is not installed."}}}})
	if a.Level != RebootNone || len(a.Caveats) != 1 {
		t.Errorf("%+v", a)
	}
}

func TestSeveralRebootReasonsAreAllReportedAndNeverOptional(t *testing.T) {
	a := AssessReboot(RebootInput{Running: "6.8.0-60-generic", NewestInstalled: "6.8.0-151-generic", LiveConfirmed: true, Provider: "livepatch",
		Indicators: RebootIndicators{FlagFile: true, OtherCausesChecked: true, FlagPackages: []string{"linux-image-6.8.0-151-generic", "libc6", "systemd"}}})
	if a.Level != RebootRequired || reasons(a) != "kernel_not_running,package_restart" || !strings.Contains(a.Reasons[1].Text, "libc6, systemd") {
		t.Errorf("%s %s", a.Level, reasons(a))
	}
	// RHEL family: kernel behind plus needs-restarting.
	a = AssessReboot(RebootInput{Running: "5.14.0-427.13.1.el9_4.x86_64", NewestInstalled: "5.14.0-503.1.el9_5.x86_64", LiveConfirmed: true, Provider: "kernelcare",
		Indicators: RebootIndicators{NeedsRestarting: True(), OtherCausesChecked: true}})
	if a.Level != RebootRequired || reasons(a) != "kernel_not_running,needs_restarting" {
		t.Errorf("%s %s", a.Level, reasons(a))
	}
}

func osHost(t *testing.T, osrelease string, respond func(id string, a []string) (string, error, bool)) *testhost.Host {
	h := testhost.New(t)
	os.WriteFile(filepath.Join(h.Base, "etc/os-release"), []byte(osrelease), 0o644)
	h.Env.Platform = platform.Detect(h.Env.Root)
	h.Respond = respond
	return h
}

func TestIndicatorSourcesOnTheDebianFamily(t *testing.T) {
	for _, os := range []string{"ID=ubuntu\nID_LIKE=debian\n", "ID=debian\n"} {
		// update-notifier-common installed: the flag file is a working sign even when it does not exist yet.
		h := osHost(t, os, func(id string, a []string) (string, error, bool) {
			if id == "dpkg-query" {
				return "ii", nil, true
			}
			return "", nil, false
		})
		ind := ReadRebootIndicators(context.Background(), h.Env)
		if !ind.OtherCausesChecked || len(ind.Sources) != 1 || !ind.Sources[0].Checked {
			t.Errorf("%s with the helper: %+v", os, ind)
		}
		// Not installed (plain Debian, minimal images): a missing file proves nothing.
		h = osHost(t, os, func(id string, a []string) (string, error, bool) {
			if id == "dpkg-query" {
				return "", errors.New("exit status 1"), true
			}
			return "", nil, false
		})
		ind = ReadRebootIndicators(context.Background(), h.Env)
		if ind.OtherCausesChecked || ind.Sources[0].Checked || !strings.Contains(ind.Sources[0].Caveat, "update-notifier-common is not installed") {
			t.Errorf("%s without the helper: %+v", os, ind)
		}
	}
}

func TestIndicatorSourcesOnTheRedHatFamily(t *testing.T) {
	for _, os := range []string{"ID=\"almalinux\"\nID_LIKE=\"rhel centos fedora\"\nVERSION_ID=\"9.4\"\n", "ID=\"rocky\"\nID_LIKE=\"rhel centos fedora\"\nVERSION_ID=\"9.4\"\n", "ID=\"rhel\"\nVERSION_ID=\"9.4\"\n"} {
		run := func(err error) *testhost.Host {
			return osHost(t, os, func(id string, a []string) (string, error, bool) {
				if id == "needs-restarting" {
					return "", err, true
				}
				return "", nil, false
			})
		}
		if ind := ReadRebootIndicators(context.Background(), run(nil).Env); ind.NeedsRestarting == nil || *ind.NeedsRestarting || !ind.OtherCausesChecked {
			t.Errorf("exit 0 is no restart needed: %+v", ind)
		}
		// Exit status 1 (a real exit error) means a restart is needed.
		if ind := ReadRebootIndicators(context.Background(), run(exec.Command("false").Run()).Env); ind.NeedsRestarting == nil || !*ind.NeedsRestarting || !ind.OtherCausesChecked {
			t.Errorf("exit 1 is a restart needed: %+v", ind)
		}
		// Any other failure must stay unknown, not "no".
		ind := ReadRebootIndicators(context.Background(), run(errors.New("boom")).Env)
		if ind.NeedsRestarting != nil || ind.OtherCausesChecked || !strings.Contains(ind.Sources[0].Caveat, "not understood") {
			t.Errorf("a failure is unknown: %+v", ind)
		}
		// needs-restarting not installed.
		h := osHost(t, os, nil)
		h.Runner.Unavailable["needs-restarting"] = true
		ind = ReadRebootIndicators(context.Background(), h.Env)
		if ind.OtherCausesChecked || !strings.Contains(ind.Sources[0].Caveat, "dnf-utils") {
			t.Errorf("not installed: %+v", ind)
		}
	}
}
