package localca

import (
	"context"
	"crypto/x509"
	"encoding/json"
	"encoding/pem"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/filesystem"
	"github.com/NimVor/nimvor/agent/internal/platform"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

type fx struct {
	t    *testing.T
	h    *testhost.Host
	r    *actions.Registry
	runs []string
	// updateWorks makes the fake trust tool rebuild the bundle.
	updateWorks bool
}

// setup builds a test host with a fake system trust store for one family.
func setup(t *testing.T, family string) *fx {
	t.Helper()
	h := testhost.New(t)
	r := actions.NewRegistry(true)
	f := &fx{t: t, h: h, r: r, updateWorks: true}
	if family == "rhel" {
		os.WriteFile(filepath.Join(h.Base, "etc/os-release"), []byte("ID=\"rocky\"\nID_LIKE=\"rhel centos fedora\"\nVERSION_ID=\"9.4\"\n"), 0o644)
		root, _ := filesystem.NewRoot(h.Base)
		m := platform.Detect(root).Managed()
		h.Env.M.Trust = m.Trust
		// The agent derives its write policy from the platform at start; the
		// swapped family needs its own anchor file allowed.
		h.Env.Writer.Policy.Patterns = append(h.Env.Writer.Policy.Patterns, m.Trust.AnchorFile)
	}
	tr := h.Env.M.Trust
	os.MkdirAll(filepath.Join(h.Base, filepath.Dir(tr.AnchorFile)), 0o755)
	os.MkdirAll(filepath.Join(h.Base, filepath.Dir(tr.Bundles[0])), 0o755)
	os.WriteFile(filepath.Join(h.Base, tr.Bundles[0]), []byte("# system bundle\n"), 0o644)
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id != tr.UpdateCommand {
			return "", nil, false
		}
		f.runs = append(f.runs, id+" "+strings.Join(args, " "))
		if !f.updateWorks {
			return "", nil, true
		}
		// Rebuild the bundle from the anchors folder, like the real tool.
		bundle := "# system bundle\n"
		if b, err := os.ReadFile(filepath.Join(h.Base, tr.AnchorFile)); err == nil {
			bundle += string(b)
		}
		os.WriteFile(filepath.Join(h.Base, tr.Bundles[0]), []byte(bundle), 0o644)
		return "", nil, true
	}
	Register(r, h.Env)
	return f
}

func (f *fx) call(name, params string) (map[string]any, error) {
	f.t.Helper()
	a, err := f.r.Lookup(name)
	if err != nil {
		f.t.Fatalf("no action %s", name)
	}
	res, err := a.Handler(context.Background(), json.RawMessage(params))
	if err != nil {
		return nil, err
	}
	b, _ := json.Marshal(res)
	var m map[string]any
	json.Unmarshal(b, &m)
	return m, nil
}

func (f *fx) must(name, params string) map[string]any {
	f.t.Helper()
	m, err := f.call(name, params)
	if err != nil {
		f.t.Fatalf("%s: %v", name, err)
	}
	return m
}

func (f *fx) caCert() *x509.Certificate {
	f.t.Helper()
	m := f.must("localca.export", "")
	c, err := ParseCertPEM([]byte(m["certificate"].(string)))
	if err != nil {
		f.t.Fatal(err)
	}
	return c
}

func verify(t *testing.T, ca *x509.Certificate, leafPEM, host string, at time.Time) error {
	t.Helper()
	leaf, err := ParseCertPEM([]byte(leafPEM))
	if err != nil {
		t.Fatal(err)
	}
	pool := x509.NewCertPool()
	pool.AddCert(ca)
	_, err = leaf.Verify(x509.VerifyOptions{Roots: pool, DNSName: host, CurrentTime: at, KeyUsages: []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth}})
	return err
}

func TestCreateRootStoresKeyPrivately(t *testing.T) {
	f := setup(t, "debian")
	st := f.must("localca.create", `{}`)
	if st["exists"] != true {
		t.Fatalf("no CA: %v", st)
	}
	keyFile := filepath.Join(f.h.Base, f.h.Env.Cfg.StateDir, "localca", "ca.key.pem")
	info, err := os.Stat(keyFile)
	if err != nil {
		t.Fatal(err)
	}
	if info.Mode().Perm() != 0o600 {
		t.Errorf("CA key mode %v, want 0600", info.Mode().Perm())
	}
	ca := f.caCert()
	if !ca.IsCA || ca.KeyUsage&x509.KeyUsageCertSign == 0 {
		t.Error("not a signing CA")
	}
	if len(ca.PermittedDNSDomains) == 0 || !ca.PermittedDNSDomainsCritical {
		t.Error("a default CA must carry critical name constraints")
	}
	if _, err := f.call("localca.create", `{}`); err == nil {
		t.Error("a second create must be refused")
	}
}

// No action may ever return a private key.
func TestNoActionReturnsPrivateKey(t *testing.T) {
	f := setup(t, "debian")
	f.must("localca.create", `{}`)
	issued := f.must("localca.issue", `{"names":["localhost"]}`)
	id := issued["id"].(string)
	for name, params := range map[string]string{
		"localca.status": "", "localca.export": "", "localca.certs": "", "localca.cert": `{"id":"` + id + `"}`,
		"localca.crl": "", "localca.renew": `{"id":"` + id + `"}`, "localca.rotate": `{}`,
	} {
		m, err := f.call(name, params)
		if err != nil {
			t.Fatalf("%s: %v", name, err)
		}
		b, _ := json.Marshal(m)
		if strings.Contains(string(b), "PRIVATE KEY") {
			t.Errorf("%s returned private key material", name)
		}
	}
	b, _ := json.Marshal(issued)
	if strings.Contains(string(b), "PRIVATE KEY") {
		t.Error("localca.issue returned a private key")
	}
}

func TestIssueCoversLocalNamesAndAddresses(t *testing.T) {
	f := setup(t, "debian")
	f.must("localca.create", `{}`)
	c := f.must("localca.issue", `{"names":["localhost","127.0.0.1","::1","project.test","api.project.test","*.shop.test","192.168.1.20"]}`)
	pemText := c["certificate"].(string)
	ca := f.caCert()
	now := f.h.Env.Now()
	for _, host := range []string{"localhost", "127.0.0.1", "::1", "project.test", "api.project.test", "admin.shop.test", "192.168.1.20"} {
		if err := verify(t, ca, pemText, host, now); err != nil {
			t.Errorf("%s should verify: %v", host, err)
		}
	}
	for _, host := range []string{"other.test", "example.com", "shop.test.evil.com"} {
		if err := verify(t, ca, pemText, host, now); err == nil {
			t.Errorf("%s must not verify", host)
		}
	}
	leaf, _ := ParseCertPEM([]byte(pemText))
	if len(leaf.IPAddresses) != 3 || len(leaf.DNSNames) != 4 {
		t.Errorf("SANs wrong: dns=%v ip=%v", leaf.DNSNames, leaf.IPAddresses)
	}
}

func TestIssueRefusesPublicNames(t *testing.T) {
	f := setup(t, "debian")
	f.must("localca.create", `{}`)
	for _, n := range []string{`"example.com"`, `"google.com"`, `"8.8.8.8"`, `"*.com"`, `"shop.test.com"`, `"BAD NAME"`, `"-x.test"`, `"a..test"`, `""`} {
		if _, err := f.call("localca.issue", `{"names":[`+n+`]}`); err == nil {
			t.Errorf("name %s must be refused", n)
		}
	}
	if _, err := f.call("localca.issue", `{"names":[]}`); err == nil {
		t.Error("an empty list must be refused")
	}
	many := make([]string, 60)
	for i := range many {
		many[i] = `"h` + string(rune('a'+i%26)) + string(rune('a'+i/26)) + `.test"`
	}
	if _, err := f.call("localca.issue", `{"names":[`+strings.Join(many, ",")+`]}`); err == nil {
		t.Error("more than 50 names must be refused")
	}
}

func TestUnrestrictedCAMaySignAnyName(t *testing.T) {
	f := setup(t, "debian")
	f.must("localca.create", `{"unrestricted":true}`)
	if _, err := f.call("localca.issue", `{"names":["intranet.example.org"]}`); err != nil {
		t.Errorf("unrestricted CA should sign: %v", err)
	}
	if len(f.caCert().PermittedDNSDomains) != 0 {
		t.Error("unrestricted CA must carry no constraints")
	}
}

func TestExpiry(t *testing.T) {
	f := setup(t, "debian")
	f.must("localca.create", `{"days":60}`)
	if _, err := f.call("localca.issue", `{"names":["a.test"],"days":826}`); err == nil {
		t.Error("826 days must be refused")
	}
	c := f.must("localca.issue", `{"names":["a.test"],"days":365}`)
	ca := f.caCert()
	leaf, _ := ParseCertPEM([]byte(c["certificate"].(string)))
	if leaf.NotAfter.After(ca.NotAfter) {
		t.Error("a certificate must not outlive its CA")
	}
	f.h.Env.Now = func() time.Time { return time.Date(2026, 9, 1, 12, 0, 0, 0, time.UTC).Add(40 * 24 * time.Hour) }
	certs := f.must("localca.certs", "")["certificates"].([]any)
	if s := certs[0].(map[string]any)["status"]; s != "expiring" {
		t.Errorf("status %v, want expiring", s)
	}
	if err := verify(t, ca, c["certificate"].(string), "a.test", time.Date(2027, 1, 1, 0, 0, 0, 0, time.UTC)); err == nil {
		t.Error("an expired certificate must not verify")
	}
	f.h.Env.Now = func() time.Time { return time.Date(2026, 9, 1, 12, 0, 0, 0, time.UTC).Add(400 * 24 * time.Hour) }
	st := f.must("localca.status", "")
	if st["ca"].(map[string]any)["status"] != "expired" {
		t.Errorf("CA status %v", st["ca"])
	}
	if _, err := f.call("localca.issue", `{"names":["b.test"]}`); err == nil {
		t.Error("an expired CA must not issue")
	}
}

func TestTrustInstallAndVerifyOnEveryFamily(t *testing.T) {
	for _, family := range []string{"debian", "rhel"} {
		t.Run(family, func(t *testing.T) {
			f := setup(t, family)
			tr := f.h.Env.M.Trust
			f.must("localca.create", `{}`)
			st := f.must("localca.status", "")["trust"].(map[string]any)
			if st["state"] != "not_installed" || st["trusted"] != false {
				t.Fatalf("before install: %v", st)
			}
			if _, err := f.call("localca.trust_install", `{}`); err == nil {
				t.Fatal("install without confirm must be refused")
			}
			if f.h.Exists(tr.AnchorFile) {
				t.Fatal("nothing may be written before confirmation")
			}
			res := f.must("localca.trust_install", `{"confirm":true}`)["trust"].(map[string]any)
			if res["state"] != "trusted" || res["trusted"] != true || res["managed"] != true {
				t.Fatalf("after install: %v", res)
			}
			if !strings.Contains(strings.Join(f.runs, "|"), tr.UpdateCommand) {
				t.Errorf("trust tool not run: %v", f.runs)
			}
			// Remove again.
			res = f.must("localca.trust_remove", ``)["trust"].(map[string]any)
			if res["state"] != "not_installed" {
				t.Fatalf("after remove: %v", res)
			}
		})
	}
}

// A tool that "succeeds" without putting the CA in the bundle must never be
// reported as trusted, and the change must be undone.
func TestTrustNotClaimedWithoutVerification(t *testing.T) {
	f := setup(t, "debian")
	f.must("localca.create", `{}`)
	f.updateWorks = false
	if _, err := f.call("localca.trust_install", `{"confirm":true}`); err == nil {
		t.Fatal("an unverified install must fail")
	}
	if f.h.Exists(f.h.Env.M.Trust.AnchorFile) {
		t.Error("the anchor file must be removed again")
	}
	st := f.must("localca.status", "")["trust"].(map[string]any)
	if st["trusted"] != false {
		t.Errorf("must not be trusted: %v", st)
	}
}

func TestTrustToolMissing(t *testing.T) {
	f := setup(t, "debian")
	f.must("localca.create", `{}`)
	f.h.Runner.Unavailable[f.h.Env.M.Trust.UpdateCommand] = true
	f.h.Runner.Handler = nil
	f.h.Runner.Outputs = map[string]string{}
	st := f.must("localca.status", "")["trust"].(map[string]any)
	if st["state"] != "tool_missing" {
		t.Errorf("state %v", st["state"])
	}
	if _, err := f.call("localca.trust_install", `{"confirm":true}`); err == nil {
		t.Error("install without the tool must fail")
	}
}

func TestStaleAnchorIsReplaced(t *testing.T) {
	f := setup(t, "debian")
	f.must("localca.create", `{}`)
	f.must("localca.trust_install", `{"confirm":true}`)
	old := f.caCert()
	res := f.must("localca.rotate", `{}`)
	if res["trust_error"] != nil {
		t.Fatalf("trust error: %v", res["trust_error"])
	}
	if res["trust"].(map[string]any)["state"] != "trusted" {
		t.Errorf("a trusted CA must stay trusted after rotation: %v", res["trust"])
	}
	cur := f.caCert()
	if string(cur.Raw) == string(old.Raw) {
		t.Fatal("rotation kept the old CA")
	}
	bundle := f.h.Read(f.h.Env.M.Trust.Bundles[0])
	blk, _ := pem.Decode([]byte(bundle[strings.Index(bundle, "-----BEGIN"):]))
	if blk == nil || string(blk.Bytes) != string(cur.Raw) {
		t.Error("the bundle must hold the new CA only")
	}
}

func TestRotateReissuesAndArchives(t *testing.T) {
	f := setup(t, "debian")
	f.must("localca.create", `{}`)
	c := f.must("localca.issue", `{"names":["project.test","localhost"]}`)
	id := c["id"].(string)
	oldCA := f.caCert()
	res := f.must("localca.rotate", `{}`)
	if r, _ := res["reissued"].([]any); len(r) != 1 || r[0] != id {
		t.Fatalf("reissued %v", res["reissued"])
	}
	newCert := f.must("localca.cert", `{"id":"`+id+`"}`)
	now := f.h.Env.Now()
	if err := verify(t, f.caCert(), newCert["certificate"].(string), "project.test", now); err != nil {
		t.Errorf("reissued certificate must verify under the new CA: %v", err)
	}
	if err := verify(t, oldCA, newCert["certificate"].(string), "project.test", now); err == nil {
		t.Error("the reissued certificate must not verify under the old CA")
	}
	arch := filepath.Join(f.h.Base, f.h.Env.Cfg.StateDir, "localca", "archive")
	entries, _ := os.ReadDir(arch)
	if len(entries) != 1 {
		t.Fatalf("archive entries: %d", len(entries))
	}
	if info, err := os.Stat(filepath.Join(arch, entries[0].Name(), "ca.key.pem")); err != nil || info.Mode().Perm() != 0o600 {
		t.Error("the archived key must be root-only")
	}
}

func TestRevokeWritesCRLAndDeletesKey(t *testing.T) {
	f := setup(t, "debian")
	f.must("localca.create", `{}`)
	c := f.must("localca.issue", `{"names":["x.test"]}`)
	id, serial := c["id"].(string), c["serial"].(string)
	v := f.must("localca.revoke", `{"id":"`+id+`"}`)
	if v["status"] != "revoked" {
		t.Fatalf("status %v", v["status"])
	}
	_, keyPath, _ := LeafPaths(f.h.Env, id)
	if f.h.Exists(keyPath) {
		t.Error("a revoked certificate's key must be deleted")
	}
	crlPEM := f.must("localca.crl", "")["crl"].(string)
	blk, _ := pem.Decode([]byte(crlPEM))
	crl, err := x509.ParseRevocationList(blk.Bytes)
	if err != nil {
		t.Fatal(err)
	}
	if err := crl.CheckSignatureFrom(f.caCert()); err != nil {
		t.Errorf("CRL signature: %v", err)
	}
	found := false
	for _, e := range crl.RevokedCertificateEntries {
		if e.SerialNumber.Text(16) == serial {
			found = true
		}
	}
	if !found {
		t.Error("the serial is not on the CRL")
	}
	if _, err := f.call("localca.renew", `{"id":"`+id+`"}`); err == nil {
		t.Error("a revoked certificate must not be renewed")
	}
}

func TestRenewKeepsIDAndChangesKey(t *testing.T) {
	f := setup(t, "debian")
	f.must("localca.create", `{}`)
	c := f.must("localca.issue", `{"names":["x.test"],"days":10}`)
	id := c["id"].(string)
	f.h.Env.Now = func() time.Time { return time.Date(2026, 9, 5, 12, 0, 0, 0, time.UTC) }
	r := f.must("localca.renew", `{"id":"`+id+`","days":200}`)
	if r["id"] != id || r["fingerprint"] == c["fingerprint"] || r["status"] != "valid" {
		t.Errorf("renew: %v", r)
	}
}

func TestExportImportRoundTrip(t *testing.T) {
	a := setup(t, "debian")
	a.must("localca.create", `{}`)
	certPEM := a.must("localca.export", "")["certificate"].(string)
	keyPEM, err := os.ReadFile(filepath.Join(a.h.Base, a.h.Env.Cfg.StateDir, "localca", "ca.key.pem"))
	if err != nil {
		t.Fatal(err)
	}
	b := setup(t, "rhel")
	j, _ := json.Marshal(map[string]any{"certificate": certPEM, "key": string(keyPEM)})
	st := b.must("localca.import", string(j))
	if st["exists"] != true {
		t.Fatal("import did not create the CA")
	}
	if string(b.caCert().Raw) != string(a.caCert().Raw) {
		t.Error("the imported CA differs")
	}
	if _, err := b.call("localca.import", string(j)); err == nil {
		t.Error("importing over an existing CA needs replace")
	}
	// A certificate from the imported CA verifies against the original.
	c := b.must("localca.issue", `{"names":["z.test"]}`)
	if err := verify(t, a.caCert(), c["certificate"].(string), "z.test", b.h.Env.Now()); err != nil {
		t.Errorf("imported CA output must verify under the original: %v", err)
	}
}

func TestImportValidation(t *testing.T) {
	f := setup(t, "debian")
	g := setup(t, "debian")
	g.must("localca.create", `{}`)
	goodCert := g.must("localca.export", "")["certificate"].(string)
	goodKey, _ := os.ReadFile(filepath.Join(g.h.Base, g.h.Env.Cfg.StateDir, "localca", "ca.key.pem"))
	other := setup(t, "debian")
	other.must("localca.create", `{}`)
	otherKey, _ := os.ReadFile(filepath.Join(other.h.Base, other.h.Env.Cfg.StateDir, "localca", "ca.key.pem"))
	leaf := g.must("localca.issue", `{"names":["l.test"]}`)["certificate"].(string)
	encrypted := "-----BEGIN ENCRYPTED PRIVATE KEY-----\nAAAA\n-----END ENCRYPTED PRIVATE KEY-----\n"
	cases := map[string][2]string{
		"key of another CA": {goodCert, string(otherKey)},
		"not a CA":          {leaf, string(goodKey)},
		"encrypted key":     {goodCert, encrypted},
		"garbage":           {"nope", "nope"},
	}
	for name, c := range cases {
		j, _ := json.Marshal(map[string]any{"certificate": c[0], "key": c[1]})
		if _, err := f.call("localca.import", string(j)); err == nil {
			t.Errorf("%s must be refused", name)
		}
	}
	f.h.Env.Now = func() time.Time { return time.Date(2060, 1, 1, 0, 0, 0, 0, time.UTC) }
	j, _ := json.Marshal(map[string]any{"certificate": goodCert, "key": string(goodKey)})
	if _, err := f.call("localca.import", string(j)); err == nil {
		t.Error("an expired CA must be refused")
	}
}

func TestDestroyNeedsConfirmAndRemovesTrust(t *testing.T) {
	f := setup(t, "rhel")
	f.must("localca.create", `{}`)
	f.must("localca.trust_install", `{"confirm":true}`)
	if _, err := f.call("localca.destroy", `{}`); err == nil {
		t.Fatal("destroy needs confirmation")
	}
	f.must("localca.destroy", `{"confirm":"delete"}`)
	if f.h.Exists(f.h.Env.M.Trust.AnchorFile) {
		t.Error("the anchor must be removed")
	}
	if f.must("localca.status", "")["exists"] != false {
		t.Error("the CA must be gone")
	}
	if _, err := os.Stat(filepath.Join(f.h.Base, f.h.Env.Cfg.StateDir, "localca", "ca.key.pem")); err == nil {
		t.Error("the CA key must be deleted")
	}
}

func TestCertDeleteRemovesKey(t *testing.T) {
	f := setup(t, "debian")
	f.must("localca.create", `{}`)
	id := f.must("localca.issue", `{"names":["d.test"]}`)["id"].(string)
	_, keyPath, err := LeafPaths(f.h.Env, id)
	if err != nil || !f.h.Exists(keyPath) {
		t.Fatal("key missing before delete")
	}
	f.must("localca.cert_delete", `{"id":"`+id+`"}`)
	if f.h.Exists(keyPath) {
		t.Error("key not deleted")
	}
	if _, err := f.call("localca.cert_delete", `{"id":"../../etc"}`); err == nil {
		t.Error("a path as id must be refused")
	}
}

func TestStatusListsManualStepsAndPlatform(t *testing.T) {
	f := setup(t, "rhel")
	st := f.must("localca.status", "")
	if st["exists"] != false {
		t.Error("no CA yet")
	}
	if m, _ := st["manual"].([]any); len(m) < 5 {
		t.Errorf("manual steps: %v", st["manual"])
	}
	if tr := st["trust"].(map[string]any); !strings.Contains(tr["command"].(string), "update-ca-trust") {
		t.Errorf("rhel trust command: %v", tr)
	}
}

func TestWritePolicyAllowsOnlyTheAnchorFile(t *testing.T) {
	f := setup(t, "debian")
	p := f.h.Env.Writer.Policy
	anchor := f.h.Env.M.Trust.AnchorFile
	if !p.Allows(anchor) {
		t.Errorf("the anchor file %s must be writable", anchor)
	}
	for _, other := range []string{"/usr/local/share/ca-certificates/evil.crt", "/etc/ssl/certs/ca-certificates.crt", "/etc/pki/ca-trust/source/anchors/evil.crt"} {
		if p.Allows(other) {
			t.Errorf("%s must not be writable", other)
		}
	}
}

// A file NimVor did not put in the trust store is never overwritten or
// removed, even at NimVor's own path.
func TestForeignAnchorFileIsLeftAlone(t *testing.T) {
	for _, family := range []string{"debian", "rhel"} {
		f := setup(t, family)
		f.must("localca.create", `{}`)
		anchor := filepath.Join(f.h.Base, f.h.Env.M.Trust.AnchorFile)
		foreign, _, _, err := NewRoot(f.h.Env.Now(), CAParams{Unrestricted: true})
		if err != nil {
			t.Fatal(err)
		}
		os.WriteFile(anchor, foreign, 0o644)
		if _, err := f.call("localca.trust_install", `{"confirm":true}`); err == nil {
			t.Fatalf("%s: install must refuse to overwrite a foreign certificate", family)
		}
		if _, err := f.call("localca.trust_remove", ``); err == nil {
			t.Fatalf("%s: remove must refuse to delete a foreign certificate", family)
		}
		if b, _ := os.ReadFile(anchor); string(b) != string(foreign) {
			t.Fatalf("%s: the foreign file was changed", family)
		}
		if len(f.runs) != 0 {
			t.Fatalf("%s: the trust tool must not run: %v", family, f.runs)
		}
	}
}

// The CA NimVor installed earlier is replaced by a new one, but only because
// NimVor recorded having installed it.
func TestOwnedAnchorSurvivesMetadataOfRotation(t *testing.T) {
	f := setup(t, "debian")
	f.must("localca.create", `{}`)
	f.must("localca.trust_install", `{"confirm":true}`)
	f.must("localca.rotate", `{}`)
	f.must("localca.rotate", `{}`)
	if st := f.must("localca.status", "")["trust"].(map[string]any); st["state"] != "trusted" {
		t.Fatalf("after two rotations: %v", st)
	}
}

func TestInstallForAWebsite(t *testing.T) {
	f := setup(t, "debian")
	f.must("localca.create", `{}`)
	id := f.must("localca.issue", `{"names":["shop.test"]}`)["id"].(string)
	res := f.must("localca.install", `{"id":"`+id+`","domain":"shop.test"}`)
	for _, k := range []string{"cert_file", "key_file"} {
		p, _ := res[k].(string)
		if p == "" || !f.h.Env.Root.Exists(p) {
			t.Fatalf("%s was not written: %v", k, res)
		}
	}
	if _, ok := res["private_key"]; ok {
		t.Error("the private key must not be returned")
	}
	for _, bad := range []string{`{"id":"` + id + `","domain":"other.test"}`, `{"id":"../x","domain":"shop.test"}`, `{"id":"` + id + `","domain":"../etc"}`} {
		if _, err := f.call("localca.install", bad); err == nil {
			t.Errorf("accepted %s", bad)
		}
	}
}
