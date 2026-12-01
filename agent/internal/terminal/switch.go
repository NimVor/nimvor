package terminal

import (
	"context"
	"encoding/json"
	"path/filepath"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// A switch for the web terminal and for root shells in it, set from the panel by an administrator. It is kept
// in the agent's state folder and decides only what the configuration file allows: the listener must exist
// (terminal_listen) for the terminal to work at all. Without a saved choice the terminal is on, and root shells
// follow terminal_root.

type choice struct {
	Enabled bool  `json:"enabled"`
	Root    *bool `json:"root,omitempty"`
}

func (m *Manager) choicePath() string { return filepath.Join(m.Env.Cfg.StateDir, "terminal.json") }

func (m *Manager) loadChoice() choice {
	c := choice{Enabled: true}
	if b, err := m.Env.Root.ReadFile(m.choicePath()); err == nil {
		_ = json.Unmarshal(b, &c)
	}
	return c
}

// On reports whether new sessions may be opened: the listener runs and no administrator switched it off.
func (m *Manager) On() bool { return m.Enabled && m.loadChoice().Enabled }

// RootAllowed reports whether a root shell may be opened.
func (m *Manager) RootAllowed() bool {
	if !m.On() {
		return false
	}
	if r := m.loadChoice().Root; r != nil {
		return *r
	}
	return m.Env.Cfg.TerminalRoot
}

func (m *Manager) save(c choice) error {
	b, _ := json.MarshalIndent(c, "", "  ")
	set := m.Env.Changes("terminal-switch")
	set.Write(m.choicePath(), append(b, '\n'), 0o600, agentfs.RootOwner)
	_, err := set.Commit(nil)
	return err
}

func registerSwitch(r *actions.Registry, m *Manager) {
	r.Register(actions.Action{Name: "terminal.configure", Mutating: true, Description: "Turn the web terminal on or off, and root shells in it on or off. Kept in the agent's state folder; turning the terminal off, or root shells off, ends the sessions that depend on it. The listener itself (terminal_listen) is still set in /etc/nimvor/agent.json.", Handler: func(_ context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			Enabled *bool `json:"enabled"`
			Root    *bool `json:"root"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		if in.Enabled == nil && in.Root == nil {
			return nil, actions.InvalidParams("give enabled and/or root")
		}
		if !m.Enabled {
			return nil, actions.Conflict("The web terminal's listener is not set up on this server (terminal_listen). It needs the panel served by Nginx (install.sh --public-https).")
		}
		c := m.loadChoice()
		wasRoot := m.RootAllowed()
		if in.Enabled != nil {
			c.Enabled = *in.Enabled
		}
		if in.Root != nil {
			c.Root = in.Root
		}
		if c.Root != nil && *c.Root && !c.Enabled {
			return nil, actions.InvalidParams("root shells need the web terminal to be on")
		}
		if err := m.save(c); err != nil {
			return nil, actions.Failed("The setting could not be saved.", err.Error())
		}
		closed := 0
		if !c.Enabled {
			closed = m.killWhere(func(*Session) bool { return true }, "The web terminal was turned off.")
		} else if wasRoot && !m.RootAllowed() {
			closed = m.killWhere(func(s *Session) bool { return s.Mode == ModeRoot }, "Root shells were turned off.")
		}
		return map[string]any{"enabled": m.On(), "root_allowed": m.RootAllowed(), "closed": closed}, nil
	}})
}

// killWhere ends the sessions that match.
func (m *Manager) killWhere(match func(*Session) bool, reason string) int {
	m.mu.Lock()
	var hit []*Session
	for _, s := range m.sessions {
		if match(s) {
			hit = append(hit, s)
		}
	}
	m.mu.Unlock()
	for _, s := range hit {
		s.end(reason)
	}
	return len(hit)
}
