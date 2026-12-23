package mailcatch

import (
	"encoding/json"
	"path/filepath"
	"strconv"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// Config is what the administrator chose. The inbox is off until turned on.
type Config struct {
	Enabled     bool `json:"enabled"`
	Port        int  `json:"port"`
	MaxMessages int  `json:"max_messages"`
	MaxMB       int  `json:"max_mb"`
}

// DefaultPort is the usual port of development mail catchers.
const DefaultPort = 1025

func defaults() Config { return Config{Port: DefaultPort, MaxMessages: 500, MaxMB: 256} }

func cfgPath(env *host.Env) string { return filepath.Join(env.Cfg.StateDir, "mailcatch.json") }

// Load reads the configuration (defaults when none was saved).
func Load(env *host.Env) Config {
	c := defaults()
	if b, err := env.Root.ReadFile(cfgPath(env)); err == nil {
		json.Unmarshal(b, &c)
	}
	return c.normalized()
}

func (c Config) normalized() Config {
	d := defaults()
	if c.Port < 1024 || c.Port > 65535 {
		c.Port = d.Port
	}
	if c.MaxMessages < 10 {
		c.MaxMessages = d.MaxMessages
	}
	if c.MaxMessages > 5000 {
		c.MaxMessages = 5000
	}
	if c.MaxMB < 8 {
		c.MaxMB = d.MaxMB
	}
	if c.MaxMB > 4096 {
		c.MaxMB = 4096
	}
	return c
}

func save(env *host.Env, c Config) error {
	b, _ := json.MarshalIndent(c, "", "  ")
	if _, err := env.Writer.EnsureDir(env.Cfg.StateDir, 0o700, agentfs.RootOwner); err != nil {
		return actions.Failed("The mail inbox settings could not be saved.", err.Error())
	}
	if _, err := env.Writer.WriteFile(cfgPath(env), b, 0o600, agentfs.RootOwner); err != nil {
		return actions.Failed("The mail inbox settings could not be saved.", err.Error())
	}
	return nil
}

// SendmailArgs is what a website in capture mode gets as its PHP sendmail_path (after the agent binary): the message
// is handed to the inbox on the loopback address and nowhere else. With the inbox off the command fails instead of
// sending: a website in capture mode never falls back to real delivery.
func SendmailArgs(env *host.Env) string {
	return "sendmail --smtp 127.0.0.1:" + strconv.Itoa(Load(env).Port) + " -t -i"
}
