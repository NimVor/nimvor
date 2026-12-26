// Package sslmgr issues, renews, installs and removes TLS certificates.
//
// Let's Encrypt certificates are obtained with certbot's webroot method
// using the shared ACME directory that every NimVor site serves at
// /.well-known/acme-challenge/, so Nginx is never stopped or edited by
// certbot. Custom certificates are validated (parse, key match, expiry)
// before they are stored.
package sslmgr

import (
	"context"
	"crypto/tls"
	"crypto/x509"
	"encoding/json"
	"encoding/pem"
	"fmt"
	"io"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/ssl"
	"github.com/NimVor/nimvor/agent/internal/validate"
	"github.com/NimVor/nimvor/agent/internal/webserver"
)

// DeployHook reloads Nginx after automatic renewals.
const DeployHook = "/etc/letsencrypt/renewal-hooks/deploy/nimvor-reload-nginx.sh"

var emailRe = regexp.MustCompile(`^[A-Za-z0-9._%+-]{1,64}@[A-Za-z0-9.-]{1,190}\.[A-Za-z]{2,}$`)

type issueReq struct {
	CertName string   `json:"cert_name"`
	Names    []string `json:"names"`
	Email    string   `json:"email"`
	Staging  bool     `json:"staging"`
	// Provider selects the certificate authority (default: letsencrypt).
	// Its directory URL is added as certbot's --server for non-default CAs;
	// the account must already be registered (ssl.account_register).
	Provider string `json:"provider"`
}

type customReq struct {
	Name        string `json:"name"`
	Certificate string `json:"certificate"`
	PrivateKey  string `json:"private_key"`
	Chain       string `json:"chain"`
	// KeyID installs against a key made on the server (instead of PrivateKey);
	// with UseSelfSigned its self-signed certificate is installed.
	KeyID         string `json:"key_id"`
	UseSelfSigned bool   `json:"use_self_signed"`
	// Domain, when set, must be covered by the certificate.
	Domain string `json:"domain"`
}

// Register adds certificate actions.
func Register(r *actions.Registry, env *host.Env) {
	registerServices(r, env)
	host.RefreshCertHook = RefreshHook
	webserver.RegisterExtraVhosts("hostname", ApacheHostnameVhost)
	env.Writer.Policy.Patterns = append(env.Writer.Policy.Patterns, DeployHook, filepath.Dir(DeployHook))
	registerKeys(r, env)
	registerStore(r, env)
	registerAccount(r, env)
	registerWildcard(r, env)

	r.Register(actions.Action{Name: "ssl.issue", Mutating: true, Timeout: 5 * time.Minute, Description: "Issue or expand a Let's Encrypt certificate (webroot).", Handler: func(ctx context.Context, p json.RawMessage) (any, error) {
		var in issueReq
		if err := host.Decode(p, &in); err != nil {
			return nil, err
		}
		return Issue(ctx, env, in, nil)
	}})

	r.Register(actions.Action{Name: "ssl.renew", Mutating: true, Timeout: 5 * time.Minute, Description: "Force renewal of a certbot certificate and reload Nginx.", Handler: func(ctx context.Context, p json.RawMessage) (any, error) {
		var in struct {
			CertName string `json:"cert_name"`
		}
		if err := host.Decode(p, &in); err != nil {
			return nil, err
		}
		if err := validate.Domain("cert_name", in.CertName); err != nil {
			return nil, host.Invalid(err)
		}
		out, err := env.Runner.RunWith(ctx, "certbot", execx.Opts{Timeout: 4 * time.Minute}, "renew", "--cert-name", in.CertName, "--force-renewal", "--non-interactive")
		if err != nil {
			return nil, actions.Failed("The certificate could not be renewed.", host.Output(out))
		}
		unlock := env.LockWebConfig()
		err = env.WebReload(ctx)
		unlock()
		if err != nil {
			return nil, host.FailWithValidation("The certificate was renewed but Nginx was not reloaded", err)
		}
		live := filepath.Join(env.M.LiveDir(), in.CertName)
		return ssl.Inspect(env.Root, filepath.Join(live, "fullchain.pem"), filepath.Join(live, "privkey.pem"), env.Now()), nil
	}})

	r.Register(actions.Action{Name: "ssl.delete", Mutating: true, Description: "Delete a certbot certificate that no NimVor site uses any more.", Handler: func(ctx context.Context, p json.RawMessage) (any, error) {
		var in struct {
			CertName string `json:"cert_name"`
		}
		if err := host.Decode(p, &in); err != nil {
			return nil, err
		}
		if err := validate.Domain("cert_name", in.CertName); err != nil {
			return nil, host.Invalid(err)
		}
		live := filepath.Join(env.M.LiveDir(), in.CertName)
		if users := referencing(ctx, env, live); len(users) > 0 {
			return nil, actions.Conflict("The certificate is still used by: " + strings.Join(users, ", ") + ". Switch them to another certificate first (for a domain's mail names, turn the names off).")
		}
		out, err := env.Runner.Run(ctx, "certbot", "delete", "--cert-name", in.CertName, "--non-interactive")
		if err != nil {
			return nil, actions.Failed("The certificate could not be deleted.", host.Output(out))
		}
		return map[string]any{"deleted": in.CertName}, nil
	}})

	r.Register(actions.Action{Name: "ssl.custom", Mutating: true, Description: "Install an uploaded certificate and private key after validating them.", Handler: func(ctx context.Context, p json.RawMessage) (any, error) {
		var in customReq
		if err := host.Decode(p, &in); err != nil {
			return nil, err
		}
		if err := validate.Domain("name", in.Name); err != nil {
			return nil, host.Invalid(err)
		}
		if in.KeyID != "" {
			if in.PrivateKey != "" {
				return nil, actions.InvalidParams("give either a private key or key_id, not both")
			}
			key, err := readStoredKey(env, in.KeyID)
			if err != nil {
				return nil, err
			}
			in.PrivateKey = key
			if in.UseSelfSigned {
				m, err := readKeyMeta(env, in.KeyID, true)
				if err != nil {
					return nil, err
				}
				if !m.SelfSigned {
					return nil, actions.InvalidParams("that key has no self-signed certificate")
				}
				in.Certificate, in.Chain = m.Certificate, ""
			}
		}
		info, fullchain, err := CheckCustom(in, env.Now())
		if err != nil {
			return nil, err
		}
		dir := filepath.Join(env.Cfg.StateDir, "certs", in.Name)
		set := env.Changes("cert-" + in.Name)
		set.Mkdir(filepath.Join(env.Cfg.StateDir, "certs"), 0o700, agentfs.RootOwner)
		set.Mkdir(dir, 0o700, agentfs.RootOwner)
		set.Write(filepath.Join(dir, "fullchain.pem"), fullchain, 0o644, agentfs.RootOwner)
		set.Write(filepath.Join(dir, "privkey.pem"), []byte(strings.TrimSpace(in.PrivateKey)+"\n"), 0o600, agentfs.RootOwner)
		if _, err := set.Apply(); err != nil {
			return nil, host.FailWithValidation("The certificate was not stored", err)
		}
		return map[string]any{"cert_file": filepath.Join(dir, "fullchain.pem"), "key_file": filepath.Join(dir, "privkey.pem"), "certificate": info}, nil
	}})

	r.Register(actions.Action{Name: "ssl.inspect", Description: "Details of a certificate file used by a site.", Handler: func(ctx context.Context, p json.RawMessage) (any, error) {
		var in struct {
			CertFile string `json:"cert_file"`
			KeyFile  string `json:"key_file"`
		}
		if err := host.Decode(p, &in); err != nil {
			return nil, err
		}
		if validate.Within("cert_file", "/etc/letsencrypt", in.CertFile) != nil && validate.Within("cert_file", filepath.Join(env.Cfg.StateDir, "certs"), in.CertFile) != nil {
			return nil, actions.InvalidParams("cert_file must be a certbot or NimVor certificate")
		}
		return ssl.Inspect(env.Root, in.CertFile, in.KeyFile, env.Now()), nil
	}})

	r.Register(actions.Action{Name: "ssl.renewal_status", Description: "Whether automatic certificate renewal is active.", Handler: func(ctx context.Context, p json.RawMessage) (any, error) {
		return RenewalStatus(ctx, env), nil
	}})

	r.Register(actions.Action{Name: "ssl.renewal_log", Description: "What certbot did in its recent runs (renewals, certificates not yet due, failures), from /var/log/letsencrypt.", Handler: func(ctx context.Context, p json.RawMessage) (any, error) {
		return map[string]any{"lines": RenewalLog(env, 300)}, nil
	}})

	r.Register(actions.Action{Name: "ssl.renewal_enable", Mutating: true, Description: "Turn on certbot's renewal timer.", Handler: func(ctx context.Context, p json.RawMessage) (any, error) {
		if err := EnsureRenewal(ctx, env); err != nil {
			return nil, actions.Failed("Automatic renewal could not be turned on.", err.Error())
		}
		return RenewalStatus(ctx, env), nil
	}})
}

// renewalTimers are the timers certbot packages ship: Debian/Ubuntu
// (certbot.timer, enabled on install), EPEL (certbot-renew.timer, NOT
// enabled on install) and the snap.
var renewalTimers = []string{"certbot.timer", "certbot-renew.timer", "snap.certbot.renew.timer"}

// RenewalStatus reports whether certbot renews certificates on its own.
func RenewalStatus(ctx context.Context, env *host.Env) map[string]any {
	status := map[string]any{"certbot_installed": env.Runner.Available("certbot"), "timer_active": false, "method": "none", "deploy_hook": env.Root.Exists(DeployHook), "can_enable": false}
	for _, t := range renewalTimers {
		if env.UnitActive(ctx, t) {
			status["timer_active"], status["method"] = true, t
			return status
		}
	}
	if env.Root.Exists("/etc/cron.d/certbot") {
		status["timer_active"], status["method"] = true, "/etc/cron.d/certbot"
		return status
	}
	status["can_enable"] = renewalTimer(env) != ""
	return status
}

// renewalLogRe picks the lines of certbot's debug log worth showing.
var renewalLogRe = regexp.MustCompile(`(?i)(renewing an existing certificate|certificate not yet due for renewal|not yet due for renewal|congratulations|successfully received certificate|renewal configuration|all renewals succeeded|all renewals failed|the following (certificates|renewals) (are not due|succeeded|failed)|failed to renew|challenge failed|error|requesting a certificate|cert is due for renewal|processing /etc/letsencrypt/renewal/|hook .* ran with|running deploy-hook)`)

// RenewalLog returns up to max interesting lines of certbot's logs, oldest
// first (letsencrypt.log and its rotated copies .1 … .9).
func RenewalLog(env *host.Env, max int) []string {
	var out []string
	for i := 9; i >= 0; i-- {
		f := "/var/log/letsencrypt/letsencrypt.log"
		if i > 0 {
			f += "." + strconv.Itoa(i)
		}
		b, err := env.Root.ReadFile(f)
		if err != nil || len(b) > 32<<20 {
			continue
		}
		for _, line := range strings.Split(string(b), "\n") {
			if renewalLogRe.MatchString(line) && !strings.Contains(line, "DEBUG:urllib3") && !strings.Contains(line, "acme.client") {
				if len(line) > 400 {
					line = line[:400] + "…"
				}
				out = append(out, line)
			}
		}
	}
	if len(out) > max {
		out = out[len(out)-max:]
	}
	if out == nil {
		out = []string{}
	}
	return out
}

// HasCertificates reports whether certbot manages any certificate.
func HasCertificates(env *host.Env) bool {
	names, err := env.Root.ReadDir(env.M.LiveDir())
	if err != nil {
		return false
	}
	for _, n := range names {
		if n.IsDir() {
			return true
		}
	}
	return false
}

// renewalTimer is the installed certbot timer, or "".
func renewalTimer(env *host.Env) string {
	for _, t := range renewalTimers {
		for _, d := range []string{"/usr/lib/systemd/system", "/lib/systemd/system", "/etc/systemd/system"} {
			if env.Root.Exists(filepath.Join(d, t)) {
				return t
			}
		}
	}
	return ""
}

// EnsureRenewal enables and starts certbot's renewal timer when nothing
// renews certificates yet. The timer is called by its fixed name
// (env.Systemctl takes services only).
func EnsureRenewal(ctx context.Context, env *host.Env) error {
	if st := RenewalStatus(ctx, env); st["timer_active"] == true {
		return nil
	}
	t := renewalTimer(env)
	if t == "" {
		return fmt.Errorf("no certbot renewal timer is installed (install the certbot package)")
	}
	if out, err := env.Runner.Run(ctx, "systemctl", "enable", "--now", "--", t); err != nil {
		return fmt.Errorf("systemctl enable --now %s failed: %s", t, host.Output(out))
	}
	if err := ensureDeployHook(env); err != nil {
		env.Log.Warn("could not install certbot deploy hook", "error", err)
	}
	return nil
}

func ensureACMERoot(env *host.Env) error {
	set := env.Changes("acme-root")
	set.Mkdir(env.M.ACMERoot, 0o755, agentfs.RootOwner)
	_, err := set.Apply()
	if err != nil {
		return host.FailWithValidation("The ACME challenge directory could not be created", err)
	}
	return nil
}

// deployHookScript reloads what uses certificates after a renewal: Nginx
// (only with a valid configuration) and the mail server, which keeps its
// certificate in memory too.
func deployHookScript(mailDir string) string {
	return "#!/bin/sh\n# Managed by NimVor: reload the services that use certificates after a renewal (a web server only if it runs and its configuration is valid).\n" +
		// Postfix reads the key and the chain of a domain's own mail name from one file: refresh it.
		"for p in " + mailDir + "/sni/*.pem; do\n  [ -f \"$p\" ] || continue\n  n=$(basename \"$p\" .pem)\n" +
		"  if [ \"$RENEWED_LINEAGE\" = \"/etc/letsencrypt/live/$n\" ]; then\n" +
		"    ( umask 077; cat \"$RENEWED_LINEAGE/privkey.pem\" \"$RENEWED_LINEAGE/fullchain.pem\" > \"$p.new\" ) && mv \"$p.new\" \"$p\"\n  fi\ndone\n" +
		// Whichever web server is running is the one that serves the certificates, so the hook needs no change when the web server is switched.
		"if systemctl -q is-active nginx.service; then nginx -t -q && systemctl reload nginx; fi\n" +
		// NimVor's own Apache instance (the one the web server switch starts) has its own unit and configuration file.
		"if systemctl -q is-active " + webserver.LiveUnit + "; then ( apache2 -t -f " + webserver.LiveConf() + " || httpd -t -f " + webserver.LiveConf() + " ) >/dev/null 2>&1 && systemctl reload " + webserver.LiveUnit + "; fi\n" +
		"if systemctl -q is-active apache2.service; then apache2ctl configtest >/dev/null 2>&1 && systemctl reload apache2; fi\n" +
		"if systemctl -q is-active httpd.service; then httpd -t >/dev/null 2>&1 && systemctl reload httpd; fi\n" +
		"for u in postfix.service dovecot.service; do systemctl -q is-active \"$u\" && systemctl reload \"$u\"; done\nexit 0\n"
}

// RefreshHook writes the current renewal hook; the web server switch calls it before it changes anything.
func RefreshHook(env *host.Env) error { return ensureDeployHook(env) }

func ensureDeployHook(env *host.Env) error {
	script := deployHookScript(env.M.MailDir)
	if b, err := env.Root.ReadFile(DeployHook); err == nil && string(b) == script {
		return nil
	}
	set := env.Changes("certbot-hook")
	// certbot only makes this folder when it first runs, and the hook has to be there before that.
	set.Mkdir(filepath.Dir(DeployHook), 0o755, agentfs.RootOwner)
	set.Write(DeployHook, []byte(script), 0o755, agentfs.RootOwner)
	_, err := set.Apply()
	return err
}

// referencing lists Nginx vhost files that use certificates under dir.
func referencing(ctx context.Context, env *host.Env, dir string) []string {
	var out []string
	for _, v := range webserver.VHosts(ctx, env) {
		if v.CertFile != "" && strings.HasPrefix(v.CertFile, dir+"/") {
			out = append(out, filepath.Base(v.File))
		}
	}
	// Dovecot and Postfix (mail certificates and the mail names) name certificates in their own files.
	for f, users := range mailUse(env) {
		if strings.HasPrefix(f, dir+"/") {
			for _, u := range users {
				out = append(out, u)
			}
		}
	}
	return out
}

// CheckCustom validates an uploaded certificate/key pair and returns the
// fullchain (leaf + chain) to store.
func CheckCustom(in customReq, now time.Time) (ssl.Certificate, []byte, error) {
	certPEM := strings.TrimSpace(in.Certificate)
	chainPEM := strings.TrimSpace(in.Chain)
	keyPEM := strings.TrimSpace(in.PrivateKey)
	if len(certPEM)+len(chainPEM)+len(keyPEM) > 256<<10 {
		return ssl.Certificate{}, nil, actions.InvalidParams("the certificate data is too large")
	}
	full := certPEM + "\n"
	if chainPEM != "" {
		full += chainPEM + "\n"
	}
	if strings.Contains(certPEM, "PRIVATE KEY") || strings.Contains(chainPEM, "PRIVATE KEY") {
		return ssl.Certificate{}, nil, actions.InvalidParams("the private key must be pasted in the private key field only")
	}
	pair, err := tls.X509KeyPair([]byte(full), []byte(keyPEM))
	if err != nil {
		return ssl.Certificate{}, nil, actions.InvalidParams("the private key does not match the certificate, or one of them is malformed")
	}
	leaf, err := x509.ParseCertificate(pair.Certificate[0])
	if err != nil {
		return ssl.Certificate{}, nil, actions.InvalidParams("the certificate is malformed")
	}
	if now.After(leaf.NotAfter) {
		return ssl.Certificate{}, nil, actions.InvalidParams("the certificate has expired")
	}
	if block, _ := pem.Decode([]byte(keyPEM)); block == nil {
		return ssl.Certificate{}, nil, actions.InvalidParams("the private key is not PEM encoded")
	}
	if now.Before(leaf.NotBefore) {
		return ssl.Certificate{}, nil, actions.InvalidParams("the certificate is not valid yet (from " + leaf.NotBefore.UTC().Format("2006-01-02 15:04") + " UTC)")
	}
	if err := checkChain([]byte(full)); err != nil {
		return ssl.Certificate{}, nil, actions.InvalidParams(err.Error())
	}
	info := ssl.Certificate{
		CommonName: leaf.Subject.CommonName, DNSNames: leaf.DNSNames, Issuer: leaf.Issuer.String(),
		NotBefore: leaf.NotBefore, NotAfter: leaf.NotAfter, DaysRemaining: int(leaf.NotAfter.Sub(now).Hours() / 24),
		ChainLength: len(pair.Certificate), SelfSigned: leaf.Issuer.String() == leaf.Subject.String(),
	}
	if info.DNSNames == nil {
		info.DNSNames = []string{}
	}
	if in.Domain != "" && !info.Covers(in.Domain) {
		return ssl.Certificate{}, nil, actions.InvalidParams("the certificate is not valid for " + in.Domain + " (it covers " + strings.Join(append([]string{info.CommonName}, info.DNSNames...), ", ") + ")")
	}
	return info, []byte(full), nil
}

// IssueFor obtains a Let's Encrypt certificate for names (stored under
// certName) with the webroot method, for callers in other packages — e.g.
// webmail issuing for its own host name once its site serves the ACME
// challenge. log may be nil.
func IssueFor(ctx context.Context, env *host.Env, certName string, names []string, log io.Writer) (map[string]any, error) {
	return Issue(ctx, env, issueReq{CertName: certName, Names: names}, log)
}

// IssueNames is IssueFor with a contact address and a certificate authority (empty: Let's Encrypt).
func IssueNames(ctx context.Context, env *host.Env, certName string, names []string, email, provider string, log io.Writer) (map[string]any, error) {
	return Issue(ctx, env, issueReq{CertName: certName, Names: names, Email: email, Provider: provider}, log)
}

// Issue obtains or expands a Let's Encrypt certificate (webroot) and makes
// sure it is renewed.
// log, when set, receives certbot's output as it runs.
func Issue(ctx context.Context, env *host.Env, in issueReq, log io.Writer) (map[string]any, error) {
	if err := validate.Domain("cert_name", in.CertName); err != nil {
		return nil, host.Invalid(err)
	}
	if len(in.Names) == 0 || len(in.Names) > 100 {
		return nil, actions.InvalidParams("names: 1–100 domain names are required")
	}
	if err := validate.Domains("names", in.Names); err != nil {
		return nil, host.Invalid(err)
	}
	if in.Email != "" && !emailRe.MatchString(in.Email) {
		return nil, actions.InvalidParams("email: not a valid address")
	}
	// Let's Encrypt rejects contact emails at reserved/example domains
	// (RFC 2606 and localhost); such an address — e.g. the installer's
	// you@example.com placeholder — otherwise fails every issuance at
	// account registration ("contact email has forbidden domain"). Issue
	// the certificate without a contact instead, and note it so the
	// administrator knows to set a real address for expiry notices.
	emailIgnored := ""
	if in.Email != "" && reservedEmailDomain(in.Email) {
		emailIgnored = in.Email
		in.Email = ""
		if log != nil {
			fmt.Fprintf(log, "Ignoring the contact address %s: Let's Encrypt forbids that domain. Issuing without a contact; set a real email address for renewal notices.\n", emailIgnored)
		}
	}
	if !env.Runner.Available("certbot") {
		return nil, actions.Failed("certbot is not installed. Install it on the Packages page (package: certbot).", "")
	}
	if err := ensureACMERoot(env); err != nil {
		return nil, err
	}
	if err := ensureDeployHook(env); err != nil {
		env.Log.Warn("could not install certbot deploy hook", "error", err)
	}
	args := []string{"certonly", "--webroot", "--webroot-path", env.M.ACMERoot, "--cert-name", in.CertName,
		"--non-interactive", "--agree-tos", "--keep-until-expiring", "--expand", "--no-eff-email"}
	if in.Email != "" {
		args = append(args, "--email", in.Email)
	} else {
		args = append(args, "--register-unsafely-without-email")
	}
	p, ok := provider(in.Provider)
	if !ok {
		return nil, actions.InvalidParams("provider: unknown certificate authority")
	}
	if p.Directory != "" {
		// A non-default CA (ZeroSSL, Buypass): point certbot at its ACME
		// directory. The account must already be registered for it, with
		// EAB where the provider needs it (ssl.account_register).
		args = append(args, "--server", p.Directory)
	} else if in.Staging {
		args = append(args, "--staging")
	}
	for _, n := range in.Names {
		args = append(args, "-d", n)
	}
	out, err := env.Runner.RunWith(ctx, "certbot", execx.Opts{Timeout: 4 * time.Minute, Output: log}, args...)
	if err == nil {
		// EPEL's certbot does not enable its renewal timer.
		if rerr := EnsureRenewal(ctx, env); rerr != nil {
			env.Log.Warn("certificate renewal is not scheduled", "error", rerr)
		}
	}
	if err != nil {
		return nil, actions.Failed(acmeFailureHeadline(string(out)), host.Output(out))
	}
	live := filepath.Join(env.M.LiveDir(), in.CertName)
	c := ssl.Inspect(env.Root, filepath.Join(live, "fullchain.pem"), filepath.Join(live, "privkey.pem"), env.Now())
	res := map[string]any{"cert_file": c.File, "key_file": c.KeyFile, "certificate": c}
	if emailIgnored != "" {
		res["email_ignored"] = emailIgnored
	}
	return res, nil
}

// reservedEmailDomain reports whether email is at a domain Let's Encrypt
// will not accept as a contact: the RFC 2606 example/test/invalid domains
// and localhost (and the .local mDNS suffix).
func reservedEmailDomain(email string) bool {
	at := strings.LastIndexByte(email, '@')
	if at < 0 {
		return false
	}
	d := strings.ToLower(email[at+1:])
	switch d {
	case "localhost", "example.com", "example.net", "example.org":
		return true
	}
	for _, suffix := range []string{".example", ".test", ".invalid", ".localhost", ".local"} {
		if strings.HasSuffix(d, suffix) {
			return true
		}
	}
	return false
}

// acmeFailureHeadline turns certbot's output into a one-line explanation
// aimed at the actual cause. A failure to register the ACME account (or any
// connection/DNS/timeout error) is about the server reaching Let's Encrypt
// outbound — not about inbound DNS or port 80 — so the default "point your
// DNS at this server" advice is wrong and misleading for those.
func acmeFailureHeadline(out string) string {
	l := strings.ToLower(out)
	switch {
	case strings.Contains(l, "unable to register an account") ||
		strings.Contains(l, "error creating new account") ||
		strings.Contains(l, "newaccount") ||
		strings.Contains(l, "connection refused") ||
		strings.Contains(l, "network is unreachable") ||
		strings.Contains(l, "no route to host") ||
		strings.Contains(l, "timeout") || strings.Contains(l, "timed out") ||
		strings.Contains(l, "temporary failure in name resolution") ||
		strings.Contains(l, "could not connect") ||
		strings.Contains(l, "failed to establish a new connection"):
		return "Let's Encrypt could not be reached to register the account. From this server, check outbound HTTPS to acme-v02.api.letsencrypt.org (port 443), that DNS resolves, and that the server clock is correct."
	case strings.Contains(l, "too many") || strings.Contains(l, "ratelimited") || strings.Contains(l, "rate limit"):
		return "Let's Encrypt is rate-limiting this server or domain. Wait before trying again, or use the staging environment to test."
	default:
		return "Let's Encrypt did not issue the certificate. Check that every domain's DNS points to this server and that port 80 is reachable."
	}
}
