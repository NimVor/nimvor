package containers

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/execx"
)

const tenantCfg = `{"services":{"web":{"image":"nginx:1.27","ports":[{"host_ip":"127.0.0.1","published":"20001","target":80,"protocol":"tcp"}]}}}`

func tenantFx(t *testing.T) (*fx, *composeFake) {
	f, cf, _ := composeFx(t)
	cf.config = tenantCfg
	cf.ps = running("web")
	if err := os.WriteFile(filepath.Join(f.h.Base, "etc/passwd"), []byte("root:x:0:0::/root:/bin/sh\nwww-data:x:33:33::/var/www:/usr/sbin/nologin\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	return f, cf
}

func deploy(t *testing.T, f *fx, name, owner string, limits any) (string, error) {
	t.Helper()
	in := map[string]any{"name": name, "yaml": "services: {}\n", "env": "", "owner": owner}
	if limits != nil {
		in["tenant"] = limits
	}
	m, err := f.call("compose.deploy", in)
	if err != nil {
		return "", err
	}
	f.h.Env.Jobs.Drain()
	j, _ := f.h.Env.Jobs.Get(m["job_id"].(string))
	return j.Error, nil
}

var small = map[string]int{"cpu_percent": 50, "memory_mb": 256}

func TestATenantApplicationGetsLimitsHardeningAndAPrivatePort(t *testing.T) {
	f, _ := tenantFx(t)
	if msg, err := deploy(t, f, "shop", "7", small); err != nil || msg != "" {
		t.Fatal(msg, err)
	}
	dir := "/var/lib/nimvor-containers/compose/shop/"
	var o struct {
		Services map[string]map[string]any `json:"services"`
	}
	if err := json.Unmarshal([]byte(f.h.Read(dir+"nimvor-override.yaml")), &o); err != nil {
		t.Fatal(err)
	}
	web := o.Services["web"]
	if web["cpus"] != 0.5 || web["mem_limit"] != "256m" || web["pids_limit"] != float64(512) || web["security_opt"].([]any)[0] != "no-new-privileges:true" || web["logging"] == nil {
		t.Fatalf("%v", web)
	}
	rules := f.h.Read(execx.NftTenantFile)
	for _, want := range []string{"ct original proto-dst { 20001 }", "meta skuid != { 0, 33 } reject", "ct original ip daddr 127.0.0.0/8"} {
		if !strings.Contains(rules, want) {
			t.Fatalf("%q missing from:\n%s", want, rules)
		}
	}
	up, load := -1, -1
	for i, c := range f.h.Runner.Calls {
		if strings.HasPrefix(c, "nft -f ") && load < 0 {
			load = i
		}
		if strings.Contains(c, " up -d ") && up < 0 {
			up = i
		}
	}
	if load < 0 || up < 0 || load > up {
		t.Fatalf("the port must be closed before the application starts: %v", f.h.Runner.Calls)
	}
}

func TestATenantFileMayNotSetItsOwnLimitsOrPublishBroadly(t *testing.T) {
	for name, cfg := range map[string]string{
		"its own memory limit": `{"services":{"web":{"image":"a:1","mem_limit":"8g"}}}`,
		"replicas":             `{"services":{"web":{"image":"a:1","deploy":{"replicas":9}}}}`,
		"an outside network":   `{"services":{"web":{"image":"a:1","networks":{"x":null}}},"networks":{"x":{"external":true,"name":"other_default"}}}`,
		"a public port":        `{"services":{"web":{"image":"a:1","ports":[{"host_ip":"0.0.0.0","published":"20001","target":80}]}}}`,
		"a low port":           `{"services":{"web":{"image":"a:1","ports":[{"host_ip":"127.0.0.1","published":"25","target":80}]}}}`,
		"a random port":        `{"services":{"web":{"image":"a:1","ports":[{"host_ip":"127.0.0.1","target":80}]}}}`,
	} {
		f, cf := tenantFx(t)
		cf.config = cfg
		msg, err := deploy(t, f, "shop", "7", small)
		if err == nil && msg == "" {
			t.Errorf("%s was accepted", name)
		}
		if cf.upCount != 0 {
			t.Errorf("%s: something was started", name)
		}
	}
}

func TestAnotherAccountCannotSeeOrTouchAnApplication(t *testing.T) {
	f, cf := tenantFx(t)
	if msg, err := deploy(t, f, "shop", "7", small); err != nil || msg != "" {
		t.Fatal(msg, err)
	}
	ups := cf.upCount
	for _, a := range []string{"compose.status", "compose.logs", "compose.start", "compose.stop", "compose.restart", "compose.update", "compose.remove"} {
		if _, err := f.call(a, map[string]any{"name": "shop", "tenant_owner": "8"}); err == nil || !strings.Contains(err.Error(), "no application") {
			t.Errorf("%s by another account: %v", a, err)
		}
	}
	if msg, err := deploy(t, f, "shop", "8", small); err == nil && msg == "" {
		t.Error("another account redeployed it")
	}
	if cf.upCount != ups || !f.h.Exists("/var/lib/nimvor-containers/compose/shop/compose.yaml") {
		t.Fatal("another account changed it")
	}
	m, err := f.call("compose.status", map[string]any{"name": "shop", "tenant_owner": "7"})
	if err != nil || m["owner"] != "7" || m["yaml"] != nil {
		t.Fatalf("the owner sees their application, without the file: %v %v", m, err)
	}
	// An application an administrator wrote is not any account's.
	if msg, err := deploy(t, f, "adminapp", "1", nil); err != nil || msg != "" {
		t.Fatal(msg, err)
	}
	if _, err := f.call("compose.logs", map[string]any{"name": "adminapp", "tenant_owner": "1"}); err == nil {
		t.Error("an account reached an application that is not a tenant one")
	}
	if msg, err := deploy(t, f, "adminapp", "7", small); err == nil && msg == "" {
		t.Error("an account took over an administrator's application")
	}
}

func TestAnAdministratorsEditKeepsTheLimitsAndTheOwner(t *testing.T) {
	f, _ := tenantFx(t)
	if msg, err := deploy(t, f, "shop", "7", small); err != nil || msg != "" {
		t.Fatal(msg, err)
	}
	if msg, err := deploy(t, f, "shop", "1", nil); err != nil || msg != "" {
		t.Fatal(msg, err)
	}
	o := f.h.Read("/var/lib/nimvor-containers/compose/shop/nimvor-override.yaml")
	if !strings.Contains(o, `"mem_limit": "256m"`) || !strings.Contains(o, `"nimvor.owner": "7"`) {
		t.Fatal(o)
	}
}

func TestSuspensionStopsAndHoldsUntilResumed(t *testing.T) {
	f, cf := tenantFx(t)
	if msg, err := deploy(t, f, "shop", "7", small); err != nil || msg != "" {
		t.Fatal(msg, err)
	}
	if _, err := f.call("compose.suspend", map[string]any{"name": "shop", "tenant_owner": "7"}); err == nil {
		t.Fatal("an account suspended its own application")
	}
	run := func(action string, in map[string]any) string {
		m, err := f.call(action, in)
		if err != nil {
			return err.Error()
		}
		f.h.Env.Jobs.Drain()
		j, _ := f.h.Env.Jobs.Get(m["job_id"].(string))
		return j.Error
	}
	if e := run("compose.suspend", map[string]any{"name": "shop"}); e != "" {
		t.Fatal(e)
	}
	ups := cf.upCount
	for _, a := range []string{"compose.start", "compose.restart", "compose.update"} {
		if e := run(a, map[string]any{"name": "shop", "tenant_owner": "7"}); !strings.Contains(e, "suspended") {
			t.Errorf("%s while suspended: %q", a, e)
		}
	}
	if msg, err := deploy(t, f, "shop", "7", small); err == nil && msg == "" || cf.upCount != ups {
		t.Error("redeployed while suspended")
	}
	if e := run("compose.resume", map[string]any{"name": "shop"}); e != "" {
		t.Fatal(e)
	}
	if e := run("compose.start", map[string]any{"name": "shop", "tenant_owner": "7"}); e != "" {
		t.Fatal(e)
	}
}

func TestPortRulesAreRestoredWhenTheyDisappearAndGoWithTheApplication(t *testing.T) {
	f, _ := tenantFx(t)
	if msg, err := deploy(t, f, "shop", "7", small); err != nil || msg != "" {
		t.Fatal(msg, err)
	}
	loads := len(f.calls("nft -f "))
	if err := restoreGuard(context.Background(), f.h.Env); err != nil || len(f.calls("nft -f ")) != loads {
		t.Fatal("rules that are there were reloaded", err)
	}
	base := f.h.Respond
	f.h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "nft" && args[0] == "list" {
			return "Error: No such file or directory", errors.New("exit 1"), true
		}
		return base(id, args)
	}
	if err := restoreGuard(context.Background(), f.h.Env); err != nil || len(f.calls("nft -f ")) != loads+1 {
		t.Fatal("missing rules were not restored", err)
	}
	f.h.Respond = base
	m, err := f.call("compose.remove", map[string]any{"name": "shop", "tenant_owner": "7"})
	if err != nil {
		t.Fatal(err)
	}
	f.h.Env.Jobs.Drain()
	_ = m
	if len(f.calls("nft delete table inet nimvor_tenants")) == 0 {
		t.Fatalf("the rules stayed after the last application went: %v", f.h.Runner.Calls)
	}
}

func TestTransferMovesTheApplicationToAnotherAccount(t *testing.T) {
	f, _ := tenantFx(t)
	if msg, err := deploy(t, f, "shop", "7", small); err != nil || msg != "" {
		t.Fatal(msg, err)
	}
	for _, bad := range []string{"", "0", "8;rm", "-1"} {
		if _, err := f.call("compose.transfer", map[string]any{"name": "shop", "owner": bad}); err == nil {
			t.Errorf("owner %q accepted", bad)
		}
	}
	if _, err := f.call("compose.transfer", map[string]any{"name": "shop", "owner": "8"}); err != nil {
		t.Fatal(err)
	}
	if _, err := f.call("compose.status", map[string]any{"name": "shop", "tenant_owner": "7"}); err == nil {
		t.Error("the old owner still reaches it")
	}
	if _, err := f.call("compose.status", map[string]any{"name": "shop", "tenant_owner": "8"}); err != nil {
		t.Error(err)
	}
	o := f.h.Read("/var/lib/nimvor-containers/compose/shop/nimvor-override.yaml")
	if !strings.Contains(o, `"nimvor.owner": "8"`) || !strings.Contains(o, `"mem_limit": "256m"`) {
		t.Fatal(o)
	}
	if msg, err := deploy(t, f, "adminapp", "1", nil); err != nil || msg != "" {
		t.Fatal(msg, err)
	}
	if _, err := f.call("compose.transfer", map[string]any{"name": "adminapp", "owner": "8"}); err == nil {
		t.Error("an application that is not a tenant one was transferred")
	}
}

func TestTwoApplicationsCannotTakeTheSamePortAndAllocationSkipsIt(t *testing.T) {
	f, _ := tenantFx(t)
	if msg, err := deploy(t, f, "shop", "7", small); err != nil || msg != "" {
		t.Fatal(msg, err)
	}
	// Another account asking for the same port is refused, even while nothing listens on it.
	msg, err := deploy(t, f, "blog", "8", small)
	if err != nil || !strings.Contains(msg, "20001") {
		t.Fatalf("%q %v", msg, err)
	}
	for _, p := range FreePorts(10, 20000, 20002) {
		if p == 20000 || p == 20002 {
			t.Fatalf("an excluded port was offered: %d", p)
		}
	}
	m, err := f.call("container.free_ports", map[string]any{"count": 10, "exclude": []int{20000}})
	if err != nil {
		t.Fatal(err)
	}
	b, _ := json.Marshal(m["ports"])
	if s := "," + strings.Trim(string(b), "[]") + ","; strings.Contains(s, ",20000,") || strings.Contains(s, ",20001,") {
		t.Fatalf("offered %s", b)
	}
}

func TestATenantApplicationsSecretsAreNotShownInItsLogs(t *testing.T) {
	out := redactSecrets("db | using hunter2hunter2 for db\napp | Authorization: Bearer abcdefghijklmnop\napp | site http://example.test",
		"DB_PASSWORD=hunter2hunter2\nSITE_URL=http://example.test\n")
	if strings.Contains(out, "hunter2hunter2") || strings.Contains(out, "abcdefghijklmnop") || !strings.Contains(out, "http://example.test") {
		t.Fatal(out)
	}
}

func TestStorageCountsTheApplicationsOwnVolumesAndOnlyForItsOwner(t *testing.T) {
	f, cf := tenantFx(t)
	if msg, err := deploy(t, f, "shop", "7", small); err != nil || msg != "" {
		t.Fatal(msg, err)
	}
	cf.config = `{"services":{},"volumes":{"data":{"name":"shop_data"},"never":{"name":"shop_never"},"out":{"name":"other","external":true}}}`
	if _, err := f.call("volume.create", map[string]any{"engine": "docker", "name": "shop_data"}); err != nil {
		t.Fatal(err)
	}
	f.writeVolumeFile("shop_data", "a.bin", strings.Repeat("x", 2<<20))
	m, err := f.call("compose.storage", map[string]any{"name": "shop", "tenant_owner": "7"})
	if err != nil {
		t.Fatal(err)
	}
	b, _ := json.Marshal(m)
	if got := string(b); got != `{"complete":true,"total_mb":2,"volumes":[{"name":"data","size_known":true,"size_mb":2},{"name":"never","size_known":true,"size_mb":0}]}` {
		t.Fatal(got)
	}
	if _, err := f.call("compose.storage", map[string]any{"name": "shop", "tenant_owner": "8"}); err == nil {
		t.Fatal("another account measured it")
	}
}

func TestStatsAreForTheOwnerOrTheAdministratorOfEveryTenant(t *testing.T) {
	f, _ := tenantFx(t)
	if msg, err := deploy(t, f, "shop", "7", small); err != nil || msg != "" {
		t.Fatal(msg, err)
	}
	m, err := f.call("compose.stats", map[string]any{"name": "shop", "tenant_owner": "7"})
	if err != nil {
		t.Fatal(err)
	}
	if apps := m["apps"].([]any); len(apps) != 1 || apps[0].(map[string]any)["name"] != "shop" {
		t.Fatalf("%v", m)
	}
	for name, in := range map[string]map[string]any{
		"another account":    {"name": "shop", "tenant_owner": "8"},
		"all, by an account": {"tenant_owner": "7"},
		"unknown":            {"name": "nothing"},
	} {
		if _, err := f.call("compose.stats", in); err == nil {
			t.Error(name)
		}
	}
	all, err := f.call("compose.stats", map[string]any{})
	if err != nil || len(all["apps"].([]any)) != 1 {
		t.Fatal(all, err)
	}
	// The administrator's dashboard also wants the applications they wrote themselves.
	if msg, err := deploy(t, f, "adminapp", "1", nil); err != nil || msg != "" {
		t.Fatal(msg, err)
	}
	if only, err := f.call("compose.stats", map[string]any{}); err != nil || len(only["apps"].([]any)) != 1 {
		t.Fatal(only, err)
	}
	if every, err := f.call("compose.stats", map[string]any{"all": true}); err != nil || len(every["apps"].([]any)) != 2 {
		t.Fatal(every, err)
	}
}

// The unit that loads the rules at boot reads the file the agent writes, and runs before the runtimes.
func TestTheBootUnitLoadsTheRulesBeforeTheRuntimes(t *testing.T) {
	b, err := os.ReadFile("../../../installer/systemd/nimvor-tenant-ports.service")
	if err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"ExecStart=/usr/sbin/nft -f " + execx.NftTenantFile, "ConditionPathExists=" + execx.NftTenantFile, "Before=docker.service podman.service podman-restart.service"} {
		if !strings.Contains(string(b), want) {
			t.Errorf("%q missing", want)
		}
	}
}
