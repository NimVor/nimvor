package containers

import (
	"errors"
	"strings"
	"testing"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
)

func recreateFx(t *testing.T) (*fx, *fakeDaemon, *imageStore, *volNetStore) {
	settleDelay = time.Millisecond
	f, d, s, v := volnetFx(t)
	s.add("bf8527eb54c3", "nginx:1.27")
	v.vols["data1"] = true
	d.add("web1", true, true)
	return f, d, s, v
}

func (f *fx) recreate(in map[string]any) (map[string]any, error) {
	f.t.Helper()
	in["engine"], in["name"] = "docker", "web1"
	m, err := f.call("container.recreate", in)
	if err != nil {
		return nil, err
	}
	f.h.Env.Jobs.Drain()
	j, _ := f.h.Env.Jobs.Get(m["job_id"].(string))
	if j.Status != "succeeded" {
		return map[string]any{"log": j.Error}, errors.New(j.Error)
	}
	return nil, nil
}

func TestRecreateWithANewImageKeepsEnvironmentDataAndPortsAndRemovesTheOldContainer(t *testing.T) {
	f, d, s, _ := recreateFx(t)
	if _, err := f.recreate(map[string]any{"image": "nginx:1.28"}); err != nil {
		t.Fatal(err)
	}
	if got := s.pulled; len(got) != 1 || got[0] != "nginx:1.28" {
		t.Fatalf("pulled %v", got)
	}
	var order []string
	for _, c := range f.h.Runner.Calls {
		for _, p := range []string{"docker pull", "docker stop -- web1", "docker rename -- web1 web1-old", "docker create --name web1", "docker start -- web1", "docker rm -- web1-old"} {
			if strings.HasPrefix(c, p) {
				order = append(order, p)
			}
		}
	}
	want := "docker pull|docker stop -- web1|docker rename -- web1 web1-old|docker create --name web1|docker start -- web1|docker rm -- web1-old"
	if strings.Join(order, "|") != want {
		t.Fatalf("order:\n%s\nwant:\n%s", strings.Join(order, "|"), want)
	}
	args := strings.Join(d.created["web1"], " ")
	for _, w := range []string{"-p 127.0.0.1:18080:80/tcp", "-v data1:/data", "--restart unless-stopped", "--memory 512m", "--cpus 1.5", "--security-opt no-new-privileges", "--label nimvor.owner=7", "-- nginx:1.28"} {
		if !strings.Contains(args, w) {
			t.Errorf("create line lacks %q: %s", w, args)
		}
	}
	if strings.Contains(args, "hunter2") || strings.Contains(args, "PATH") || strings.Contains(args, "nginx -") {
		t.Fatalf("create line: %s", args)
	}
	if d.envFiles["web1"] != "DB_PASSWORD=hunter2-secret\n" {
		t.Fatalf("env file: %q (image's own PATH must not be pinned)", d.envFiles["web1"])
	}
	if _, ok := d.c["web1-old"]; ok {
		t.Fatal("old container kept after success")
	}
	if d.c["web1"]["Config"].(map[string]any)["Labels"].(map[string]string)["marker"] != "new" {
		t.Fatal("not the new container")
	}
	for _, c := range f.calls("docker rm") {
		if strings.Contains(c, " -v") {
			t.Fatalf("volumes removed: %s", c)
		}
	}
}

func TestRecreateRollsBackWhenTheNewContainerDoesNotStart(t *testing.T) {
	f, d, _, _ := recreateFx(t)
	d.failStart = true
	_, err := f.recreate(map[string]any{})
	if err == nil || !strings.Contains(err.Error(), "was not changed") {
		t.Fatalf("%v", err)
	}
	if _, ok := d.c["web1-old"]; ok {
		t.Fatal("old container left under its set-aside name")
	}
	c, ok := d.c["web1"]
	if !ok {
		t.Fatal("the container is gone")
	}
	if c["Config"].(map[string]any)["Labels"].(map[string]string)["marker"] == "new" {
		t.Fatal("the failed replacement was kept")
	}
	if len(f.calls("docker rename -- web1-old web1")) != 1 || len(f.calls("docker rm -f -- web1")) != 1 {
		t.Fatalf("rollback calls: %v", f.h.Runner.Calls)
	}
	if strings.Contains(err.Error(), "hunter2") {
		t.Fatal("secret in the error")
	}
}

func TestRecreateRollsBackWhenTheNewContainerStartsButDoesNotStayUp(t *testing.T) {
	f, d, _, _ := recreateFx(t)
	d.dieAfterStart = true
	if _, err := f.recreate(map[string]any{}); err == nil || !strings.Contains(err.Error(), "did not stay running") {
		t.Fatalf("%v", err)
	}
	if _, ok := d.c["web1-old"]; ok {
		t.Fatal("old container left under its set-aside name")
	}
}

func TestRecreateRefusesWhatItCannotCarryOverAndChangesNothing(t *testing.T) {
	f, d, _, v := recreateFx(t)
	d.c["web1"]["Mounts"] = []map[string]any{{"Type": "volume", "Name": strings.Repeat("a1", 32), "Destination": "/var/lib/x", "RW": true}}
	if _, err := f.recreate(map[string]any{}); err == nil || !strings.Contains(err.Error(), "unnamed volume") {
		t.Fatalf("anonymous volume: %v", err)
	}
	d.c["web1"]["Mounts"] = []map[string]any{{"Type": "bind", "Source": "/etc", "Destination": "/x", "RW": true}}
	if _, err := f.recreate(map[string]any{}); err == nil || !strings.Contains(err.Error(), "NimVor did not set up") {
		t.Fatalf("foreign bind: %v", err)
	}
	d.add("web1", true, true)
	v.nets["theirs"] = &netState{containers: map[string]string{}}
	net := "theirs"
	_ = net
	if _, err := f.recreate(map[string]any{"network": "theirs"}); err == nil {
		t.Fatal("moved onto a foreign network")
	}
	if _, err := f.recreate(map[string]any{"set_ports": true, "ports": []map[string]any{{"host_ip": "0.0.0.0", "host_port": 18081, "container_port": 80}}}); err == nil || !strings.Contains(err.Error(), "reachable from other computers") {
		t.Fatalf("public port without approval: %v", err)
	}
	if _, err := f.recreate(map[string]any{"image": "nginx;id"}); err == nil {
		t.Fatal("bad image accepted")
	}
	for _, c := range f.h.Runner.Calls {
		for _, p := range []string{"docker stop", "docker rename", "docker create", "docker rm"} {
			if strings.HasPrefix(c, p) {
				t.Fatalf("changed something before refusing: %s", c)
			}
		}
	}
}

func TestRecreateStopsNothingWhenTheDownloadFails(t *testing.T) {
	f, _, _, _ := recreateFx(t)
	_, err := f.recreate(map[string]any{"image": "missing:2"})
	if err == nil || !strings.Contains(err.Error(), "was not changed") {
		t.Fatalf("%v", err)
	}
	if len(f.calls("docker stop")) != 0 || len(f.calls("docker rename")) != 0 {
		t.Fatalf("the container was touched: %v", f.h.Runner.Calls)
	}
}

func TestRecreateOfAStoppedContainerStaysStopped(t *testing.T) {
	f, d, _, _ := recreateFx(t)
	d.setState("web1", "exited", false)
	if _, err := f.recreate(map[string]any{"restart": "always", "memory": nil}); err != nil {
		t.Fatal(err)
	}
	if len(f.calls("docker stop")) != 0 || len(f.calls("docker start")) != 0 {
		t.Fatalf("a stopped container was started or stopped: %v", f.h.Runner.Calls)
	}
	if !strings.Contains(strings.Join(d.created["web1"], " "), "--restart always") {
		t.Fatal("change not applied")
	}
}

func TestRecreateRefusesALeftoverOldContainerAndForeignContainers(t *testing.T) {
	f, d, _, _ := recreateFx(t)
	d.add("web1-old", true, false)
	if _, err := f.recreate(map[string]any{}); err == nil || !strings.Contains(err.Error(), "left over") {
		t.Fatalf("%v", err)
	}
	delete(d.c, "web1-old")
	d.add("foreign", false, true)
	_, err := f.call("container.recreate", map[string]any{"engine": "docker", "name": "foreign"})
	var ae *actions.Error
	if !errors.As(err, &ae) || ae.Status != 404 {
		t.Fatalf("%v", err)
	}
}

func TestPlanFindsProblemsWithoutChangingAnything(t *testing.T) {
	f, d, s, v := volnetFx(t)
	s.add("bf8527eb54c3", "nginx:1.27")
	v.vols["foreign"] = false
	d.add("taken", true, true)
	plan := func(over map[string]any) map[string]any {
		m, err := f.call("container.plan", create(over))
		if err != nil {
			t.Fatal(err)
		}
		return m
	}
	ok := plan(map[string]any{"name": "fresh", "image": "nginx:1.27"})
	if ok["ok"] != true || len(ok["errors"].([]any)) != 0 || ok["download"] != false {
		t.Fatalf("ok plan: %v", ok)
	}
	bad := plan(map[string]any{"name": "taken", "mounts": []map[string]any{{"source": "foreign", "target": "/x"}}, "network": "nowhere"})
	if bad["ok"] != false || len(bad["errors"].([]any)) != 3 {
		t.Fatalf("bad plan: %v", bad)
	}
	pub := plan(map[string]any{"name": "pub", "image": "ghcr.io/x/app:latest", "allow_public": true, "ports": []map[string]any{{"host_ip": "0.0.0.0", "host_port": freeTCPPort(t), "container_port": 80}}})
	if pub["download"] != true || len(pub["warnings"].([]any)) != 2 {
		t.Fatalf("public plan: %v", pub)
	}
	if invalid := plan(map[string]any{"name": "-x"}); invalid["ok"] != false {
		t.Fatal("invalid name planned")
	}
	for _, c := range f.h.Runner.Calls {
		for _, p := range []string{"docker create", "docker volume create", "docker start", "docker pull", "docker network create"} {
			if strings.HasPrefix(c, p) {
				t.Fatalf("plan changed something: %s", c)
			}
		}
	}
}
