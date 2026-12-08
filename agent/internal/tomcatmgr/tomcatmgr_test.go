package tomcatmgr

import (
	"context"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

func respond(h *testhost.Host, ss string) {
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "ss" {
			return ss, nil, true
		}
		return "", nil, false
	}
}

func TestALoopbackConnectorIsNotExposed(t *testing.T) {
	h := testhost.New(t)
	respond(h, `LISTEN 0 100 127.0.0.1:8080 0.0.0.0:* users:(("java",pid=900,fd=40))
LISTEN 0 511 0.0.0.0:80 0.0.0.0:* users:(("nginx",pid=1,fd=6))`)
	st := Status(context.Background(), h.Env)
	if st["exposed"] != false {
		t.Errorf("a loopback connector is not exposed: %v", st)
	}
	if st["proxy_target"] != "http://127.0.0.1:8080" {
		t.Errorf("proxy target: %v", st["proxy_target"])
	}
}

func TestAConnectorOnAllAddressesIsReported(t *testing.T) {
	h := testhost.New(t)
	respond(h, `LISTEN 0 100 *:8080 *:* users:(("java",pid=900,fd=40))
LISTEN 0 100 [::]:8081 [::]:* users:(("java",pid=900,fd=41))
LISTEN 0 100 127.0.0.1:8080 0.0.0.0:* users:(("other",pid=5,fd=3))`)
	st := Status(context.Background(), h.Env)
	if st["exposed"] != true {
		t.Fatalf("a connector on all addresses must be reported: %v", st)
	}
	bad := st["exposed_ports"].([]int)
	if len(bad) != 2 || bad[0] != 8080 || bad[1] != 8081 {
		t.Errorf("exposed ports: %v", bad)
	}
}

func TestNothingListeningIsNotAnError(t *testing.T) {
	h := testhost.New(t)
	respond(h, "")
	st := Status(context.Background(), h.Env)
	if st["exposed"] != false || len(st["ports"].([]int)) != 0 {
		t.Errorf("%v", st)
	}
	if _, has := st["proxy_target"]; has {
		t.Error("no proxy target without a listener")
	}
}

const serverXML = `<?xml version="1.0" encoding="UTF-8"?>
<Server port="8005" shutdown="SHUTDOWN">
  <Service name="Catalina">
    <!--
    <Connector port="8081" protocol="HTTP/1.1" connectionTimeout="20000" />
    -->
    <Connector port="8080" protocol="HTTP/1.1"
               connectionTimeout="20000"
               redirectPort="8443" />
    <Connector port="8082" protocol="HTTP/1.1" address="0.0.0.0"/>
    <Connector port="8083" protocol="HTTP/1.1" address="::1"/>
    <Connector port="8009" protocol="AJP/1.3" address="127.0.0.1" secretRequired="true"></Connector>
  </Service>
</Server>
`

func TestEveryRealConnectorGetsTheLoopbackAddressAndCommentsAreLeftAlone(t *testing.T) {
	out, changed, err := Loopback(serverXML)
	if err != nil || !changed {
		t.Fatalf("changed=%v err=%v", changed, err)
	}
	for _, want := range []string{
		`redirectPort="8443" address="127.0.0.1"/>`, `<Connector port="8082" protocol="HTTP/1.1" address="127.0.0.1"/>`,
		`address="::1"/>`, `<Connector port="8081" protocol="HTTP/1.1" connectionTimeout="20000" />`,
	} {
		if !strings.Contains(out, want) {
			t.Errorf("lacks %q:\n%s", want, out)
		}
	}
	if strings.Count(out, `address="127.0.0.1"`) != 3 { // 8080, 8082 and the AJP one that already had it
		t.Errorf("addresses:\n%s", out)
	}
	if strings.Contains(out, `port="8081" protocol="HTTP/1.1" connectionTimeout="20000" address`) {
		t.Error("a commented-out connector must not be changed")
	}
	again, changed, err := Loopback(out)
	if err != nil || changed || again != out {
		t.Errorf("a second run changes nothing: changed=%v err=%v", changed, err)
	}
}

func TestAServerXMLThatIsNotXMLIsRefusedUntouched(t *testing.T) {
	if _, _, err := Loopback(`<Server><Service></Server>`); err == nil {
		t.Error("malformed XML must be refused")
	}
}

func allowWrites(h *testhost.Host) {
	Register(actions.NewRegistry(true), h.Env)
}

func TestRestrictRewritesServerXMLKeepingItsModeAndRestartsTomcat(t *testing.T) {
	h := testhost.New(t)
	path := filepath.Join(h.Base, "etc/tomcat10/server.xml")
	os.MkdirAll(filepath.Dir(path), 0o755)
	os.WriteFile(path, []byte(serverXML), 0o640)
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "systemctl" && len(args) > 0 && args[0] == "is-active" {
			return "active", nil, true
		}
		return "", nil, false
	}
	allowWrites(h)
	changed, err := restrict(context.Background(), h.Env, "tomcat10.service")
	if err != nil || !changed {
		t.Fatalf("changed=%v err=%v", changed, err)
	}
	if got := h.Read("/etc/tomcat10/server.xml"); !strings.Contains(got, `redirectPort="8443" address="127.0.0.1"`) {
		t.Errorf("server.xml not rewritten:\n%s", got)
	}
	if st, _ := os.Stat(path); st.Mode().Perm() != 0o640 {
		t.Errorf("mode: %v", st.Mode())
	}
	if !h.Runner.Called("systemctl restart -- tomcat10.service") {
		t.Error("Tomcat must be restarted to listen on the new address")
	}
	if changed, err := restrict(context.Background(), h.Env, "tomcat10.service"); err != nil || changed {
		t.Errorf("already restricted: changed=%v err=%v", changed, err)
	}
}

func TestIfTomcatDoesNotComeBackTheOldServerXMLIsPutBack(t *testing.T) {
	h := testhost.New(t)
	path := filepath.Join(h.Base, "etc/tomcat10/server.xml")
	os.MkdirAll(filepath.Dir(path), 0o755)
	os.WriteFile(path, []byte(serverXML), 0o640)
	restarted := false
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "systemctl" && len(args) > 0 {
			switch args[0] {
			case "is-active":
				if restarted {
					return "failed", fmt.Errorf("inactive"), true
				}
				return "active", nil, true
			case "restart":
				restarted = true
				return "", fmt.Errorf("start failed"), true
			}
		}
		return "", nil, false
	}
	allowWrites(h)
	if _, err := restrict(context.Background(), h.Env, "tomcat10.service"); err == nil {
		t.Fatal("a Tomcat that does not start is an error")
	}
	if got := h.Read("/etc/tomcat10/server.xml"); got != serverXML {
		t.Errorf("the previous configuration must be back:\n%s", got)
	}
}

func TestConnectorsComeFromServerXMLWhenTheProcessCannotBeRead(t *testing.T) {
	h := testhost.New(t)
	os.MkdirAll(filepath.Join(h.Base, "etc/tomcat10"), 0o755)
	os.WriteFile(filepath.Join(h.Base, "etc/tomcat10/server.xml"), []byte(serverXML), 0o640)
	h.Respond = func(id string, args []string) (string, error, bool) {
		switch {
		case id == "ss":
			// no process shown: the agent may not inspect other accounts' processes
			return "LISTEN 0 100 *:8080 *:*\nLISTEN 0 100 127.0.0.1:8009 0.0.0.0:*\nLISTEN 0 100 127.0.0.1:8083 0.0.0.0:*\nLISTEN 0 511 0.0.0.0:3306 0.0.0.0:*", nil, true
		case id == "systemctl" && len(args) > 0 && args[0] == "show":
			return "Id=tomcat10.service\nLoadState=loaded\nActiveState=active\nSubState=running\nUnitFileState=enabled\nMainPID=900\n", nil, true
		}
		return "", nil, false
	}
	st := Status(context.Background(), h.Env)
	if st["unit"] != "tomcat10.service" || st["running"] != true {
		t.Fatalf("the fake service manager did not describe the unit: %v", st)
	}
	if st["exposed"] != true || len(st["exposed_ports"].([]int)) != 1 || st["exposed_ports"].([]int)[0] != 8080 {
		t.Errorf("the connector on every address must be reported: %v", st)
	}
	if st["proxy_target"] != "http://127.0.0.1:8080" {
		t.Errorf("the AJP connector (8009) is never a proxy target, and 3306 is not Tomcat's: %v", st["proxy_target"])
	}
}

func TestDeployCopiesAnArchiveFromTheWebsitesFolderOnly(t *testing.T) {
	h := testhost.New(t)
	sites := h.Env.Cfg.SitesRoot
	webapps, _ := h.Env.Root.Path("/var/lib/tomcat10/webapps")
	os.MkdirAll(webapps, 0o755)
	siteRoot := filepath.Join(sites, "shop.test")
	hostWar := filepath.Join(siteRoot, "app.war")
	realWar, _ := h.Env.Root.Path(hostWar)
	os.MkdirAll(filepath.Dir(realWar), 0o755)
	os.WriteFile(realWar, []byte("PK-archive"), 0o644)

	r, err := Deploy(h.Env, siteRoot, hostWar, "shop")
	if err != nil {
		t.Fatalf("deploy: %v", err)
	}
	if b, _ := os.ReadFile(filepath.Join(webapps, "shop.war")); string(b) != "PK-archive" || r["context"] != "shop" {
		t.Errorf("archive not in place: %v", r)
	}
	// Replaced, not duplicated.
	os.WriteFile(realWar, []byte("PK-new"), 0o644)
	if _, err := Deploy(h.Env, siteRoot, hostWar, "shop"); err != nil {
		t.Fatal(err)
	}
	if b, _ := os.ReadFile(filepath.Join(webapps, "shop.war")); string(b) != "PK-new" {
		t.Error("an application deployed under the same name must be replaced")
	}
	if left, _ := filepath.Glob(filepath.Join(webapps, ".nimvor-deploy-*")); len(left) != 0 {
		t.Errorf("temporary files left: %v", left)
	}

	// What must be refused.
	otherWar, _ := h.Env.Root.Path(filepath.Join(sites, "other.test", "b.war"))
	os.MkdirAll(filepath.Dir(otherWar), 0o755)
	os.WriteFile(otherWar, []byte("x"), 0o644)
	outside, _ := h.Env.Root.Path("/etc/evil.war")
	os.MkdirAll(filepath.Dir(outside), 0o755)
	os.WriteFile(outside, []byte("x"), 0o644)
	link := filepath.Join(filepath.Dir(realWar), "link.war")
	os.Symlink(outside, link)
	for name, c := range map[string][2]string{
		"outside the website's folder": {"/etc/evil.war", "x"},
		"a link out of it":             {filepath.Join(sites, "shop.test", "link.war"), "x"},
		"not a war":                    {filepath.Join(sites, "shop.test", "a.txt"), "x"},
		"a traversing path":            {sites + "/../etc/evil.war", "x"},
		"another website's archive":    {filepath.Join(sites, "other.test", "b.war"), "x"},
		"Tomcat's manager":             {hostWar, "manager"},
		"a path as the name":           {hostWar, "../x"},
		"an empty name":                {hostWar, ""},
	} {
		if _, err := Deploy(h.Env, siteRoot, c[0], func() string {
			if c[1] == "x" {
				return "ok"
			}
			return c[1]
		}()); err == nil {
			t.Errorf("accepted %s", name)
		}
	}
	if _, err := os.Stat(filepath.Join(webapps, "ok.war")); err == nil {
		t.Error("a refused archive was copied")
	}

	if _, err := Undeploy(h.Env, "shop"); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(filepath.Join(webapps, "shop.war")); err == nil {
		t.Error("undeploy left the archive")
	}
	if _, err := Undeploy(h.Env, "manager"); err == nil {
		t.Error("undeploy must only remove applications deployed from an archive")
	}
}
