package execx

import (
	"errors"
	"strings"
	"testing"
)

func TestContainerCommandsAreLimitedToTheListedShapes(t *testing.T) {
	ok := []string{
		"--version",
		"version --format {{json .}}",
		"info --format {{json .}}",
		"ps -a --format {{.State}}",
		"images --format {{.ID}}",
		"volume ls --format {{.Name}}",
		"volume ls --filter label=com.docker.compose.project --format {{.Name}}",
		"network ls --format {{.Name}}",
	}
	for _, id := range []string{"docker", "podman"} {
		for _, l := range ok {
			if err := checkArgs(id, Opts{}, strings.Fields(l)); err != nil {
				t.Errorf("%s %s refused: %v", id, l, err)
			}
		}
	}
	bad := []string{
		"run --privileged alpine sh",
		"run alpine",
		"exec abc sh",
		"ps -a --format {{.State}} --no-trunc",
		"info",
		"info --format {{json .}} --debug",
		"-H tcp://0.0.0.0:2375 info --format {{json .}}",
		"--host unix:///x info --format {{json .}}",
		"rm -f abc",
		"system prune -af",
		"volume rm v1",
		"cp abc:/etc/shadow /tmp/x",
		"build /",
		"login",
	}
	for _, id := range []string{"docker", "podman"} {
		for _, l := range bad {
			err := checkArgs(id, Opts{}, strings.Fields(l))
			if !errors.Is(err, ErrNotAllowed) {
				t.Errorf("%s %s was allowed (%v)", id, l, err)
			}
		}
	}
	// "compose" is Docker's; Podman has no such command.
	if err := checkArgs("docker", Opts{}, []string{"compose", "version", "--short"}); err != nil {
		t.Error(err)
	}
	if err := checkArgs("podman", Opts{}, []string{"compose", "version", "--short"}); !errors.Is(err, ErrNotAllowed) {
		t.Error("podman compose allowed")
	}
}

func TestContainerCommandsRunAsRootOutsideTheAgentsSandbox(t *testing.T) {
	if !unconfined("docker", []string{"info", "--format", "{{json .}}"}) || !unconfined("podman", []string{"--version"}) {
		t.Fatal("not run through PID 1")
	}
	if unconfined("docker", []string{"run", "--privileged", "x"}) {
		t.Fatal("an unlisted command line would run unconfined")
	}
}

func fields(s string) []string { return strings.Fields(s) }

func TestContainerCreateAcceptsOnlyTheSafeShapes(t *testing.T) {
	base := "create --name web1 --label nimvor.managed=true"
	good := []string{
		base + " -- nginx:1.27",
		base + " --label nimvor.owner=7 -e FOO -e BAR_1 --env-file " + ContainerEnvDir + "/0123456789abcdef0123456789abcdef.env -p 127.0.0.1:8080:80/tcp -p [::1]:5432:5432 -v data1:/var/lib/x -v " + ContainerDataDir + "/web1:/data:ro --network appnet --restart unless-stopped --cpus 1.5 --memory 512m --workdir /app --user 1000:1000 --hostname web1 --health-cmd true --health-interval 30s --health-retries 3 --security-opt no-new-privileges -- ghcr.io/org/app@sha256:abc sh -c ls",
		base + " --restart on-failure:5 -- postgres:16 -c max_connections=50",
	}
	for _, id := range []string{"docker", "podman"} {
		for _, l := range good {
			if err := checkArgs(id, Opts{}, fields(l)); err != nil {
				t.Errorf("%s %s refused: %v", id, l, err)
			}
		}
	}
	bad := map[string]string{
		"no managed label":      "create --name web1 -- nginx",
		"no name":               "create --label nimvor.managed=true -- nginx",
		"privileged":            base + " --privileged -- nginx",
		"cap-add":               base + " --cap-add SYS_ADMIN -- nginx",
		"device":                base + " --device /dev/sda -- nginx",
		"host network":          base + " --network host -- nginx",
		"container network":     base + " --network container:db -- nginx",
		"host pid":              base + " --pid host -- nginx",
		"host userns":           base + " --userns host -- nginx",
		"ipc host":              base + " --ipc host -- nginx",
		"security opt":          base + " --security-opt seccomp=unconfined -- nginx",
		"apparmor":              base + " --security-opt apparmor=unconfined -- nginx",
		"volumes-from":          base + " --volumes-from other -- nginx",
		"docker socket":         base + " -v /var/run/docker.sock:/var/run/docker.sock -- nginx",
		"root mount":            base + " -v /:/host -- nginx",
		"etc mount":             base + " -v /etc:/etc:ro -- nginx",
		"data dir escape":       base + " -v " + ContainerDataDir + "/../../etc:/x -- nginx",
		"mount flag":            base + " --mount type=bind,src=/,dst=/h -- nginx",
		"bad mount mode":        base + " -v data1:/x:z -- nginx",
		"mount to root":         base + " -v data1:/ -- nginx",
		"env with value":        base + " -e FOO=bar -- nginx",
		"env file elsewhere":    base + " --env-file /etc/shadow -- nginx",
		"env file escape":       base + " --env-file " + ContainerEnvDir + "/../x.env -- nginx",
		"port without ip":       base + " -p 8080:80 -- nginx",
		"port zero":             base + " -p 127.0.0.1:0:80 -- nginx",
		"port too big":          base + " -p 127.0.0.1:70000:80 -- nginx",
		"label nimvor reserved": base + " --label nimvor.managed=false -- nginx",
		"label nimvor other":    base + " --label nimvor.admin=1 -- nginx",
		"equals form":           base + " --privileged=true -- nginx",
		"flag as image":         base + " -- --privileged",
		"no image":              base + " --",
		"flag missing value":    base + " --cpus",
		"restart bad":           base + " --restart always;id -- nginx",
		"memory bad":            base + " --memory lots -- nginx",
		"user root name":        base + " --user root -- nginx",
		"pull flag":             base + " --pull always -- nginx",
		"sysctl":                base + " --sysctl net.ipv4.ip_forward=1 -- nginx",
		"tmpfs":                 base + " --tmpfs /x -- nginx",
		"add-host":              base + " --add-host a:1.2.3.4 -- nginx",
		"log driver":            base + " --log-driver syslog -- nginx",
		"cgroup parent":         base + " --cgroup-parent /x -- nginx",
		"name with slash":       "create --name a/b --label nimvor.managed=true -- nginx",
		"image with injection":  base + " -- nginx;id",
	}
	for why, l := range bad {
		for _, id := range []string{"docker", "podman"} {
			args := fields(l)
			if why == "image with injection" {
				args = []string{"create", "--name", "web1", "--label", "nimvor.managed=true", "--", "nginx;id sh"}
				args[len(args)-1] = "nginx;id"
				// a space-free but metacharacter image reference
			}
			if err := checkArgs(id, Opts{}, args); !errors.Is(err, ErrNotAllowed) {
				t.Errorf("%s: %s %s was allowed (%v)", why, id, l, err)
			}
		}
	}
}

func TestContainerInspectTakesNamesOnly(t *testing.T) {
	ok := []string{"inspect", "--format", "{{json .}}", "--", "web1", "web2"}
	if err := checkArgs("docker", Opts{}, ok); err != nil {
		t.Fatal(err)
	}
	for _, bad := range [][]string{
		{"inspect", "--format", "{{json .}}", "--", "-x"},
		{"inspect", "--format", "{{json .}}", "--"},
		{"inspect", "--format", "{{.Config.Env}}", "--", "web1"},
		{"inspect", "--size", "--", "web1"},
	} {
		if err := checkArgs("docker", Opts{}, bad); !errors.Is(err, ErrNotAllowed) {
			t.Errorf("%v allowed", bad)
		}
	}
}

func TestContainerLifecycleCommandsTakeExactlyOneNameAfterTheSeparator(t *testing.T) {
	for _, l := range []string{"start -- web1", "stop -- web1", "restart -- web1", "pause -- web1", "unpause -- web1", "rm -- web1", "rm -f -- web1", "rename -- web1 web2", "logs --tail 200 --timestamps -- web1", "ps -a --filter label=nimvor.managed=true --format {{.Names}}"} {
		if err := checkArgs("docker", Opts{}, fields(l)); err != nil {
			t.Errorf("%s refused: %v", l, err)
		}
	}
	for _, l := range []string{"start web1", "start -- web1 web2", "start -- -web1", "start -- ../x", "stop -t 0 -- web1", "rm -v -- web1", "rm -fv -- web1", "rm -- web1 web2", "rename -- web1", "rename -- web1 a/b", "logs -f -- web1", "logs --tail 99999 --timestamps -- web1", "logs --tail 10 --timestamps -- web1 web2", "exec -- web1", "kill -- web1", "inspect -- web1", "ps -a", "ps -a --format {{.Names}}", "run -- web1", "commit -- web1"} {
		if err := checkArgs("docker", Opts{}, fields(l)); !errors.Is(err, ErrNotAllowed) {
			t.Errorf("%s was allowed (%v)", l, err)
		}
	}
}

func TestImageCommandsAreLimitedToTheirShapes(t *testing.T) {
	ok := [][]string{
		{"pull", "--", "nginx:1.27"},
		{"search", "--limit", "25", "--format", "{{json .}}", "wordpress"},
		{"image", "inspect", "--format", "{{json .}}", "--", "abc123def456", "nginx:1.27"},
		{"image", "rm", "--", "nginx:1.27"},
		{"image", "prune", "-f"},
	}
	bad := [][]string{
		{"pull", "-a", "--", "nginx"},
		{"pull", "--platform", "linux/arm64", "--", "nginx"},
		{"pull", "--", "-x"},
		{"pull", "--", "nginx;id"},
		{"search", "--limit", "25", "--format", "{{json .}}", "-x"},
		{"search", "wordpress"},
		{"image", "rm", "-f", "--", "nginx"},
		{"image", "rm", "--", "a", "b"},
		{"image", "prune", "-a", "-f"},
		{"image", "prune", "-af"},
		{"image", "prune"},
		{"image", "load"},
		{"image", "save", "--", "nginx"},
		{"image", "push", "--", "nginx"},
		{"image", "inspect", "--", "nginx"},
		{"image", "tag", "a", "b"},
		{"rmi", "--", "nginx"},
		{"save", "nginx"},
		{"load"},
		{"login"},
	}
	for _, id := range []string{"docker", "podman"} {
		for _, a := range ok {
			if err := checkArgs(id, Opts{}, a); err != nil {
				t.Errorf("%s %v refused: %v", id, a, err)
			}
		}
		for _, a := range bad {
			if err := checkArgs(id, Opts{}, a); !errors.Is(err, ErrNotAllowed) {
				t.Errorf("%s %v allowed (%v)", id, a, err)
			}
		}
	}
}

func TestVolumeAndNetworkCommandsAreLimitedToTheirShapes(t *testing.T) {
	ok := [][]string{
		{"volume", "create", "--label", "nimvor.managed=true", "--", "data1"},
		{"volume", "ls", "--filter", "label=nimvor.managed=true", "--format", "{{.Name}}"},
		{"volume", "inspect", "--format", "{{json .}}", "--", "data1", "data2"},
		{"volume", "rm", "--", "data1"},
		{"network", "create", "--driver", "bridge", "--label", "nimvor.managed=true", "--", "appnet"},
		{"network", "create", "--driver", "bridge", "--internal", "--subnet", "10.77.0.0/24", "--label", "nimvor.managed=true", "--", "appnet"},
		{"network", "ls", "--filter", "label=nimvor.managed=true", "--format", "{{.Name}}"},
		{"network", "inspect", "--format", "{{json .}}", "--", "appnet", "bridge"},
		{"network", "connect", "--", "appnet", "web1"},
		{"network", "disconnect", "--", "appnet", "web1"},
		{"network", "rm", "--", "appnet"},
		{"cp", "-", "nimvor-restore-ab12cd34:/restore"},
	}
	bad := [][]string{
		{"volume", "create", "--driver", "local", "--opt", "device=/etc", "--opt", "o=bind", "--", "x"},
		{"volume", "create", "--", "x"},
		{"volume", "create", "--label", "nimvor.managed=true", "--opt", "device=/etc", "--", "x"},
		{"volume", "rm", "-f", "--", "x"},
		{"volume", "prune", "-f"},
		{"volume", "inspect", "--", "x"},
		{"network", "create", "--driver", "host", "--label", "nimvor.managed=true", "--", "x"},
		{"network", "create", "--driver", "macvlan", "--label", "nimvor.managed=true", "--", "x"},
		{"network", "create", "--driver", "bridge", "--subnet", "10.0.0.0/8;id", "--label", "nimvor.managed=true", "--", "x"},
		{"network", "create", "--driver", "bridge", "--opt", "com.docker.network.bridge.host_binding_ipv4=0.0.0.0", "--label", "nimvor.managed=true", "--", "x"},
		{"network", "create", "--driver", "bridge", "--", "x"},
		{"network", "connect", "--ip", "10.0.0.5", "--", "a", "b"},
		{"network", "connect", "--", "a"},
		{"network", "prune", "-f"},
		{"network", "rm", "-f", "--", "a"},
		{"cp", "-", "web1:/etc"},
		{"cp", "-", "nimvor-restore-ab12:/etc"},
		{"cp", "/etc/shadow", "nimvor-restore-ab12cd34:/restore"},
		{"cp", "nimvor-restore-ab12cd34:/restore", "-"},
		{"cp", "-L", "-", "nimvor-restore-ab12cd34:/restore"},
	}
	for _, id := range []string{"docker", "podman"} {
		for _, a := range ok {
			if err := checkArgs(id, Opts{}, a); err != nil {
				t.Errorf("%s %v refused: %v", id, a, err)
			}
		}
		for _, a := range bad {
			if err := checkArgs(id, Opts{}, a); !errors.Is(err, ErrNotAllowed) {
				t.Errorf("%s %v allowed (%v)", id, a, err)
			}
		}
	}
}

func TestComposeCommandsAreLimitedToTheProjectsOwnFilesAndTheListedVerbs(t *testing.T) {
	base := ContainerRoot + "/compose/shop"
	head := []string{"compose", "-p", "shop", "-f", base + "/compose.yaml", "--project-directory", base}
	withOverride := []string{"compose", "-p", "shop", "-f", base + "/compose.yaml", "-f", base + "/nimvor-override.yaml", "--project-directory", base}
	staging := []string{"compose", "-p", "shop", "-f", base + "/staging/compose.yaml", "--project-directory", base + "/staging"}
	join := func(h []string, rest ...string) []string { return append(append([]string{}, h...), rest...) }
	ok := [][]string{
		join(head, "config", "--format", "json", "--no-env-resolution"),
		join(staging, "config", "--format", "json", "--no-env-resolution"),
		join(withOverride, "up", "-d", "--remove-orphans"),
		join(withOverride, "pull"),
		join(withOverride, "ps", "--all", "--format", "json"),
		join(withOverride, "start"), join(withOverride, "stop"), join(withOverride, "restart"),
		join(withOverride, "down", "--remove-orphans"),
		join(withOverride, "down", "--remove-orphans", "--volumes"),
		join(withOverride, "logs", "--no-color", "--timestamps", "--tail", "100"),
		join(withOverride, "logs", "--no-color", "--timestamps", "--tail", "100", "web"),
		{"compose", "version", "--short"},
	}
	bad := [][]string{
		join([]string{"compose", "-p", "shop", "-f", "/tmp/evil.yaml", "--project-directory", base}, "up", "-d", "--remove-orphans"),
		join([]string{"compose", "-p", "shop", "-f", ContainerRoot + "/compose/other/compose.yaml", "--project-directory", base}, "up", "-d", "--remove-orphans"),
		join([]string{"compose", "-p", "shop", "-f", base + "/../../etc/x.yaml", "--project-directory", base}, "up", "-d", "--remove-orphans"),
		join([]string{"compose", "-p", "shop", "-f", base + "/compose.yaml", "--project-directory", "/etc"}, "up", "-d", "--remove-orphans"),
		join([]string{"compose", "-p", "Shop", "-f", ContainerRoot + "/compose/Shop/compose.yaml", "--project-directory", ContainerRoot + "/compose/Shop"}, "up", "-d", "--remove-orphans"),
		join([]string{"compose", "-p", "shop", "-f", base + "/compose.yaml", "-f", "/etc/x.yaml", "--project-directory", base}, "up", "-d", "--remove-orphans"),
		join([]string{"compose", "-p", "shop", "-f", base + "/compose.yaml", "--env-file", "/etc/shadow", "--project-directory", base}, "up", "-d", "--remove-orphans"),
		join(head, "up", "-d", "--remove-orphans", "--build"),
		join(head, "up", "-d"),
		join(head, "exec", "web", "sh"),
		join(head, "run", "web", "sh"),
		join(head, "cp", "web:/etc/passwd", "/tmp"),
		join(head, "down", "--rmi", "all"),
		join(head, "down", "-v"),
		join(head, "config"),
		join(head, "config", "--format", "json"),
		join(head, "logs", "--follow"),
		join(head, "logs", "--no-color", "--timestamps", "--tail", "10", "web;id"),
		join(head, "kill"),
		join(head, "build"),
		join(head, "push"),
		join(head, "watch"),
		{"compose", "-f", "x", "up"},
		{"compose", "--profile", "x", "up"},
	}
	for _, a := range ok {
		if err := checkArgs("docker", Opts{}, a); err != nil {
			t.Errorf("docker %v refused: %v", a[3:], err)
		}
	}
	for _, a := range bad {
		if err := checkArgs("docker", Opts{}, a); !errors.Is(err, ErrNotAllowed) {
			t.Errorf("docker %v allowed (%v)", a, err)
		}
	}
	if err := checkArgs("podman", Opts{}, ok[2]); !errors.Is(err, ErrNotAllowed) {
		t.Error("podman compose allowed")
	}
}

func TestStatsDiskUsageAndLogsSinceHaveFixedShapes(t *testing.T) {
	ok := [][]string{
		{"stats", "--no-stream", "--format", "{{json .}}", "--", "web1", "web2"},
		{"system", "df", "--format", "{{json .}}"},
		{"logs", "--tail", "100", "--timestamps", "--since", "10m", "--", "web1"},
		{"logs", "--tail", "100", "--timestamps", "--since", "2026-09-01T12:00:00.123456789Z", "--", "web1"},
	}
	bad := [][]string{
		{"stats", "--format", "{{json .}}", "--", "web1"},
		{"stats", "--no-stream", "--format", "{{json .}}"},
		{"stats", "--no-stream", "--format", "{{json .}}", "--", "-a"},
		{"stats", "--no-stream", "--all", "--format", "{{json .}}", "--", "a"},
		{"system", "prune", "-af"},
		{"system", "df", "-v"},
		{"system", "df", "--format", "{{.Type}}"},
		{"logs", "--tail", "100", "--timestamps", "--since", "yesterday", "--", "web1"},
		{"logs", "--tail", "100", "--timestamps", "--since", "10m;id", "--", "web1"},
		{"logs", "--tail", "100", "--timestamps", "--until", "10m", "--", "web1"},
		{"logs", "--tail", "100", "--timestamps", "--follow", "--", "web1"},
	}
	for _, id := range []string{"docker", "podman"} {
		for _, a := range ok {
			if err := checkArgs(id, Opts{}, a); err != nil {
				t.Errorf("%s %v refused: %v", id, a, err)
			}
		}
		for _, a := range bad {
			if err := checkArgs(id, Opts{}, a); !errors.Is(err, ErrNotAllowed) {
				t.Errorf("%s %v allowed (%v)", id, a, err)
			}
		}
	}
}
