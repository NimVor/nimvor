package sslmgr

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

const testToken = "cf-token-0123456789abcdefghij"

// cloudflareStub answers the few calls a challenge makes, for the zone example.test.
func cloudflareStub(t *testing.T) *[]string {
	t.Helper()
	var mu sync.Mutex
	var log []string
	ok := func(w http.ResponseWriter, result any) {
		b, _ := json.Marshal(result)
		w.Write([]byte(`{"success":true,"errors":[],"result":` + string(b) + `}`))
	}
	mux := http.NewServeMux()
	mux.HandleFunc("/user/tokens/verify", func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "Bearer "+testToken {
			w.Write([]byte(`{"success":false,"errors":[{"code":1000,"message":"Invalid API Token"}],"result":null}`))
			return
		}
		ok(w, map[string]string{"status": "active"})
	})
	mux.HandleFunc("/zones", func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Query().Get("name") == "example.test" {
			ok(w, []map[string]string{{"id": "z1", "name": "example.test"}})
			return
		}
		ok(w, []any{})
	})
	mux.HandleFunc("/zones/z1/dns_records", func(w http.ResponseWriter, r *http.Request) {
		mu.Lock()
		defer mu.Unlock()
		if r.Method == http.MethodPost {
			var in map[string]any
			json.NewDecoder(r.Body).Decode(&in)
			log = append(log, "add "+in["name"].(string)+" "+in["content"].(string))
			ok(w, map[string]string{"id": "r1"})
			return
		}
		ok(w, []map[string]string{{"id": "r1", "content": "challenge-value-1"}})
	})
	mux.HandleFunc("/zones/z1/dns_records/r1", func(w http.ResponseWriter, r *http.Request) {
		mu.Lock()
		defer mu.Unlock()
		log = append(log, "delete r1")
		ok(w, map[string]string{"id": "r1"})
	})
	srv := httptest.NewServer(mux)
	old, oldWait := cloudflareBase, propagationWait["cloudflare"]
	cloudflareBase, propagationWait["cloudflare"] = srv.URL, time.Millisecond
	t.Cleanup(func() { srv.Close(); cloudflareBase, propagationWait["cloudflare"] = old, oldWait })
	return &log
}

func wcall(t *testing.T, r *actions.Registry, name, params string) (any, error) {
	t.Helper()
	a, err := r.Lookup(name)
	if err != nil {
		t.Fatal(err)
	}
	return a.Handler(context.Background(), json.RawMessage(params))
}

func TestAWildcardCertificateIsIssuedWithTheDNSChallengeAndRemembersWhichDNS(t *testing.T) {
	h := testhost.New(t)
	agentExe = func() (string, error) { return "/usr/local/bin/nimvor-agent", nil }
	defer func() { agentExe = os.Executable }()
	cloudflareStub(t)
	r := actions.NewRegistry(true)
	Register(r, h.Env)

	// No token yet: nothing is asked of the certificate authority.
	if _, err := wcall(t, r, "ssl.wildcard_issue", `{"cert_name":"example.test","dns":"cloudflare"}`); err == nil || !strings.Contains(err.Error(), "Cloudflare is not connected") {
		t.Fatalf("without a token: %v", err)
	}
	if h.Runner.Called("certbot") {
		t.Fatal("certbot ran without a usable DNS")
	}
	if _, err := wcall(t, r, "ssl.dns_credentials", `{"provider":"cloudflare","token":"`+testToken+`","domain":"example.test"}`); err != nil {
		t.Fatal(err)
	}
	if info, err := os.Stat(filepath.Join(h.Base, cfTokenPath(h.Env, "example.test"))); err != nil || info.Mode().Perm() != 0o600 {
		t.Errorf("the token file must be private to root: %v %v", info, err)
	}
	if _, err := wcall(t, r, "ssl.dns_credentials", `{"provider":"cloudflare","token":"`+testToken+`","domain":"not-mine.test"}`); err == nil {
		t.Error("a token that cannot see the domain's zone was stored")
	}
	if _, err := wcall(t, r, "ssl.dns_credentials", `{"provider":"cloudflare","token":"`+testToken+`"}`); err == nil {
		t.Error("a token without a domain was stored")
	}
	if p, _ := os.Stat(filepath.Join(h.Base, cfTokenPath(h.Env, "not-mine.test"))); p != nil {
		t.Error("a refused token left a file behind")
	}

	if _, err := wcall(t, r, "ssl.wildcard_issue", `{"cert_name":"example.test","dns":"cloudflare","email":"ops@nimvor.com"}`); err != nil {
		t.Fatal(err)
	}
	want := "certbot certonly --manual --preferred-challenges dns --manual-auth-hook " + filepath.Join(h.Env.Cfg.StateDir, "acme-dns-hook.sh") + " auth --manual-cleanup-hook " + filepath.Join(h.Env.Cfg.StateDir, "acme-dns-hook.sh") + " cleanup --cert-name example.test --non-interactive --agree-tos --keep-until-expiring --expand --no-eff-email --email ops@nimvor.com -d example.test -d *.example.test"
	if !h.Runner.Called(want) {
		t.Fatalf("certbot was not asked as expected; calls: %v", h.Runner.Calls)
	}
	script := h.Read(strings.TrimPrefix(acmeHookPath(h.Env), h.Base))
	if !strings.Contains(script, "exec /usr/local/bin/nimvor-agent acme-dns-hook \"$@\"") {
		t.Errorf("hook script:\n%s", script)
	}
	if p, ok := dnsFor(h.Env, "example.test"); !ok || p != "cloudflare" {
		t.Errorf("the DNS choice was not kept for renewals: %q %v", p, ok)
	}
	if p, ok := dnsFor(h.Env, "shop.eu.example.test"); !ok || p != "cloudflare" {
		t.Errorf("a subdomain follows its parent's choice: %q %v", p, ok)
	}
	for _, bad := range []string{`{"cert_name":"example.test","dns":"route53"}`, `{"cert_name":"nodots","dns":"cloudflare"}`, `{"cert_name":"example.test","dns":"cloudflare","email":"a@b.c --staging"}`} {
		if _, err := wcall(t, r, "ssl.wildcard_issue", bad); err == nil {
			t.Errorf("accepted %s", bad)
		}
	}
}

func TestAFailedWildcardIssueForgetsTheDNSChoiceOfACertificateThatDoesNotExist(t *testing.T) {
	h := testhost.New(t)
	agentExe = func() (string, error) { return "/usr/local/bin/nimvor-agent", nil }
	defer func() { agentExe = os.Executable }()
	cloudflareStub(t)
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	wcall(t, r, "ssl.dns_credentials", `{"provider":"cloudflare","token":"`+testToken+`","domain":"example.test"}`)
	h.Fail["certbot certonly --manual"] = "Some challenges have failed."
	if _, err := wcall(t, r, "ssl.wildcard_issue", `{"cert_name":"example.test","dns":"cloudflare"}`); err == nil {
		t.Fatal("a failed certbot run was reported as success")
	}
	if _, ok := dnsFor(h.Env, "example.test"); ok {
		t.Error("the DNS choice was kept for a certificate that was never issued")
	}
	// ...and then a challenge for it is refused: the hook cannot be used to write DNS records for any domain.
	if _, err := wcall(t, r, "ssl.dns_challenge", `{"op":"add","domain":"example.test","validation":"challenge-value-1"}`); err == nil || !strings.Contains(err.Error(), "No wildcard certificate was set up") {
		t.Errorf("a challenge for an unset-up domain: %v", err)
	}
}

func TestTheChallengeHookWritesAndRemovesTheRecordAtCloudflareAndOnlyForSetUpDomains(t *testing.T) {
	h := testhost.New(t)
	agentExe = func() (string, error) { return "/usr/local/bin/nimvor-agent", nil }
	defer func() { agentExe = os.Executable }()
	log := cloudflareStub(t)
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	wcall(t, r, "ssl.dns_credentials", `{"provider":"cloudflare","token":"`+testToken+`","domain":"example.test"}`)
	if _, err := wcall(t, r, "ssl.wildcard_issue", `{"cert_name":"example.test","dns":"cloudflare"}`); err != nil {
		t.Fatal(err)
	}
	if _, err := wcall(t, r, "ssl.dns_challenge", `{"op":"add","domain":"example.test","validation":"challenge-value-1"}`); err != nil {
		t.Fatal(err)
	}
	if _, err := wcall(t, r, "ssl.dns_challenge", `{"op":"remove","domain":"example.test","validation":"challenge-value-1"}`); err != nil {
		t.Fatal(err)
	}
	if strings.Join(*log, "|") != "add _acme-challenge.example.test challenge-value-1|delete r1" {
		t.Errorf("Cloudflare calls: %v", *log)
	}
	for _, bad := range []string{`{"op":"add","domain":"other.test","validation":"challenge-value-1"}`, `{"op":"add","domain":"example.test","validation":"a b"}`, `{"op":"flip","domain":"example.test","validation":"challenge-value-1"}`, `{"op":"add","domain":"example.test","validation":""}`} {
		if _, err := wcall(t, r, "ssl.dns_challenge", bad); err == nil {
			t.Errorf("accepted %s", bad)
		}
	}
	if n := len(*log); n != 2 {
		t.Errorf("a refused request still reached Cloudflare (%d calls)", n)
	}
}

func TestAWildcardOnNimVorsOwnDNSNeedsTheZoneToBeServedHere(t *testing.T) {
	h := testhost.New(t)
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	if _, err := wcall(t, r, "ssl.wildcard_issue", `{"cert_name":"example.test","dns":"local"}`); err == nil || !strings.Contains(err.Error(), "does not serve a zone for example.test") {
		t.Fatalf("got %v", err)
	}
	if h.Runner.Called("certbot") {
		t.Error("certbot ran although no zone is served here")
	}
}
