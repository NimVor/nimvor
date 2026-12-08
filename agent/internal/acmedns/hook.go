package acmedns

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net"
	"net/http"
	"os"
	"time"

	"github.com/NimVor/nimvor/agent/internal/config"
)

// HookMain is `nimvor-agent acme-dns-hook auth|cleanup`, run by certbot (as root, with CERTBOT_DOMAIN and CERTBOT_VALIDATION set) once for
// each name of a certificate. It does nothing itself: it asks the running agent, over its own socket with its own token, to add or remove
// the challenge record, so the agent's checks, its write gate and its audit apply, and the same hook works at every automatic renewal.
func HookMain(args []string) int {
	if len(args) != 1 || (args[0] != "auth" && args[0] != "cleanup") {
		fmt.Fprintln(os.Stderr, "usage: nimvor-agent acme-dns-hook auth|cleanup (run by certbot)")
		return 2
	}
	domain, value := os.Getenv("CERTBOT_DOMAIN"), os.Getenv("CERTBOT_VALIDATION")
	if domain == "" || value == "" {
		fmt.Fprintln(os.Stderr, "CERTBOT_DOMAIN and CERTBOT_VALIDATION are not set: this command is run by certbot")
		return 2
	}
	path := os.Getenv("NIMVOR_AGENT_CONFIG")
	if path == "" {
		path = config.DefaultPath
	}
	cfg, err := config.Load(path)
	if err != nil {
		fmt.Fprintln(os.Stderr, "the agent's configuration could not be read:", err)
		return 1
	}
	token, err := cfg.ReadToken()
	if err != nil {
		fmt.Fprintln(os.Stderr, err)
		return 1
	}
	op := map[string]string{"auth": "add", "cleanup": "remove"}[args[0]]
	if msg, err := askAgent(cfg.SocketPath, token, op, domain, value); err != nil {
		fmt.Fprintln(os.Stderr, msg)
		return 1
	}
	return 0
}

// askAgent posts the request to ssl.dns_challenge on the agent's Unix socket. On failure it returns the sentence to show.
func askAgent(socket, token, op, domain, value string) (string, error) {
	body, _ := json.Marshal(map[string]string{"op": op, "domain": domain, "validation": value})
	c := &http.Client{
		Timeout: 4 * time.Minute,
		Transport: &http.Transport{DialContext: func(ctx context.Context, _, _ string) (net.Conn, error) {
			return (&net.Dialer{Timeout: 5 * time.Second}).DialContext(ctx, "unix", socket)
		}},
	}
	req, err := http.NewRequest(http.MethodPost, "http://agent/v1/actions/ssl.dns_challenge", bytes.NewReader(body))
	if err != nil {
		return err.Error(), err
	}
	req.Header.Set("Authorization", "Bearer "+token)
	req.Header.Set("Content-Type", "application/json")
	resp, err := c.Do(req)
	if err != nil {
		return "The NimVor agent could not be reached (" + err.Error() + "): is it running?", err
	}
	defer resp.Body.Close()
	data, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	var env struct {
		Success bool   `json:"success"`
		Message string `json:"message"`
	}
	_ = json.Unmarshal(data, &env)
	if resp.StatusCode != http.StatusOK || !env.Success {
		msg := env.Message
		if msg == "" {
			msg = resp.Status
		}
		return "The NimVor agent refused the DNS challenge: " + msg, fmt.Errorf("%s", msg)
	}
	return "", nil
}
