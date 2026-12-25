package containers

import (
	"encoding/json"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/execx"
)

const projDir = execx.ComposeDir + "/shop"

func cfg(t *testing.T, s string) map[string]any {
	var m map[string]any
	if err := json.Unmarshal([]byte(s), &m); err != nil {
		t.Fatal(err)
	}
	delete(m, "name")
	return m
}

const goodConfig = `{
 "name": "shop",
 "networks": {"default": {"name": "shop_default", "ipam": {}}, "back": {"name": "shop_back", "internal": true, "ipam": {"config": [{"subnet": "10.88.0.0/24"}]}}},
 "services": {
  "web": {"image": "nginx:1.27", "command": null, "entrypoint": null, "restart": "unless-stopped", "networks": {"default": null, "back": null},
    "environment": {"A": "1"}, "env_file": [{"path": "` + projDir + `/web.env"}],
    "ports": [{"mode": "ingress", "host_ip": "127.0.0.1", "target": 80, "published": "8080", "protocol": "tcp"}],
    "volumes": [{"type": "volume", "source": "data", "target": "/data", "volume": {}}, {"type": "bind", "source": "` + projDir + `/site", "target": "/site"}, {"type": "tmpfs", "target": "/tmp"}],
    "healthcheck": {"test": ["CMD", "true"]}, "security_opt": ["no-new-privileges"], "logging": {"driver": "json-file"}, "deploy": {"resources": {"limits": {"cpus": "1"}}}},
  "db": {"image": "postgres:16", "restart": "always", "volumes": [{"type": "volume", "source": "data", "target": "/var/lib/postgresql/data", "volume": {}}]}
 },
 "volumes": {"data": {"name": "shop_data"}},
 "secrets": {"tok": {"file": "` + projDir + `/tok.txt"}}
}`

func TestAGoodComposeFilePasses(t *testing.T) {
	r := checkCompose(cfg(t, goodConfig), "shop", false)
	if len(r.Errors) != 0 {
		t.Fatalf("errors: %v", r.Errors)
	}
	if strings.Join(r.Services, ",") != "db,web" || len(r.Ports) != 1 || len(r.Warnings) != 0 {
		t.Fatalf("result: %+v", r)
	}
}

func TestEveryDangerousComposeOptionIsRefused(t *testing.T) {
	svc := func(extra string) string {
		return `{"services": {"web": {"image": "nginx:1.27"` + extra + `}}}`
	}
	cases := map[string]struct{ json, want string }{
		"privileged":           {svc(`, "privileged": true`), "privileged"},
		"cap_add":              {svc(`, "cap_add": ["SYS_ADMIN"]`), "cap_add"},
		"devices":              {svc(`, "devices": ["/dev/sda"]`), "devices"},
		"pid host":             {svc(`, "pid": "host"`), "pid"},
		"ipc host":             {svc(`, "ipc": "host"`), "ipc"},
		"uts host":             {svc(`, "uts": "host"`), "uts"},
		"userns":               {svc(`, "userns_mode": "host"`), "userns_mode"},
		"cgroup parent":        {svc(`, "cgroup_parent": "/x"`), "cgroup_parent"},
		"volumes_from":         {svc(`, "volumes_from": ["other"]`), "volumes_from"},
		"sysctls":              {svc(`, "sysctls": {"net.ipv4.ip_forward": "1"}`), "sysctls"},
		"runtime":              {svc(`, "runtime": "nvidia"`), "runtime"},
		"build":                {`{"services": {"web": {"build": {"context": "/"}}}}`, "build"},
		"provider":             {svc(`, "provider": {"type": "x"}`), "provider"},
		"external_links":       {svc(`, "external_links": ["db"]`), "external_links"},
		"group_add":            {svc(`, "group_add": ["docker"]`), "group_add"},
		"hook":                 {svc(`, "post_start": [{"command": "x"}]`), "post_start"},
		"host network":         {svc(`, "network_mode": "host"`), "network_mode"},
		"container network":    {svc(`, "network_mode": "container:db"`), "network_mode"},
		"seccomp off":          {svc(`, "security_opt": ["seccomp=unconfined"]`), "security_opt"},
		"apparmor off":         {svc(`, "security_opt": ["apparmor=unconfined"]`), "security_opt"},
		"no image":             {`{"services": {"web": {"restart": "no"}}}`, "image is required"},
		"public port":          {svc(`, "ports": [{"target": 80, "published": "8080"}]`), "reachable from other computers"},
		"public ip":            {svc(`, "ports": [{"host_ip": "0.0.0.0", "target": 80, "published": "8080"}]`), "reachable from other computers"},
		"root mount":           {svc(`, "volumes": [{"type": "bind", "source": "/", "target": "/host"}]`), "cannot be mounted"},
		"etc mount":            {svc(`, "volumes": [{"type": "bind", "source": "/etc", "target": "/host", "read_only": true}]`), "cannot be mounted"},
		"docker socket":        {svc(`, "volumes": [{"type": "bind", "source": "/var/run/docker.sock", "target": "/var/run/docker.sock"}]`), "cannot be mounted"},
		"escape the project":   {svc(`, "volumes": [{"type": "bind", "source": "` + projDir + `/../../../etc", "target": "/x"}]`), "cannot be mounted"},
		"other project":        {svc(`, "volumes": [{"type": "bind", "source": "` + execx.ComposeDir + `/other/data", "target": "/x"}]`), "cannot be mounted"},
		"prefix trick":         {svc(`, "volumes": [{"type": "bind", "source": "` + execx.ComposeDir + `/shopper/data", "target": "/x"}]`), "cannot be mounted"},
		"npipe":                {svc(`, "volumes": [{"type": "npipe", "source": "x", "target": "/x"}]`), "not allowed"},
		"undeclared volume":    {svc(`, "volumes": [{"type": "volume", "source": "ghost", "target": "/x"}]`), "not declared"},
		"env file elsewhere":   {svc(`, "env_file": [{"path": "/etc/shadow"}]`), "env_file"},
		"nimvor label":         {svc(`, "labels": {"nimvor.managed": "false"}`), "nimvor."},
		"syslog":               {svc(`, "logging": {"driver": "syslog"}`), "logging driver"},
		"gpu":                  {svc(`, "deploy": {"resources": {"reservations": {"devices": [{"driver": "nvidia"}]}}}`), "GPUs"},
		"bad container name":   {svc(`, "container_name": "a/b"`), "container_name"},
		"undeclared network":   {svc(`, "networks": {"ghost": null}`), "not declared"},
		"unknown top key":      {`{"services": {"web": {"image": "x:1"}}, "models": {"m": {}}}`, "top-level key"},
		"no services":          {`{"services": {}}`, "no services"},
		"volume bind opts":     {svc("")[:len(svc(""))-2] + `}, "volumes": {"v": {"driver": "local", "driver_opts": {"type": "none", "o": "bind", "device": "/etc"}}}}`, "driver options"},
		"volume driver":        {`{"services": {"web": {"image": "x:1"}}, "volumes": {"v": {"driver": "nfs"}}}`, "driver"},
		"volume foreign name":  {`{"services": {"web": {"image": "x:1"}}, "volumes": {"v": {"name": "otherproj_data"}}}`, "must use the name"},
		"network host driver":  {`{"services": {"web": {"image": "x:1"}}, "networks": {"n": {"driver": "host", "name": "shop_n"}}}`, "driver"},
		"network opts":         {`{"services": {"web": {"image": "x:1"}}, "networks": {"n": {"name": "shop_n", "driver_opts": {"com.docker.network.bridge.host_binding_ipv4": "0.0.0.0"}}}}`, "driver options"},
		"network foreign name": {`{"services": {"web": {"image": "x:1"}}, "networks": {"n": {"name": "bridge"}}}`, "must use the name"},
		"public subnet":        {`{"services": {"web": {"image": "x:1"}}, "networks": {"n": {"name": "shop_n", "ipam": {"config": [{"subnet": "8.8.8.0/24"}]}}}}`, "private range"},
		"secret elsewhere":     {`{"services": {"web": {"image": "x:1"}}, "secrets": {"s": {"file": "/etc/shadow"}}}`, "inside the project"},
		"secret from env":      {`{"services": {"web": {"image": "x:1"}}, "secrets": {"s": {"environment": "HOME"}}}`, "variable of the server"},
		"config elsewhere":     {`{"services": {"web": {"image": "x:1"}}, "configs": {"c": {"file": "/root/.ssh/id_rsa"}}}`, "inside the project"},
		"external secret":      {`{"services": {"web": {"image": "x:1"}}, "secrets": {"s": {"external": true}}}`, "external"},
	}
	for why, c := range cases {
		r := checkCompose(cfg(t, c.json), "shop", false)
		if len(r.Errors) == 0 {
			t.Errorf("%s: accepted", why)
			continue
		}
		if !strings.Contains(strings.Join(r.Errors, " | "), c.want) {
			t.Errorf("%s: errors %v do not mention %q", why, r.Errors, c.want)
		}
	}
}

func TestPublicPortsAreAllowedOnlyWhenApprovedAndFalsePrivilegedPasses(t *testing.T) {
	c := cfg(t, `{"services": {"web": {"image": "nginx:1.27", "privileged": false, "ports": [{"target": 80, "published": "8080"}]}}}`)
	if r := checkCompose(c, "shop", false); len(r.Errors) != 1 {
		t.Fatalf("%v", r.Errors)
	}
	if r := checkCompose(c, "shop", true); len(r.Errors) != 0 {
		t.Fatalf("approved: %v", r.Errors)
	}
}

func TestExternalNetworksAndVolumesAreReportedForTheManagedCheck(t *testing.T) {
	r := checkCompose(cfg(t, `{"services": {"web": {"image": "x:1"}}, "networks": {"n": {"external": true, "name": "appnet"}}, "volumes": {"v": {"external": true, "name": "shared"}}}`), "shop", false)
	if len(r.Errors) != 0 || len(r.ExternalNetwork) != 1 || r.ExternalNetwork[0] != "appnet" || len(r.ExternalVolume) != 1 || r.ExternalVolume[0] != "shared" {
		t.Fatalf("%+v", r)
	}
}

func TestTextRefusalsCatchIncludeExtendsAndProvider(t *testing.T) {
	for _, y := range []string{"include:\n  - /etc/other.yaml\nservices: {}", "services:\n  web:\n    extends:\n      file: /etc/x.yaml\n      service: a", "services:\n  web:\n    provider:\n      type: x"} {
		if len(checkComposeText(y)) == 0 {
			t.Errorf("accepted: %q", y)
		}
	}
	if len(checkComposeText("services:\n  web:\n    image: nginx:1.27\n    environment:\n      NOTE: include something\n")) != 0 {
		t.Error("a value containing the word include was refused")
	}
}

func TestAnotherContainersOrProjectsDataFolderCannotBeMounted(t *testing.T) {
	for _, src := range []string{execx.ContainerDataDir + "/web1/site", execx.ContainerDataDir + "/shopper/x", execx.ContainerDataDir + "/", execx.ContainerDataDir} {
		r := checkCompose(cfg(t, `{"services": {"web": {"image": "x:1", "volumes": [{"type": "bind", "source": "`+src+`", "target": "/x"}]}}}`), "shop", false)
		if len(r.Errors) == 0 {
			t.Errorf("%s accepted", src)
		}
	}
	r := checkCompose(cfg(t, `{"services": {"web": {"image": "x:1", "volumes": [{"type": "bind", "source": "`+execx.ContainerDataDir+`/shop/site", "target": "/x"}]}}}`), "shop", false)
	if len(r.Errors) != 0 {
		t.Errorf("its own data folder refused: %v", r.Errors)
	}
}
