package sysmgr

import (
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

func TestParseKernelCare(t *testing.T) {
	act, st, k := ParseKernelCare("kpatch-state: patch is applied\nkpatch-for: Linux version 5.15.0-91-generic (buildd@x)\nkpatch-build-time: Tue Jan\n")
	if !act || st != "patch is applied" || k != "5.15.0-91-generic" {
		t.Errorf("%v %q %q", act, st, k)
	}
	if act, _, _ := ParseKernelCare("kpatch-state: unsupported kernel\n"); act {
		t.Error("an unsupported kernel is not covered")
	}
	if act, _, _ := ParseKernelCare("kpatch-state: patch is not applied\n"); act {
		t.Error("'not applied' is not covered")
	}
}

func TestParseLivepatch(t *testing.T) {
	act, st, k := ParseLivepatch("last check: 3 minutes ago\nkernel: 6.8.0-45.45-generic\nserver check-in: succeeded\npatch state: ✓ all applicable livepatch modules inserted\npatch version: 106.1\n")
	if !act || k != "6.8.0-45.45-generic" || !strings.Contains(st, "inserted") {
		t.Errorf("%v %q %q", act, st, k)
	}
	if act, st, _ := ParseLivepatch("Client is not enabled. Run 'canonical-livepatch enable <token>'\n"); act || !strings.Contains(st, "not set up") {
		t.Errorf("not enabled: %v %q", act, st)
	}
	if act, _, _ := ParseLivepatch("kernel: 6.8.0-45.45-generic\npatch state: ✗ kernel not supported\n"); act {
		t.Error("an unsupported kernel is not covered")
	}
}

func TestParseKpatchAndKernelOnly(t *testing.T) {
	if act, _ := ParseKpatch("Loaded patch modules:\nkpatch_5_14 [enabled]\n\nInstalled patch modules:\nkpatch_5_14 (5.14.0-1)\n"); !act {
		t.Error("an enabled module is active")
	}
	if act, _ := ParseKpatch("Loaded patch modules:\n\nInstalled patch modules:\nkpatch_5_14 (5.14.0-1)\n"); act {
		t.Error("an installed module that is not loaded is not active")
	}
	if !KernelOnly([]string{"linux-image-6.8.0-151-generic", "linux-base"}) || KernelOnly([]string{"linux-image-6.8.0-151-generic", "libc6"}) || KernelOnly(nil) {
		t.Error("kernel-only detection")
	}
	if !sameKernel("6.8.0-45.45-generic", "6.8.0-45-generic") || sameKernel("6.8.0-46.46-generic", "6.8.0-45-generic") || sameKernel("", "6.8.0-45-generic") {
		t.Error("kernel version comparison")
	}
}

func lpHost(t *testing.T, kernel string, respond func(id string, a []string) (string, error, bool)) (*testhost.Host, *actions.Registry) {
	h := testhost.New(t)
	os.MkdirAll(filepath.Join(h.Base, "proc/sys/kernel"), 0o755)
	os.WriteFile(filepath.Join(h.Base, "proc/sys/kernel/osrelease"), []byte(kernel+"\n"), 0o644)
	os.WriteFile(filepath.Join(h.Base, "etc/os-release"), []byte("ID=ubuntu\n"), 0o644)
	h.Respond = respond
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	return h, r
}

func TestLivePatchCoverageFollowsTheRunningKernel(t *testing.T) {
	_, r := lpHost(t, "6.8.0-45-generic", func(id string, a []string) (string, error, bool) {
		if id == "canonical-livepatch" {
			return "kernel: 6.8.0-45.45-generic\npatch state: ✓ all applicable livepatch modules inserted\n", nil, true
		}
		return "", nil, false
	})
	res, err := call(t, r, "server.livepatch", `{}`)
	if err != nil {
		t.Fatal(err)
	}
	lp := res.(LivePatch)
	if !lp.Covered || lp.Provider != "livepatch" {
		t.Fatalf("%+v", lp)
	}
	// The same service, but for another kernel than the one running: not covered.
	_, r = lpHost(t, "6.8.0-60-generic", func(id string, a []string) (string, error, bool) {
		if id == "canonical-livepatch" {
			return "kernel: 6.8.0-45.45-generic\npatch state: ✓ all applicable livepatch modules inserted\n", nil, true
		}
		return "", nil, false
	})
	res, _ = call(t, r, "server.livepatch", `{}`)
	if res.(LivePatch).Covered {
		t.Fatalf("patches for another kernel do not cover this one: %+v", res)
	}
}

func TestEnableLivepatchNeverLogsTheTokenAndChecksIt(t *testing.T) {
	const token = "abcd1234efgh5678ijkl"
	var ran []string
	h, r := lpHost(t, "6.8.0-45-generic", func(id string, a []string) (string, error, bool) {
		ran = append(ran, id+" "+strings.Join(a, " "))
		if id == "canonical-livepatch" && len(a) == 2 {
			return "error: invalid token " + token + "\n", errors.New("exit status 1"), true
		}
		return "", nil, false
	})
	for _, bad := range []string{`{"provider":"livepatch","token":"short"}`, `{"provider":"livepatch","token":"a b c d e f g h"}`, `{"provider":"livepatch","token":"--force-me-now"}`, `{"provider":"livepatch","token":"x;rm -rf /;yyyy"}`, `{"provider":"nope","token":"abcd1234efgh5678"}`} {
		if _, err := call(t, r, "server.livepatch_enable", bad); err == nil {
			t.Errorf("accepted %s", bad)
		}
	}
	res, err := call(t, r, "server.livepatch_enable", `{"provider":"livepatch","token":"`+token+`"}`)
	if err != nil {
		t.Fatal(err)
	}
	j, log := wait(t, h, res)
	if j.Status != "failed" {
		t.Fatalf("a refused token fails the job: %+v", j)
	}
	if strings.Contains(log, token) {
		t.Errorf("the token is in the job log:\n%s", log)
	}
}

func flagRestartForKernel(t *testing.T, h *testhost.Host) {
	t.Helper()
	os.MkdirAll(filepath.Join(h.Base, "run"), 0o755)
	os.MkdirAll(filepath.Join(h.Base, "boot"), 0o755)
	os.WriteFile(filepath.Join(h.Base, "run/reboot-required"), nil, 0o644)
	os.WriteFile(filepath.Join(h.Base, "run/reboot-required.pkgs"), []byte("linux-image-6.8.0-151-generic\nlinux-base\n"), 0o644)
	for _, k := range []string{"6.8.0-45-generic", "6.8.0-151-generic"} {
		os.WriteFile(filepath.Join(h.Base, "boot", "vmlinuz-"+k), nil, 0o644)
	}
}

// What the page shows: the provider's nine-state status, with everything NimVor did not read marked as such.
func TestProvidersCarryAStateAndSayWhatWasNotRead(t *testing.T) {
	h, r := lpHost(t, "6.8.0-45-generic", func(id string, a []string) (string, error, bool) {
		if id == "canonical-livepatch" {
			return "kernel: 6.8.0-45.45-generic\npatch state: ✓ all applicable livepatch modules inserted\n", nil, true
		}
		return "", nil, false
	})
	flagRestartForKernel(t, h)
	res, err := call(t, r, "server.livepatch", `{}`)
	if err != nil {
		t.Fatal(err)
	}
	lp := res.(LivePatch)
	byID := map[string]LiveProvider{}
	for _, p := range lp.Providers {
		byID[p.ID] = p
	}
	cl := byID["livepatch"]
	if cl.StateCode != StatePatchApplied || cl.StateLabel != "Patch applied" || cl.StateExplain == "" {
		t.Errorf("%+v", cl)
	}
	// Everything that needs the provider's own words is listed as not read; none of it is shown as a value.
	for _, want := range []string{"client_version", "last_check", "last_patch", "cves", "unapplied_updates", "registered", "connection"} {
		found := false
		for _, u := range cl.Unverified {
			found = found || u == want
		}
		if !found {
			t.Errorf("%s is not marked as unverified: %v", want, cl.Unverified)
		}
	}
	if cl.ClientVersion != "" || cl.LastCheck != "" || cl.LastPatch != "" || len(cl.CVEs) != 0 {
		t.Errorf("a field NimVor does not read is empty, not invented: %+v", cl)
	}
	if lp.Kernel == nil || lp.Kernel.Running != "6.8.0-45-generic" || lp.Kernel.NewestInstalled != "6.8.0-151-generic" || lp.Kernel.Reboot.Level != RebootOptional {
		t.Fatalf("confirmed patches for the running kernel make the kernel restart optional: %+v", lp.Kernel)
	}
}

func TestAnInstalledProviderWithNoConfirmationNeverMakesARestartOptional(t *testing.T) {
	h, r := lpHost(t, "6.8.0-45-generic", func(id string, a []string) (string, error, bool) {
		if id == "canonical-livepatch" {
			return "something this version of NimVor does not understand\n", nil, true
		}
		return "", nil, false
	})
	flagRestartForKernel(t, h)
	res, _ := call(t, r, "server.livepatch", `{}`)
	lp := res.(LivePatch)
	var cl LiveProvider
	for _, p := range lp.Providers {
		if p.ID == "livepatch" {
			cl = p
		}
	}
	if cl.StateCode != "" || cl.Active || lp.Covered || !strings.Contains(cl.StateLabel, "not confirmed") {
		t.Errorf("nothing was confirmed, so nothing is claimed: %+v covered=%v", cl, lp.Covered)
	}
	if lp.Kernel.Reboot.Level != RebootRequired || lp.Kernel.Reboot.LivePatchConfirmed {
		t.Errorf("%+v", lp.Kernel.Reboot)
	}
}

func TestPatchesForAnotherKernelDoNotCountAsProtection(t *testing.T) {
	h, r := lpHost(t, "6.8.0-60-generic", func(id string, a []string) (string, error, bool) {
		if id == "canonical-livepatch" {
			return "kernel: 6.8.0-45.45-generic\npatch state: ✓ all applicable livepatch modules inserted\n", nil, true
		}
		return "", nil, false
	})
	flagRestartForKernel(t, h)
	res, _ := call(t, r, "server.livepatch", `{}`)
	lp := res.(LivePatch)
	if lp.Covered || lp.Kernel.Reboot.Level != RebootRequired {
		t.Errorf("%+v", lp.Kernel.Reboot)
	}
}
