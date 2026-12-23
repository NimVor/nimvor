package localca

import (
	"strings"

	"github.com/NimVor/nimvor/agent/internal/host"
)

// Info is what other parts of the agent (the panel's network mode) need to know about the CA.
type Info struct {
	Exists  bool   `json:"exists"`
	Trusted bool   `json:"trusted"`
	State   string `json:"trust_state"`
}

// Status reports whether the CA exists and whether this server's system store trusts it (verified, see TrustState).
func Status(env *host.Env) Info {
	mu.Lock()
	defer mu.Unlock()
	s := store{env}
	if !s.hasCA() {
		return Info{State: "no_ca"}
	}
	t := s.trustState()
	return Info{Exists: true, Trusted: t.Trusted, State: t.State}
}

// LeafFiles locates an issued certificate's files.
type LeafFiles struct {
	ID          string
	CertFile    string
	KeyFile     string
	Fingerprint string
	// Issued is true when a new certificate was made; Superseded are earlier certificates with the same label that
	// the caller may delete once the new one is in use.
	Issued     bool
	Superseded []string
}

// EnsureLeaf returns a certificate from the local CA with label that covers all names and is not about to expire,
// issuing one when there is none. With createCA, a missing CA is created first (the defaults: limited to local names).
func EnsureLeaf(env *host.Env, label string, names []string, createCA bool) (*LeafFiles, error) {
	mu.Lock()
	defer mu.Unlock()
	s := store{env}
	if !s.hasCA() {
		if !createCA {
			return nil, errNoCA
		}
		certPEM, keyPEM, cert, err := NewRoot(env.Now(), CAParams{})
		if err != nil {
			return nil, err
		}
		if _, _, err := s.installCA(certPEM, keyPEM, cert, CAMeta{Created: env.Now().UTC()}, false); err != nil {
			return nil, err
		}
	}
	parsed, err := ParseNames(names)
	if err != nil {
		return nil, err
	}
	ca, key, _, err := s.loadCA()
	if err != nil {
		return nil, err
	}
	meta := s.caMeta()
	if err := CheckNames(parsed, effectivePermitted(meta), !meta.Unrestricted); err != nil {
		return nil, err
	}
	fp := Fingerprint(ca)
	var superseded []string
	for _, id := range s.ids() {
		m, err := s.meta(id)
		if err != nil || m.Label != label || m.Revoked {
			continue
		}
		v, err := s.view(id, false, fp)
		if err != nil {
			continue
		}
		if v.Status == "valid" && covers(v.Names, parsed) {
			cf, kf, _ := LeafPaths(env, id)
			return &LeafFiles{ID: id, CertFile: cf, KeyFile: kf, Fingerprint: v.Fingerprint}, nil
		}
		superseded = append(superseded, id)
	}
	issued, err := Issue(env.Now(), ca, key, parsed, 365, "ecdsa256")
	if err != nil {
		return nil, err
	}
	id := s.freshID(parsed[0].String(), env.Now())
	if err := s.writeLeaf(id, label, fp, issued, env.Now()); err != nil {
		return nil, err
	}
	cf, kf, _ := LeafPaths(env, id)
	return &LeafFiles{ID: id, CertFile: cf, KeyFile: kf, Fingerprint: Fingerprint(issued.Cert), Issued: true, Superseded: superseded}, nil
}

// DeleteLeaf removes an issued certificate (used for the ones EnsureLeaf superseded).
func DeleteLeaf(env *host.Env, id string) {
	mu.Lock()
	defer mu.Unlock()
	if idRe.MatchString(id) {
		store{env}.removeLeaf(id)
	}
}

func covers(have []string, want []Name) bool {
	set := map[string]bool{}
	for _, h := range have {
		set[strings.ToLower(h)] = true
	}
	for _, w := range want {
		if !set[w.String()] {
			return false
		}
	}
	return true
}

// Covered reports whether a valid, unrevoked certificate from the current CA covers every one of names, and which
// one. It reads only; the key never leaves the store.
func Covered(env *host.Env, names []string) (string, bool) {
	mu.Lock()
	defer mu.Unlock()
	s := store{env}
	if !s.hasCA() {
		return "", false
	}
	parsed, err := ParseNames(names)
	if err != nil {
		return "", false
	}
	ca, _, _, err := s.loadCA()
	if err != nil {
		return "", false
	}
	fp := Fingerprint(ca)
	for _, id := range s.ids() {
		m, err := s.meta(id)
		if err != nil || m.Revoked {
			continue
		}
		v, err := s.view(id, false, fp)
		if err == nil && v.Status == "valid" && covers(v.Names, parsed) {
			return id, true
		}
	}
	return "", false
}
