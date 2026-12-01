package sysmgr

import (
	"errors"
	"os"
	"path/filepath"
	"regexp"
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
		os.WriteFile(filepath.Join(h.Base, "boot", "initrd.img-"+k), nil, 0o644)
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

func TestProcessListHiddenReadsTheMountInEffect(t *testing.T) {
	for _, c := range []struct {
		name, mounts string
		want         string // "hidden", "visible" or "unknown"
	}{
		{"plain", "proc /proc proc rw,nosuid,nodev,noexec,relatime 0 0\n", "visible"},
		{"hidepid 2", "proc /proc proc rw,nosuid,hidepid=2,gid=999 0 0\n", "hidden"},
		{"hidepid invisible", "proc /proc proc rw,hidepid=invisible 0 0\n", "hidden"},
		{"hidepid 1", "proc /proc proc rw,hidepid=1 0 0\n", "hidden"},
		{"hidepid 0 is off", "proc /proc proc rw,hidepid=0 0 0\n", "visible"},
		{"the last mount wins", "proc /proc proc rw,hidepid=2 0 0\nproc /proc proc rw 0 0\n", "visible"},
		{"another proc mount is not /proc", "proc /run/x/proc proc rw,hidepid=2 0 0\n", "unknown"},
		{"nothing readable", "", "unknown"},
	} {
		got := "unknown"
		if v := ProcessListHidden(c.mounts); v != nil {
			got = map[bool]string{true: "hidden", false: "visible"}[*v]
		}
		if got != c.want {
			t.Errorf("%s: %s, want %s", c.name, got, c.want)
		}
	}
}

// Nothing is claimed that was not verified: every provider says how the credential is passed and whether that was confirmed.
func TestProvidersSayHowTheyGetACredentialAndWhatIsNotVerified(t *testing.T) {
	h, r := lpHost(t, "6.8.0-45-generic", func(id string, a []string) (string, error, bool) { return "", nil, false })
	os.WriteFile(filepath.Join(h.Base, "proc/mounts"), []byte("proc /proc proc rw 0 0\n"), 0o644)
	res, _ := call(t, r, "server.livepatch", `{}`)
	lp := res.(LivePatch)
	for _, p := range lp.Providers {
		c := p.Credential
		switch p.ID {
		case "livepatch", "kernelcare":
			if c.Method != "argument" || c.Verified || !strings.Contains(c.Detail, "not verified") {
				t.Errorf("%s: nothing about a safer way may be claimed: %+v", p.ID, c)
			}
		case "kpatch":
			if c.Method != "none" || !strings.Contains(c.Detail, "no credential") {
				t.Errorf("kpatch: %+v", c)
			}
		}
	}
	if lp.Credentials == nil || lp.Credentials.ProcessListHidden == nil || *lp.Credentials.ProcessListHidden {
		t.Fatalf("/proc without hidepid: %+v", lp.Credentials)
	}
	joined := strings.Join(lp.Credentials.Notes, " ")
	if !strings.Contains(joined, "every account on this server can read") || !strings.Contains(joined, "does not claim a credential is protected from root-level inspection") {
		t.Errorf("%s", joined)
	}
}

func TestSameKernelOnTheRedHatFamilyComparesTheWholeRelease(t *testing.T) {
	if sameKernel("5.14.0-427.13.1.el9_4.x86_64", "5.14.0-427.20.1.el9_4.x86_64") {
		t.Error("two different Red Hat family kernels were treated as one")
	}
	if !sameKernel("5.14.0-427.13.1.el9_4", "5.14.0-427.13.1.el9_4.x86_64") || sameKernel("5.14.0-427.13.1.el9_4.x86_64", "5.14.0-503.1.el9_5.x86_64") {
		t.Error("the same release, with or without the architecture")
	}
}

func provider(lp LivePatch, id string) LiveProvider {
	for _, p := range lp.Providers {
		if p.ID == id {
			return p
		}
	}
	return LiveProvider{}
}

// A provider that is installed but gives no usable status is never reported as protecting the server.
func TestMissingProviderStatusIsNeverProtection(t *testing.T) {
	for name, c := range map[string]struct {
		id, out string
		err     error
	}{
		"livepatch client prints nothing":  {"canonical-livepatch", "", nil},
		"livepatch client fails":           {"canonical-livepatch", "", errors.New("exit status 1")},
		"kernelcare prints nothing":        {"kcarectl", "", nil},
		"kernelcare fails with no output":  {"kcarectl", "", errors.New("exit status 1")},
		"kernelcare says no patch applied": {"kcarectl", "kpatch-state: patch is not applied\nkpatch-for: Linux version 6.8.0-45-generic\n", nil},
	} {
		h, r := lpHost(t, "6.8.0-45-generic", func(id string, a []string) (string, error, bool) {
			if id == c.id {
				return c.out, c.err, true
			}
			return "", nil, false
		})
		flagRestartForKernel(t, h)
		res, err := call(t, r, "server.livepatch", `{}`)
		if err != nil {
			t.Fatal(name, err)
		}
		lp := res.(LivePatch)
		p := provider(lp, map[string]string{"canonical-livepatch": "livepatch", "kcarectl": "kernelcare"}[c.id])
		if !p.Installed || p.Active || p.StateCode.Protecting() || lp.Covered || lp.Kernel.Reboot.LivePatchConfirmed || lp.Kernel.Reboot.Level != RebootRequired {
			t.Errorf("%s: %+v covered=%v reboot=%+v", name, p, lp.Covered, lp.Kernel.Reboot)
		}
		if p.StateLabel == "" || strings.Contains(strings.ToLower(p.StateLabel), "applied") && !strings.Contains(strings.ToLower(p.StateLabel), "not") {
			t.Errorf("%s: the state must not read as protection: %q", name, p.StateLabel)
		}
	}
}

func TestKernelCarePatchForAnotherKernelIsNotProtection(t *testing.T) {
	h, r := lpHost(t, "6.8.0-60-generic", func(id string, a []string) (string, error, bool) {
		if id == "kcarectl" {
			return "kpatch-state: patch is applied\nkpatch-for: Linux version 6.8.0-45-generic\n", nil, true
		}
		return "", nil, false
	})
	flagRestartForKernel(t, h)
	res, _ := call(t, r, "server.livepatch", `{}`)
	lp := res.(LivePatch)
	if p := provider(lp, "kernelcare"); p.Active || lp.Covered || lp.Kernel.Reboot.Level != RebootRequired || lp.Kernel.Reboot.LivePatchConfirmed {
		t.Errorf("%+v covered=%v %+v", p, lp.Covered, lp.Kernel.Reboot)
	}
	// And for the kernel actually running, it is.
	_, r2 := lpHost(t, "6.8.0-45-generic", func(id string, a []string) (string, error, bool) {
		if id == "kcarectl" {
			return "kpatch-state: patch is applied\nkpatch-for: Linux version 6.8.0-45-generic\n", nil, true
		}
		return "", nil, false
	})
	res, _ = call(t, r2, "server.livepatch", `{}`)
	if lp := res.(LivePatch); !lp.Covered || lp.Provider != "kernelcare" {
		t.Errorf("%+v", lp)
	}
}

// NimVor never installs, downloads or removes a provider's client: a missing client gets instructions and a link, and no
// action runs a package or snap command.
func TestAMissingClientGetsInstructionsAndNeverAnInstall(t *testing.T) {
	h, r := lpHost(t, "6.8.0-45-generic", nil)
	h.Runner.Unavailable["canonical-livepatch"], h.Runner.Unavailable["kcarectl"], h.Runner.Unavailable["kpatch"] = true, true, true
	res, err := call(t, r, "server.livepatch", `{}`)
	if err != nil {
		t.Fatal(err)
	}
	lp := res.(LivePatch)
	for id, docs := range map[string]string{"livepatch": docsLivepatch, "kernelcare": docsKernelCare, "kpatch": docsKpatch} {
		p := provider(lp, id)
		if p.Installed || p.CanSetUp || p.DocsURL != docs || !strings.Contains(p.SetUpHint, "does not install") || p.StateCode != StateNotInstalled {
			t.Errorf("%s: %+v", id, p)
		}
	}
	for _, body := range []string{`{"provider":"livepatch","token":"abcd1234efgh5678"}`, `{"provider":"kernelcare","token":"abcd1234efgh5678"}`} {
		_, err := call(t, r, "server.livepatch_enable", body)
		if err == nil || !strings.Contains(err.Error(), "does not install") {
			t.Errorf("enabling without the client must be refused with instructions: %v", err)
		}
	}
	if _, err := call(t, r, "server.livepatch_update", `{}`); err == nil {
		t.Error("updating KernelCare without it must be refused")
	}
	assertNoInstallCalls(t, h)
}

func assertNoInstallCalls(t *testing.T, h *testhost.Host) {
	t.Helper()
	for _, c := range h.Runner.Calls {
		f := strings.Fields(c)
		if len(f) == 0 {
			continue
		}
		bad := f[0] == "snap" || f[0] == "curl" || f[0] == "wget" || f[0] == "sh" || f[0] == "bash"
		if (f[0] == "apt-get" || f[0] == "apt" || f[0] == "dnf" || f[0] == "yum" || f[0] == "rpm" || f[0] == "dpkg") && strings.Contains(c, "livepatch") ||
			strings.Contains(c, "kernelcare") || strings.Contains(c, "kpatch-patch") || strings.Contains(c, "canonical-livepatch install") {
			bad = true
		}
		if bad {
			t.Errorf("a provider client must never be installed or removed by NimVor: %q", c)
		}
	}
}

func TestEnablingAndStatusChecksNeverInstallAnything(t *testing.T) {
	h, r := lpHost(t, "6.8.0-45-generic", func(id string, a []string) (string, error, bool) {
		if id == "canonical-livepatch" || id == "kcarectl" {
			return "kernel: 6.8.0-45.45-generic\n", nil, true
		}
		return "", nil, false
	})
	for _, body := range []string{`{"provider":"livepatch","token":"abcd1234efgh5678"}`, `{"provider":"kernelcare","token":"abcd1234efgh5678"}`} {
		res, err := call(t, r, "server.livepatch_enable", body)
		if err != nil {
			t.Fatal(err)
		}
		wait(t, h, res)
	}
	call(t, r, "server.livepatch", `{}`)
	call(t, r, "server.livepatch_update", `{}`)
	assertNoInstallCalls(t, h)
	if !h.Runner.Called("canonical-livepatch enable abcd1234efgh5678") || !h.Runner.Called("kcarectl --register abcd1234efgh5678") {
		t.Errorf("the installed clients are still handed the credential: %v", h.Runner.Calls)
	}
}

// A guard over the source: nothing in the agent names a command that installs, downloads, upgrades or removes a provider
// client. (Detecting, registering and reading status are the only things allowed.)
func TestNoSourceInstallsOrRemovesAProviderClient(t *testing.T) {
	provider := regexp.MustCompile(`(?i)canonical-livepatch|kcarectl|kernelcare|kcare|kpatch|"snap"|snap\s+install`)
	verb := regexp.MustCompile(`(?i)"(un)?install"|"remove"|"refresh"|"upgrade"|"--uninstall"|"--auto-update"|snap\s+(install|remove|refresh)|"snap"`)
	skip := map[string]bool{"livepatch_test.go": true, "execx_test.go": true}
	err := filepath.Walk("..", func(p string, info os.FileInfo, err error) error {
		if err != nil || info.IsDir() || !strings.HasSuffix(p, ".go") || skip[filepath.Base(p)] {
			return err
		}
		b, _ := os.ReadFile(p)
		for i, l := range strings.Split(string(b), "\n") {
			t2 := strings.TrimSpace(l)
			if strings.HasPrefix(t2, "//") || strings.Contains(l, "does not install") || strings.Contains(l, "never install") || strings.Contains(l, "NimVor does not") {
				continue
			}
			if provider.MatchString(l) && verb.MatchString(l) {
				t.Errorf("%s:%d: %s", p, i+1, t2)
			}
		}
		return nil
	})
	if err != nil {
		t.Fatal(err)
	}
}

// ---- "Update patches now" (KernelCare) ----

func kcareUpdateHost(t *testing.T, info func(n int) (string, error), update func() (string, error)) (*testhost.Host, *actions.Registry) {
	infoCalls := 0
	return lpHost(t, "6.8.0-60-generic", func(id string, a []string) (string, error, bool) {
		if id != "kcarectl" {
			return "", nil, false
		}
		switch strings.Join(a, " ") {
		case "--info":
			infoCalls++
			o, e := info(infoCalls)
			return o, e, true
		case "--update":
			o, e := update()
			return o, e, true
		}
		return "", nil, false
	})
}

const kcareApplied = "kpatch-state: patch is applied\nkpatch-for: Linux version 6.8.0-60-generic\n"

func TestKernelCareUpdateIsOnlyOfferedWhenInstalledAndRegistered(t *testing.T) {
	for name, c := range map[string]struct {
		info string
		err  error
		want bool
	}{
		"registered":           {kcareApplied, nil, true},
		"registered, no patch": {"kpatch-state: patch is not applied\nkpatch-for: Linux version 6.8.0-60-generic\n", nil, true},
		"no key yet":           {"This server is not registered\n", nil, false},
		"not answering":        {"", errors.New("exit status 1"), false},
	} {
		_, r := kcareUpdateHost(t, func(int) (string, error) { return c.info, c.err }, func() (string, error) { return "", nil })
		res, _ := call(t, r, "server.livepatch", `{}`)
		if got := provider(res.(LivePatch), "kernelcare").CanUpdate; got != c.want {
			t.Errorf("%s: can_update %v, want %v", name, got, c.want)
		}
	}
	_, r := lpHost(t, "6.8.0-60-generic", nil)
	res, _ := call(t, r, "server.livepatch", `{}`)
	if provider(res.(LivePatch), "kernelcare").CanUpdate {
		t.Error("a KernelCare that is not installed cannot be updated")
	}
}

func TestKernelCareUpdateRefusesWithoutAnInstalledRegisteredClientAndRunsNothing(t *testing.T) {
	// not installed
	h, r := lpHost(t, "6.8.0-60-generic", nil)
	h.Runner.Unavailable["kcarectl"] = true
	if _, err := call(t, r, "server.livepatch_update", `{}`); err == nil || !strings.Contains(err.Error(), "does not install") || h.Runner.Called("kcarectl --update") {
		t.Errorf("not installed: %v %v", err, h.Runner.Calls)
	}
	// installed, not registered, and not answering
	for name, c := range map[string]struct {
		info string
		err  error
		msg  string
	}{"unregistered": {"nothing useful\n", nil, "no licence key is registered"}, "silent": {"", errors.New("exit status 1"), "not answering"}} {
		h, r := kcareUpdateHost(t, func(int) (string, error) { return c.info, c.err }, func() (string, error) { return "", nil })
		if _, err := call(t, r, "server.livepatch_update", `{}`); err == nil || !strings.Contains(err.Error(), c.msg) {
			t.Errorf("%s: %v", name, err)
		}
		if h.Runner.Called("kcarectl --update") {
			t.Errorf("%s: the update must not run", name)
		}
	}
}

func TestKernelCareUpdateReportsOnlyWhatTheProviderConfirms(t *testing.T) {
	// Confirmed: asked again afterwards, KernelCare says applied for the running kernel.
	_, r := kcareUpdateHost(t, func(n int) (string, error) {
		if n == 1 {
			return "kpatch-state: patch is not applied\nkpatch-for: Linux version 6.8.0-60-generic\n", nil
		}
		return kcareApplied, nil
	}, func() (string, error) { return "Downloading patches\nDone\n", nil })
	res, err := call(t, r, "server.livepatch_update", `{}`)
	if err != nil {
		t.Fatal(err)
	}
	u := res.(LivePatchUpdate).Update
	if !u.CommandSucceeded || !u.Confirmed || u.StateBefore != "patch is not applied" || u.StateAfter != "patch is applied" || !strings.Contains(u.Output, "Downloading patches") {
		t.Errorf("%+v", u)
	}
	// The command exits cleanly but KernelCare still does not say patches are applied: no claim.
	_, r = kcareUpdateHost(t, func(int) (string, error) {
		return "kpatch-state: patch is not applied\nkpatch-for: Linux version 6.8.0-60-generic\n", nil
	}, func() (string, error) { return "Nothing to do\n", nil })
	res, _ = call(t, r, "server.livepatch_update", `{}`)
	if u := res.(LivePatchUpdate).Update; !u.CommandSucceeded || u.Confirmed || res.(LivePatchUpdate).Covered {
		t.Errorf("a clean exit is not confirmation: %+v", u)
	}
	// Patches applied, but for another kernel: not confirmed for the running one.
	_, r = kcareUpdateHost(t, func(int) (string, error) {
		return "kpatch-state: patch is applied\nkpatch-for: Linux version 6.8.0-45-generic\n", nil
	}, func() (string, error) { return "ok\n", nil })
	res, _ = call(t, r, "server.livepatch_update", `{}`)
	if u := res.(LivePatchUpdate).Update; u.Confirmed || u.Kernel != "6.8.0-45-generic" {
		t.Errorf("%+v", u)
	}
	// The command fails: an error with the client's words, no success.
	_, r = kcareUpdateHost(t, func(int) (string, error) { return kcareApplied, nil }, func() (string, error) {
		return "Error: server unreachable\n", errors.New("exit status 1")
	})
	if _, err := call(t, r, "server.livepatch_update", `{}`); err == nil || !strings.Contains(err.Error(), "nothing is assumed to have been applied") {
		t.Errorf("%v", err)
	}
}

func TestKernelCareUpdateHasNoCredentialAndFiltersWhatItShows(t *testing.T) {
	h, r := kcareUpdateHost(t, func(int) (string, error) { return kcareApplied, nil }, func() (string, error) {
		return "Authorization: Bearer abcdef0123456789abcdef0123456789\npassword=hunter2hunter2\nDone\n", nil
	})
	res, err := call(t, r, "server.livepatch_update", `{}`)
	if err != nil {
		t.Fatal(err)
	}
	for _, c := range h.Runner.Calls {
		if strings.HasPrefix(c, "kcarectl") && c != "kcarectl --info" && c != "kcarectl --update" {
			t.Errorf("unexpected KernelCare call %q", c)
		}
	}
	out := res.(LivePatchUpdate).Update.Output
	if strings.Contains(out, "abcdef0123456789") || strings.Contains(out, "hunter2hunter2") || !strings.Contains(out, "Done") {
		t.Errorf("secret-looking values must be removed and the rest kept: %q", out)
	}
	// An error carrying such output is filtered too.
	_, r = kcareUpdateHost(t, func(int) (string, error) { return kcareApplied, nil }, func() (string, error) {
		return "token=abcdef0123456789abcdef0123456789 rejected\n", errors.New("exit status 1")
	})
	if _, err := call(t, r, "server.livepatch_update", `{}`); err == nil || strings.Contains(err.Error(), "abcdef0123456789") {
		t.Errorf("%v", err)
	}
}
