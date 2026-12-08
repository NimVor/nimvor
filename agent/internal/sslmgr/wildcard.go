package sslmgr

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/acmedns"
	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/dnsmgr"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/ssl"
	"github.com/NimVor/nimvor/agent/internal/validate"
)

// Wildcard certificates (*.example.com) are issued with the DNS-01 challenge: certbot's manual hooks run `nimvor-agent acme-dns-hook`, which
// asks this agent (ssl.dns_challenge) to put a TXT record at _acme-challenge.<domain> where the domain's DNS lives. Which DNS is chosen when
// the certificate is first issued and remembered, so every automatic renewal does the same without anyone present.

var (
	// cloudflareBase is the Cloudflare API's address; tests point it at their own server.
	cloudflareBase = acmedns.CloudflareAPI
	// propagationWait is how long the challenge record is given to reach the certificate authority before certbot asks it to check.
	propagationWait = map[string]time.Duration{"local": 3 * time.Second, "cloudflare": 25 * time.Second}
	// agentExe is the program the hook script runs; tests replace it.
	agentExe = os.Executable

	challengeValueRe = regexp.MustCompile(`^[A-Za-z0-9_-]{8,128}$`)
)

type acmeDNSState struct {
	// Domains maps a certificate's domain to the DNS that proves it: "local" (NimVor's own DNS server) or "cloudflare".
	Domains map[string]string `json:"domains"`
}

func acmeDNSPath(env *host.Env) string { return filepath.Join(env.Cfg.StateDir, "acme-dns.json") }

// cfTokenPath is where the Cloudflare token of a certificate's domain is kept: one file per domain, because each customer connects their own.
func cfTokenPath(env *host.Env, domain string) string {
	return filepath.Join(env.Cfg.StateDir, "acme-dns-"+strings.ToLower(domain)+".cloudflare.token")
}
func acmeHookPath(env *host.Env) string { return filepath.Join(env.Cfg.StateDir, "acme-dns-hook.sh") }
func loadACMEDNS(env *host.Env) acmeDNSState {
	st := acmeDNSState{Domains: map[string]string{}}
	if b, err := env.Root.ReadFile(acmeDNSPath(env)); err == nil {
		json.Unmarshal(b, &st)
	}
	if st.Domains == nil {
		st.Domains = map[string]string{}
	}
	return st
}

func saveACMEDNS(env *host.Env, st acmeDNSState) error {
	b, _ := json.MarshalIndent(st, "", "  ")
	set := env.Changes("acme-dns")
	set.Write(acmeDNSPath(env), b, 0o600, agentfs.RootOwner)
	_, err := set.Commit(nil)
	return err
}

// cloudflareToken is the token stored for domain or, for a subdomain, for the nearest parent that has one.
func cloudflareToken(env *host.Env, domain string) string {
	for d := strings.ToLower(domain); d != ""; {
		if b, err := env.Root.ReadFile(cfTokenPath(env, d)); err == nil {
			return strings.TrimSpace(string(b))
		}
		i := strings.Index(d, ".")
		if i < 0 {
			break
		}
		d = d[i+1:]
	}
	return ""
}

func cloudflare(env *host.Env, domain string) *acmedns.Cloudflare {
	return &acmedns.Cloudflare{Token: cloudflareToken(env, domain), Base: cloudflareBase}
}

// dnsFor finds the DNS chosen for domain or, for a subdomain, for the nearest parent that was set up.
func dnsFor(env *host.Env, domain string) (string, bool) {
	st := loadACMEDNS(env)
	for d := strings.ToLower(domain); d != ""; {
		if p, ok := st.Domains[d]; ok {
			return p, true
		}
		i := strings.Index(d, ".")
		if i < 0 {
			break
		}
		d = d[i+1:]
	}
	return "", false
}

// ensureACMEHook writes the script certbot runs for each name; it is rewritten at every issue so it follows the agent's program.
func ensureACMEHook(env *host.Env) (string, error) {
	exe, err := agentExe()
	if err != nil || strings.ContainsAny(exe, " \t\n'\"\\$`") {
		return "", actions.Failed("The agent's program could not be located for the DNS hook.", fmt.Sprint(err))
	}
	script := "#!/bin/sh\n# Managed by NimVor: asks the agent to add or remove the DNS record for a certificate challenge.\nexec " + exe + " acme-dns-hook \"$@\"\n"
	set := env.Changes("acme-dns-hook")
	set.Write(acmeHookPath(env), []byte(script), 0o755, agentfs.RootOwner)
	if _, err := set.Commit(nil); err != nil {
		return "", err
	}
	return acmeHookPath(env), nil
}

func sleepCtx(ctx context.Context, d time.Duration) {
	t := time.NewTimer(d)
	defer t.Stop()
	select {
	case <-ctx.Done():
	case <-t.C:
	}
}

// checkDNS says, before anything is asked of the certificate authority, whether the chosen DNS can hold the challenge for domain.
func checkDNS(ctx context.Context, env *host.Env, provider, domain string) error {
	switch provider {
	case "local":
		if _, _, ok := dnsmgr.ZoneFor(env, domain); !ok {
			return actions.Conflict("NimVor's DNS server does not serve a zone for " + domain + ". Add the zone on the DNS page and point the domain's name servers here, or choose Cloudflare.")
		}
	case "cloudflare":
		if cloudflareToken(env, domain) == "" {
			return actions.Conflict("Cloudflare is not connected for " + domain + ". Add an API token on the website's Cloudflare page first.")
		}
		if err := cloudflare(env, domain).Verify(ctx, domain); err != nil {
			return actions.Failed("Cloudflare cannot be used for "+domain+": "+err.Error(), "")
		}
	default:
		return actions.InvalidParams("dns: local or cloudflare")
	}
	return nil
}

func registerWildcard(r *actions.Registry, env *host.Env) {
	r.Register(actions.Action{Name: "ssl.dns_credentials", Mutating: true, Description: "Store (or remove) the Cloudflare API token of a domain on the server for DNS certificate challenges, so its wildcard certificate renews without the panel. Verified against Cloudflare: the token must see the domain's zone. The token file is readable by root only and is never returned.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			Provider string `json:"provider"`
			Token    string `json:"token"`
			Domain   string `json:"domain"`
			Remove   bool   `json:"remove"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		if in.Provider != "cloudflare" {
			return nil, actions.InvalidParams("provider: cloudflare")
		}
		if err := validate.Domain("domain", in.Domain); err != nil {
			return nil, host.Invalid(err)
		}
		if in.Remove {
			if real, err := env.Root.Path(cfTokenPath(env, in.Domain)); err == nil {
				os.Remove(real)
			}
			return map[string]any{"stored": false}, nil
		}
		if !regexp.MustCompile(`^[A-Za-z0-9_-]{20,120}$`).MatchString(in.Token) {
			return nil, actions.InvalidParams("token: that does not look like a Cloudflare API token")
		}
		if err := (&acmedns.Cloudflare{Token: in.Token, Base: cloudflareBase}).Verify(ctx, in.Domain); err != nil {
			return nil, actions.Failed("The token does not work for "+in.Domain+": "+err.Error(), "")
		}
		set := env.Changes("acme-dns-token")
		set.Write(cfTokenPath(env, in.Domain), []byte(in.Token+"\n"), 0o600, agentfs.RootOwner)
		if _, err := set.Commit(nil); err != nil {
			return nil, actions.Failed("The token could not be stored.", err.Error())
		}
		return map[string]any{"stored": true}, nil
	}})

	r.Register(actions.Action{Name: "ssl.dns_challenge", Mutating: true, Timeout: 4 * time.Minute, Description: "Add or remove the TXT record for a DNS certificate challenge (the hook certbot runs for a wildcard certificate). Only for a domain whose wildcard certificate was set up here; the record goes where the domain's DNS lives (NimVor's own DNS server or Cloudflare), and nothing else is changed.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			Op         string `json:"op"`
			Domain     string `json:"domain"`
			Validation string `json:"validation"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		if in.Op != "add" && in.Op != "remove" {
			return nil, actions.InvalidParams("op: add or remove")
		}
		if err := validate.Domain("domain", in.Domain); err != nil {
			return nil, host.Invalid(err)
		}
		if !challengeValueRe.MatchString(in.Validation) {
			return nil, actions.InvalidParams("validation: not a challenge value")
		}
		provider, ok := dnsFor(env, in.Domain)
		if !ok {
			return nil, actions.Conflict("No wildcard certificate was set up for " + in.Domain + " on this server, so no DNS record is written for it.")
		}
		add := in.Op == "add"
		var err error
		switch provider {
		case "local":
			err = dnsmgr.ChallengeTXT(ctx, env, in.Domain, in.Validation, add)
		case "cloudflare":
			cf := cloudflare(env, in.Domain)
			if cf.Token == "" {
				return nil, actions.Conflict("The Cloudflare token is not stored on this server any more.")
			}
			if add {
				err = cf.AddTXT(ctx, in.Domain, in.Validation)
			} else {
				err = cf.RemoveTXT(ctx, in.Domain, in.Validation)
			}
			if err != nil {
				err = actions.Failed(err.Error(), "")
			}
		}
		if err != nil {
			return nil, err
		}
		if add {
			sleepCtx(ctx, propagationWait[provider])
		}
		return map[string]any{"domain": in.Domain, "op": in.Op, "dns": provider}, nil
	}})

	r.Register(actions.Action{Name: "ssl.wildcard_issue", Mutating: true, Timeout: 8 * time.Minute, Description: "Issue a wildcard certificate (example.com and *.example.com) with the DNS challenge, stored under the domain's name so it replaces its certificate and renews on its own. dns is local (NimVor's DNS server serves the zone) or cloudflare (token stored with ssl.dns_credentials).", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			CertName string `json:"cert_name"`
			DNS      string `json:"dns"`
			Email    string `json:"email"`
			Staging  bool   `json:"staging"`
			Provider string `json:"provider"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		return IssueWildcard(ctx, env, in.CertName, in.DNS, in.Email, in.Provider, in.Staging, nil)
	}})
}

// IssueWildcard obtains a certificate for domain and *.domain with the DNS challenge, under certName = domain.
func IssueWildcard(ctx context.Context, env *host.Env, domain, dns, email, caProvider string, staging bool, log io.Writer) (map[string]any, error) {
	if err := validate.Domain("cert_name", domain); err != nil {
		return nil, host.Invalid(err)
	}
	if strings.Count(domain, ".") < 1 {
		return nil, actions.InvalidParams("cert_name: a full domain name")
	}
	if email != "" && !emailRe.MatchString(email) {
		return nil, actions.InvalidParams("email: not a valid address")
	}
	if !env.Runner.Available("certbot") {
		return nil, actions.Failed("certbot is not installed. Install it on the Packages page (package: certbot).", "")
	}
	p, ok := provider(caProvider)
	if !ok {
		return nil, actions.InvalidParams("provider: unknown certificate authority")
	}
	if err := checkDNS(ctx, env, dns, domain); err != nil {
		return nil, err
	}
	hook, err := ensureACMEHook(env)
	if err != nil {
		return nil, err
	}
	if err := ensureDeployHook(env); err != nil {
		env.Log.Warn("could not install certbot deploy hook", "error", err)
	}
	// Remembered before certbot runs: its hooks ask for this, and so does every renewal.
	st := loadACMEDNS(env)
	st.Domains[strings.ToLower(domain)] = dns
	if err := saveACMEDNS(env, st); err != nil {
		return nil, actions.Failed("The DNS choice could not be saved.", err.Error())
	}
	args := []string{"certonly", "--manual", "--preferred-challenges", "dns",
		"--manual-auth-hook", hook + " auth", "--manual-cleanup-hook", hook + " cleanup",
		"--cert-name", domain, "--non-interactive", "--agree-tos", "--keep-until-expiring", "--expand", "--no-eff-email"}
	if email != "" && !reservedEmailDomain(email) {
		args = append(args, "--email", email)
	} else {
		args = append(args, "--register-unsafely-without-email")
	}
	if p.Directory != "" {
		args = append(args, "--server", p.Directory)
	} else if staging {
		args = append(args, "--staging")
	}
	args = append(args, "-d", domain, "-d", "*."+domain)
	out, err := env.Runner.RunWith(ctx, "certbot", execx.Opts{Timeout: 7 * time.Minute, Output: log}, args...)
	if err != nil {
		// The choice is only kept for a certificate that exists.
		if !env.Root.Exists(filepath.Join(env.M.LiveDir(), domain, "fullchain.pem")) {
			delete(st.Domains, strings.ToLower(domain))
			saveACMEDNS(env, st)
		}
		return nil, actions.Failed(acmeFailureHeadline(string(out)), host.Output(out))
	}
	if rerr := EnsureRenewal(ctx, env); rerr != nil {
		env.Log.Warn("certificate renewal is not scheduled", "error", rerr)
	}
	live := filepath.Join(env.M.LiveDir(), domain)
	c := ssl.Inspect(env.Root, filepath.Join(live, "fullchain.pem"), filepath.Join(live, "privkey.pem"), env.Now())
	return map[string]any{"cert_file": c.File, "key_file": c.KeyFile, "certificate": c, "wildcard": true, "dns": dns}, nil
}
