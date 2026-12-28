package localca

import (
	"context"
	"crypto/x509"
	"encoding/json"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/validate"
)

// Register adds the local CA actions.
func Register(r *actions.Registry, env *host.Env) {
	s := store{env}

	r.Register(actions.Action{Name: "localca.status", Description: "The local certificate authority: whether it exists, its fingerprint and validity, the names it may sign, whether the operating system trusts it (verified by reading the system certificate bundle), the distribution's trust store mechanism and the steps to trust it in browsers and on other devices. Never returns a private key.", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		mu.Lock()
		defer mu.Unlock()
		return s.status(), nil
	}})

	r.Register(actions.Action{Name: "localca.create", Mutating: true, Timeout: time.Minute, Description: "Create the NimVor local CA: a private root certificate authority for development names. The key is created and kept on the server (root-only) and is never returned. By default it may sign only local names (.test, .localhost, .local, .lan, .internal, home.arpa) and loopback and private addresses; unrestricted removes that limit.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			KeyType      string   `json:"key_type"`
			Days         int      `json:"days"`
			Permitted    []string `json:"permitted_domains"`
			Unrestricted bool     `json:"unrestricted"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		perm, err := normalisePermitted(in.Permitted)
		if err != nil {
			return nil, err
		}
		mu.Lock()
		defer mu.Unlock()
		if s.hasCA() {
			return nil, actions.Conflict("A local CA already exists. Rotate it to replace it.")
		}
		certPEM, keyPEM, cert, err := NewRoot(env.Now(), CAParams{KeyType: in.KeyType, Days: in.Days, Permitted: perm, Unrestricted: in.Unrestricted})
		if err != nil {
			return nil, err
		}
		meta := CAMeta{Created: env.Now().UTC(), Permitted: perm, Unrestricted: in.Unrestricted}
		if _, _, err := s.installCA(certPEM, keyPEM, cert, meta, false); err != nil {
			return nil, err
		}
		return s.status(), nil
	}})

	r.Register(actions.Action{Name: "localca.rotate", Mutating: true, Timeout: 3 * time.Minute, Description: "Replace the local CA with a new one (regeneration). The old CA is archived on the server, every certificate is reissued under the new CA, and when the old CA was in the system trust store it is replaced by the new one. Browsers and devices must trust the new CA again.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			KeyType      string   `json:"key_type"`
			Days         int      `json:"days"`
			Permitted    []string `json:"permitted_domains"`
			Unrestricted *bool    `json:"unrestricted"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		mu.Lock()
		defer mu.Unlock()
		if !s.hasCA() {
			return nil, errNoCA
		}
		old := s.caMeta()
		perm := old.Permitted
		if in.Permitted != nil {
			var err error
			if perm, err = normalisePermitted(in.Permitted); err != nil {
				return nil, err
			}
		}
		unres := old.Unrestricted
		if in.Unrestricted != nil {
			unres = *in.Unrestricted
		}
		wasTrusted := s.trustState().Managed
		certPEM, keyPEM, cert, err := NewRoot(env.Now(), CAParams{KeyType: in.KeyType, Days: in.Days, Permitted: perm, Unrestricted: unres})
		if err != nil {
			return nil, err
		}
		meta := CAMeta{Created: env.Now().UTC(), Permitted: perm, Unrestricted: unres}
		return s.replaceCA(ctx, certPEM, keyPEM, cert, meta, wasTrusted)
	}})

	r.Register(actions.Action{Name: "localca.import", Mutating: true, Timeout: 3 * time.Minute, Description: "Use an existing CA instead of generating one: its certificate and unencrypted private key (PEM). The pair is checked (a CA certificate, not expired, key matches). With replace, an existing local CA is archived and certificates are reissued under the imported one.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			Certificate string `json:"certificate"`
			Key         string `json:"key"`
			Replace     bool   `json:"replace"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		if len(in.Certificate) > 64<<10 || len(in.Key) > 64<<10 {
			return nil, actions.InvalidParams("The certificate or key is too large.")
		}
		cert, err := ParseCertPEM([]byte(in.Certificate))
		if err != nil {
			return nil, err
		}
		key, err := ParseKeyPEM([]byte(in.Key))
		if err != nil {
			return nil, err
		}
		if !cert.IsCA || !cert.BasicConstraintsValid {
			return nil, actions.InvalidParams("That certificate is not a certificate authority.")
		}
		if cert.KeyUsage != 0 && cert.KeyUsage&x509KeyCertSign == 0 {
			return nil, actions.InvalidParams("That CA certificate may not sign certificates.")
		}
		if !env.Now().Before(cert.NotAfter) {
			return nil, actions.InvalidParams("That CA certificate has expired.")
		}
		if !matches(cert, key) {
			return nil, actions.InvalidParams("The private key does not belong to that certificate.")
		}
		keyPEM, err := encodeKey(key)
		if err != nil {
			return nil, err
		}
		mu.Lock()
		defer mu.Unlock()
		unres := len(cert.PermittedDNSDomains) == 0 && len(cert.PermittedIPRanges) == 0
		meta := CAMeta{Created: env.Now().UTC(), Unrestricted: unres, Permitted: cert.PermittedDNSDomains, Imported: true}
		certPEM := []byte(strings.TrimSpace(in.Certificate) + "\n")
		if s.hasCA() {
			if !in.Replace {
				return nil, actions.Conflict("A local CA already exists. Import with replace to archive it and use the imported CA.")
			}
			return s.replaceCA(ctx, certPEM, keyPEM, cert, meta, s.trustState().Managed)
		}
		if _, _, err := s.installCA(certPEM, keyPEM, cert, meta, false); err != nil {
			return nil, err
		}
		return s.status(), nil
	}})

	r.Register(actions.Action{Name: "localca.export", Description: "The CA's public certificate (PEM) for installing in a browser or on another device, and its fingerprint. Never the private key.", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		mu.Lock()
		defer mu.Unlock()
		ca, _, certPEM, err := s.loadCA()
		if err != nil {
			return nil, err
		}
		return map[string]any{"certificate": string(certPEM), "fingerprint": Fingerprint(ca), "filename": "nimvor-local-ca.crt"}, nil
	}})

	r.Register(actions.Action{Name: "localca.destroy", Mutating: true, Timeout: time.Minute, Description: "Delete the local CA with every certificate it issued and its archive. It is first removed from the system trust store. confirm must be \"delete\".", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			Confirm string `json:"confirm"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		if in.Confirm != "delete" {
			return nil, actions.InvalidParams("confirm: type \"delete\" to delete the CA and all its certificates")
		}
		mu.Lock()
		defer mu.Unlock()
		if !s.hasCA() {
			return nil, errNoCA
		}
		if _, err := s.trustRemove(ctx); err != nil {
			return nil, err
		}
		if err := s.wipe(); err != nil {
			return nil, err
		}
		return map[string]any{"deleted": true}, nil
	}})

	r.Register(actions.Action{Name: "localca.issue", Mutating: true, Timeout: time.Minute, Description: "Issue a server certificate from the local CA for localhost, 127.0.0.1, ::1, private addresses and local names such as project.test (wildcards like *.project.test allowed). Returns the certificate details; the private key stays on the server.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			Names   []string `json:"names"`
			Days    int      `json:"days"`
			KeyType string   `json:"key_type"`
			Label   string   `json:"label"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		names, err := ParseNames(in.Names)
		if err != nil {
			return nil, err
		}
		if len(in.Label) > 80 || strings.ContainsAny(in.Label, "\x00\r\n") {
			return nil, actions.InvalidParams("label: up to 80 characters")
		}
		mu.Lock()
		defer mu.Unlock()
		ca, key, _, err := s.loadCA()
		if err != nil {
			return nil, err
		}
		meta := s.caMeta()
		if err := CheckNames(names, effectivePermitted(meta), !meta.Unrestricted); err != nil {
			return nil, err
		}
		leaf, err := Issue(env.Now(), ca, key, names, in.Days, in.KeyType)
		if err != nil {
			return nil, err
		}
		id := newID(names[0].String(), env.Now())
		if env.Root.Exists(s.certDir(id)) {
			return nil, actions.Conflict("A certificate for this name was issued a moment ago; try again in a second.")
		}
		if err := s.writeLeaf(id, in.Label, Fingerprint(ca), leaf, env.Now()); err != nil {
			return nil, err
		}
		return s.view(id, true, Fingerprint(ca))
	}})

	r.Register(actions.Action{Name: "localca.install", Mutating: true, Timeout: time.Minute, Description: "Put a certificate the local CA issued into the website certificate store under a domain it covers, so that website can use it. The private key is copied on this server and never returned.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			ID     string `json:"id"`
			Domain string `json:"domain"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		if err := validate.Domain("domain", in.Domain); err != nil {
			return nil, host.Invalid(err)
		}
		mu.Lock()
		defer mu.Unlock()
		return s.install(in.ID, in.Domain)
	}})

	r.Register(actions.Action{Name: "localca.certs", Description: "Certificates issued by the local CA with their names, validity and status (valid, expiring, expired, revoked, stale).", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		mu.Lock()
		defer mu.Unlock()
		return map[string]any{"certificates": s.list()}, nil
	}})

	r.Register(actions.Action{Name: "localca.cert", Description: "One issued certificate with its PEM and the chain (certificate and CA). Never the private key.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			ID string `json:"id"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		mu.Lock()
		defer mu.Unlock()
		return s.view(in.ID, true, s.caFP())
	}})

	r.Register(actions.Action{Name: "localca.renew", Mutating: true, Timeout: time.Minute, Description: "Issue a fresh certificate (new key and validity) for the same names under the same id; whatever uses the certificate files keeps working after its next reload.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			ID   string `json:"id"`
			Days int    `json:"days"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		mu.Lock()
		defer mu.Unlock()
		ca, key, _, err := s.loadCA()
		if err != nil {
			return nil, err
		}
		v, err := s.view(in.ID, false, Fingerprint(ca))
		if err != nil {
			return nil, err
		}
		if v.Status == "revoked" {
			return nil, actions.Conflict("A revoked certificate cannot be renewed. Issue a new one.")
		}
		names, err := ParseNames(v.Names)
		if err != nil {
			return nil, err
		}
		meta := s.caMeta()
		if err := CheckNames(names, effectivePermitted(meta), !meta.Unrestricted); err != nil {
			return nil, err
		}
		leaf, err := Issue(env.Now(), ca, key, names, in.Days, "")
		if err != nil {
			return nil, err
		}
		if err := s.writeLeaf(in.ID, v.Label, Fingerprint(ca), leaf, v.Created); err != nil {
			return nil, err
		}
		return s.view(in.ID, true, Fingerprint(ca))
	}})

	r.Register(actions.Action{Name: "localca.revoke", Mutating: true, Timeout: time.Minute, Description: "Revoke a certificate: it is added to the CA's revocation list (localca.crl) and its private key is deleted so it can no longer be deployed. Browsers do not fetch a local CA's list, so to stop a copy of the key being used elsewhere, rotate the CA.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			ID string `json:"id"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		mu.Lock()
		defer mu.Unlock()
		ca, key, _, err := s.loadCA()
		if err != nil {
			return nil, err
		}
		v, err := s.view(in.ID, false, Fingerprint(ca))
		if err != nil {
			return nil, err
		}
		if v.Status == "revoked" {
			return v, nil
		}
		m, _ := s.meta(in.ID)
		m.Revoked, m.RevokedAt = true, env.Now().UTC()
		list := append(s.revoked(), Revoked{Serial: v.Serial, ID: in.ID, At: m.RevokedAt})
		if err := s.saveRevoked(list); err != nil {
			return nil, err
		}
		if err := s.writeCRL(ca, key); err != nil {
			return nil, err
		}
		if err := s.public(s.certDir(in.ID)+"/meta.json", mustJSON(m)); err != nil {
			return nil, err
		}
		env.Writer.Remove(s.certDir(in.ID) + "/key.pem")
		return s.view(in.ID, false, Fingerprint(ca))
	}})

	r.Register(actions.Action{Name: "localca.crl", Description: "The CA's certificate revocation list (PEM).", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		mu.Lock()
		defer mu.Unlock()
		if !s.hasCA() {
			return nil, errNoCA
		}
		b, err := env.Root.ReadFile(s.crlPath())
		if err != nil {
			return nil, actions.NotFound("There is no revocation list yet.")
		}
		return map[string]any{"crl": string(b), "revoked": s.revoked()}, nil
	}})

	r.Register(actions.Action{Name: "localca.cert_delete", Mutating: true, Description: "Delete an issued certificate and its private key. Anything still configured to use it must be pointed at another certificate first.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			ID string `json:"id"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		if !idRe.MatchString(in.ID) {
			return nil, actions.InvalidParams("id is not valid")
		}
		mu.Lock()
		defer mu.Unlock()
		if _, err := s.meta(in.ID); err != nil {
			return nil, err
		}
		if err := s.removeLeaf(in.ID); err != nil {
			return nil, err
		}
		return map[string]any{"deleted": in.ID}, nil
	}})

	r.Register(actions.Action{Name: "localca.trust_install", Mutating: true, Timeout: 2 * time.Minute, Description: "Add the CA certificate to the operating system's trust store with the distribution's own tool (update-ca-certificates on Debian and Ubuntu, update-ca-trust on AlmaLinux, Rocky Linux and RHEL), then verify that the system bundle contains it. confirm must be true: this changes what the whole server trusts. If verification fails the change is undone. Browsers with their own lists still need the manual steps.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in struct {
			Confirm bool `json:"confirm"`
		}
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		if !in.Confirm {
			return nil, actions.InvalidParams("confirm: this adds a certificate authority to what the whole server trusts; confirm to continue")
		}
		mu.Lock()
		defer mu.Unlock()
		st, err := s.trustInstall(ctx)
		if err != nil {
			return nil, err
		}
		return map[string]any{"trust": st}, nil
	}})

	r.Register(actions.Action{Name: "localca.trust_remove", Mutating: true, Timeout: 2 * time.Minute, Description: "Remove the CA from the operating system's trust store (the file NimVor added) and rebuild the bundle.", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		mu.Lock()
		defer mu.Unlock()
		st, err := s.trustRemove(ctx)
		if err != nil {
			return nil, err
		}
		return map[string]any{"trust": st}, nil
	}})
}

const x509KeyCertSign = x509.KeyUsageCertSign

func normalisePermitted(in []string) ([]string, error) {
	var out []string
	seen := map[string]bool{}
	for _, d := range in {
		d = strings.ToLower(strings.Trim(strings.TrimSpace(d), "."))
		if d == "" || seen[d] {
			continue
		}
		for _, l := range strings.Split(d, ".") {
			if !labelRe.MatchString(l) {
				return nil, actions.InvalidParams("permitted_domains: " + trunc(d) + " is not a valid domain")
			}
		}
		seen[d] = true
		out = append(out, d)
	}
	if len(out) > 20 {
		return nil, actions.InvalidParams("permitted_domains: at most 20")
	}
	return out, nil
}

func (s store) caFP() string {
	if ca, _, _, err := s.loadCA(); err == nil {
		return Fingerprint(ca)
	}
	return ""
}

func (s store) list() []CertView {
	out := []CertView{}
	fp := s.caFP()
	for _, id := range s.ids() {
		if v, err := s.view(id, false, fp); err == nil {
			out = append(out, v)
		}
	}
	return out
}

// replaceCA archives the current CA, installs the new one, reissues the
// certificates and, when the old CA was in the system trust store, replaces
// it there too.
func (s store) replaceCA(ctx context.Context, certPEM, keyPEM []byte, cert *x509.Certificate, meta CAMeta, wasTrusted bool) (any, error) {
	reissued, skipped, err := s.installCA(certPEM, keyPEM, cert, meta, true)
	if err != nil {
		return nil, err
	}
	out := map[string]any{"reissued": reissued, "skipped": skipped}
	if wasTrusted {
		if _, err := s.trustInstall(ctx); err != nil {
			out["trust_error"] = err.Error()
		}
	}
	st := s.status()
	st["reissued"], st["skipped"] = out["reissued"], out["skipped"]
	if v, ok := out["trust_error"]; ok {
		st["trust_error"] = v
	}
	return st, nil
}

func (s store) status() map[string]any {
	out := map[string]any{
		"exists":          false,
		"os":              map[string]any{"id": s.env.Platform.Info().ID, "family": s.env.Platform.Info().Family, "arch": s.env.Platform.Info().Arch},
		"trust":           s.trustState(),
		"manual":          ManualSteps(),
		"leaf_key_types":  LeafKeyTypes,
		"ca_key_types":    CAKeyTypes,
		"default_domains": DefaultPermitted,
	}
	ca, _, _, err := s.loadCA()
	if err != nil {
		return out
	}
	m := s.caMeta()
	days := int(ca.NotAfter.Sub(s.env.Now()).Hours() / 24)
	state := "valid"
	switch {
	case !s.env.Now().Before(ca.NotAfter):
		state, days = "expired", 0
	case days <= expiringDays:
		state = "expiring"
	}
	out["exists"] = true
	out["ca"] = map[string]any{
		"subject": ca.Subject.CommonName, "fingerprint": Fingerprint(ca), "serial": ca.SerialNumber.Text(16),
		"not_before": ca.NotBefore, "not_after": ca.NotAfter, "days_left": days, "status": state,
		"key_type": keyTypeOf(ca.PublicKey), "unrestricted": m.Unrestricted, "permitted_domains": effectivePermitted(m),
		"imported": m.Imported, "created": m.Created, "revoked_count": len(s.revoked()),
	}
	out["certificates"] = s.list()
	return out
}
