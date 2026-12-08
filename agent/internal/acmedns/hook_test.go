package acmedns

import (
	"encoding/json"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"testing"
)

// The hook only forwards: certbot's environment becomes one request to the agent's socket, with the agent's own token.
func TestTheHookAsksTheAgentOverItsSocketWithItsToken(t *testing.T) {
	sock := filepath.Join(t.TempDir(), "agent.sock")
	ln, err := net.Listen("unix", sock)
	if err != nil {
		t.Fatal(err)
	}
	var got map[string]string
	var auth, path string
	status := http.StatusOK
	srv := &http.Server{Handler: http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		auth, path = r.Header.Get("Authorization"), r.URL.Path
		json.NewDecoder(r.Body).Decode(&got)
		w.WriteHeader(status)
		w.Write([]byte(`{"success":` + map[bool]string{true: "true", false: "false"}[status == 200] + `,"message":"nope"}`))
	})}
	go srv.Serve(ln)
	defer srv.Close()

	if msg, err := askAgent(sock, "secret-token", "add", "example.com", "value-123"); err != nil {
		t.Fatalf("%v %s", err, msg)
	}
	if auth != "Bearer secret-token" || path != "/v1/actions/ssl.dns_challenge" || got["op"] != "add" || got["domain"] != "example.com" || got["validation"] != "value-123" {
		t.Errorf("request: %s %s %v", auth, path, got)
	}
	status = http.StatusConflict
	if msg, err := askAgent(sock, "secret-token", "remove", "example.com", "value-123"); err == nil || msg == "" {
		t.Errorf("a refusal must fail the hook, with its reason: %q %v", msg, err)
	}
	if _, err := askAgent(filepath.Join(t.TempDir(), "none.sock"), "t", "add", "d.com", "v"); err == nil {
		t.Error("an agent that is not running must fail the hook")
	}
}

func TestTheHookRefusesToRunOutsideCertbot(t *testing.T) {
	os.Unsetenv("CERTBOT_DOMAIN")
	os.Unsetenv("CERTBOT_VALIDATION")
	if HookMain([]string{"auth"}) == 0 || HookMain([]string{"wat"}) == 0 || HookMain(nil) == 0 {
		t.Error("the hook ran without certbot's environment or with a bad command")
	}
}
