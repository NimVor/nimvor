//go:build realhost

package localca

import (
	"context"
	"crypto/sha256"
	"crypto/tls"
	"crypto/x509"
	"encoding/hex"
	"encoding/json"
	"encoding/pem"
	"fmt"
	"io"
	"log/slog"
	"net"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"sort"
	"strings"
	"syscall"
	"testing"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/config"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/filesystem"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/jobs"
	"github.com/NimVor/nimvor/agent/internal/platform"
)

// flakyRunner delegates to the real runner but can make the trust tool fail
// or "succeed" without doing anything, to prove the rollback on a real file
// system. Everything else (the file writes, the bundle reads) is real.
type flakyRunner struct {
	execx.Runner
	mode string // "", "fail" or "swallow"
	cmd  string
}

func (f *flakyRunner) Run(ctx context.Context, id string, args ...string) ([]byte, error) {
	return f.RunWith(ctx, id, execx.Opts{}, args...)
}

func (f *flakyRunner) RunWith(ctx context.Context, id string, o execx.Opts, args ...string) ([]byte, error) {
	if id == f.cmd && f.mode == "fail" {
		return []byte("simulated failure"), fmt.Errorf("exit status 1")
	}
	if id == f.cmd && f.mode == "swallow" {
		return nil, nil
	}
	return f.Runner.RunWith(ctx, id, o, args...)
}

type realFx struct {
	t    *testing.T
	env  *host.Env
	r    *actions.Registry
	run  *flakyRunner
	base string
}

func (f *realFx) call(name, params string) (map[string]any, error) {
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

func (f *realFx) must(name, params string) map[string]any {
	f.t.Helper()
	m, err := f.call(name, params)
	if err != nil {
		f.t.Fatalf("%s: %v", name, err)
	}
	return m
}

func (f *realFx) trustState() map[string]any {
	return f.must("localca.status", "")["trust"].(map[string]any)
}

// bundleFingerprints lists the certificates in the system bundle.
func bundleFingerprints(t *testing.T, env *host.Env) map[string]bool {
	t.Helper()
	out := map[string]bool{}
	for _, p := range env.M.Trust.Bundles {
		b, err := os.ReadFile(p)
		if err != nil {
			continue
		}
		for {
			var blk *pem.Block
			blk, b = pem.Decode(b)
			if blk == nil {
				break
			}
			if blk.Type == "CERTIFICATE" {
				sum := sha256.Sum256(blk.Bytes)
				out[hex.EncodeToString(sum[:])] = true
			}
		}
		return out
	}
	t.Fatalf("no system bundle among %v", env.M.Trust.Bundles)
	return nil
}

func fp(c *x509.Certificate) string {
	sum := sha256.Sum256(c.Raw)
	return hex.EncodeToString(sum[:])
}

// hashTree fingerprints a folder (names, modes, contents); "" when absent.
func hashTree(root string) string {
	if _, err := os.Stat(root); err != nil {
		return ""
	}
	h := sha256.New()
	var paths []string
	filepath.Walk(root, func(p string, info os.FileInfo, err error) error {
		if err == nil && info.Mode().IsRegular() {
			paths = append(paths, p)
		}
		return nil
	})
	sort.Strings(paths)
	for _, p := range paths {
		info, _ := os.Stat(p)
		b, _ := os.ReadFile(p)
		fmt.Fprintf(h, "%s %o %d\n", p, info.Mode().Perm(), len(b))
		h.Write(b)
	}
	return hex.EncodeToString(h.Sum(nil))
}

// tlsServer serves the issued certificate (read from disk on every
// handshake, so renewals and rotations are picked up) over IPv4 and IPv6
// loopback. It returns the addresses it listens on.
func tlsServer(t *testing.T, env *host.Env, certID string) (v4, v6 string) {
	t.Helper()
	certPath, keyPath, err := LeafPaths(env, certID)
	if err != nil {
		t.Fatal(err)
	}
	cfg := &tls.Config{GetCertificate: func(*tls.ClientHelloInfo) (*tls.Certificate, error) {
		c, err := tls.LoadX509KeyPair(certPath, keyPath)
		return &c, err
	}}
	srv := &http.Server{Handler: http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { io.WriteString(w, "nimvor-ok") })}
	l4, err := tls.Listen("tcp", "127.0.0.1:0", cfg)
	if err != nil {
		t.Fatal(err)
	}
	go srv.Serve(l4)
	t.Cleanup(func() { srv.Close() })
	v4 = l4.Addr().String()
	if l6, err := tls.Listen("tcp", "[::1]:0", cfg); err == nil {
		go srv.Serve(l6)
		v6 = l6.Addr().String()
	} else {
		t.Logf("IPv6 loopback not available on this host: %v", err)
	}
	return v4, v6
}

// goVerifies connects with the system bundle as read from disk right now.
func goVerifies(env *host.Env, addr, serverName string) error {
	pool := x509.NewCertPool()
	for _, p := range env.M.Trust.Bundles {
		if b, err := os.ReadFile(p); err == nil {
			pool.AppendCertsFromPEM(b)
			break
		}
	}
	conn, err := tls.DialWithDialer(&net.Dialer{Timeout: 5 * time.Second}, "tcp", addr, &tls.Config{RootCAs: pool, ServerName: serverName})
	if err != nil {
		return err
	}
	conn.Close()
	return nil
}

// opensslVerifies asks the system's own openssl, which reads the system store
// by itself.
func opensslVerifies(addr, name string) (bool, string) {
	if _, err := exec.LookPath("openssl"); err != nil {
		return false, "openssl not installed"
	}
	flag := "-verify_hostname"
	if net.ParseIP(name) != nil {
		flag = "-verify_ip"
	}
	cmd := exec.Command("openssl", "s_client", "-connect", addr, "-servername", name, flag, name, "-verify_return_error")
	cmd.Stdin = strings.NewReader("")
	out, err := cmd.CombinedOutput()
	s := string(out)
	return err == nil && (strings.Contains(s, "Verification: OK") || strings.Contains(s, "Verify return code: 0 (ok)")), s
}

// curlVerifies asks the system's curl, which reads the system store itself.
func curlVerifies(addr, name string) (ok bool, installed bool, out string) {
	if _, err := exec.LookPath("curl"); err != nil {
		return false, false, "curl not installed"
	}
	host, port, _ := net.SplitHostPort(addr)
	url := "https://" + name + ":" + port + "/"
	if strings.Contains(name, ":") {
		url = "https://[" + name + "]:" + port + "/"
	}
	b, err := exec.Command("curl", "-sS", "--noproxy", "*", "-m", "10", "--resolve", name+":"+port+":"+host, url).CombinedOutput()
	if strings.Contains(name, ":") || net.ParseIP(name) != nil {
		b, err = exec.Command("curl", "-sS", "--noproxy", "*", "-m", "10", url).CombinedOutput()
	}
	return err == nil && strings.Contains(string(b), "nimvor-ok"), true, string(b)
}

// expect checks every consumer (Go, openssl, curl) for one name.
func expect(t *testing.T, env *host.Env, addr, name string, want bool, label string) {
	t.Helper()
	if err := goVerifies(env, addr, name); (err == nil) != want {
		t.Errorf("%s: Go TLS client for %s: verified=%v, want %v (%v)", label, name, err == nil, want, err)
	}
	if ok, out := opensslVerifies(addr, name); out != "openssl not installed" && ok != want {
		t.Errorf("%s: openssl for %s: verified=%v, want %v\n%s", label, name, ok, want, trim(out))
	}
	if ok, installed, out := curlVerifies(addr, name); installed && ok != want {
		t.Errorf("%s: curl for %s: verified=%v, want %v\n%s", label, name, ok, want, trim(out))
	}
}

func trim(s string) string {
	if len(s) > 600 {
		return s[:600]
	}
	return s
}

func TestRealHostLocalCA(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("needs root")
	}
	root := filesystem.Host()
	cfg := config.Default()
	cfg.StateDir = t.TempDir()
	cfg.AllowWriteActions = true
	log := slog.New(slog.NewTextHandler(io.Discard, nil))
	jm, _ := jobs.NewManager(t.TempDir(), 1, time.Minute, log)
	plat := platform.Detect(root)
	run := &flakyRunner{Runner: execx.NewSystemRunner(2 * time.Minute)}
	env := host.New(cfg, root, plat, run, jm, log)
	run.cmd = env.M.Trust.UpdateCommand
	r := actions.NewRegistry(true)
	Register(r, env)
	f := &realFx{t: t, env: env, r: r, run: run}
	info := plat.Info()
	t.Logf("host: %s %s (%s family) arch=%s trust=%s", info.ID, info.VersionID, info.Family, info.Arch, env.M.Trust.Name)

	// The distribution's tool may be missing on a minimal image: that must be
	// reported, and nothing may be written.
	if !env.Runner.Available(env.M.Trust.UpdateCommand) {
		if st := f.trustState(); st["state"] != "no_ca" {
			t.Fatalf("state %v", st)
		}
		f.must("localca.create", `{}`)
		if st := f.trustState(); st["state"] != "tool_missing" {
			t.Fatalf("without %s the state must be tool_missing: %v", env.M.Trust.UpdateCommand, st)
		}
		if _, err := f.call("localca.trust_install", `{"confirm":true}`); err == nil {
			t.Fatal("install must fail without the tool")
		}
		if _, err := os.Stat(env.M.Trust.AnchorFile); err == nil {
			t.Fatal("nothing may be written when the tool is missing")
		}
		f.must("localca.destroy", `{"confirm":"delete"}`)
		return
	}
	anchorDir := filepath.Dir(env.M.Trust.AnchorFile)
	if _, err := os.Stat(anchorDir); err != nil {
		t.Fatalf("anchors folder %s missing although the tool exists", anchorDir)
	}

	// Public SSL data that must stay untouched by every step below.
	protected := []string{"/etc/letsencrypt", "/etc/nginx", "/etc/ssl/private", "/etc/pki/tls/private"}
	before := map[string]string{}
	for _, p := range protected {
		before[p] = hashTree(p)
	}

	// An unrelated, pre-existing trust entry (as an administrator might have).
	otherPEM, _, otherCert, err := NewRoot(time.Now(), CAParams{Unrestricted: true})
	if err != nil {
		t.Fatal(err)
	}
	other := filepath.Join(anchorDir, "zz-unrelated-test-ca.crt")
	if err := os.WriteFile(other, otherPEM, 0o644); err != nil {
		t.Fatal(err)
	}
	updateArgs := env.M.Trust.UpdateArgs
	cleanup := func() {
		os.Remove(other)
		os.Remove(env.M.Trust.AnchorFile)
		exec.Command(env.M.Trust.UpdateCommand, env.M.Trust.RemoveArgs...).Run()
	}
	t.Cleanup(cleanup)
	if out, err := exec.Command(env.M.Trust.UpdateCommand, updateArgs...).CombinedOutput(); err != nil {
		t.Fatalf("%s: %v %s", env.M.Trust.UpdateCommand, err, out)
	}
	baseline := bundleFingerprints(t, env)
	if !baseline[fp(otherCert)] {
		t.Fatal("the unrelated test CA did not reach the system bundle")
	}

	// 1. Create: key private, nothing trusted yet.
	f.must("localca.create", `{}`)
	keyFile := filepath.Join(cfg.StateDir, "localca", "ca.key.pem")
	st, err := os.Stat(keyFile)
	if err != nil || st.Mode().Perm() != 0o600 || st.Sys().(*syscall.Stat_t).Uid != 0 {
		t.Fatalf("CA key must be root-owned 0600: %v %v", st, err)
	}
	if ts := f.trustState(); ts["state"] != "not_installed" {
		t.Fatalf("a new CA must not be trusted: %v", ts)
	}

	// 2. Issue for localhost, loopback addresses and local domains.
	names := []string{"localhost", "127.0.0.1", "::1", "project.test", "api.project.test", "*.shop.test"}
	nj, _ := json.Marshal(map[string]any{"names": names, "days": 90})
	cert := f.must("localca.issue", string(nj))
	id := cert["id"].(string)
	certPath, keyPath, _ := LeafPaths(env, id)
	if st, err := os.Stat(keyPath); err != nil || st.Mode().Perm() != 0o600 {
		t.Fatalf("leaf key must be 0600: %v %v", st, err)
	}
	_ = certPath
	v4, v6 := tlsServer(t, env, id)
	checks := []struct{ name, addr string }{{"localhost", v4}, {"127.0.0.1", v4}, {"project.test", v4}, {"api.project.test", v4}, {"admin.shop.test", v4}}
	if v6 != "" {
		checks = append(checks, struct{ name, addr string }{"::1", v6})
	}

	// 3. Before trust, no consumer accepts it, and a self-signed look-alike is no different.
	for _, c := range checks {
		expect(t, env, c.addr, c.name, false, "before trust")
	}

	// 4. Trust: needs confirmation; after it every system consumer accepts it.
	if _, err := f.call("localca.trust_install", `{}`); err == nil {
		t.Fatal("install without confirmation must be refused")
	}
	f.must("localca.trust_install", `{"confirm":true}`)
	if ts := f.trustState(); ts["state"] != "trusted" || ts["managed"] != true {
		t.Fatalf("after install: %v", ts)
	}
	for _, c := range checks {
		expect(t, env, c.addr, c.name, true, "after trust")
	}
	expect(t, env, v4, "other.test", false, "name not in the certificate")
	expect(t, env, v4, "example.com", false, "public name")
	if bf := bundleFingerprints(t, env); !bf[fp(otherCert)] {
		t.Fatal("the pre-existing unrelated trust entry disappeared on install")
	}
	// Installing twice changes nothing.
	f.must("localca.trust_install", `{"confirm":true}`)

	// 5. Renew keeps working under the same CA.
	oldFP := cert["fingerprint"]
	renewed := f.must("localca.renew", `{"id":"`+id+`"}`)
	if renewed["fingerprint"] == oldFP {
		t.Fatal("renew did not change the certificate")
	}
	for _, c := range checks {
		expect(t, env, c.addr, c.name, true, "after renew")
	}

	// 6. Replace the CA: the old CA leaves the bundle, the new one is
	// trusted, the reissued certificate verifies and the old one does not.
	oldCA := f.mustCA()
	oldLeafPEM := f.must("localca.cert", `{"id":"`+id+`"}`)["certificate"].(string)
	res := f.must("localca.rotate", `{}`)
	if res["trust_error"] != nil {
		t.Fatalf("rotate: trust error %v", res["trust_error"])
	}
	newCA := f.mustCA()
	if fp(newCA) == fp(oldCA) {
		t.Fatal("rotate kept the old CA")
	}
	bf := bundleFingerprints(t, env)
	if bf[fp(oldCA)] || !bf[fp(newCA)] || !bf[fp(otherCert)] {
		t.Fatalf("bundle after rotate: old=%v new=%v unrelated=%v", bf[fp(oldCA)], bf[fp(newCA)], bf[fp(otherCert)])
	}
	for _, c := range checks {
		expect(t, env, c.addr, c.name, true, "after rotate")
	}
	// The system's openssl checks every name in the certificate against the
	// system store without a socket, so ::1 is covered even where the host has
	// no IPv6 loopback.
	if _, err := exec.LookPath("openssl"); err == nil {
		certFile, _, _ := LeafPaths(env, id)
		for _, n := range []string{"localhost", "127.0.0.1", "::1", "project.test", "api.project.test", "any.shop.test"} {
			flag := "-verify_hostname"
			if net.ParseIP(n) != nil {
				flag = "-verify_ip"
			}
			out, err := exec.Command("openssl", "verify", flag, n, certFile).CombinedOutput()
			if err != nil || !strings.Contains(string(out), "OK") {
				t.Errorf("openssl verify %s: %v %s", n, err, trim(string(out)))
			}
		}
		if out, err := exec.Command("openssl", "verify", "-verify_hostname", "evil.test", certFile).CombinedOutput(); err == nil {
			t.Errorf("openssl accepted a name that is not in the certificate: %s", out)
		}
	}
	oldLeaf, _ := ParseCertPEM([]byte(oldLeafPEM))
	pool := x509.NewCertPool()
	pool.AddCert(newCA)
	if _, err := oldLeaf.Verify(x509.VerifyOptions{Roots: pool, DNSName: "project.test"}); err == nil {
		t.Error("a certificate from before the rotation must not verify under the new CA")
	}

	// 7. Revoke: CRL signed, key removed.
	f.must("localca.revoke", `{"id":"`+id+`"}`)
	if _, err := os.Stat(keyPath); err == nil {
		t.Error("the revoked certificate's key must be deleted")
	}
	crlPEM := f.must("localca.crl", "")["crl"].(string)
	blk, _ := pem.Decode([]byte(crlPEM))
	if crl, err := x509.ParseRevocationList(blk.Bytes); err != nil || crl.CheckSignatureFrom(newCA) != nil || len(crl.RevokedCertificateEntries) != 1 {
		t.Errorf("CRL invalid: %v", err)
	}

	// 8. Removal: leaves the bundle, consumers refuse again, unrelated stays.
	id2 := f.must("localca.issue", `{"names":["project.test","localhost","127.0.0.1"]}`)["id"].(string)
	w4, _ := tlsServer(t, env, id2)
	expect(t, env, w4, "project.test", true, "second certificate while trusted")
	f.must("localca.trust_remove", ``)
	if _, err := os.Stat(env.M.Trust.AnchorFile); err == nil {
		t.Fatal("anchor file still present after removal")
	}
	bf = bundleFingerprints(t, env)
	if bf[fp(newCA)] || !bf[fp(otherCert)] {
		t.Fatalf("bundle after removal: ca=%v unrelated=%v", bf[fp(newCA)], bf[fp(otherCert)])
	}
	expect(t, env, w4, "project.test", false, "after trust removal")
	if ts := f.trustState(); ts["state"] != "not_installed" {
		t.Fatalf("state after removal: %v", ts)
	}

	// 9. Rollback on failure, on the real file system.
	snapshot := bundleFingerprints(t, env)
	for _, mode := range []string{"fail", "swallow"} {
		run.mode = mode
		if _, err := f.call("localca.trust_install", `{"confirm":true}`); err == nil {
			t.Fatalf("mode %s: install must fail", mode)
		}
		run.mode = ""
		if _, err := os.Stat(env.M.Trust.AnchorFile); err == nil {
			t.Errorf("mode %s: the anchor file must be removed again", mode)
		}
		if ts := f.trustState(); ts["trusted"] != false {
			t.Errorf("mode %s: must not be trusted: %v", mode, ts)
		}
		now := bundleFingerprints(t, env)
		if len(now) != len(snapshot) {
			t.Errorf("mode %s: bundle changed (%d -> %d certificates)", mode, len(snapshot), len(now))
		}
	}
	// A removal that fails leaves the CA in place and still trusted.
	f.must("localca.trust_install", `{"confirm":true}`)
	run.mode = "fail"
	if _, err := f.call("localca.trust_remove", ``); err == nil {
		t.Error("a failing removal must report the failure")
	}
	run.mode = ""
	if ts := f.trustState(); ts["state"] != "trusted" {
		t.Errorf("a failed removal must leave the CA as it was: %v", ts)
	}

	// 10. Destroy removes everything NimVor added and nothing else.
	f.must("localca.destroy", `{"confirm":"delete"}`)
	if _, err := os.Stat(env.M.Trust.AnchorFile); err == nil {
		t.Error("anchor survived destroy")
	}
	bf = bundleFingerprints(t, env)
	if bf[fp(newCA)] || !bf[fp(otherCert)] {
		t.Errorf("bundle after destroy: ca=%v unrelated=%v", bf[fp(newCA)], bf[fp(otherCert)])
	}
	if _, err := os.Stat(filepath.Join(cfg.StateDir, "localca", "ca.key.pem")); err == nil {
		t.Error("CA key survived destroy")
	}

	// 10b. A certificate NimVor did not install, at NimVor's own path, is never
	// overwritten or removed.
	f.must("localca.create", `{}`)
	foreignPEM, _, foreignCert, _ := NewRoot(time.Now(), CAParams{Unrestricted: true})
	if err := os.WriteFile(env.M.Trust.AnchorFile, foreignPEM, 0o644); err != nil {
		t.Fatal(err)
	}
	if _, err := f.call("localca.trust_install", `{"confirm":true}`); err == nil {
		t.Error("install must refuse to overwrite a certificate NimVor did not install")
	}
	if _, err := f.call("localca.trust_remove", ``); err == nil {
		t.Error("remove must refuse to delete a certificate NimVor did not install")
	}
	if b, _ := os.ReadFile(env.M.Trust.AnchorFile); string(b) != string(foreignPEM) {
		t.Error("the foreign certificate file was changed")
	}
	_ = foreignCert
	os.Remove(env.M.Trust.AnchorFile)
	f.must("localca.destroy", `{"confirm":"delete"}`)

	// 11. Back to where we began.
	cleanup()
	after := bundleFingerprints(t, env)
	if len(after) != len(baseline)-1 {
		t.Errorf("bundle did not return to its original state: %d vs %d (expected %d)", len(after), len(baseline), len(baseline)-1)
	}
	for _, p := range protected {
		if got := hashTree(p); got != before[p] {
			t.Errorf("%s was modified", p)
		}
	}
}

func (f *realFx) mustCA() *x509.Certificate {
	f.t.Helper()
	c, err := ParseCertPEM([]byte(f.must("localca.export", "")["certificate"].(string)))
	if err != nil {
		f.t.Fatal(err)
	}
	return c
}
