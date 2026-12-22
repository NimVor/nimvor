// Package localca is NimVor's local certificate authority for development
// machines: a private root CA that signs certificates for localhost, loopback
// addresses and local development names (project.test, api.project.test, ...).
//
// A browser or tool trusts such a certificate only after the CA's public
// certificate is installed in the places it reads (the system trust store,
// Firefox's own list, the Chromium NSS database, another device). Until that
// is verified NimVor never calls a certificate trusted.
//
// The CA private key is created and stored here (root-only, 0600), is never
// returned by any action and is never copied into configuration backups.
// By default the CA is limited by name constraints to names that cannot
// exist on the public internet (.test, .localhost, .local, .lan, private
// address ranges), so a leaked key cannot be used to impersonate a public
// website to a browser that trusts the CA.
package localca

import (
	"crypto"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/rsa"
	"crypto/sha256"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/hex"
	"encoding/json"
	"encoding/pem"
	"fmt"
	"math/big"
	"net"
	"regexp"
	"sort"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
)

// CAKeyTypes and LeafKeyTypes are the key types that can be chosen.
var (
	CAKeyTypes   = []string{"ecdsa256", "ecdsa384", "rsa3072"}
	LeafKeyTypes = []string{"ecdsa256", "rsa2048"}
)

// DefaultPermitted are the DNS names (and everything below them) a restricted
// CA may sign, and PermittedNets the address ranges.
var (
	DefaultPermitted = []string{"localhost", "test", "local", "lan", "internal", "home.arpa", "localdomain", "example"}
	PermittedNets    = []string{"127.0.0.0/8", "::1/128", "10.0.0.0/8", "172.16.0.0/12", "192.168.0.0/16", "fc00::/7", "fe80::/10"}
)

const (
	maxNames    = 50
	maxLeafDays = 825
	maxCADays   = 3650
	defaultLeaf = 365
	defaultCA   = 3650
	// expiringDays is when a certificate is reported as expiring.
	expiringDays = 30
)

var labelRe = regexp.MustCompile(`^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$`)

// Name is one subject alternative name: a DNS name or an IP address.
type Name struct {
	DNS string
	IP  net.IP
}

func (n Name) String() string {
	if n.IP != nil {
		return n.IP.String()
	}
	return n.DNS
}

// ParseNames validates and normalises a list of requested names. DNS names
// are lowercase letters, digits and hyphens in dot-separated labels (a single
// label such as "localhost" is fine); a wildcard is allowed as the first
// label only ("*.shop.test"). IP addresses may be IPv4 or IPv6.
func ParseNames(in []string) ([]Name, error) {
	if len(in) == 0 {
		return nil, actions.InvalidParams("names: at least one name or address")
	}
	if len(in) > maxNames {
		return nil, actions.InvalidParams(fmt.Sprintf("names: at most %d", maxNames))
	}
	seen := map[string]bool{}
	var out []Name
	for _, raw := range in {
		s := strings.ToLower(strings.TrimSpace(raw))
		s = strings.TrimSuffix(strings.TrimPrefix(s, "["), "]")
		if s == "" {
			return nil, actions.InvalidParams("names: an empty name")
		}
		var n Name
		if ip := net.ParseIP(s); ip != nil {
			n = Name{IP: ip}
		} else {
			if len(s) > 253 {
				return nil, actions.InvalidParams("names: " + trunc(raw) + " is too long")
			}
			labels := strings.Split(s, ".")
			for i, l := range labels {
				if i == 0 && l == "*" && len(labels) > 1 {
					continue
				}
				if !labelRe.MatchString(l) {
					return nil, actions.InvalidParams("names: " + trunc(raw) + " is not a valid host name (lowercase letters, digits and hyphens; a wildcard only as the first label)")
				}
			}
			n = Name{DNS: s}
		}
		if seen[n.String()] {
			continue
		}
		seen[n.String()] = true
		out = append(out, n)
	}
	return out, nil
}

func trunc(s string) string {
	if len(s) > 60 {
		return s[:60] + "…"
	}
	return s
}

// dnsPermitted reports whether a DNS name (wildcard included) is the same as,
// or below, one of the permitted domains.
func dnsPermitted(name string, permitted []string) bool {
	base := strings.TrimPrefix(name, "*.")
	for _, p := range permitted {
		if base == p || strings.HasSuffix(base, "."+p) {
			return true
		}
	}
	return false
}

func ipPermitted(ip net.IP) bool {
	for _, c := range PermittedNets {
		if _, n, err := net.ParseCIDR(c); err == nil && n.Contains(ip) {
			return true
		}
	}
	return false
}

// CheckNames refuses names a restricted CA must not sign. permitted is nil for
// an unrestricted CA.
func CheckNames(names []Name, permitted []string, restricted bool) error {
	if !restricted {
		return nil
	}
	for _, n := range names {
		if n.IP != nil {
			if !ipPermitted(n.IP) {
				return actions.InvalidParams(fmt.Sprintf("names: %s is not a loopback or private address. This CA signs only local addresses; use a public certificate for a public address.", n.IP))
			}
			continue
		}
		if !dnsPermitted(n.DNS, permitted) {
			return actions.InvalidParams(fmt.Sprintf("names: %s is not a local name. This CA signs only names under %s; use a public certificate (Let's Encrypt) for a public domain.", n.DNS, strings.Join(permitted, ", ")))
		}
	}
	return nil
}

func newSerial() (*big.Int, error) {
	return rand.Int(rand.Reader, new(big.Int).Lsh(big.NewInt(1), 127))
}

func generateKey(kind string) (crypto.Signer, error) {
	switch kind {
	case "ecdsa256", "":
		return ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	case "ecdsa384":
		return ecdsa.GenerateKey(elliptic.P384(), rand.Reader)
	case "rsa2048":
		return rsa.GenerateKey(rand.Reader, 2048)
	case "rsa3072":
		return rsa.GenerateKey(rand.Reader, 3072)
	}
	return nil, actions.InvalidParams("key_type is not supported")
}

func keyTypeOf(pub crypto.PublicKey) string {
	switch k := pub.(type) {
	case *ecdsa.PublicKey:
		if k.Curve == elliptic.P384() {
			return "ecdsa384"
		}
		return "ecdsa256"
	case *rsa.PublicKey:
		return fmt.Sprintf("rsa%d", k.N.BitLen())
	}
	return "unknown"
}

// CAParams are the choices for a new root CA.
type CAParams struct {
	KeyType      string
	Days         int
	Permitted    []string // nil: DefaultPermitted
	Unrestricted bool
}

// NewRoot creates a root CA certificate and key (PEM).
func NewRoot(now time.Time, p CAParams) (certPEM, keyPEM []byte, cert *x509.Certificate, err error) {
	if p.KeyType == "" {
		p.KeyType = "ecdsa256"
	}
	if !contains(CAKeyTypes, p.KeyType) {
		return nil, nil, nil, actions.InvalidParams("key_type: one of " + strings.Join(CAKeyTypes, ", "))
	}
	if p.Days == 0 {
		p.Days = defaultCA
	}
	if p.Days < 30 || p.Days > maxCADays {
		return nil, nil, nil, actions.InvalidParams(fmt.Sprintf("days: 30 to %d", maxCADays))
	}
	key, err := generateKey(p.KeyType)
	if err != nil {
		return nil, nil, nil, err
	}
	serial, err := newSerial()
	if err != nil {
		return nil, nil, nil, err
	}
	tag := make([]byte, 3)
	rand.Read(tag)
	tpl := &x509.Certificate{
		SerialNumber:          serial,
		Subject:               pkix.Name{CommonName: "NimVor Local CA " + strings.ToUpper(hex.EncodeToString(tag)), Organization: []string{"NimVor"}, OrganizationalUnit: []string{"Local development"}},
		NotBefore:             now.Add(-5 * time.Minute).UTC(),
		NotAfter:              now.Add(time.Duration(p.Days) * 24 * time.Hour).UTC(),
		KeyUsage:              x509.KeyUsageCertSign | x509.KeyUsageCRLSign,
		BasicConstraintsValid: true,
		IsCA:                  true,
		MaxPathLen:            0,
		MaxPathLenZero:        true,
	}
	if !p.Unrestricted {
		permitted := p.Permitted
		if len(permitted) == 0 {
			permitted = DefaultPermitted
		}
		tpl.PermittedDNSDomainsCritical = true
		tpl.PermittedDNSDomains = permitted
		for _, c := range PermittedNets {
			_, n, _ := net.ParseCIDR(c)
			tpl.PermittedIPRanges = append(tpl.PermittedIPRanges, n)
		}
	}
	der, err := x509.CreateCertificate(rand.Reader, tpl, tpl, key.Public(), key)
	if err != nil {
		return nil, nil, nil, err
	}
	cert, err = x509.ParseCertificate(der)
	if err != nil {
		return nil, nil, nil, err
	}
	keyPEM, err = encodeKey(key)
	if err != nil {
		return nil, nil, nil, err
	}
	return pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: der}), keyPEM, cert, nil
}

func encodeKey(k crypto.Signer) ([]byte, error) {
	der, err := x509.MarshalPKCS8PrivateKey(k)
	if err != nil {
		return nil, err
	}
	return pem.EncodeToMemory(&pem.Block{Type: "PRIVATE KEY", Bytes: der}), nil
}

// ParseKeyPEM reads an unencrypted private key (PKCS#8, EC or PKCS#1).
func ParseKeyPEM(data []byte) (crypto.Signer, error) {
	blk, _ := pem.Decode(data)
	if blk == nil {
		return nil, actions.InvalidParams("The private key is not in PEM form.")
	}
	if blk.Type == "ENCRYPTED PRIVATE KEY" || blk.Headers["Proc-Type"] != "" {
		return nil, actions.InvalidParams("The private key is encrypted. Remove the passphrase first (openssl pkcs8 -nocrypt) and import it again.")
	}
	switch blk.Type {
	case "PRIVATE KEY":
		k, err := x509.ParsePKCS8PrivateKey(blk.Bytes)
		if err != nil {
			return nil, actions.InvalidParams("The private key could not be read.")
		}
		if s, ok := k.(crypto.Signer); ok {
			return s, nil
		}
	case "EC PRIVATE KEY":
		if k, err := x509.ParseECPrivateKey(blk.Bytes); err == nil {
			return k, nil
		}
	case "RSA PRIVATE KEY":
		if k, err := x509.ParsePKCS1PrivateKey(blk.Bytes); err == nil {
			return k, nil
		}
	}
	return nil, actions.InvalidParams("The private key could not be read (PKCS#8, EC or RSA PEM expected).")
}

// ParseCertPEM reads the first certificate in data.
func ParseCertPEM(data []byte) (*x509.Certificate, error) {
	for {
		var blk *pem.Block
		blk, data = pem.Decode(data)
		if blk == nil {
			return nil, actions.InvalidParams("The certificate is not in PEM form.")
		}
		if blk.Type != "CERTIFICATE" {
			continue
		}
		c, err := x509.ParseCertificate(blk.Bytes)
		if err != nil {
			return nil, actions.InvalidParams("The certificate could not be read.")
		}
		return c, nil
	}
}

// matches reports whether key is the private key of cert.
func matches(cert *x509.Certificate, key crypto.Signer) bool {
	type eq interface{ Equal(crypto.PublicKey) bool }
	pub, ok := cert.PublicKey.(eq)
	return ok && pub.Equal(key.Public())
}

// Leaf is a certificate issued by the CA.
type Leaf struct {
	CertPEM []byte
	KeyPEM  []byte
	Cert    *x509.Certificate
}

// Issue signs a server certificate for names. It never outlives the CA.
func Issue(now time.Time, ca *x509.Certificate, caKey crypto.Signer, names []Name, days int, keyType string) (*Leaf, error) {
	if days == 0 {
		days = defaultLeaf
	}
	if days < 1 || days > maxLeafDays {
		return nil, actions.InvalidParams(fmt.Sprintf("days: 1 to %d", maxLeafDays))
	}
	if keyType == "" {
		keyType = "ecdsa256"
	}
	if !contains(LeafKeyTypes, keyType) {
		return nil, actions.InvalidParams("key_type: one of " + strings.Join(LeafKeyTypes, ", "))
	}
	if !now.Before(ca.NotAfter) {
		return nil, actions.Failed("The local CA has expired.", "Rotate the CA (it reissues your certificates) and trust the new one.")
	}
	notAfter := now.Add(time.Duration(days) * 24 * time.Hour)
	if notAfter.After(ca.NotAfter) {
		notAfter = ca.NotAfter
	}
	key, err := generateKey(keyType)
	if err != nil {
		return nil, err
	}
	serial, err := newSerial()
	if err != nil {
		return nil, err
	}
	tpl := &x509.Certificate{
		SerialNumber: serial,
		Subject:      pkix.Name{CommonName: cn(names), Organization: []string{"NimVor local development"}},
		NotBefore:    now.Add(-5 * time.Minute).UTC(),
		NotAfter:     notAfter.UTC(),
		KeyUsage:     x509.KeyUsageDigitalSignature,
		ExtKeyUsage:  []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth},
	}
	if _, ok := key.Public().(*rsa.PublicKey); ok {
		tpl.KeyUsage |= x509.KeyUsageKeyEncipherment
	}
	for _, n := range names {
		if n.IP != nil {
			tpl.IPAddresses = append(tpl.IPAddresses, n.IP)
		} else {
			tpl.DNSNames = append(tpl.DNSNames, n.DNS)
		}
	}
	der, err := x509.CreateCertificate(rand.Reader, tpl, ca, key.Public(), caKey)
	if err != nil {
		return nil, err
	}
	cert, err := x509.ParseCertificate(der)
	if err != nil {
		return nil, err
	}
	keyPEM, err := encodeKey(key)
	if err != nil {
		return nil, err
	}
	return &Leaf{CertPEM: pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: der}), KeyPEM: keyPEM, Cert: cert}, nil
}

// cn is the common name: the first DNS name, else the first address.
func cn(names []Name) string {
	for _, n := range names {
		if n.DNS != "" {
			return n.DNS
		}
	}
	return names[0].String()
}

// Fingerprint is the SHA-256 of the certificate, upper-case hex with colons.
func Fingerprint(c *x509.Certificate) string {
	sum := sha256.Sum256(c.Raw)
	h := strings.ToUpper(hex.EncodeToString(sum[:]))
	parts := make([]string, 0, 32)
	for i := 0; i < len(h); i += 2 {
		parts = append(parts, h[i:i+2])
	}
	return strings.Join(parts, ":")
}

// SANs lists a certificate's names (DNS first, then addresses).
func SANs(c *x509.Certificate) []string {
	out := append([]string{}, c.DNSNames...)
	for _, ip := range c.IPAddresses {
		out = append(out, ip.String())
	}
	return out
}

// CRL builds a revocation list signed by the CA.
func CRL(now time.Time, ca *x509.Certificate, caKey crypto.Signer, number int64, revoked []Revoked) ([]byte, error) {
	var entries []x509.RevocationListEntry
	for _, r := range revoked {
		s, ok := new(big.Int).SetString(r.Serial, 16)
		if !ok {
			continue
		}
		entries = append(entries, x509.RevocationListEntry{SerialNumber: s, RevocationTime: r.At.UTC()})
	}
	sort.Slice(entries, func(i, j int) bool { return entries[i].SerialNumber.Cmp(entries[j].SerialNumber) < 0 })
	der, err := x509.CreateRevocationList(rand.Reader, &x509.RevocationList{
		Number:                    big.NewInt(number),
		ThisUpdate:                now.UTC(),
		NextUpdate:                now.Add(30 * 24 * time.Hour).UTC(),
		RevokedCertificateEntries: entries,
	}, ca, caKey)
	if err != nil {
		return nil, err
	}
	return pem.EncodeToMemory(&pem.Block{Type: "X509 CRL", Bytes: der}), nil
}

// Revoked is one revoked certificate.
type Revoked struct {
	Serial string    `json:"serial"` // hex
	ID     string    `json:"id"`
	At     time.Time `json:"at"`
}

func contains(l []string, s string) bool {
	for _, x := range l {
		if x == s {
			return true
		}
	}
	return false
}

func mustJSON(v any) []byte {
	b, _ := json.MarshalIndent(v, "", "  ")
	return b
}

var errNoCA = actions.NotFound("There is no local CA yet. Create one first.")
