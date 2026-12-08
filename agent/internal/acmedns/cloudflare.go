// Package acmedns proves control of a domain for a certificate authority with a DNS record (the DNS-01 challenge), which is the only
// challenge that can issue a wildcard certificate (*.example.com). certbot runs a hook for each name; the hook asks the running agent,
// and the agent adds the TXT record at _acme-challenge.<domain> where the domain's DNS lives: in NimVor's own DNS server, or at Cloudflare.
package acmedns

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strings"
	"time"
)

// CloudflareAPI is the API's address; tests point a Cloudflare at their own server.
const CloudflareAPI = "https://api.cloudflare.com/client/v4"

// Cloudflare adds and removes the challenge record in a zone at Cloudflare with an API token that may edit that zone's DNS.
type Cloudflare struct {
	Token string
	Base  string
	HTTP  *http.Client
}

func (c *Cloudflare) base() string {
	if c.Base != "" {
		return c.Base
	}
	return CloudflareAPI
}

func (c *Cloudflare) client() *http.Client {
	if c.HTTP != nil {
		return c.HTTP
	}
	return &http.Client{Timeout: 30 * time.Second}
}

type cfEnvelope struct {
	Success bool `json:"success"`
	Errors  []struct {
		Code    int    `json:"code"`
		Message string `json:"message"`
	} `json:"errors"`
	Result json.RawMessage `json:"result"`
}

func (c *Cloudflare) call(ctx context.Context, method, path string, body any) (json.RawMessage, error) {
	var rd io.Reader
	if body != nil {
		b, _ := json.Marshal(body)
		rd = bytes.NewReader(b)
	}
	req, err := http.NewRequestWithContext(ctx, method, c.base()+path, rd)
	if err != nil {
		return nil, err
	}
	req.Header.Set("Authorization", "Bearer "+c.Token)
	req.Header.Set("Content-Type", "application/json")
	resp, err := c.client().Do(req)
	if err != nil {
		return nil, fmt.Errorf("Cloudflare could not be reached: %w", err)
	}
	defer resp.Body.Close()
	data, _ := io.ReadAll(io.LimitReader(resp.Body, 4<<20))
	var env cfEnvelope
	if err := json.Unmarshal(data, &env); err != nil {
		return nil, fmt.Errorf("Cloudflare answered %d with something that is not its API", resp.StatusCode)
	}
	if !env.Success {
		msg := resp.Status
		if len(env.Errors) > 0 {
			msg = env.Errors[0].Message
		}
		return nil, errors.New("Cloudflare refused the request: " + msg)
	}
	return env.Result, nil
}

// ZoneID finds the Cloudflare zone that holds name, trying the name and then each parent.
func (c *Cloudflare) ZoneID(ctx context.Context, name string) (id, zone string, err error) {
	name = strings.ToLower(strings.TrimSuffix(name, "."))
	for cand := name; strings.Contains(cand, "."); cand = cand[strings.Index(cand, ".")+1:] {
		raw, err := c.call(ctx, http.MethodGet, "/zones?name="+url.QueryEscape(cand), nil)
		if err != nil {
			return "", "", err
		}
		var zs []struct {
			ID   string `json:"id"`
			Name string `json:"name"`
		}
		if json.Unmarshal(raw, &zs) == nil && len(zs) > 0 {
			return zs[0].ID, zs[0].Name, nil
		}
	}
	return "", "", fmt.Errorf("The Cloudflare account of the token has no zone for %s. Check the domain and the token's access.", name)
}

// AddTXT creates _acme-challenge.<domain> with value.
func (c *Cloudflare) AddTXT(ctx context.Context, domain, value string) error {
	zid, _, err := c.ZoneID(ctx, domain)
	if err != nil {
		return err
	}
	_, err = c.call(ctx, http.MethodPost, "/zones/"+zid+"/dns_records", map[string]any{
		"type": "TXT", "name": "_acme-challenge." + domain, "content": value, "ttl": 120,
	})
	return err
}

// RemoveTXT deletes the challenge records that hold value.
func (c *Cloudflare) RemoveTXT(ctx context.Context, domain, value string) error {
	zid, _, err := c.ZoneID(ctx, domain)
	if err != nil {
		return err
	}
	raw, err := c.call(ctx, http.MethodGet, "/zones/"+zid+"/dns_records?type=TXT&name="+url.QueryEscape("_acme-challenge."+domain), nil)
	if err != nil {
		return err
	}
	var recs []struct {
		ID      string `json:"id"`
		Content string `json:"content"`
	}
	if err := json.Unmarshal(raw, &recs); err != nil {
		return err
	}
	for _, r := range recs {
		if strings.Trim(r.Content, `"`) == value {
			if _, err := c.call(ctx, http.MethodDelete, "/zones/"+zid+"/dns_records/"+r.ID, nil); err != nil {
				return err
			}
		}
	}
	return nil
}

// Verify checks that the token is active and can see the domain's zone.
func (c *Cloudflare) Verify(ctx context.Context, domain string) error {
	if _, err := c.call(ctx, http.MethodGet, "/user/tokens/verify", nil); err != nil {
		return err
	}
	_, _, err := c.ZoneID(ctx, domain)
	return err
}
