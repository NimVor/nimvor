package containers

import (
	"encoding/json"
	"strings"
	"testing"
)

// Podman's "network inspect" names its ranges "subnets" and lists no members: they come from the containers.
func TestPodmanNetworksShowSubnetsAndMembersAndDisconnect(t *testing.T) {
	f := setup(t, false, true)
	onNet := true
	base := f.h.Respond
	f.h.Respond = func(id string, args []string) (string, error, bool) {
		if id != "podman" {
			return base(id, args)
		}
		key := strings.Join(args, " ")
		switch {
		case key == "network inspect --format {{json .}} -- appnet":
			return `{"name":"appnet","id":"f41f0640325e1471","driver":"bridge","internal":true,"labels":{"nimvor.managed":"true"},"subnets":[{"subnet":"10.89.1.0/24","gateway":"10.89.1.1"}]}`, nil, true
		case key == "ps -a --filter label=nimvor.managed=true --format {{.Names}}":
			return "web\n", nil, true
		case args[0] == "inspect":
			nets := map[string]any{"podman": map[string]string{}}
			if onNet {
				nets["appnet"] = map[string]string{"IPAddress": "10.89.1.2"}
			}
			b, _ := json.Marshal(map[string]any{"Name": "web", "Id": "0123456789abcdef", "Config": map[string]any{"Labels": map[string]string{"nimvor.managed": "true"}}, "NetworkSettings": map[string]any{"Networks": nets}})
			return string(b), nil, true
		case key == "network disconnect -- appnet web":
			onNet = false
			return "", nil, true
		}
		return base(id, args)
	}
	in := map[string]any{"engine": "podman", "name": "appnet", "container": "web"}
	if _, err := f.call("network.remove", in); err == nil {
		t.Fatal("a network in use was removed")
	}
	m, err := f.call("network.disconnect", in)
	if err != nil {
		t.Fatal(err)
	}
	if got := f.calls("podman network disconnect"); len(got) != 1 {
		t.Fatalf("disconnect did not run: %v", f.h.Runner.Calls)
	}
	if len(m["containers"].([]any)) != 0 {
		t.Fatalf("%v", m)
	}
	if s, _ := json.Marshal(m["subnets"]); string(s) != `["10.89.1.0/24"]` {
		t.Fatalf("subnets: %s", s)
	}
}
