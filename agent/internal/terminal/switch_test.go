package terminal

import (
	"context"
	"encoding/json"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
)

func configure(t *testing.T, r *actions.Registry, in map[string]any) (map[string]any, error) {
	t.Helper()
	a, _ := r.Lookup("terminal.configure")
	raw, _ := json.Marshal(in)
	res, err := a.Handler(context.Background(), raw)
	if err != nil {
		return nil, err
	}
	b, _ := json.Marshal(res)
	var out map[string]any
	_ = json.Unmarshal(b, &out)
	return out, nil
}

func TestTerminalSwitch(t *testing.T) {
	_, m := fixture(t, "normal")
	r := actions.NewRegistry(true)
	RegisterWith(r, m)
	if !m.On() || m.RootAllowed() {
		t.Fatal("default: the terminal is on and root shells follow terminal_root (off)")
	}
	if _, err := configure(t, r, map[string]any{}); err == nil {
		t.Error("an empty request was accepted")
	}
	if _, err := configure(t, r, map[string]any{"enabled": false, "root": true}); err == nil {
		t.Error("root shells without the terminal were accepted")
	}
	// Root shells on, from the panel, although terminal_root is off in the configuration file.
	res, err := configure(t, r, map[string]any{"root": true})
	if err != nil || res["root_allowed"] != true {
		t.Fatalf("root on: %v %v", res, err)
	}
	if _, err := m.Open(OpenParams{Root: true}); err != nil {
		t.Fatalf("root shell: %v", err)
	}
	// The choice survives a new manager (an agent restart).
	m2 := NewManager(m.Env)
	m2.Enabled = true
	if !m2.RootAllowed() {
		t.Error("the choice was not kept")
	}
	// Root off ends root sessions only.
	user, _ := m.Open(OpenParams{User: "shop"})
	_ = user
	if _, err := configure(t, r, map[string]any{"root": false}); err != nil || m.RootAllowed() {
		t.Fatalf("root off: %v", err)
	}
	if _, err := m.Open(OpenParams{Root: true}); err == nil {
		t.Error("a root shell opened while off")
	}
	// Terminal off.
	if res, err := configure(t, r, map[string]any{"enabled": false}); err != nil || res["enabled"] != false {
		t.Fatalf("off: %v %v", res, err)
	}
	if _, err := m.Open(OpenParams{User: "shop"}); err == nil || !strings.Contains(err.Error(), "turned off") {
		t.Fatalf("open while off: %v", err)
	}
	if res, _ := configure(t, r, map[string]any{"enabled": true}); res["enabled"] != true {
		t.Error("not on again")
	}
	// Without the listener there is nothing to switch.
	m.Enabled = false
	if _, err := configure(t, r, map[string]any{"enabled": true}); err == nil {
		t.Error("switched without a listener")
	}
}
