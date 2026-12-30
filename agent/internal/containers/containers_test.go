package containers

import (
	"context"
	"encoding/json"
	"errors"
	"io"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/platform"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

const dockerInfo = `{"ServerVersion":"27.3.1","DockerRootDir":"/var/lib/docker","Driver":"overlay2","CgroupDriver":"systemd","CgroupVersion":"2","SecurityOptions":["name=seccomp,profile=builtin","name=cgroupns"],"LiveRestoreEnabled":false}`
const podmanInfo = `{"host":{"cgroupManager":"systemd","cgroupVersion":"v2","security":{"rootless":false}},"store":{"graphDriverName":"overlay"},"version":{"Version":"4.9.3"}}`

type fx struct {
	t *testing.T
	h *testhost.Host
	r *actions.Registry
}

// withRuntime makes the fake server answer like a running Docker (and Podman when podman is true).
func setup(t *testing.T, docker, podman bool) *fx {
	t.Helper()
	h := testhost.New(t)
	h.Runner.Unavailable = map[string]bool{"docker": !docker, "podman": !podman}
	h.Respond = func(id string, args []string) (string, error, bool) {
		key := id + " " + strings.Join(args, " ")
		switch key {
		case "docker --version":
			return "Docker version 27.3.1, build ce12230", nil, true
		case "podman --version":
			return "podman version 4.9.3", nil, true
		case "docker info --format {{json .}}":
			return dockerInfo, nil, true
		case "podman info --format {{json .}}":
			return podmanInfo, nil, true
		case "docker compose version --short":
			return "2.29.7\n", nil, true
		case "docker ps -a --format {{.State}}":
			return "running\nrunning\nexited\n", nil, true
		case "docker images --format {{.ID}}":
			return "aaa\nbbb\n", nil, true
		case "docker volume ls --format {{.Name}}":
			return "v1\n", nil, true
		case "docker network ls --format {{.Name}}":
			return "bridge\nhost\nnone\n", nil, true
		}
		return "", nil, false
	}
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	return &fx{t: t, h: h, r: r}
}

func (f *fx) call(name string, in any) (map[string]any, error) {
	f.t.Helper()
	a, err := f.r.Lookup(name)
	if err != nil {
		f.t.Fatalf("no action %s", name)
	}
	raw, _ := json.Marshal(in)
	res, err := a.Handler(context.Background(), raw)
	if err != nil {
		return nil, err
	}
	b, _ := json.Marshal(res)
	var m map[string]any
	json.Unmarshal(b, &m)
	return m, nil
}

func (f *fx) calls(prefix string) []string {
	var out []string
	for _, c := range f.h.Runner.Calls {
		if strings.HasPrefix(c, prefix) {
			out = append(out, c)
		}
	}
	return out
}

func TestDetectsARunningDockerWithItsCounts(t *testing.T) {
	f := setup(t, true, false)
	m, err := f.call("container_runtime.status", map[string]any{"engine": "docker"})
	if err != nil {
		t.Fatal(err)
	}
	if m["installed"] != true || m["reachable"] != true || m["version"] != "27.3.1" {
		t.Fatalf("status: %v", m)
	}
	if m["containers"] != float64(3) || m["running"] != float64(2) || m["images"] != float64(2) || m["volumes"] != float64(1) || m["networks"] != float64(3) {
		t.Fatalf("counts: %v", m)
	}
	if m["storage_driver"] != "overlay2" || m["cgroup_driver"] != "systemd" {
		t.Fatalf("driver: %v", m)
	}
	c := m["capabilities"].(map[string]any)
	if c["compose"] != true || c["cgroup_v2"] != true || c["rootless"] != false {
		t.Fatalf("capabilities: %v", c)
	}
}

func TestDetectsPodmanWithItsOwnInfoShape(t *testing.T) {
	f := setup(t, false, true)
	m, _ := f.call("container_runtime.status", map[string]any{"engine": "podman"})
	if m["installed"] != true || m["reachable"] != true || m["version"] != "4.9.3" || m["storage_driver"] != "overlay" {
		t.Fatalf("status: %v", m)
	}
	if m["capabilities"].(map[string]any)["pods"] != true {
		t.Fatalf("pods: %v", m)
	}
}

func TestRootlessIsDetectedForBothRuntimes(t *testing.T) {
	f := setup(t, true, true)
	old := f.h.Respond
	f.h.Respond = func(id string, args []string) (string, error, bool) {
		k := id + " " + strings.Join(args, " ")
		if k == "docker info --format {{json .}}" {
			return `{"ServerVersion":"27.3.1","SecurityOptions":["name=rootless"]}`, nil, true
		}
		if k == "podman info --format {{json .}}" {
			return `{"host":{"security":{"rootless":true}}}`, nil, true
		}
		return old(id, args)
	}
	for _, e := range []string{"docker", "podman"} {
		m, _ := f.call("container_runtime.status", map[string]any{"engine": e})
		if m["capabilities"].(map[string]any)["rootless"] != true {
			t.Fatalf("%s not rootless: %v", e, m)
		}
	}
}

func TestMissingRuntimeIsReportedNotAnError(t *testing.T) {
	f := setup(t, false, false)
	m, err := f.call("container_runtime.detect", nil)
	if err != nil {
		t.Fatal(err)
	}
	list := m["runtimes"].([]any)
	if len(list) != 2 {
		t.Fatalf("runtimes: %v", list)
	}
	for _, r := range list {
		r := r.(map[string]any)
		if r["installed"] != false || r["installable"] != true {
			t.Fatalf("%v", r)
		}
	}
	if len(f.calls("docker")) != 0 || len(f.calls("podman")) != 0 {
		t.Fatalf("a runtime that is not installed was run: %v", f.h.Runner.Calls)
	}
}

func TestInstalledButStoppedShowsTheReasonAndNoCounts(t *testing.T) {
	f := setup(t, true, false)
	old := f.h.Respond
	f.h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "docker" && len(args) > 0 && args[0] == "info" {
			return "Cannot connect to the Docker daemon at unix:///var/run/docker.sock. Is the docker daemon running?", errors.New("exit status 1"), true
		}
		if id == "systemctl" && args[0] == "is-active" {
			return "inactive", errors.New("exit 3"), true
		}
		return old(id, args)
	}
	m, _ := f.call("container_runtime.status", map[string]any{"engine": "docker"})
	if m["installed"] != true || m["reachable"] != false || m["unit_state"] != "inactive" || !strings.Contains(m["error"].(string), "Cannot connect") {
		t.Fatalf("%v", m)
	}
	if m["containers"] != float64(0) {
		t.Fatalf("counted containers of a runtime that does not answer: %v", m)
	}
}

func TestUnknownEngineIsRefused(t *testing.T) {
	f := setup(t, true, true)
	for _, name := range []string{"container_runtime.status", "container_runtime.install", "container_runtime.start"} {
		_, err := f.call(name, map[string]any{"engine": "lxc; rm -rf /"})
		var ae *actions.Error
		if !errors.As(err, &ae) || ae.Code != "invalid_params" && ae.Code != "invalid" && ae.Status != 400 {
			t.Fatalf("%s: %v", name, err)
		}
	}
	if len(f.calls("systemctl start")) != 0 {
		t.Fatal("a unit was started for an unknown engine")
	}
}

func TestInstallNeverTouchesAnExistingRuntime(t *testing.T) {
	f := setup(t, true, false)
	_, err := f.call("container_runtime.install", map[string]any{"engine": "docker"})
	var ae *actions.Error
	if !errors.As(err, &ae) || ae.Status != 409 {
		t.Fatalf("want a conflict, got %v", err)
	}
	if len(f.calls("apt-get")) != 0 {
		t.Fatalf("package manager ran: %v", f.h.Runner.Calls)
	}
}

func TestInstallRunsAsAJobWithTheDistributionsPackages(t *testing.T) {
	f := setup(t, false, false)
	// The package appears once apt-get has run.
	old := f.h.Respond
	f.h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "apt-get" && len(args) > 0 && args[0] == "install" {
			f.h.Runner.Unavailable["podman"] = false
			return "", nil, true
		}
		return old(id, args)
	}
	m, err := f.call("container_runtime.install", map[string]any{"engine": "podman"})
	if err != nil {
		t.Fatal(err)
	}
	f.h.Env.Jobs.Drain()
	j, _ := f.h.Env.Jobs.Get(m["job_id"].(string))
	if j.Status != "succeeded" && j.Status != "completed" {
		t.Fatalf("job: %+v", j)
	}
	var install string
	for _, c := range f.calls("apt-get install") {
		install = c
	}
	if !strings.HasSuffix(install, "-- podman") {
		t.Fatalf("install line: %q (calls %v)", install, f.h.Runner.Calls)
	}
}

// installDocker runs the Docker installation against repositories that offer the given candidate versions and returns
// the apt-get install lines.
func installDocker(t *testing.T, candidates map[string]string) []string {
	t.Helper()
	f := setup(t, false, false)
	old := f.h.Respond
	f.h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "apt-cache" && len(args) >= 2 && args[0] == "policy" {
			var out strings.Builder
			for _, n := range args[1:] {
				if v := candidates[n]; v != "" {
					out.WriteString(n + ":\n  Installed: (none)\n  Candidate: " + v + "\n")
				}
			}
			return out.String(), nil, true
		}
		if id == "apt-get" && len(args) > 0 && args[0] == "install" {
			f.h.Runner.Unavailable["docker"] = false
			return "", nil, true
		}
		return old(id, args)
	}
	m, err := f.call("container_runtime.install", map[string]any{"engine": "docker"})
	if err != nil {
		t.Fatal(err)
	}
	f.h.Env.Jobs.Drain()
	if j, _ := f.h.Env.Jobs.Get(m["job_id"].(string)); j.Status != "succeeded" && j.Status != "completed" {
		t.Fatalf("job: %+v", j)
	}
	var lines []string
	for _, c := range f.calls("apt-get install") {
		lines = append(lines, c[strings.Index(c, " -- ")+4:])
	}
	return lines
}

func TestInstallingDockerAddsComposeAndTheSeparateCommandWhereTheyExist(t *testing.T) {
	for _, tc := range []struct {
		name string
		repo map[string]string
		want []string
	}{
		{"ubuntu", map[string]string{"docker.io": "27.5.1", "docker-compose-v2": "2.33.0", "docker-compose": "1.29.2-6"}, []string{"docker.io", "docker-compose-v2"}},
		{"debian 13", map[string]string{"docker.io": "26.1.5", "docker-cli": "26.1.5", "docker-compose": "2.26.1-4"}, []string{"docker.io", "docker-cli docker-compose"}},
		{"debian 12", map[string]string{"docker.io": "20.10.24", "docker-compose": "1.29.2-3"}, []string{"docker.io"}},
	} {
		if got := installDocker(t, tc.repo); strings.Join(got, "|") != strings.Join(tc.want, "|") {
			t.Errorf("%s: installed %q, want %q", tc.name, got, tc.want)
		}
	}
}

func rhel(t *testing.T, f *fx) {
	t.Helper()
	os.MkdirAll(filepath.Join(f.h.Base, "etc"), 0o755)
	os.WriteFile(filepath.Join(f.h.Base, "etc/os-release"), []byte("ID=almalinux\nID_LIKE=\"rhel centos fedora\"\nVERSION_ID=\"9.4\"\nNAME=\"AlmaLinux\"\n"), 0o644)
	f.h.Env.Platform = platform.Detect(f.h.Env.Root)
}

func TestDockerOnRHELComesFromDockersRepositoryOnlyWhenAsked(t *testing.T) {
	f := setup(t, false, false)
	rhel(t, f)
	for _, id := range []string{"docker", "podman"} {
		m, _ := f.call("container_runtime.status", map[string]any{"engine": id})
		if m["installable"] != true {
			t.Fatalf("%s should be installable: %v", id, m)
		}
		if id == "docker" && !strings.Contains(m["install_note"].(string), "download.docker.com") {
			t.Fatalf("the third-party repository is not named: %v", m)
		}
	}
	if len(f.calls("dnf")) != 0 || f.h.Env.Root.Exists(dockerRepoFile) {
		t.Fatalf("looking changed something: %v", f.h.Runner.Calls)
	}
	repo := dockerRepo(dockerRepoDistro(f.h.Env))
	for _, want := range []string{"baseurl=https://download.docker.com/linux/centos/$releasever/$basearch/stable", "gpgcheck=1", "gpgkey=https://download.docker.com/linux/centos/gpg"} {
		if !strings.Contains(repo, want) {
			t.Fatalf("no %q in %s", want, repo)
		}
	}
}

func TestDockerRepositoryIsNotAddedOnOtherReleases(t *testing.T) {
	f := setup(t, false, false)
	rhel(t, f)
	os.WriteFile(filepath.Join(f.h.Base, "etc/os-release"), []byte("ID=almalinux\nID_LIKE=\"rhel\"\nVERSION_ID=\"8.10\"\n"), 0o644)
	f.h.Env.Platform = platform.Detect(f.h.Env.Root)
	if m, _ := f.call("container_runtime.status", map[string]any{"engine": "docker"}); m["installable"] != false {
		t.Fatalf("%v", m)
	}
}

func TestStoppingARuntimeWithRunningContainersNeedsConfirmation(t *testing.T) {
	f := setup(t, true, false)
	_, err := f.call("container_runtime.stop", map[string]any{"engine": "docker"})
	var ae *actions.Error
	if !errors.As(err, &ae) || ae.Status != 409 || !strings.Contains(ae.Message, "2 container(s) are running") {
		t.Fatalf("want a warning, got %v", err)
	}
	if len(f.calls("systemctl stop")) != 0 {
		t.Fatal("stopped without confirmation")
	}
	if _, err := f.call("container_runtime.stop", map[string]any{"engine": "docker", "confirm": true}); err != nil {
		t.Fatal(err)
	}
	got := strings.Join(f.calls("systemctl stop"), "|")
	if got != "systemctl stop -- docker.service|systemctl stop -- docker.socket" {
		t.Fatalf("units: %s", got)
	}
}

func TestEnableAndStartDoNotNeedConfirmationAndUseTheRuntimesUnits(t *testing.T) {
	f := setup(t, false, true)
	for _, verb := range []string{"start", "enable"} {
		if _, err := f.call("container_runtime."+verb, map[string]any{"engine": "podman"}); err != nil {
			t.Fatal(verb, err)
		}
		want := "systemctl " + verb + " -- podman.socket"
		if verb == "enable" {
			want += "|systemctl enable -- podman-restart.service"
		}
		if got := strings.Join(f.calls("systemctl "+verb), "|"); got != want {
			t.Fatalf("%s: %v", verb, got)
		}
	}
}

func TestControllingARuntimeThatIsNotInstalledIsNotFound(t *testing.T) {
	f := setup(t, false, false)
	_, err := f.call("container_runtime.start", map[string]any{"engine": "docker"})
	var ae *actions.Error
	if !errors.As(err, &ae) || ae.Status != 404 {
		t.Fatalf("%v", err)
	}
}

func TestEveryModifyingRuntimeActionIsBehindTheWriteGate(t *testing.T) {
	r := actions.NewRegistry(false)
	f := setup(t, true, true)
	Register(r, f.h.Env)
	for _, n := range []string{"container_runtime.install", "container_runtime.start", "container_runtime.stop", "container_runtime.restart", "container_runtime.enable", "container_runtime.disable"} {
		a, err := r.Lookup(n)
		if err == nil {
			t.Fatalf("%s is callable with writes off (%v)", n, a.Name)
		}
	}
	for _, n := range []string{"container_runtime.detect", "container_runtime.status"} {
		if _, err := r.Lookup(n); err != nil {
			t.Fatalf("%s: %v", n, err)
		}
	}
}

func debian(t *testing.T, f *fx, version, codename string) {
	t.Helper()
	os.MkdirAll(filepath.Join(f.h.Base, "etc"), 0o755)
	os.WriteFile(filepath.Join(f.h.Base, "etc/os-release"), []byte("ID=debian\nVERSION_ID=\""+version+"\"\nVERSION_CODENAME="+codename+"\nNAME=\"Debian\"\n"), 0o644)
	f.h.Env.Platform = platform.Detect(f.h.Env.Root)
}

// installDebianDocker installs Docker on a Debian 12 whose simulated installation prints sim.
func installDebianDocker(t *testing.T, sim string) (*fx, string) {
	t.Helper()
	before := fetchDockerKey
	t.Cleanup(func() { fetchDockerKey = before })
	fetchDockerKey = func(context.Context) ([]byte, error) { return []byte("-----BEGIN PGP PUBLIC KEY BLOCK-----\n"), nil }
	f := setup(t, false, false)
	debian(t, f, "12", "bookworm")
	os.MkdirAll(filepath.Join(f.h.Base, "etc/apt/sources.list.d"), 0o755)
	old := f.h.Respond
	f.h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "apt-cache" && len(args) > 1 && args[0] == "policy" {
			var out strings.Builder
			for _, n := range args[1:] {
				if n != "--" {
					out.WriteString(n + ":\n  Installed: (none)\n  Candidate: 1.0\n")
				}
			}
			return out.String(), nil, true
		}
		if id == "apt-get" && len(args) > 0 && args[0] == "-s" {
			return sim, nil, true
		}
		if id == "apt-get" && len(args) > 0 && args[0] == "install" {
			f.h.Runner.Unavailable["docker"] = false
			return "", nil, true
		}
		return old(id, args)
	}
	m, err := f.call("container_runtime.install", map[string]any{"engine": "docker"})
	if err != nil {
		t.Fatal(err)
	}
	f.h.Env.Jobs.Drain()
	j, _ := f.h.Env.Jobs.Get(m["job_id"].(string))
	return f, j.Error
}

func TestDockerOnDebianComesFromDockersRepository(t *testing.T) {
	f, failed := installDebianDocker(t, "Inst docker-ce (5:27 Docker CE)\n")
	if failed != "" {
		t.Fatal(failed)
	}
	src, err := f.h.Env.Root.ReadFile(dockerAptSources)
	if err != nil || !strings.Contains(string(src), "Suites: bookworm") || !strings.Contains(string(src), "Signed-By: "+dockerAptKeyring) {
		t.Fatalf("%v %s", err, src)
	}
	var line string
	for _, c := range f.calls("apt-get install") {
		line = c
	}
	if !strings.HasSuffix(line, "-- "+strings.Join(dockerCEPackages, " ")) {
		t.Fatalf("install line: %q", line)
	}
}

func TestDockerOnDebianIsNotInstalledWhenItWouldRemoveAPackage(t *testing.T) {
	f, failed := installDebianDocker(t, "Remv runc [1.1.5]\nInst containerd.io (1.7 Docker CE)\n")
	if failed == "" || len(f.calls("apt-get install")) != 0 {
		t.Fatalf("installed anyway: %q %v", failed, f.calls("apt-get install"))
	}
	if f.h.Env.Root.Exists(dockerAptSources) || f.h.Env.Root.Exists(dockerAptKeyring) {
		t.Fatal("the repository stayed")
	}
}

func TestTheKernelModulesDockerNeedsAreInstalledWhereTheyAreMissing(t *testing.T) {
	f := setup(t, false, false)
	rhel(t, f)
	const release = "6.12.0-124.el10.x86_64"
	write := func(name, content string) {
		t.Helper()
		p := filepath.Join(f.h.Base, name)
		if err := os.MkdirAll(filepath.Dir(p), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(p, []byte(content), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	if got := missingKernelModules(f.h.Env); got != "" {
		t.Fatalf("nothing to judge by, yet: %q", got)
	}
	write("proc/sys/kernel/osrelease", release+"\n")
	write("lib/modules/"+release+"/modules.builtin", "")
	write("lib/modules/"+release+"/modules.dep", "kernel/net/netfilter/xt_nat.ko.xz:\n")
	if got := missingKernelModules(f.h.Env); got != "kernel-modules-extra-"+release {
		t.Fatalf("%q", got)
	}
	write("lib/modules/"+release+"/modules.dep", "kernel/net/netfilter/xt_addrtype.ko.xz:\n")
	if got := missingKernelModules(f.h.Env); got != "" {
		t.Fatalf("%q", got)
	}
}

func TestFirewalldIsRestartedOnceWhenItRefusesDockersRules(t *testing.T) {
	for name, c := range map[string]struct {
		journal string
		works   bool
	}{
		"refused by firewalld": {"COMMAND_FAILED: INVALID_IPV: 'ipv4' is not a valid backend", true},
		"something else":       {"no space left on device", false},
	} {
		t.Run(name, func(t *testing.T) {
			f := setup(t, false, false)
			starts := 0
			old := f.h.Respond
			f.h.Respond = func(id string, args []string) (string, error, bool) {
				if id == "systemctl" && len(args) > 0 && args[0] == "start" {
					starts++
					if starts == 1 {
						return "failed", errors.New("exit status 1"), true
					}
					return "", nil, true
				}
				if id == "journalctl" {
					return c.journal, nil, true
				}
				return old(id, args)
			}
			docker, _ := Lookup(Docker)
			err := startDockerCE(context.Background(), f.h.Env, docker, io.Discard)
			restarted := strings.Contains(strings.Join(f.calls("systemctl"), "\n"), "try-restart -- firewalld.service")
			if (err == nil) != c.works || restarted != c.works {
				t.Fatalf("err=%v restarted=%v calls=%v", err, restarted, f.calls("systemctl"))
			}
		})
	}
}

func TestOnVersion10IptablesIsInstalledWithDockerWhenItIsMissing(t *testing.T) {
	for version, want := range map[string]bool{"9.5": false, "10.1": true} {
		f := setup(t, false, false)
		rhel(t, f)
		os.WriteFile(filepath.Join(f.h.Base, "etc/os-release"), []byte("ID=rocky\nID_LIKE=\"rhel\"\nVERSION_ID=\""+version+"\"\n"), 0o644)
		f.h.Env.Platform = platform.Detect(f.h.Env.Root)
		if got := slices.Contains(missingForDockerNetworking(f.h.Env), "iptables-nft"); got != want {
			t.Errorf("%s: %v", version, got)
		}
		os.MkdirAll(filepath.Join(f.h.Base, "usr/sbin"), 0o755)
		os.WriteFile(filepath.Join(f.h.Base, "usr/sbin/iptables"), nil, 0o755)
		if len(missingForDockerNetworking(f.h.Env)) != 0 {
			t.Errorf("%s: iptables is there", version)
		}
	}
}

func TestPodmanContainersThatShouldRestartTurnOnTheBootUnit(t *testing.T) {
	for policy, want := range map[string]string{"always": "always", "unless-stopped": "always", "no": "no", "on-failure": "on-failure"} {
		f := setup(t, false, true)
		if _, err := Create(context.Background(), f.h.Env, Engine{ID: Podman}, CreateRequest{Engine: Podman, Name: "web", Image: "nginx", Restart: policy}, io.Discard); err != nil {
			t.Logf("%s: %v", policy, err) // the fake runtime has nothing to show for the new container
		}
		if c := f.calls("podman create"); len(c) != 1 || !strings.Contains(c[0], "--restart "+want+" ") {
			t.Errorf("%s: created with %v", policy, c)
		}
		if got := len(f.calls("systemctl enable -- podman-restart.service")); got != map[bool]int{true: 1}[want == "always"] {
			t.Errorf("%s: boot unit turned on %d times", policy, got)
		}
	}
}

func TestDockerKeepsItsRestartPolicy(t *testing.T) {
	f := setup(t, true, false)
	_, _ = Create(context.Background(), f.h.Env, Engine{ID: Docker}, CreateRequest{Engine: Docker, Name: "web", Image: "nginx", Restart: "unless-stopped"}, io.Discard)
	if c := f.calls("docker create"); len(c) != 1 || !strings.Contains(c[0], "--restart unless-stopped ") {
		t.Fatalf("created with %v", c)
	}
	if c := f.calls("systemctl enable"); len(c) != 0 {
		t.Fatalf("unit enabled for Docker: %v", c)
	}
}
