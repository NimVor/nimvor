package localca

import (
	"crypto"
	"crypto/x509"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"sync"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// One CA operation at a time: they read and rewrite the same few files.
var mu sync.Mutex

// CAMeta is what is kept next to the CA certificate.
type CAMeta struct {
	Created      time.Time `json:"created"`
	Permitted    []string  `json:"permitted_domains,omitempty"`
	Unrestricted bool      `json:"unrestricted"`
	CRLNumber    int64     `json:"crl_number"`
	Imported     bool      `json:"imported"`
	// Installed lists the fingerprints of the CA certificates NimVor put in
	// the system trust store. Only a file holding one of them is treated as
	// NimVor's: anything else at the same path is left alone.
	Installed []string `json:"installed,omitempty"`
}

// CertMeta is kept for each issued certificate; the validity dates and names
// are read from the certificate itself.
type CertMeta struct {
	ID        string    `json:"id"`
	Created   time.Time `json:"created"`
	Revoked   bool      `json:"revoked"`
	RevokedAt time.Time `json:"revoked_at,omitempty"`
	Issuer    string    `json:"issuer"` // fingerprint of the CA that signed it
	Label     string    `json:"label,omitempty"`
}

// CertView is how a certificate is shown: never with its private key.
type CertView struct {
	ID          string    `json:"id"`
	Label       string    `json:"label,omitempty"`
	Names       []string  `json:"names"`
	Serial      string    `json:"serial"`
	Fingerprint string    `json:"fingerprint"`
	KeyType     string    `json:"key_type"`
	NotBefore   time.Time `json:"not_before"`
	NotAfter    time.Time `json:"not_after"`
	DaysLeft    int       `json:"days_left"`
	// Status is valid, expiring (30 days or less), expired, revoked or
	// stale (signed by a CA that is no longer the current one).
	Status      string    `json:"status"`
	Created     time.Time `json:"created"`
	RevokedAt   time.Time `json:"revoked_at,omitempty"`
	Certificate string    `json:"certificate,omitempty"`
	Chain       string    `json:"chain,omitempty"`
}

var idRe = regexp.MustCompile(`^[a-z0-9][a-z0-9.-]{0,80}-[0-9]{14}$`)

type store struct{ env *host.Env }

func (s store) base() string       { return filepath.Join(s.env.Cfg.StateDir, "localca") }
func (s store) caCertPath() string { return filepath.Join(s.base(), "ca.crt") }
func (s store) caKeyPath() string  { return filepath.Join(s.base(), "ca.key.pem") }
func (s store) caMetaPath() string { return filepath.Join(s.base(), "ca.json") }
func (s store) certsDir() string   { return filepath.Join(s.base(), "certs") }
func (s store) revokedPath() string {
	return filepath.Join(s.base(), "revoked.json")
}
func (s store) crlPath() string          { return filepath.Join(s.base(), "ca.crl.pem") }
func (s store) archiveDir() string       { return filepath.Join(s.base(), "archive") }
func (s store) certDir(id string) string { return filepath.Join(s.certsDir(), id) }

// LeafPaths returns the certificate and key files of an issued certificate,
// for the parts of the agent that configure the web server.
func LeafPaths(env *host.Env, id string) (cert, key string, err error) {
	if !idRe.MatchString(id) {
		return "", "", actions.InvalidParams("certificate id is not valid")
	}
	s := store{env}
	d := s.certDir(id)
	if !env.Root.Exists(filepath.Join(d, "cert.pem")) {
		return "", "", actions.NotFound("That certificate does not exist.")
	}
	return filepath.Join(d, "cert.pem"), filepath.Join(d, "key.pem"), nil
}

func (s store) hasCA() bool {
	return s.env.Root.Exists(s.caCertPath()) && s.env.Root.Exists(s.caKeyPath())
}

func (s store) ensureDirs() error {
	for _, d := range []string{s.base(), s.certsDir(), s.archiveDir()} {
		if _, err := s.env.Writer.EnsureDir(d, 0o700, agentfs.RootOwner); err != nil {
			return actions.Failed("The local CA folder could not be created.", err.Error())
		}
	}
	return nil
}

// secret writes a file only root can read; key material is written directly,
// never through a configuration change set, so it is never copied into
// configuration backups.
func (s store) secret(path string, data []byte) error {
	if _, err := s.env.Writer.WriteFile(path, data, 0o600, agentfs.RootOwner); err != nil {
		return actions.Failed("A file of the local CA could not be written.", err.Error())
	}
	return nil
}

func (s store) public(path string, data []byte) error {
	if _, err := s.env.Writer.WriteFile(path, data, 0o644, agentfs.RootOwner); err != nil {
		return actions.Failed("A file of the local CA could not be written.", err.Error())
	}
	return nil
}

func (s store) loadCA() (*x509.Certificate, crypto.Signer, []byte, error) {
	if !s.hasCA() {
		return nil, nil, nil, errNoCA
	}
	certPEM, err := s.env.Root.ReadFile(s.caCertPath())
	if err != nil {
		return nil, nil, nil, actions.Failed("The CA certificate could not be read.", err.Error())
	}
	cert, err := ParseCertPEM(certPEM)
	if err != nil {
		return nil, nil, nil, actions.Failed("The stored CA certificate is damaged.", "")
	}
	keyPEM, err := s.env.Root.ReadFile(s.caKeyPath())
	if err != nil {
		return nil, nil, nil, actions.Failed("The CA key could not be read.", err.Error())
	}
	key, err := ParseKeyPEM(keyPEM)
	if err != nil || !matches(cert, key) {
		return nil, nil, nil, actions.Failed("The stored CA key does not belong to the CA certificate.", "Restore the CA from a backup or create a new one.")
	}
	return cert, key, certPEM, nil
}

func (s store) caMeta() CAMeta {
	var m CAMeta
	if b, err := s.env.Root.ReadFile(s.caMetaPath()); err == nil {
		json.Unmarshal(b, &m)
	}
	return m
}

func (s store) saveCAMeta(m CAMeta) error { return s.public(s.caMetaPath(), mustJSON(m)) }

func (s store) revoked() []Revoked {
	var r []Revoked
	if b, err := s.env.Root.ReadFile(s.revokedPath()); err == nil {
		json.Unmarshal(b, &r)
	}
	return r
}

func (s store) ids() []string {
	var out []string
	entries, _ := s.env.Root.ReadDir(s.certsDir())
	for _, e := range entries {
		if e.IsDir() && idRe.MatchString(e.Name()) {
			out = append(out, e.Name())
		}
	}
	sort.Strings(out)
	return out
}

func (s store) meta(id string) (CertMeta, error) {
	var m CertMeta
	b, err := s.env.Root.ReadFile(filepath.Join(s.certDir(id), "meta.json"))
	if err != nil {
		return m, actions.NotFound("That certificate does not exist.")
	}
	if err := json.Unmarshal(b, &m); err != nil {
		return m, actions.Failed("The certificate record is damaged.", "")
	}
	return m, nil
}

func (s store) view(id string, withPEM bool, caFP string) (CertView, error) {
	var v CertView
	if !idRe.MatchString(id) {
		return v, actions.InvalidParams("certificate id is not valid")
	}
	m, err := s.meta(id)
	if err != nil {
		return v, err
	}
	pemb, err := s.env.Root.ReadFile(filepath.Join(s.certDir(id), "cert.pem"))
	if err != nil {
		return v, actions.Failed("The certificate file is missing.", "")
	}
	c, err := ParseCertPEM(pemb)
	if err != nil {
		return v, actions.Failed("The certificate file is damaged.", "")
	}
	now := s.env.Now()
	v = CertView{
		ID: id, Label: m.Label, Names: SANs(c), Serial: c.SerialNumber.Text(16), Fingerprint: Fingerprint(c),
		KeyType: keyTypeOf(c.PublicKey), NotBefore: c.NotBefore, NotAfter: c.NotAfter,
		DaysLeft: int(c.NotAfter.Sub(now).Hours() / 24), Created: m.Created, RevokedAt: m.RevokedAt,
	}
	switch {
	case m.Revoked:
		v.Status = "revoked"
	case !now.Before(c.NotAfter):
		v.Status, v.DaysLeft = "expired", 0
	case caFP != "" && m.Issuer != "" && m.Issuer != caFP:
		v.Status = "stale"
	case v.DaysLeft <= expiringDays:
		v.Status = "expiring"
	default:
		v.Status = "valid"
	}
	if withPEM {
		v.Certificate = string(pemb)
		if caPEM, err := s.env.Root.ReadFile(s.caCertPath()); err == nil {
			v.Chain = string(pemb) + string(caPEM)
		}
	}
	return v, nil
}

// slug turns the first name into the readable part of a certificate id.
func slug(first string) string {
	first = strings.ReplaceAll(first, "*.", "wildcard.")
	var b strings.Builder
	for _, r := range first {
		switch {
		case r >= 'a' && r <= 'z', r >= '0' && r <= '9', r == '.', r == '-':
			b.WriteRune(r)
		default:
			b.WriteRune('-')
		}
	}
	out := strings.Trim(b.String(), ".-")
	if len(out) > 60 {
		out = strings.Trim(out[:60], ".-")
	}
	if out == "" {
		out = "cert"
	}
	return out
}

func newID(first string, now time.Time) string {
	return slug(first) + "-" + now.UTC().Format("20060102150405")
}

// freshID is newID, moved on by a second at a time while a certificate with that id exists (two certificates for
// the same name issued within one second).
func (s store) freshID(first string, now time.Time) string {
	id := newID(first, now)
	for i := 0; i < 30 && s.env.Root.Exists(s.certDir(id)); i++ {
		now = now.Add(time.Second)
		id = newID(first, now)
	}
	return id
}

// writeLeaf stores an issued certificate under id.
func (s store) writeLeaf(id, label, issuerFP string, l *Leaf, created time.Time) error {
	if err := s.ensureDirs(); err != nil {
		return err
	}
	d := s.certDir(id)
	if _, err := s.env.Writer.EnsureDir(d, 0o700, agentfs.RootOwner); err != nil {
		return actions.Failed("The certificate folder could not be created.", err.Error())
	}
	if err := s.secret(filepath.Join(d, "key.pem"), l.KeyPEM); err != nil {
		return err
	}
	if err := s.public(filepath.Join(d, "cert.pem"), l.CertPEM); err != nil {
		return err
	}
	return s.public(filepath.Join(d, "meta.json"), mustJSON(CertMeta{ID: id, Created: created.UTC(), Issuer: issuerFP, Label: label}))
}

// removeLeaf deletes a certificate and its key (directly: a private key is
// not kept in configuration backups).
func (s store) removeLeaf(id string) error {
	d := s.certDir(id)
	for _, f := range []string{"key.pem", "cert.pem", "meta.json"} {
		if _, err := s.env.Writer.Remove(filepath.Join(d, f)); err != nil {
			return actions.Failed("The certificate was not deleted completely.", err.Error())
		}
	}
	if real, err := s.env.Root.Path(d); err == nil {
		os.Remove(real)
	}
	return nil
}

func (s store) writeCRL(ca *x509.Certificate, key crypto.Signer) error {
	m := s.caMeta()
	m.CRLNumber++
	crl, err := CRL(s.env.Now(), ca, key, m.CRLNumber, s.revoked())
	if err != nil {
		return actions.Failed("The revocation list could not be made.", err.Error())
	}
	if err := s.public(s.crlPath(), crl); err != nil {
		return err
	}
	return s.saveCAMeta(m)
}

func (s store) saveRevoked(r []Revoked) error { return s.public(s.revokedPath(), mustJSON(r)) }

// archive keeps the CA being replaced (certificate and key, root-only) so
// certificates it signed can still be understood and a mistaken rotation can
// be undone by hand. At most five are kept.
func (s store) archive() error {
	if !s.hasCA() {
		return nil
	}
	certPEM, err1 := s.env.Root.ReadFile(s.caCertPath())
	keyPEM, err2 := s.env.Root.ReadFile(s.caKeyPath())
	if err1 != nil || err2 != nil {
		return nil
	}
	d := filepath.Join(s.archiveDir(), s.env.Now().UTC().Format("20060102150405"))
	if _, err := s.env.Writer.EnsureDir(d, 0o700, agentfs.RootOwner); err != nil {
		return actions.Failed("The old CA could not be archived.", err.Error())
	}
	if err := s.public(filepath.Join(d, "ca.crt"), certPEM); err != nil {
		return err
	}
	if err := s.secret(filepath.Join(d, "ca.key.pem"), keyPEM); err != nil {
		return err
	}
	entries, _ := s.env.Root.ReadDir(s.archiveDir())
	var names []string
	for _, e := range entries {
		if e.IsDir() {
			names = append(names, e.Name())
		}
	}
	sort.Strings(names)
	for len(names) > 5 {
		old := filepath.Join(s.archiveDir(), names[0])
		for _, f := range []string{"ca.crt", "ca.key.pem"} {
			s.env.Writer.Remove(filepath.Join(old, f))
		}
		if real, err := s.env.Root.Path(old); err == nil {
			os.Remove(real)
		}
		names = names[1:]
	}
	return nil
}

// installCA makes cert/key the current CA. Existing certificates are reissued
// under it when reissue is true; the ones that cannot be (a name the new CA
// may not sign) are reported.
func (s store) installCA(certPEM, keyPEM []byte, cert *x509.Certificate, meta CAMeta, reissue bool) (reissued []string, skipped []string, err error) {
	if err := s.ensureDirs(); err != nil {
		return nil, nil, err
	}
	var old []CertView
	if reissue {
		for _, id := range s.ids() {
			if v, e := s.view(id, false, ""); e == nil && v.Status != "revoked" {
				old = append(old, v)
			}
		}
	}
	if err := s.archive(); err != nil {
		return nil, nil, err
	}
	if err := s.secret(s.caKeyPath(), keyPEM); err != nil {
		return nil, nil, err
	}
	if err := s.public(s.caCertPath(), certPEM); err != nil {
		return nil, nil, err
	}
	meta.CRLNumber = 0
	meta.Installed = s.caMeta().Installed
	if err := s.saveCAMeta(meta); err != nil {
		return nil, nil, err
	}
	// Serials of the old CA mean nothing to the new one.
	if err := s.saveRevoked(nil); err != nil {
		return nil, nil, err
	}
	key, _ := ParseKeyPEM(keyPEM)
	if err := s.writeCRL(cert, key); err != nil {
		return nil, nil, err
	}
	now := s.env.Now()
	fp := Fingerprint(cert)
	for _, v := range old {
		names, perr := ParseNames(v.Names)
		if perr == nil {
			perr = CheckNames(names, effectivePermitted(meta), !meta.Unrestricted)
		}
		if perr != nil {
			skipped = append(skipped, v.ID)
			continue
		}
		days := int(v.NotAfter.Sub(v.NotBefore).Hours() / 24)
		if days < 1 || days > maxLeafDays {
			days = defaultLeaf
		}
		leaf, ierr := Issue(now, cert, key, names, days, "ecdsa256")
		if ierr != nil {
			skipped = append(skipped, v.ID)
			continue
		}
		if werr := s.writeLeaf(v.ID, v.Label, fp, leaf, v.Created); werr != nil {
			return reissued, skipped, werr
		}
		reissued = append(reissued, v.ID)
	}
	return reissued, skipped, nil
}

func effectivePermitted(m CAMeta) []string {
	if len(m.Permitted) > 0 {
		return m.Permitted
	}
	return DefaultPermitted
}

func (s store) wipe() error {
	for _, id := range s.ids() {
		if err := s.removeLeaf(id); err != nil {
			return err
		}
	}
	for _, p := range []string{s.caKeyPath(), s.caCertPath(), s.caMetaPath(), s.revokedPath(), s.crlPath()} {
		if _, err := s.env.Writer.Remove(p); err != nil {
			return actions.Failed("The CA was not deleted completely.", fmt.Sprint(err))
		}
	}
	entries, _ := s.env.Root.ReadDir(s.archiveDir())
	for _, e := range entries {
		d := filepath.Join(s.archiveDir(), e.Name())
		for _, f := range []string{"ca.crt", "ca.key.pem"} {
			s.env.Writer.Remove(filepath.Join(d, f))
		}
		if real, err := s.env.Root.Path(d); err == nil {
			os.Remove(real)
		}
	}
	for _, d := range []string{s.archiveDir(), s.certsDir(), s.base()} {
		if real, err := s.env.Root.Path(d); err == nil {
			os.Remove(real)
		}
	}
	return nil
}

// install copies an issued certificate (with the CA after it) and its key to the website certificate store.
func (s store) install(id, domain string) (map[string]any, error) {
	_, _, caPEM, err := s.loadCA()
	if err != nil {
		return nil, err
	}
	ca, err := ParseCertPEM(caPEM)
	if err != nil {
		return nil, actions.Failed("The CA certificate is damaged.", "")
	}
	v, err := s.view(id, true, Fingerprint(ca))
	if err != nil {
		return nil, err
	}
	if v.Status != "valid" && v.Status != "expiring" {
		return nil, actions.Conflict("That certificate is " + v.Status + "; renew or issue one first.")
	}
	certPEM, err := s.env.Root.ReadFile(filepath.Join(s.certDir(id), "cert.pem"))
	if err != nil {
		return nil, actions.Failed("The certificate file is missing.", "")
	}
	cert, err := ParseCertPEM(certPEM)
	if err != nil {
		return nil, actions.Failed("The certificate file is damaged.", "")
	}
	if err := cert.VerifyHostname(domain); err != nil {
		return nil, actions.Conflict("That certificate does not cover " + domain + ".")
	}
	key, err := s.env.Root.ReadFile(filepath.Join(s.certDir(id), "key.pem"))
	if err != nil {
		return nil, actions.Failed("The certificate's key is missing.", "")
	}
	certs := filepath.Join(s.env.Cfg.StateDir, "certs")
	dir := filepath.Join(certs, domain)
	full := append(append([]byte{}, certPEM...), caPEM...)
	set := s.env.Changes("cert-" + domain)
	set.Mkdir(certs, 0o700, agentfs.RootOwner)
	set.Mkdir(dir, 0o700, agentfs.RootOwner)
	set.Write(filepath.Join(dir, "fullchain.pem"), full, 0o644, agentfs.RootOwner)
	set.Write(filepath.Join(dir, "privkey.pem"), key, 0o600, agentfs.RootOwner)
	if _, err := set.Apply(); err != nil {
		return nil, host.FailWithValidation("The certificate was not stored", err)
	}
	return map[string]any{"cert_file": filepath.Join(dir, "fullchain.pem"), "key_file": filepath.Join(dir, "privkey.pem")}, nil
}
