package componentrm

import (
	"context"
	"encoding/json"
	"fmt"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

type rig struct {
	h     *testhost.Host
	r     *actions.Registry
	cmds  []string
	dbs   string // mongosh's answer
	extra string // other packages apt would remove
}

func newRig(t *testing.T, installed ...string) *rig {
	h := testhost.New(t)
	g := &rig{h: h, r: actions.NewRegistry(true), dbs: `[{"name":"admin","sizeOnDisk":1},{"name":"shop","sizeOnDisk":4096}]`}
	have := map[string]bool{}
	for _, p := range installed {
		have[p] = true
	}
	h.Respond = func(id string, a []string) (string, error, bool) {
		key := id + " " + strings.Join(a, " ")
		switch {
		case id == "dpkg-query":
			var b strings.Builder
			for _, p := range a {
				for n := range have {
					if p == n || (strings.HasSuffix(p, "*") && strings.HasPrefix(n, strings.TrimSuffix(p, "*"))) || (p == "postgresql-[0-9]*" && strings.HasPrefix(n, "postgresql-1")) {
						if strings.Contains(strings.Join(a, " "), "Version") {
							b.WriteString(n + "\tii \t1.0\n")
						} else {
							b.WriteString(n + "\tii \n")
						}
					}
				}
			}
			return b.String(), nil, true
		case id == "systemctl" && len(a) > 0 && a[0] == "is-active":
			return "active\n", nil, true
		case id == "systemctl" && len(a) > 0 && a[0] == "is-enabled":
			return "enabled\n", nil, true
		case id == "systemctl":
			g.cmds = append(g.cmds, key)
			return "", nil, true
		case id == "mongosh":
			return g.dbs + "\n", nil, true
		case id == "apt-get" && len(a) > 0 && a[0] == "-s":
			var b strings.Builder
			for _, p := range a[3:] {
				b.WriteString("Remv " + p + " [1.0]\n")
			}
			if g.extra != "" {
				b.WriteString("Remv " + g.extra + " [1.0]\n")
			}
			return b.String(), nil, true
		case id == "apt-get" && len(a) > 0 && a[0] == "remove":
			g.cmds = append(g.cmds, key)
			return "", nil, true
		}
		return "", nil, false
	}
	Register(g.r, h.Env)
	return g
}

func (g *rig) call(t *testing.T, name string, in any) (map[string]any, error) {
	t.Helper()
	a, err := g.r.Lookup(name)
	if err != nil {
		t.Fatal(err)
	}
	b, _ := json.Marshal(in)
	out, err := a.Handler(context.Background(), b)
	if err != nil {
		return nil, err
	}
	raw, _ := json.Marshal(out)
	var m map[string]any
	_ = json.Unmarshal(raw, &m)
	return m, nil
}

func (g *rig) wait(t *testing.T, res map[string]any) string {
	t.Helper()
	j, err := g.h.Env.Jobs.Wait(context.Background(), res["job_id"].(string))
	if err != nil {
		t.Fatal(err)
	}
	if j.Status != "succeeded" {
		return fmt.Sprintf("%s: %s", j.Status, j.Error)
	}
	return "succeeded"
}

func removed(g *rig) bool {
	for _, c := range g.cmds {
		if strings.HasPrefix(c, "apt-get remove") {
			return true
		}
	}
	return false
}

func TestPlanNamesEveryMongoPackageAndTheDatabasesItHolds(t *testing.T) {
	g := newRig(t, "mongodb-org", "mongodb-org-server", "mongodb-mongosh", "nginx")
	p, err := g.call(t, "components.remove_plan", map[string]any{"id": "mongodb"})
	if err != nil {
		t.Fatal(err)
	}
	pk := fmt.Sprint(p["packages"])
	if !strings.Contains(pk, "mongodb-org-server") || !strings.Contains(pk, "mongodb-mongosh") || strings.Contains(pk, "nginx") {
		t.Fatalf("packages: %v", pk)
	}
	if fmt.Sprint(p["data"]) != "[shop]" || p["needs_acceptance"] != true {
		t.Fatalf("the user database was not found: %v", p)
	}
}

func TestADatabaseServerHoldingDatabasesIsNotRemovedWithoutAcceptance(t *testing.T) {
	g := newRig(t, "mongodb-org", "mongodb-org-server")
	if _, err := g.call(t, "components.remove", map[string]any{"id": "mongodb", "confirm": "mongodb"}); err == nil || !strings.Contains(err.Error(), "shop") {
		t.Fatalf("removal went ahead without accepting the data: %v", err)
	}
	if _, err := g.call(t, "components.remove", map[string]any{"id": "mongodb", "accept_data": true}); err == nil {
		t.Fatal("removal went ahead without the typed confirmation")
	}
	if _, err := g.call(t, "components.remove", map[string]any{"id": "mongodb", "confirm": "MongoDB", "accept_data": true}); err == nil {
		t.Fatal("a differently typed confirmation was accepted")
	}
	if removed(g) {
		t.Fatal("packages were removed")
	}
}

func TestAnUnreadableServerCountsAsHoldingData(t *testing.T) {
	g := newRig(t, "mongodb-org")
	g.h.Fail["mongosh"] = "connection refused"
	p, _ := g.call(t, "components.remove_plan", map[string]any{"id": "mongodb"})
	if p["needs_acceptance"] != true || p["data_error"] == nil || p["data_error"] == "" {
		t.Fatalf("an unreadable server was treated as empty: %v", p)
	}
}

func TestRemovalStopsTheServiceRemovesOnlyPackagesAndKeepsTheData(t *testing.T) {
	g := newRig(t, "mongodb-org", "mongodb-org-server")
	g.dbs = `[{"name":"admin","sizeOnDisk":1}]` // nothing of the customers
	res, err := g.call(t, "components.remove", map[string]any{"id": "mongodb", "confirm": "mongodb"})
	if err != nil {
		t.Fatal(err)
	}
	if s := g.wait(t, res); s != "succeeded" {
		t.Fatal(s)
	}
	all := strings.Join(g.cmds, "\n")
	stop := strings.Index(all, "systemctl stop -- mongod.service")
	rm := strings.Index(all, "apt-get remove")
	if stop < 0 || rm < 0 || stop > rm {
		t.Fatalf("the service must stop before the packages go:\n%s", all)
	}
	if strings.Contains(all, "purge") {
		t.Fatalf("data must stay:\n%s", all)
	}
}

func TestPackagesOthersNeedAreNotRemovedAndTheServiceRunsAgain(t *testing.T) {
	g := newRig(t, "redis-server")
	g.extra = "php8.3-redis"
	res, err := g.call(t, "components.remove", map[string]any{"id": "redis", "confirm": "redis"})
	if err != nil {
		t.Fatal(err)
	}
	if s := g.wait(t, res); !strings.Contains(s, "php8.3-redis") {
		t.Fatalf("the packages that would go too were not named: %s", s)
	}
	if removed(g) {
		t.Fatal("something was removed although other packages need it")
	}
	if all := strings.Join(g.cmds, "\n"); !strings.Contains(all, "systemctl start -- redis-server.service") {
		t.Fatalf("the service was not started again:\n%s", all)
	}
}

func TestAServiceThatIsNotInstalledOrNotListedIsRefused(t *testing.T) {
	g := newRig(t, "nginx")
	if _, err := g.call(t, "components.remove", map[string]any{"id": "redis", "confirm": "redis"}); err == nil {
		t.Fatal("a service that is not installed was removed")
	}
	for _, id := range []string{"web", "php", "firewall", "mail", "../x"} {
		if _, err := g.call(t, "components.remove_plan", map[string]any{"id": id}); err == nil {
			t.Fatalf("%s must not be removable here", id)
		}
	}
}

func TestPostgreSQLRemovalFindsTheServerPackagesAndItsDatabases(t *testing.T) {
	g := newRig(t, "postgresql", "postgresql-16", "postgresql-common", "postgresql-client-16")
	p, _ := g.call(t, "components.remove_plan", map[string]any{"id": "postgresql"})
	pk := fmt.Sprint(p["packages"])
	if !strings.Contains(pk, "postgresql-16") || strings.Contains(pk, "postgresql-common") || strings.Contains(pk, "client") {
		t.Fatalf("only the server's packages are removed: %s", pk)
	}
}
