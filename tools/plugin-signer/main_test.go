package main

import (
	"crypto/ed25519"
	"encoding/hex"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func do(t *testing.T, h http.Handler, method, target, host string, cookie string, body string, hdr map[string]string) *httptest.ResponseRecorder {
	t.Helper()
	r := httptest.NewRequest(method, target, strings.NewReader(body))
	r.Host = host
	if cookie != "" {
		r.AddCookie(&http.Cookie{Name: "nvs", Value: cookie})
	}
	for k, v := range hdr {
		r.Header.Set(k, v)
	}
	w := httptest.NewRecorder()
	h.ServeHTTP(w, r)
	return w
}

func TestOnlyThisBrowserSessionMayDriveTheSigner(t *testing.T) {
	a := newApp("")
	h := a.handler()
	js := map[string]string{"Content-Type": "application/json"}
	if w := do(t, h, "GET", "/", "127.0.0.1:1", "", "", nil); w.Code != 403 {
		t.Errorf("the page without the code: %d", w.Code)
	}
	if w := do(t, h, "GET", "/?t="+a.session, "127.0.0.1:1", "", "", nil); w.Code != 303 || !strings.Contains(w.Header().Get("Set-Cookie"), "HttpOnly") || !strings.Contains(w.Header().Get("Set-Cookie"), "SameSite=Strict") {
		t.Errorf("the code must set a strict cookie: %d %v", w.Code, w.Header())
	}
	if w := do(t, h, "GET", "/", "127.0.0.1:1", a.session, "", nil); w.Code != 200 || !strings.Contains(w.Body.String(), "NimVor plugin signer") {
		t.Errorf("the page with the cookie: %d", w.Code)
	}
	// DNS rebinding: a different host name pointing at this computer.
	if w := do(t, h, "GET", "/", "evil.example", a.session, "", nil); w.Code != 403 {
		t.Errorf("a foreign Host header must be refused: %d", w.Code)
	}
	if w := do(t, h, "GET", "/api/config", "127.0.0.1:1", "", "", nil); w.Code != 403 {
		t.Errorf("the API without the cookie: %d", w.Code)
	}
	if w := do(t, h, "POST", "/api/sign", "127.0.0.1:1", a.session, `{"confirm":"yes"}`, map[string]string{"Content-Type": "application/json", "Origin": "http://evil.example"}); w.Code != 403 {
		t.Errorf("a foreign Origin must be refused: %d", w.Code)
	}
	if w := do(t, h, "POST", "/api/sign", "127.0.0.1:1", a.session, `confirm=yes`, map[string]string{"Content-Type": "application/x-www-form-urlencoded"}); w.Code != 415 {
		t.Errorf("a form post must be refused: %d", w.Code)
	}
	if w := do(t, h, "POST", "/api/sign", "127.0.0.1:1", a.session, `{"confirm":"y"}`, js); w.Code != 400 {
		t.Errorf("signing without typing yes: %d", w.Code)
	}
	if w := do(t, h, "POST", "/api/sign", "127.0.0.1:1", a.session, `{"confirm":"yes"}`, js); w.Code != 400 || !strings.Contains(w.Body.String(), "Load the approved plugins first") {
		t.Errorf("signing before loading: %d %s", w.Code, w.Body.String())
	}
	csp := do(t, h, "GET", "/", "127.0.0.1:1", a.session, "", nil).Header().Get("Content-Security-Policy")
	if !strings.Contains(csp, "script-src 'self'") || strings.Contains(csp, "unsafe-inline") {
		t.Errorf("the page needs a strict CSP: %q", csp)
	}
}

func TestTheWindowLoadsChecksSignsAndRemembersOnlyTheSiteAndKeyPath(t *testing.T) {
	pub, priv, _ := ed25519.GenerateKey(nil)
	keyFile := filepath.Join(t.TempDir(), "k.secret")
	_ = os.WriteFile(keyFile, []byte(hex.EncodeToString(priv)+"\n"), 0o600)
	p, data := plugin(t, "hello", "1.0.0")
	site := newFakeSite(t, pub, []Plugin{p}, map[int][]byte{1: data})
	cfg := filepath.Join(t.TempDir(), "cfg", "settings.json")
	a := newApp(cfg)
	h := a.handler()
	js := map[string]string{"Content-Type": "application/json"}
	body := `{"site":"` + site.URL + `","token":"` + strings.Repeat("t", 40) + `","keyPath":"` + keyFile + `"}`
	w := do(t, h, "POST", "/api/load", "127.0.0.1:1", a.session, body, js)
	if w.Code != 200 || !strings.Contains(w.Body.String(), hex.EncodeToString(pub)) {
		t.Fatalf("load: %d %s", w.Code, w.Body.String())
	}
	if w := do(t, h, "GET", "/api/archive?p=hello@1.0.0", "127.0.0.1:1", a.session, "", nil); w.Code != 200 || w.Header().Get("Content-Disposition") == "" {
		t.Errorf("archive download: %d", w.Code)
	}
	if w := do(t, h, "GET", "/api/archive?p=../../etc/passwd", "127.0.0.1:1", a.session, "", nil); w.Code != 404 {
		t.Errorf("an unknown archive: %d", w.Code)
	}
	if w := do(t, h, "POST", "/api/sign", "127.0.0.1:1", a.session, `{"confirm":"yes"}`, js); w.Code != 200 || site.published == "" {
		t.Fatalf("sign: %d %s", w.Code, w.Body.String())
	}
	if !ed25519.Verify(pub, []byte(site.published), mustB64(t, site.sig)) {
		t.Error("the published signature does not verify")
	}
	saved, _ := os.ReadFile(cfg)
	if strings.Contains(string(saved), strings.Repeat("t", 40)) || strings.Contains(string(saved), hex.EncodeToString(priv)) {
		t.Errorf("the token or the key was written to disk: %s", saved)
	}
	if !strings.Contains(string(saved), keyFile) {
		t.Errorf("the key path should be remembered: %s", saved)
	}
	// Wrong key file and bad site are reported, nothing is loaded.
	if w := do(t, h, "POST", "/api/load", "127.0.0.1:1", a.session, `{"site":"http://nimvor.com","token":"`+strings.Repeat("t", 40)+`","keyPath":"`+keyFile+`"}`, js); w.Code != 400 {
		t.Errorf("a plain http site: %d", w.Code)
	}
	if w := do(t, h, "POST", "/api/load", "127.0.0.1:1", a.session, `{"site":"`+site.URL+`","token":"short","keyPath":"`+keyFile+`"}`, js); w.Code != 400 {
		t.Errorf("a short token: %d", w.Code)
	}
}
