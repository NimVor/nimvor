package fw

import (
	"context"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/testhost"
)

func TestOpenFromUFWAllowsOneNetworkOnly(t *testing.T) {
	h := testhost.New(t)
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "ufw" && strings.Join(args, " ") == "status" {
			return "Status: active\n", nil, true
		}
		return "", nil, false
	}
	note, err := OpenFrom(context.Background(), h.Env, "panel (LAN)", "192.168.1.0/24", 8443)
	if err != nil || !strings.Contains(note, "192.168.1.0/24 only") {
		t.Fatalf("%q %v", note, err)
	}
	var rule string
	for _, c := range h.Runner.Calls {
		if strings.HasPrefix(c, "ufw allow") {
			rule = c
		}
	}
	if rule != "ufw allow from 192.168.1.0/24 to any port 8443 proto tcp comment nimvor: panel (LAN)" {
		t.Errorf("rule: %q", rule)
	}
	CloseFrom(context.Background(), h.Env, "192.168.1.0/24", 8443)
	if h.Runner.Calls[len(h.Runner.Calls)-1] != "ufw delete allow from 192.168.1.0/24 to any port 8443 proto tcp" {
		t.Errorf("delete: %v", h.Runner.Calls[len(h.Runner.Calls)-1])
	}
}

func TestOpenFromFirewalldUsesARichRuleForOneSource(t *testing.T) {
	h := testhost.New(t)
	h.Runner.Unavailable["ufw"] = true
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "firewall-cmd" && strings.Join(args, " ") == "--state" {
			return "running\n", nil, true
		}
		return "", nil, false
	}
	if _, err := OpenFrom(context.Background(), h.Env, "panel (LAN)", "10.0.0.0/8", 8443); err != nil {
		t.Fatal(err)
	}
	var adds []string
	for _, c := range h.Runner.Calls {
		if strings.Contains(c, "--add-rich-rule") {
			adds = append(adds, c)
		}
	}
	want := `rule family="ipv4" source address="10.0.0.0/8" port port="8443" protocol="tcp" accept`
	if len(adds) != 2 || !strings.Contains(adds[0], want) || !strings.HasPrefix(adds[1], "firewall-cmd --permanent") {
		t.Errorf("rich rules: %v", adds)
	}
	for _, c := range h.Runner.Calls {
		if strings.Contains(c, "--add-port") {
			t.Errorf("a port open to everyone was added: %s", c)
		}
	}
}

func TestOpenFromRefusesWhatIsNotAMaskedIPv4Network(t *testing.T) {
	h := testhost.New(t)
	for _, bad := range []string{"", "0.0.0.0", "192.168.1.5/24", "::1/128", "not-a-network", "192.168.1.0/24; rm -rf /", "192.168.1.0/24 to any"} {
		if _, err := OpenFrom(context.Background(), h.Env, "x", bad, 8443); err == nil {
			t.Errorf("%q must be refused", bad)
		}
	}
	if _, err := OpenFrom(context.Background(), h.Env, "x", "192.168.1.0/24", 0); err == nil {
		t.Error("port 0 must be refused")
	}
	for _, c := range h.Runner.Calls {
		if strings.HasPrefix(c, "ufw allow") {
			t.Errorf("nothing may run for invalid input: %s", c)
		}
	}
}

func TestOpenFromWithNoFirewallChangesNothing(t *testing.T) {
	h := testhost.New(t)
	h.Runner.Unavailable["ufw"] = true
	h.Runner.Unavailable["firewall-cmd"] = true
	note, err := OpenFrom(context.Background(), h.Env, "x", "192.168.1.0/24", 8443)
	if err != nil || !strings.Contains(note, "No firewall is active") {
		t.Errorf("%q %v", note, err)
	}
}

func TestPortAllowanceReadsWhoIsAllowed(t *testing.T) {
	h := testhost.New(t)
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "ufw" && strings.Join(args, " ") == "status" {
			return "Status: active\n\nTo                         Action      From\n--                         ------      ----\n22/tcp                     ALLOW       Anywhere\n8443/tcp                   ALLOW       192.168.1.0/24\n8443/tcp                   DENY        10.0.0.0/8\n9000/tcp                   ALLOW       Anywhere\n", nil, true
		}
		return "", nil, false
	}
	a := PortAllowance(context.Background(), h.Env, 8443)
	if a.Backend != "ufw" || a.Anywhere || len(a.From) != 1 || a.From[0] != "192.168.1.0/24" {
		t.Errorf("%+v", a)
	}
	if b := PortAllowance(context.Background(), h.Env, 22); !b.Anywhere {
		t.Errorf("%+v", b)
	}
}
