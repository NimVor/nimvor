package containers

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"encoding/json"
	"errors"
	"io"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
)

type volNetStore struct {
	vols    map[string]bool   // name -> managed
	compose map[string]string // name -> Compose project label
	nets    map[string]*netState
	cpFail  bool
	cpStdin []byte
}

type netState struct {
	managed    bool
	internal   bool
	subnet     string
	containers map[string]string
}

func (s *volNetStore) wrap(f *fx, d *fakeDaemon, st *imageStore) {
	base := f.h.Respond
	s.vols = map[string]bool{}
	s.compose = map[string]string{}
	s.nets = map[string]*netState{"bridge": {containers: map[string]string{}}, "host": {containers: map[string]string{}}, "none": {containers: map[string]string{}}}
	f.h.Respond = func(id string, args []string) (string, error, bool) {
		if id != "docker" {
			return base(id, args)
		}
		switch args[0] {
		case "volume":
			switch args[1] {
			case "ls":
				var out []string
				byProject := strings.Contains(strings.Join(args, " "), "label=com.docker.compose.project ")
				for n, m := range s.vols {
					if (!byProject && m) || (byProject && s.compose[n] != "") {
						out = append(out, n)
					}
				}
				return strings.Join(out, "\n"), nil, true
			case "inspect":
				var out []string
				for _, n := range args[5:] {
					if m, ok := s.vols[n]; ok {
						labels := map[string]string{}
						if m {
							labels["nimvor.managed"] = "true"
						}
						if project := s.compose[n]; project != "" {
							labels["com.docker.compose.project"] = project
						}
						b, _ := json.Marshal(map[string]any{"Name": n, "Driver": "local", "Mountpoint": "/var/lib/docker/volumes/" + n + "/_data", "CreatedAt": "2026-09-01T12:00:00Z", "Labels": labels})
						out = append(out, string(b))
					}
				}
				if len(out) == 0 {
					return "Error: no such volume", errors.New("exit 1"), true
				}
				return strings.Join(out, "\n"), nil, true
			case "create":
				s.vols[args[5]] = true
				return args[5], nil, true
			case "rm":
				if _, used := volumeUsed(d, args[3]); used {
					return "Error response from daemon: remove " + args[3] + ": volume is in use", errors.New("exit 1"), true
				}
				delete(s.vols, args[3])
				return args[3], nil, true
			}
		case "network":
			switch args[1] {
			case "ls":
				var out []string
				for n := range s.nets {
					out = append(out, n)
				}
				return strings.Join(out, "\n"), nil, true
			case "inspect":
				var out []string
				for _, n := range args[5:] {
					if ns, ok := s.nets[n]; ok {
						labels := map[string]string{}
						if ns.managed {
							labels["nimvor.managed"] = "true"
						}
						members := map[string]any{}
						for c, ip := range ns.containers {
							members["id-"+c] = map[string]string{"Name": c, "IPv4Address": ip + "/16"}
						}
						cfg := []map[string]string{}
						if ns.subnet != "" {
							cfg = append(cfg, map[string]string{"Subnet": ns.subnet, "Gateway": "10.77.0.1"})
						}
						b, _ := json.Marshal(map[string]any{"Name": n, "Id": "abcdef0123456789", "Driver": "bridge", "Internal": ns.internal, "Labels": labels, "IPAM": map[string]any{"Config": cfg}, "Containers": members})
						out = append(out, string(b))
					}
				}
				if len(out) == 0 {
					return "Error: network not found", errors.New("exit 1"), true
				}
				return strings.Join(out, "\n"), nil, true
			case "create":
				ns := &netState{managed: true, containers: map[string]string{}}
				for i, a := range args {
					if a == "--internal" {
						ns.internal = true
					}
					if a == "--subnet" {
						ns.subnet = args[i+1]
					}
				}
				if ns.subnet == "10.1.0.0/16" {
					return "Error response from daemon: invalid pool request: Pool overlaps with other one on this address space", errors.New("exit 1"), true
				}
				s.nets[args[len(args)-1]] = ns
				return "id", nil, true
			case "connect":
				s.nets[args[3]].containers[args[4]] = "10.77.0.2"
				return "", nil, true
			case "disconnect":
				delete(s.nets[args[3]].containers, args[4])
				return "", nil, true
			case "rm":
				delete(s.nets, args[3])
				return "", nil, true
			}
		case "cp":
			if s.cpFail {
				return "Error response from daemon: no space left on device", errors.New("exit 1"), true
			}
			return "", nil, true
		}
		return base(id, args)
	}
	_ = st
}

func volumeUsed(d *fakeDaemon, vol string) (string, bool) {
	for n, c := range d.c {
		if m, ok := c["Mounts"].([]map[string]any); ok {
			for _, mm := range m {
				if mm["Name"] == vol {
					return n, true
				}
			}
		}
	}
	return "", false
}

func volnetFx(t *testing.T) (*fx, *fakeDaemon, *imageStore, *volNetStore) {
	f, d := lifecycle(t)
	s := &imageStore{}
	withImages(f, d, s)
	v := &volNetStore{}
	v.wrap(f, d, s)
	return f, d, s, v
}

func (f *fx) writeVolumeFile(name, rel, content string) string {
	p := filepath.Join(f.h.Base, "var/lib/docker/volumes", name, "_data", rel)
	os.MkdirAll(filepath.Dir(p), 0o755)
	os.WriteFile(p, []byte(content), 0o640)
	return p
}

func TestVolumesAreCreatedListedAndRemovedOnlyWhenTheyAreNimVorsAndUnused(t *testing.T) {
	f, d, _, v := volnetFx(t)
	v.vols["foreign"] = false
	if _, err := f.call("volume.create", map[string]any{"engine": "docker", "name": "data1"}); err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(f.calls("docker volume create"), ""); got != "docker volume create --label nimvor.managed=true -- data1" {
		t.Fatalf("create line: %s", got)
	}
	if _, err := f.call("volume.create", map[string]any{"engine": "docker", "name": "data1"}); err == nil {
		t.Fatal("created twice")
	}
	d.add("web1", true, true) // mounts data1
	m, _ := f.call("volume.list", map[string]any{"engine": "docker"})
	list := m["volumes"].([]any)
	if len(list) != 1 || list[0].(map[string]any)["name"] != "data1" || list[0].(map[string]any)["used_by"].([]any)[0] != "web1" {
		t.Fatalf("list: %v", list)
	}
	for _, name := range []string{"foreign", "nope"} {
		_, err := f.call("volume.remove", map[string]any{"engine": "docker", "name": name})
		var ae *actions.Error
		if !errors.As(err, &ae) || ae.Status != 404 {
			t.Errorf("remove %s: %v", name, err)
		}
	}
	_, err := f.call("volume.remove", map[string]any{"engine": "docker", "name": "data1"})
	var ae *actions.Error
	if !errors.As(err, &ae) || ae.Status != 409 || !strings.Contains(ae.Message, "web1") {
		t.Fatalf("used volume: %v", err)
	}
	delete(d.c, "web1")
	if _, err := f.call("volume.remove", map[string]any{"engine": "docker", "name": "data1"}); err != nil {
		t.Fatal(err)
	}
	if _, ok := v.vols["data1"]; ok {
		t.Fatal("not removed")
	}
	for _, c := range f.calls("docker volume rm") {
		if strings.Contains(c, " -f") {
			t.Fatalf("forced: %s", c)
		}
	}
	for _, bad := range []string{"", "-x", "a/b", "a b", "../x"} {
		if _, err := f.call("volume.create", map[string]any{"engine": "docker", "name": bad}); err == nil {
			t.Errorf("%q accepted", bad)
		}
	}
}

func TestNewContainersCreateTheirVolumesLabelledAndRefuseForeignVolumesAndNetworks(t *testing.T) {
	f, _, _, v := volnetFx(t)
	v.vols["foreign"] = false
	v.nets["theirs"] = &netState{containers: map[string]string{}}
	v.nets["ours"] = &netState{managed: true, containers: map[string]string{}}
	if _, err := f.createJob(create(map[string]any{"mounts": []map[string]any{{"source": "pgdata", "target": "/var/lib/pg"}}, "network": "ours"})); err != nil {
		t.Fatal(err)
	}
	if !v.vols["pgdata"] {
		t.Fatal("the new volume is not labelled as NimVor's")
	}
	_, err := f.createJob(create(map[string]any{"name": "web2", "mounts": []map[string]any{{"source": "foreign", "target": "/x"}}}))
	if err == nil || !strings.Contains(err.Error(), "not created by NimVor") {
		t.Fatalf("foreign volume: %v", err)
	}
	_, err = f.createJob(create(map[string]any{"name": "web3", "network": "theirs"}))
	if err == nil || !strings.Contains(err.Error(), "not created by NimVor") {
		t.Fatalf("foreign network: %v", err)
	}
	if _, err := f.createJob(create(map[string]any{"name": "web4", "network": "nowhere"})); err == nil {
		t.Fatal("unknown network accepted")
	}
}

func TestBackupArchivesFilesAndLinksWithoutFollowingThem(t *testing.T) {
	f, _, _, v := volnetFx(t)
	v.vols["data1"] = true
	f.writeVolumeFile("data1", "a.txt", "hello")
	f.writeVolumeFile("data1", "sub/b.txt", "world")
	os.Symlink("/etc/passwd", filepath.Join(f.h.Base, "var/lib/docker/volumes/data1/_data/link"))
	m, err := f.call("volume.backup", map[string]any{"engine": "docker", "name": "data1"})
	if err != nil {
		t.Fatal(err)
	}
	f.h.Env.Jobs.Drain()
	j, _ := f.h.Env.Jobs.Get(m["job_id"].(string))
	if j.Status != "succeeded" {
		t.Fatalf("job: %+v", j)
	}
	b, _ := f.call("volume.backups", nil)
	list := b["backups"].([]any)
	if len(list) != 1 {
		t.Fatalf("backups: %v", list)
	}
	file := list[0].(map[string]any)["file"].(string)
	if !strings.HasPrefix(file, "data1--20260901-120000") {
		t.Fatalf("name: %s", file)
	}
	path := filepath.Join(f.h.Base, "var/lib/nimvor-containers/backups", file)
	if fi, _ := os.Stat(path); fi.Mode().Perm() != 0o600 {
		t.Fatalf("backup mode %v", fi.Mode().Perm())
	}
	got := map[string]string{}
	fh, _ := os.Open(path)
	gz, _ := gzip.NewReader(fh)
	tr := tar.NewReader(gz)
	for {
		h, err := tr.Next()
		if err != nil {
			break
		}
		body, _ := io.ReadAll(tr)
		got[h.Name] = string(body)
		if h.Name == "link" && (h.Typeflag != tar.TypeSymlink || h.Linkname != "/etc/passwd") {
			t.Fatalf("link header: %+v", h)
		}
	}
	if got["a.txt"] != "hello" || got["sub/b.txt"] != "world" || got["link"] != "" {
		t.Fatalf("archive: %v", got)
	}
	vm, _ := f.call("volume.list", map[string]any{"engine": "docker"})
	if vm["volumes"].([]any)[0].(map[string]any)["backups"] != float64(1) {
		t.Fatalf("count: %v", vm)
	}
	if _, err := f.call("volume.backup_remove", map[string]any{"engine": "docker", "file": "../../etc/passwd"}); err == nil {
		t.Fatal("removed a path")
	}
	if _, err := f.call("volume.backup_remove", map[string]any{"engine": "docker", "file": file}); err != nil {
		t.Fatal(err)
	}
	if b, _ := f.call("volume.backups", nil); len(b["backups"].([]any)) != 0 {
		t.Fatal("still listed")
	}
}

func TestBackupRefusesAForeignVolume(t *testing.T) {
	f, _, _, v := volnetFx(t)
	v.vols["theirs"] = false
	if _, err := f.call("volume.backup", map[string]any{"engine": "docker", "name": "theirs"}); err == nil {
		t.Fatal("backed up a volume NimVor does not manage")
	}
}

func makeBackup(t *testing.T, f *fx, name string, entries []tar.Header, bodies []string) string {
	dir := filepath.Join(f.h.Base, "var/lib/nimvor-containers/backups")
	os.MkdirAll(dir, 0o700)
	p := filepath.Join(dir, name)
	fh, _ := os.Create(p)
	gz := gzip.NewWriter(fh)
	tw := tar.NewWriter(gz)
	for i, h := range entries {
		h := h
		h.Size = int64(len(bodies[i]))
		tw.WriteHeader(&h)
		tw.Write([]byte(bodies[i]))
	}
	tw.Close()
	gz.Close()
	fh.Close()
	return name
}

func TestRestoreCopiesTheArchiveThroughAHelperContainerAndCleansUp(t *testing.T) {
	f, d, s, v := volnetFx(t)
	s.add("bf8527eb54c3", "alpine:3.20")
	file := makeBackup(t, f, "data1--20260901-120000.tar.gz", []tar.Header{{Name: "a.txt", Typeflag: tar.TypeReg, Mode: 0o644}}, []string{"hello"})
	m, err := f.call("volume.restore", map[string]any{"engine": "docker", "file": file, "volume": "restored"})
	if err != nil {
		t.Fatal(err)
	}
	f.h.Env.Jobs.Drain()
	j, _ := f.h.Env.Jobs.Get(m["job_id"].(string))
	if j.Status != "succeeded" {
		t.Fatalf("job: %+v", j)
	}
	if !v.vols["restored"] {
		t.Fatal("volume not created labelled")
	}
	if len(f.h.Runner.Stdins) == 0 {
		t.Fatal("nothing was sent to the runtime")
	}
	tr := tar.NewReader(strings.NewReader(f.h.Runner.Stdins[len(f.h.Runner.Stdins)-1]))
	h, err := tr.Next()
	if err != nil || h.Name != "a.txt" {
		t.Fatalf("stream: %v %v", h, err)
	}
	var create, cp, rm string
	for _, c := range f.h.Runner.Calls {
		switch {
		case strings.HasPrefix(c, "docker create --name nimvor-restore-"):
			create = c
		case strings.HasPrefix(c, "docker cp "):
			cp = c
		case strings.HasPrefix(c, "docker rm -f -- nimvor-restore-"):
			rm = c
		}
	}
	if !strings.Contains(create, "--label nimvor.managed=true -v restored:/restore -- alpine:3.20") || !strings.HasPrefix(cp, "docker cp - nimvor-restore-") || rm == "" {
		t.Fatalf("calls: create=%q cp=%q rm=%q", create, cp, rm)
	}
	_ = d
}

func TestRestoreIntoAnExistingVolumeNeedsConfirmationAndAStoppedContainer(t *testing.T) {
	f, d, s, v := volnetFx(t)
	s.add("bf8527eb54c3", "alpine:3.20")
	v.vols["data1"] = true
	file := makeBackup(t, f, "data1--20260901-120000.tar.gz", []tar.Header{{Name: "a.txt", Typeflag: tar.TypeReg, Mode: 0o644}}, []string{"x"})
	run := func(over map[string]any) error {
		in := map[string]any{"engine": "docker", "file": file, "volume": "data1"}
		for k, val := range over {
			in[k] = val
		}
		m, err := f.call("volume.restore", in)
		if err != nil {
			return err
		}
		f.h.Env.Jobs.Drain()
		j, _ := f.h.Env.Jobs.Get(m["job_id"].(string))
		if j.Status != "succeeded" {
			return errors.New(j.Error)
		}
		return nil
	}
	if err := run(nil); err == nil || !strings.Contains(err.Error(), "already exists") {
		t.Fatalf("without confirmation: %v", err)
	}
	d.add("web1", true, true) // running, mounts data1
	if err := run(map[string]any{"overwrite": true}); err == nil || !strings.Contains(err.Error(), "running") {
		t.Fatalf("running container: %v", err)
	}
	d.setState("web1", "exited", false)
	if err := run(map[string]any{"overwrite": true}); err != nil {
		t.Fatal(err)
	}
	v.vols["theirs"] = false
	if err := run(map[string]any{"volume": "theirs", "overwrite": true}); err == nil {
		t.Fatal("restored into a volume NimVor does not manage")
	}
}

func TestRestoreRefusesDangerousOrDamagedArchivesBeforeAnythingIsCreated(t *testing.T) {
	f, _, s, v := volnetFx(t)
	s.add("bf8527eb54c3", "alpine:3.20")
	cases := map[string]struct {
		h    []tar.Header
		body []string
	}{
		"traversal": {[]tar.Header{{Name: "../../etc/cron.d/x", Typeflag: tar.TypeReg, Mode: 0o644}}, []string{"x"}},
		"absolute":  {[]tar.Header{{Name: "/etc/passwd", Typeflag: tar.TypeReg, Mode: 0o644}}, []string{"x"}},
		"device":    {[]tar.Header{{Name: "dev", Typeflag: tar.TypeChar, Mode: 0o644}}, []string{""}},
		"hardlink":  {[]tar.Header{{Name: "h", Typeflag: tar.TypeLink, Linkname: "/etc/shadow", Mode: 0o644}}, []string{""}},
	}
	i := 0
	for why, c := range cases {
		i++
		file := makeBackup(t, f, "x--2026090"+string(rune('0'+i))+"-120000.tar.gz", c.h, c.body)
		m, err := f.call("volume.restore", map[string]any{"engine": "docker", "file": file, "volume": "v" + string(rune('a'+i))})
		if err != nil {
			t.Fatal(why, err)
		}
		f.h.Env.Jobs.Drain()
		if j, _ := f.h.Env.Jobs.Get(m["job_id"].(string)); j.Status != "failed" {
			t.Errorf("%s: restored", why)
		}
	}
	if len(f.calls("docker volume create")) != 0 || len(f.calls("docker create")) != 0 || len(f.calls("docker cp")) != 0 {
		t.Fatalf("the runtime was used: %v", f.h.Runner.Calls)
	}
	os.WriteFile(filepath.Join(f.h.Base, "var/lib/nimvor-containers/backups/bad--20260909-120000.tar.gz"), []byte("not gzip"), 0o600)
	m, _ := f.call("volume.restore", map[string]any{"engine": "docker", "file": "bad--20260909-120000.tar.gz", "volume": "vz"})
	f.h.Env.Jobs.Drain()
	if j, _ := f.h.Env.Jobs.Get(m["job_id"].(string)); j.Status != "failed" {
		t.Error("damaged archive restored")
	}
	for _, bad := range []string{"../x.tar.gz", "a.tar.gz", "x--1.tar.gz"} {
		if _, err := f.call("volume.restore", map[string]any{"engine": "docker", "file": bad, "volume": "vq"}); err == nil {
			t.Errorf("%q accepted", bad)
		}
	}
	_ = v
}

func TestAFailedRestoreRemovesTheVolumeItCreatedAndTheHelper(t *testing.T) {
	f, _, s, v := volnetFx(t)
	s.add("bf8527eb54c3", "alpine:3.20")
	v.cpFail = true
	file := makeBackup(t, f, "data1--20260901-120000.tar.gz", []tar.Header{{Name: "a.txt", Typeflag: tar.TypeReg, Mode: 0o644}}, []string{"x"})
	m, _ := f.call("volume.restore", map[string]any{"engine": "docker", "file": file, "volume": "fresh"})
	f.h.Env.Jobs.Drain()
	if j, _ := f.h.Env.Jobs.Get(m["job_id"].(string)); j.Status != "failed" {
		t.Fatal("reported success")
	}
	if _, ok := v.vols["fresh"]; ok {
		t.Fatal("half-restored volume left behind")
	}
	if len(f.calls("docker rm -f -- nimvor-restore-")) == 0 {
		t.Fatal("helper left behind")
	}
}

func TestNetworksAreCreatedWithSafeOptionsAndOnlyNimVorsCanBeChanged(t *testing.T) {
	f, d, _, v := volnetFx(t)
	if _, err := f.call("network.create", map[string]any{"engine": "docker", "name": "appnet", "subnet": "10.77.0.0/24", "internal": true}); err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(f.calls("docker network create"), ""); got != "docker network create --driver bridge --internal --subnet 10.77.0.0/24 --label nimvor.managed=true -- appnet" {
		t.Fatalf("line: %s", got)
	}
	for why, in := range map[string]map[string]any{
		"public subnet": {"name": "n1", "subnet": "8.8.8.0/24"},
		"not network":   {"name": "n2", "subnet": "10.77.0.5/24"},
		"too big":       {"name": "n3", "subnet": "10.0.0.0/4"},
		"tiny":          {"name": "n4", "subnet": "10.0.0.0/31"},
		"v6":            {"name": "n5", "subnet": "fd00::/64"},
		"builtin":       {"name": "bridge"},
		"host":          {"name": "host"},
		"bad":           {"name": "a b"},
		"exists":        {"name": "appnet"},
	} {
		in["engine"] = "docker"
		if _, err := f.call("network.create", in); err == nil {
			t.Errorf("%s accepted", why)
		}
	}
	_, err := f.call("network.create", map[string]any{"engine": "docker", "name": "clash", "subnet": "10.1.0.0/16"})
	if err == nil || !strings.Contains(err.Error(), "overlaps") {
		t.Fatalf("overlap: %v", err)
	}
	d.add("web1", true, true)
	d.add("foreign", false, true)
	for i := 0; i < 2; i++ { // twice: idempotent
		if _, err := f.call("network.connect", map[string]any{"engine": "docker", "name": "appnet", "container": "web1"}); err != nil {
			t.Fatal(err)
		}
	}
	if n := len(f.calls("docker network connect")); n != 1 {
		t.Fatalf("connect ran %d times", n)
	}
	if _, err := f.call("network.connect", map[string]any{"engine": "docker", "name": "appnet", "container": "foreign"}); err == nil {
		t.Fatal("connected a container NimVor did not create")
	}
	if _, err := f.call("network.connect", map[string]any{"engine": "docker", "name": "bridge", "container": "web1"}); err == nil {
		t.Fatal("changed a built-in network")
	}
	_, err = f.call("network.remove", map[string]any{"engine": "docker", "name": "appnet"})
	var ae *actions.Error
	if !errors.As(err, &ae) || ae.Status != 409 || !strings.Contains(ae.Message, "web1") {
		t.Fatalf("attached: %v", err)
	}
	if _, err := f.call("network.disconnect", map[string]any{"engine": "docker", "name": "appnet", "container": "web1"}); err != nil {
		t.Fatal(err)
	}
	for _, name := range []string{"bridge", "host"} {
		if _, err := f.call("network.remove", map[string]any{"engine": "docker", "name": name}); err == nil {
			t.Errorf("removed %s", name)
		}
	}
	v.nets["theirs"] = &netState{containers: map[string]string{}}
	if _, err := f.call("network.remove", map[string]any{"engine": "docker", "name": "theirs"}); err == nil {
		t.Fatal("removed a network NimVor did not create")
	}
	if _, err := f.call("network.remove", map[string]any{"engine": "docker", "name": "appnet"}); err != nil {
		t.Fatal(err)
	}
	m, _ := f.call("network.list", map[string]any{"engine": "docker"})
	if len(m["networks"].([]any)) != 4 { // bridge, host, none, theirs
		t.Fatalf("list: %v", m["networks"])
	}
}

func TestVolumeAndNetworkActionsAreBehindTheWriteGate(t *testing.T) {
	f := setup(t, true, false)
	r := actions.NewRegistry(false)
	Register(r, f.h.Env)
	for _, n := range []string{"volume.create", "volume.remove", "volume.backup", "volume.restore", "volume.backup_remove", "network.create", "network.connect", "network.disconnect", "network.remove"} {
		if _, err := r.Lookup(n); err == nil {
			t.Errorf("%s callable with writes off", n)
		}
	}
	for _, n := range []string{"volume.list", "volume.inspect", "volume.backups", "network.list", "network.inspect"} {
		if _, err := r.Lookup(n); err != nil {
			t.Errorf("%s: %v", n, err)
		}
	}
}

var _ = bytes.NewReader

func TestTheVolumesOfNimVorsComposeApplicationsCanBeBackedUpAndRestored(t *testing.T) {
	f, _, s, v := volnetFx(t)
	s.add("bf8527eb54c3", "alpine:3.20")
	dir := filepath.Join(f.h.Base, "var/lib/nimvor-containers/compose/vault")
	os.MkdirAll(dir, 0o700)
	os.WriteFile(filepath.Join(dir, "compose.yaml"), []byte("services: {}"), 0o600)
	for name, project := range map[string]string{"vault_data": "vault", "other_data": "other", "lookalike": "vault"} {
		v.vols[name], v.compose[name] = false, project
	}
	f.writeVolumeFile("vault_data", "note", "kept")

	m, err := f.call("volume.list", map[string]any{"engine": "docker"})
	if err != nil {
		t.Fatal(err)
	}
	if list := m["volumes"].([]any); len(list) != 1 || list[0].(map[string]any)["name"] != "vault_data" {
		t.Fatalf("list: %v", list)
	}
	// A project NimVor does not keep, and a name that is not the project's, stay foreign.
	for _, name := range []string{"other_data", "lookalike"} {
		if _, err := f.call("volume.backup", map[string]any{"engine": "docker", "name": name}); err == nil {
			t.Errorf("backed up %s", name)
		}
	}
	finish := func(action string, in map[string]any) {
		t.Helper()
		m, err := f.call(action, in)
		if err != nil {
			t.Fatalf("%s: %v", action, err)
		}
		f.h.Env.Jobs.Drain()
		if j, _ := f.h.Env.Jobs.Get(m["job_id"].(string)); j.Status != "succeeded" {
			t.Fatalf("%s: %s", action, j.Error)
		}
	}
	finish("volume.backup", map[string]any{"engine": "docker", "name": "vault_data"})
	b, _ := f.call("volume.backups", nil)
	file := b["backups"].([]any)[0].(map[string]any)["file"].(string)
	finish("volume.restore", map[string]any{"engine": "docker", "file": file, "volume": "vault_data", "overwrite": true})
}
