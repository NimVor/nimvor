package services

import (
	"context"
	"encoding/json"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

func TestNginxIsNotStartedWhileAnotherWebServerHoldsPort80(t *testing.T) {
	h := testhost.New(t)
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "ss" {
			return `LISTEN 0 511 0.0.0.0:80 0.0.0.0:* users:(("apache2",pid=5,fd=4))`, nil, true
		}
		return "", nil, false
	}
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	a, _ := r.Lookup("services.control")
	_, err := a.Handler(context.Background(), json.RawMessage(`{"unit":"nginx.service","op":"start"}`))
	if err == nil || !strings.Contains(err.Error(), "only one web server may own ports 80 and 443") {
		t.Fatalf("expected the port-ownership refusal, got %v", err)
	}
}
