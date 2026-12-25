package containers

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
)

// fakeDaemon is a small stand-in for a container runtime: it keeps containers in memory and answers the command
// lines NimVor is allowed to run (the FakeRunner refuses any other, so a test also proves the line is allowed).
type fakeDaemon struct {
	c             map[string]map[string]any
	envFiles      map[string]string // name -> env file content read while it existed
	failStart     bool
	dieAfterStart bool
	created       map[string][]string
}

func newDaemon() *fakeDaemon {
	return &fakeDaemon{c: map[string]map[string]any{}, envFiles: map[string]string{}}
}

func (d *fakeDaemon) add(name string, managed bool, running bool) {
	labels := map[string]string{}
	if managed {
		labels["nimvor.managed"] = "true"
		labels["nimvor.owner"] = "7"
	}
	d.c[name] = map[string]any{
		"Id": "0123456789abcdef0123456789abcdef", "Image": "sha256:bf8527eb54c3aaaaaaaa", "Name": "/" + name, "Created": "2026-09-01T12:00:00Z",
		"State":           map[string]any{"Status": map[bool]string{true: "running", false: "exited"}[running], "Running": running},
		"Config":          map[string]any{"Image": "nginx:1.27", "Labels": labels, "Env": []string{"PATH=/usr/bin", "DB_PASSWORD=hunter2-secret"}, "Cmd": []string{"nginx"}},
		"HostConfig":      map[string]any{"SecurityOpt": []string{"no-new-privileges"}, "PortBindings": map[string]any{"80/tcp": []map[string]string{{"HostIp": "127.0.0.1", "HostPort": "18080"}}}, "RestartPolicy": map[string]any{"Name": "unless-stopped"}, "Memory": 536870912, "NanoCpus": 1500000000, "NetworkMode": "bridge"},
		"NetworkSettings": map[string]any{"Ports": map[string]any{}, "Networks": map[string]any{"bridge": map[string]string{"IPAddress": "172.17.0.2"}}},
		"Mounts":          []map[string]any{{"Type": "volume", "Name": "data1", "Destination": "/data", "RW": true}},
	}
}

func (d *fakeDaemon) setState(name, status string, running bool) {
	d.c[name]["State"] = map[string]any{"Status": status, "Running": running, "Paused": status == "paused"}
}

func (d *fakeDaemon) respond(f *fx) func(string, []string) (string, error, bool) {
	return func(id string, args []string) (string, error, bool) {
		if id != "docker" {
			return "", nil, false
		}
		key := strings.Join(args, " ")
		switch {
		case key == "info --format {{json .}}":
			return dockerInfo, nil, true
		case key == "ps -a --filter label=nimvor.managed=true --format {{.Names}}":
			var out []string
			for n, c := range d.c {
				if c["Config"].(map[string]any)["Labels"].(map[string]string)["nimvor.managed"] == "true" {
					out = append(out, n)
				}
			}
			return strings.Join(out, "\n"), nil, true
		case args[0] == "inspect":
			var out []string
			for _, n := range args[4:] {
				if c, ok := d.c[n]; ok {
					b, _ := json.Marshal(c)
					out = append(out, string(b))
				}
			}
			if len(out) == 0 {
				return "Error: No such container: " + args[4], errors.New("exit status 1"), true
			}
			return strings.Join(out, "\n"), nil, true
		case args[0] == "create":
			name := args[2]
			if _, ok := d.c[name]; ok {
				return "Conflict. The container name is already in use", errors.New("exit 125"), true
			}
			for i, a := range args {
				if a == "--env-file" {
					b, _ := os.ReadFile(filepath.Join(f.h.Base, args[i+1]))
					d.envFiles[name] = string(b)
				}
			}
			d.add(name, true, false)
			if d.created == nil {
				d.created = map[string][]string{}
			}
			d.created[name] = args
			d.c[name]["Config"].(map[string]any)["Labels"].(map[string]string)["marker"] = "new"
			return "0123456789abcdef", nil, true
		case args[0] == "start":
			if d.failStart {
				return "Error response from daemon: failed to create task: exec: \"nope\": executable file not found", errors.New("exit 1"), true
			}
			d.setState(args[2], "running", true)
			if d.dieAfterStart {
				d.setState(args[2], "exited", false)
			}
			return args[2], nil, true
		case args[0] == "stop":
			d.setState(args[2], "exited", false)
			return args[2], nil, true
		case args[0] == "restart":
			d.setState(args[2], "running", true)
			return args[2], nil, true
		case args[0] == "pause":
			d.setState(args[2], "paused", true)
			return args[2], nil, true
		case args[0] == "unpause":
			d.setState(args[2], "running", true)
			return args[2], nil, true
		case args[0] == "rename":
			c := d.c[args[2]]
			delete(d.c, args[2])
			c["Name"] = "/" + args[3]
			d.c[args[3]] = c
			return "", nil, true
		case args[0] == "rm":
			name := args[len(args)-1]
			if running := d.c[name]["State"].(map[string]any)["Running"].(bool); running && args[1] != "-f" {
				return "Error response from daemon: cannot remove a running container", errors.New("exit 1"), true
			}
			delete(d.c, name)
			return name, nil, true
		case args[0] == "logs":
			return "2026-09-01T12:00:00Z hello\n", nil, true
		}
		return "", nil, false
	}
}

func lifecycle(t *testing.T) (*fx, *fakeDaemon) {
	f := setup(t, true, false)
	d := newDaemon()
	f.h.Respond = d.respond(f)
	return f, d
}

func freeTCPPort(t *testing.T) int {
	l, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer l.Close()
	return l.Addr().(*net.TCPAddr).Port
}

func (f *fx) createJob(in map[string]any) (map[string]any, error) {
	f.t.Helper()
	m, err := f.call("container.create", in)
	if err != nil {
		return nil, err
	}
	f.h.Env.Jobs.Drain()
	j, err := f.h.Env.Jobs.Get(m["job_id"].(string))
	if err != nil {
		f.t.Fatal(err)
	}
	if j.Status != "succeeded" {
		return nil, fmt.Errorf("job %s: %s", j.Status, j.Error)
	}
	b, _ := json.Marshal(j.Result)
	var out map[string]any
	json.Unmarshal(b, &out)
	return out, nil
}

func create(over map[string]any) map[string]any {
	in := map[string]any{"engine": "docker", "name": "web1", "image": "nginx:1.27", "owner": "7", "start": true}
	for k, v := range over {
		in[k] = v
	}
	return in
}

func TestCreateBuildsASafeContainerAndKeepsSecretsOffTheCommandLine(t *testing.T) {
	f, d, _, vn := volnetFx(t)
	vn.nets["appnet"] = &netState{managed: true, containers: map[string]string{}}
	port := freeTCPPort(t)
	res, err := f.createJob(create(map[string]any{
		"ports":  []map[string]any{{"host_port": port, "container_port": 80}},
		"env":    []map[string]any{{"name": "DB_PASSWORD", "value": "hunter2-secret"}, {"name": "MODE", "value": "prod"}},
		"mounts": []map[string]any{{"source": "data1", "target": "/data"}, {"source": "data:site/files", "target": "/files", "read_only": true}},
		"memory": "512m", "cpus": "1.5", "network": "appnet", "command": []string{"nginx", "-g", "daemon off;"},
		"labels": map[string]string{"team": "web"},
	}))
	if err != nil {
		t.Fatal(err)
	}
	var line string
	for _, c := range f.h.Runner.Calls {
		if strings.HasPrefix(c, "docker create") {
			line = c
		}
	}
	for _, want := range []string{"--label nimvor.managed=true", "--label nimvor.owner=7", "--label team=web", fmt.Sprintf("-p 127.0.0.1:%d:80/tcp", port), "--restart unless-stopped", "--security-opt no-new-privileges", "-v data1:/data", "-v /var/lib/nimvor-containers/data/web1/site/files:/files:ro", "--memory 512m", "--cpus 1.5", "--network appnet", "-- nginx:1.27 nginx -g daemon off;"} {
		if !strings.Contains(line, want) {
			t.Errorf("create line lacks %q:\n%s", want, line)
		}
	}
	if strings.Contains(line, "hunter2-secret") || strings.Contains(line, "prod") {
		t.Fatalf("an environment value is on the command line: %s", line)
	}
	if d.envFiles["web1"] != "DB_PASSWORD=hunter2-secret\nMODE=prod\n" {
		t.Fatalf("env file: %q", d.envFiles["web1"])
	}
	// The file with the values is gone once the container exists, and the data folder exists.
	entries, _ := os.ReadDir(filepath.Join(f.h.Base, "var/lib/nimvor-containers/env"))
	if len(entries) != 0 {
		t.Fatalf("env file left behind: %v", entries)
	}
	if !f.h.Exists("/var/lib/nimvor-containers/data/web1/site/files") {
		t.Fatal("data folder not created")
	}
	if res["running"] != true || res["name"] != "web1" {
		t.Fatalf("result: %v", res)
	}
	b, _ := json.Marshal(res)
	if strings.Contains(string(b), "hunter2-secret") {
		t.Fatal("a secret is in the answer")
	}
	if !contains(strings.Split(strings.Join(f.calls("docker start"), "|"), "|"), "docker start -- web1") {
		t.Fatalf("not started: %v", f.h.Runner.Calls)
	}
}

func TestPublicPortsNeedExplicitApprovalAndLoopbackIsTheDefault(t *testing.T) {
	f, _ := lifecycle(t)
	port := freeTCPPort(t)
	_, err := f.call("container.create", create(map[string]any{"ports": []map[string]any{{"host_ip": "0.0.0.0", "host_port": port, "container_port": 80}}}))
	var ae *actions.Error
	if !errors.As(err, &ae) || !strings.Contains(ae.Message, "reachable from other computers") {
		t.Fatalf("want a refusal, got %v", err)
	}
	if len(f.calls("docker create")) != 0 {
		t.Fatal("created anyway")
	}
	if _, err := f.createJob(create(map[string]any{"allow_public": true, "ports": []map[string]any{{"host_ip": "0.0.0.0", "host_port": port, "container_port": 80}}})); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(strings.Join(f.calls("docker create"), ""), fmt.Sprintf("-p 0.0.0.0:%d:80/tcp", port)) {
		t.Fatal("approved public port missing")
	}
}

func TestCreateRefusesBadInputBeforeTouchingTheRuntime(t *testing.T) {
	f, _ := lifecycle(t)
	cases := map[string]map[string]any{
		"name":          {"name": "-rf"},
		"name slash":    {"name": "a/b"},
		"image":         {"image": "nginx;id"},
		"image dots":    {"image": "../../x"},
		"owner":         {"owner": "7;id"},
		"env name":      {"env": []map[string]any{{"name": "A B", "value": "x"}}},
		"env newline":   {"env": []map[string]any{{"name": "A", "value": "x\nB=y"}}},
		"env twice":     {"env": []map[string]any{{"name": "A", "value": "1"}, {"name": "A", "value": "2"}}},
		"mount target":  {"mounts": []map[string]any{{"source": "v", "target": "/a/../etc"}}},
		"mount root":    {"mounts": []map[string]any{{"source": "v", "target": "/"}}},
		"host path":     {"mounts": []map[string]any{{"source": "/etc", "target": "/x"}}},
		"data escape":   {"mounts": []map[string]any{{"source": "data:../../etc", "target": "/x"}}},
		"network host":  {"network": "host"},
		"label nimvor":  {"labels": map[string]string{"nimvor.managed": "false"}},
		"label upper":   {"labels": map[string]string{"Bad": "x"}},
		"restart":       {"restart": "sometimes"},
		"cpus":          {"cpus": "lots"},
		"memory":        {"memory": "1TB"},
		"user":          {"user": "root"},
		"workdir":       {"workdir": "relative"},
		"port range":    {"ports": []map[string]any{{"host_port": 70000, "container_port": 80}}},
		"port twice":    {"ports": []map[string]any{{"host_port": 8080, "container_port": 80}, {"host_port": 8080, "container_port": 81}}},
		"bad ip":        {"ports": []map[string]any{{"host_ip": "localhost", "host_port": 8080, "container_port": 80}}},
		"health":        {"health": map[string]any{"command": "", "interval": "1s"}},
		"unknown field": {"privileged": true},
		"engine":        {"engine": "lxc"},
	}
	for why, over := range cases {
		if _, err := f.call("container.create", create(over)); err == nil {
			t.Errorf("%s: accepted", why)
		}
	}
	if len(f.calls("docker create")) != 0 || len(f.calls("docker start")) != 0 {
		t.Fatalf("the runtime was used: %v", f.h.Runner.Calls)
	}
}

func TestCreateRefusesADuplicateNameAndAPortInUse(t *testing.T) {
	f, d := lifecycle(t)
	d.add("web1", true, true)
	_, err := f.createJob(create(nil))
	if err == nil || !strings.Contains(err.Error(), "already exists") {
		t.Fatalf("duplicate: %v", err)
	}
	l, _ := net.Listen("tcp", "127.0.0.1:0")
	defer l.Close()
	busy := l.Addr().(*net.TCPAddr).Port
	_, err = f.createJob(create(map[string]any{"name": "web2", "ports": []map[string]any{{"host_port": busy, "container_port": 80}}}))
	if err == nil || !strings.Contains(err.Error(), "already in use") {
		t.Fatalf("port: %v", err)
	}
	if len(f.calls("docker create")) != 0 {
		t.Fatal("created")
	}
}

func TestAContainerThatDoesNotStartIsKeptAndTheReasonIsReported(t *testing.T) {
	f, d := lifecycle(t)
	d.failStart = true
	_, err := f.createJob(create(nil))
	if err == nil || !strings.Contains(err.Error(), "did not start") {
		t.Fatalf("%v", err)
	}
	if _, ok := d.c["web1"]; !ok {
		t.Fatal("the container was removed, its log cannot be read")
	}
}

func TestOnlyContainersNimVorCreatedAreListedOrChanged(t *testing.T) {
	f, d := lifecycle(t)
	d.add("mine", true, true)
	d.add("foreign", false, true)
	m, err := f.call("container.list", map[string]any{"engine": "docker"})
	if err != nil {
		t.Fatal(err)
	}
	list := m["containers"].([]any)
	if len(list) != 1 || list[0].(map[string]any)["name"] != "mine" {
		t.Fatalf("list: %v", list)
	}
	for _, verb := range []string{"start", "stop", "restart", "pause", "unpause", "remove", "logs", "inspect"} {
		_, err := f.call("container."+verb, map[string]any{"engine": "docker", "name": "foreign", "force": true})
		var ae *actions.Error
		if !errors.As(err, &ae) || ae.Status != 404 {
			t.Errorf("%s on a foreign container: %v", verb, err)
		}
	}
	_, err = f.call("container.rename", map[string]any{"engine": "docker", "name": "foreign", "new_name": "x"})
	if err == nil {
		t.Error("renamed a foreign container")
	}
	for _, c := range f.h.Runner.Calls {
		for _, v := range []string{"docker start", "docker stop", "docker rm", "docker rename", "docker pause", "docker logs", "docker restart"} {
			if strings.HasPrefix(c, v) {
				t.Fatalf("ran %q on a container NimVor did not create", c)
			}
		}
	}
}

func TestListAndInspectNeverContainEnvironmentValues(t *testing.T) {
	f, d := lifecycle(t)
	d.add("mine", true, true)
	for _, a := range []string{"container.list", "container.inspect"} {
		m, err := f.call(a, map[string]any{"engine": "docker", "name": "mine"})
		if err != nil {
			t.Fatal(err)
		}
		b, _ := json.Marshal(m)
		if strings.Contains(string(b), "hunter2") {
			t.Fatalf("%s leaks a value: %s", a, b)
		}
		if !strings.Contains(string(b), "DB_PASSWORD") {
			t.Fatalf("%s lacks the variable name", a)
		}
	}
	m, _ := f.call("container.inspect", map[string]any{"engine": "docker", "name": "mine"})
	if m["cpus"] != 1.5 || m["memory_mb"] != float64(512) || m["owner"] != "7" || m["restart"] != "unless-stopped" {
		t.Fatalf("%v", m)
	}
	if p := m["ports"].([]any)[0].(map[string]any); p["host_ip"] != "127.0.0.1" || p["host_port"] != float64(18080) || p["container_port"] != float64(80) {
		t.Fatalf("ports: %v", p)
	}
}

func TestLifecycleVerbsChangeStateAndAreIdempotent(t *testing.T) {
	f, d := lifecycle(t)
	d.add("mine", true, false)
	state := func() string {
		m, _ := f.call("container.inspect", map[string]any{"engine": "docker", "name": "mine"})
		return m["state"].(string)
	}
	steps := []struct{ verb, want string }{{"start", "running"}, {"pause", "paused"}, {"unpause", "running"}, {"restart", "running"}, {"stop", "exited"}}
	for _, s := range steps {
		if _, err := f.call("container."+s.verb, map[string]any{"engine": "docker", "name": "mine"}); err != nil {
			t.Fatal(s.verb, err)
		}
		if got := state(); got != s.want {
			t.Fatalf("after %s: %s", s.verb, got)
		}
	}
	n := len(f.calls("docker stop"))
	f.call("container.stop", map[string]any{"engine": "docker", "name": "mine"})
	if len(f.calls("docker stop")) != n {
		t.Fatal("stopping a stopped container ran again")
	}
	if _, err := f.call("container.pause", map[string]any{"engine": "docker", "name": "mine"}); err == nil {
		t.Fatal("paused a stopped container")
	}
}

func TestRemoveNeedsForceForARunningContainerAndNeverRemovesVolumes(t *testing.T) {
	f, d := lifecycle(t)
	d.add("mine", true, true)
	_, err := f.call("container.remove", map[string]any{"engine": "docker", "name": "mine"})
	var ae *actions.Error
	if !errors.As(err, &ae) || ae.Status != 409 || !strings.Contains(ae.Message, "running") {
		t.Fatalf("%v", err)
	}
	if _, err := f.call("container.remove", map[string]any{"engine": "docker", "name": "mine", "force": true}); err != nil {
		t.Fatal(err)
	}
	if _, ok := d.c["mine"]; ok {
		t.Fatal("still there")
	}
	for _, c := range f.calls("docker rm") {
		if strings.Contains(c, " -v") {
			t.Fatalf("volumes removed: %s", c)
		}
	}
}

func TestRenameRefusesAnExistingNameAndLogsAreBounded(t *testing.T) {
	f, d := lifecycle(t)
	d.add("a", true, true)
	d.add("b", true, true)
	if _, err := f.call("container.rename", map[string]any{"engine": "docker", "name": "a", "new_name": "b"}); err == nil {
		t.Fatal("renamed over another container")
	}
	if _, err := f.call("container.rename", map[string]any{"engine": "docker", "name": "a", "new_name": "c"}); err != nil {
		t.Fatal(err)
	}
	if _, ok := d.c["c"]; !ok {
		t.Fatal("not renamed")
	}
	f.call("container.logs", map[string]any{"engine": "docker", "name": "c", "tail": 999999})
	got := f.calls("docker logs")
	if len(got) != 1 || !strings.Contains(got[0], "--tail 200 ") {
		t.Fatalf("an unbounded tail reached the runtime: %v", got)
	}
}

func TestContainerActionsNeedAnAnsweringRuntimeAndTheWriteGate(t *testing.T) {
	f := setup(t, false, false)
	_, err := f.call("container.list", map[string]any{"engine": "docker"})
	var ae *actions.Error
	if !errors.As(err, &ae) || ae.Status != 404 {
		t.Fatalf("%v", err)
	}
	r := actions.NewRegistry(false)
	Register(r, f.h.Env)
	for _, n := range []string{"container.create", "container.start", "container.stop", "container.restart", "container.pause", "container.unpause", "container.rename", "container.remove"} {
		if _, err := r.Lookup(n); err == nil {
			t.Errorf("%s callable with writes off", n)
		}
	}
	for _, n := range []string{"container.list", "container.inspect", "container.logs"} {
		if _, err := r.Lookup(n); err != nil {
			t.Errorf("%s: %v", n, err)
		}
	}
}

var _ = context.Background
