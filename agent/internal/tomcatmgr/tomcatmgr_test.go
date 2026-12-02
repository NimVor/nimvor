package tomcatmgr

import (
	"context"
	"testing"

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
