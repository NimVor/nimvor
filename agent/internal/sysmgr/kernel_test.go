package sysmgr

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/pkgs"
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

func TestInstalledKernelsFromBoot(t *testing.T) {
	h := testhost.New(t)
	bootWith(t, h, "vmlinuz-6.8.0-60-generic", "vmlinuz-6.8.0-151-generic", ".vmlinuz-6.8.0-151-generic.hmac", "vmlinuz-0-rescue-abc123", "initrd.img-6.8.0-151-generic", "config-6.8.0-151-generic", "vmlinuz-5.14.0-427.13.1.el9_4.x86_64")
	got := strings.Join(InstalledKernels(h.Env), ",")
	if got != "5.14.0-427.13.1.el9_4.x86_64,6.8.0-60-generic,6.8.0-151-generic" {
		t.Errorf("%s", got)
	}
	if InstalledKernels(testhost.New(t).Env) != nil {
		t.Error("no /boot: nothing is invented")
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
	in := RebootInput{Running: "6.8.0-60-generic", NewestInstalled: "6.8.0-151-generic", Indicators: RebootIndicators{FlagFile: true, FlagPackages: []string{"linux-image-6.8.0-151-generic", "linux-base"}}}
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
	a := AssessReboot(RebootInput{Running: "6.8.0-151-generic", NewestInstalled: "6.8.0-151-generic", Indicators: RebootIndicators{FlagFile: true, FlagPackages: []string{"linux-base"}}})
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
	bootWith(t, h, "vmlinuz-6.8.0-60-generic", "vmlinuz-6.8.0-151-generic")
	ks := ReadKernelStatus(context.Background(), h.Env, "6.8.0-60-generic", false, "")
	if ks.NewestInstalled != "6.8.0-151-generic" || ks.Reboot.Level != RebootRequired || !ks.Reboot.KernelBehind {
		t.Errorf("%+v", ks)
	}
	ks = ReadKernelStatus(context.Background(), h.Env, "6.8.0-60-generic", true, "livepatch")
	if ks.Reboot.Level != RebootOptional {
		t.Errorf("%+v", ks.Reboot)
	}
}
