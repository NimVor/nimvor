package netmode

import (
	"encoding/json"
	"path/filepath"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// Modes.
const (
	Localhost = "localhost"
	LAN       = "lan"
	Public    = "public"
)

// FirewallRule is a rule NimVor added for the panel's port; only these are ever removed again.
type FirewallRule struct {
	Kind string `json:"kind"` // "from" (one network) or "any"
	CIDR string `json:"cidr,omitempty"`
	Port int    `json:"port"`
}

// State is the network mode NimVor was asked to apply. When there is no state file, the server keeps the way it was
// installed and NimVor reports what it finds; it never picks a mode by itself.
type State struct {
	Mode           string         `json:"mode"`
	Interface      string         `json:"interface,omitempty"`
	Address        string         `json:"address,omitempty"`
	Subnet         string         `json:"subnet,omitempty"`
	Port           int            `json:"port"`
	CertMode       string         `json:"cert_mode"` // "keep" or "local_ca"
	CertID         string         `json:"cert_id,omitempty"`
	ManageFirewall bool           `json:"manage_firewall"`
	CreateCA       bool           `json:"create_ca"`
	Firewall       []FirewallRule `json:"firewall,omitempty"`
	Changed        time.Time      `json:"changed"`
	// Previous is what the last change replaced: the earlier mode and listen lines, for "go back".
	Previous *Previous `json:"previous,omitempty"`
}

// Previous describes the configuration before the last change.
type Previous struct {
	Mode    string   `json:"mode"` // what it was detected as
	Listens []string `json:"listens"`
}

func statePath(env *host.Env) string { return filepath.Join(env.Cfg.StateDir, "netmode.json") }

func loadState(env *host.Env) (State, bool) {
	var s State
	b, err := env.Root.ReadFile(statePath(env))
	if err != nil || json.Unmarshal(b, &s) != nil || s.Mode == "" {
		return State{}, false
	}
	return s, true
}

func saveState(env *host.Env, s State) error {
	b, _ := json.MarshalIndent(s, "", "  ")
	if _, err := env.Writer.EnsureDir(env.Cfg.StateDir, 0o700, agentfs.RootOwner); err != nil {
		return actions.Failed("The network mode could not be saved.", err.Error())
	}
	if _, err := env.Writer.WriteFile(statePath(env), b, 0o600, agentfs.RootOwner); err != nil {
		return actions.Failed("The network mode could not be saved.", err.Error())
	}
	return nil
}

func panelSitePath(env *host.Env) string {
	return filepath.Join(env.M.NginxAvailable, "nimvor-panel.conf")
}
