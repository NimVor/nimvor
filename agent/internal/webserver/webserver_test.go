package webserver

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

const ssBoth = `LISTEN 0      511          0.0.0.0:80        0.0.0.0:*    users:(("nginx",pid=812,fd=6),("nginx",pid=811,fd=6))
LISTEN 0      511             [::]:80           [::]:*    users:(("nginx",pid=812,fd=7))
LISTEN 0      511          0.0.0.0:443       0.0.0.0:*    users:(("nginx",pid=812,fd=8))
LISTEN 0      128          0.0.0.0:22        0.0.0.0:*    users:(("sshd",pid=600,fd=3))
LISTEN 0      4096       127.0.0.1:8080      0.0.0.0:*    users:(("java",pid=900,fd=40))
`

func TestParseListenersKeepsOnlyWebPortsAndNamesTheEngine(t *testing.T) {
	ls := ParseListeners(ssBoth)
	if len(ls) != 3 {
		t.Fatalf("got %d listeners, want 3 (ports 22 and 8080 are not web ports): %+v", len(ls), ls)
	}
	for _, l := range ls {
		if l.Engine != "nginx" || l.PID == 0 {
			t.Errorf("listener %+v should belong to nginx with a pid", l)
		}
	}
	if ls[0].Port != 80 || ls[2].Port != 443 {
		t.Errorf("not sorted by port: %+v", ls)
	}
}

func TestParseListenersRecognisesApacheAndOpenLiteSpeed(t *testing.T) {
	ls := ParseListeners(`LISTEN 0 511 *:80 *:* users:(("apache2",pid=5,fd=4))
LISTEN 0 511 *:443 *:* users:(("openlitespeed",pid=6,fd=4))
LISTEN 0 511 *:80 *:* users:(("caddy",pid=7,fd=4))
LISTEN 0 511 *:80 *:*`)
	got := []string{}
	for _, l := range ls {
		got = append(got, l.Engine+"/"+l.Process)
	}
	want := "apache/apache2 /caddy / openlitespeed/openlitespeed" // sorted by port
	if strings.Join(got, " ") != want {
		t.Errorf("got %q want %q", strings.Join(got, " "), want)
	}
}

// running makes only the given units "active" (the test host answers "active" for every unit otherwise).
func running(units ...string) func(id string, args []string) (string, error, bool) {
	return func(id string, args []string) (string, error, bool) {
		if id == "systemctl" && len(args) > 2 && args[0] == "is-active" {
			for _, u := range units {
				if args[len(args)-1] == u {
					return "active", nil, true
				}
			}
			return "inactive", fmt.Errorf("inactive"), true
		}
		return "", nil, false
	}
}

func TestStatusNeverMakesAnotherEngineActive(t *testing.T) {
	h := testhost.New(t)
	h.Respond = func(id string, args []string) (string, error, bool) {
		if r, err, ok := running("nginx.service")(id, args); ok {
			return r, err, ok
		}
		if id == "ss" {
			return `LISTEN 0 511 0.0.0.0:80 0.0.0.0:* users:(("apache2",pid=5,fd=4))`, nil, true
		}
		return "", nil, false
	}
	st := Status(context.Background(), h.Env)
	if st["active"] != "nginx" || st["default"] != "nginx" {
		t.Errorf("Nginx must stay the active default: %v", st)
	}
	if st["switch_available"] != false {
		t.Error("switching is not available in this release")
	}
	c := st["conflicts"].([]string)
	if len(c) != 1 || !strings.Contains(c[0], "Apache HTTP Server is listening on port 80") {
		t.Errorf("an Apache listener must be reported as a conflict: %v", c)
	}
}

func TestStatusListsEveryEngineAndTheManagedFlag(t *testing.T) {
	h := testhost.New(t)
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	a, lerr := r.Lookup("webserver.status")
	if lerr != nil || a.Mutating {
		t.Fatal("webserver.status must exist and be read-only")
	}
	res, err := a.Handler(context.Background(), nil)
	if err != nil {
		t.Fatal(err)
	}
	b, _ := json.Marshal(res)
	var out struct {
		Engines []struct {
			ID      string `json:"id"`
			Managed bool   `json:"managed"`
		} `json:"engines"`
	}
	if err := json.Unmarshal(b, &out); err != nil {
		t.Fatal(err)
	}
	var ids []string
	for _, e := range out.Engines {
		ids = append(ids, fmt.Sprintf("%s:%v", e.ID, e.Managed))
	}
	if strings.Join(ids, ",") != "nginx:true,apache:false,openlitespeed:false" {
		t.Errorf("engines: %v", ids)
	}
}

func TestCheckStartRefusesWhileAnotherEngineOwnsThePorts(t *testing.T) {
	h := testhost.New(t)
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "ss" {
			return `LISTEN 0 511 0.0.0.0:443 0.0.0.0:* users:(("httpd",pid=9,fd=4))`, nil, true
		}
		return "", nil, false
	}
	err := CheckStart(context.Background(), h.Env, "nginx")
	if err == nil || !strings.Contains(err.Error(), "Apache HTTP Server is using port 443") {
		t.Fatalf("starting Nginx while Apache owns 443 must be refused: %v", err)
	}
	// Nginx's own listener is no conflict (a restart of the running server).
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "ss" {
			return ssBoth, nil, true
		}
		return "", nil, false
	}
	if err := CheckStart(context.Background(), h.Env, "nginx"); err != nil {
		t.Errorf("Nginx owning its own ports is fine: %v", err)
	}
	// Unknown owners (no ss) must not block.
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "ss" {
			return "", fmt.Errorf("not found"), true
		}
		return "", nil, false
	}
	if err := CheckStart(context.Background(), h.Env, "nginx"); err != nil {
		t.Errorf("unreadable owners must not block: %v", err)
	}
}

const unreadableSS = `LISTEN 0 511 0.0.0.0:80 0.0.0.0:*
LISTEN 0 511 0.0.0.0:443 0.0.0.0:*`

func listenersWith(t *testing.T, units ...string) []Listener {
	t.Helper()
	h := testhost.New(t)
	run := running(units...)
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "ss" {
			return unreadableSS, nil, true
		}
		return run(id, args)
	}
	ls, err := Listeners(context.Background(), h.Env)
	if err != nil {
		t.Fatal(err)
	}
	return ls
}

func TestWhenTheProcessCannotBeReadTheRunningWebServerOwnsThePorts(t *testing.T) {
	// The agent runs without the right to inspect other accounts' processes, so ss shows no process on a real server.
	for _, c := range []struct{ unit, engine string }{{"nginx.service", "nginx"}, {LiveUnit, "apache"}, {"apache2.service", "apache"}} {
		ls := listenersWith(t, c.unit)
		if len(ls) != 2 || ls[0].Engine != c.engine || ls[1].Engine != c.engine || !ls[0].Inferred {
			t.Errorf("%s running: %+v", c.unit, ls)
		}
	}
}

func TestNothingIsGuessedWhenNoWebServerOrSeveralAreRunning(t *testing.T) {
	for _, units := range [][]string{{}, {"nginx.service", LiveUnit}} {
		for _, l := range listenersWith(t, units...) {
			if l.Engine != "" || l.Inferred {
				t.Errorf("%v running: %+v", units, l)
			}
		}
	}
	h := testhost.New(t)
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "ss" {
			return unreadableSS, nil, true
		}
		return running("nginx.service", LiveUnit)(id, args)
	}
	c := Status(context.Background(), h.Env)["conflicts"].([]string)
	if len(c) != 1 || !strings.Contains(c[0], "Nginx and Apache HTTP Server are running at the same time") {
		t.Errorf("two running web servers must be reported: %v", c)
	}
}

func TestTheActiveEngineIsNeverReportedAsAConflictWithItself(t *testing.T) {
	h := testhost.New(t)
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "ss" {
			return "LISTEN 0 511 0.0.0.0:80 0.0.0.0:*\nLISTEN 0 511 0.0.0.0:8443 0.0.0.0:*", nil, true
		}
		return running(LiveUnit)(id, args)
	}
	// Apache is the active engine once it is chosen and its configuration exists.
	os.MkdirAll(filepath.Join(h.Base, "etc/nimvor-apache-live"), 0o755)
	os.WriteFile(filepath.Join(h.Base, "etc/nimvor-apache-live/httpd.conf"), []byte("# live\n"), 0o644)
	if err := SaveState(h.Env, "apache"); err != nil {
		t.Fatal(err)
	}
	c := Status(context.Background(), h.Env)["conflicts"].([]string)
	if len(c) != 0 {
		t.Errorf("Apache serves the websites and owns the ports, as it should: %v", c)
	}
	// Nginx running while Apache is the web server is the conflict.
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "ss" {
			return "LISTEN 0 511 0.0.0.0:80 0.0.0.0:*", nil, true
		}
		return running("nginx.service")(id, args)
	}
	c = Status(context.Background(), h.Env)["conflicts"].([]string)
	if len(c) != 1 || !strings.Contains(c[0], "Nginx is listening on port 80 but NimVor's websites are served by Apache HTTP Server") {
		t.Errorf("%v", c)
	}
}
