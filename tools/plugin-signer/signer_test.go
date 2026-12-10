package main

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"crypto/ed25519"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

func tgz(t *testing.T, files map[string]string, extra ...tar.Header) []byte {
	t.Helper()
	var buf bytes.Buffer
	gz := gzip.NewWriter(&buf)
	tw := tar.NewWriter(gz)
	for n, c := range files {
		_ = tw.WriteHeader(&tar.Header{Name: n, Mode: 0o644, Size: int64(len(c)), Typeflag: tar.TypeReg})
		_, _ = tw.Write([]byte(c))
	}
	for _, h := range extra {
		h := h
		_ = tw.WriteHeader(&h)
	}
	_ = tw.Close()
	_ = gz.Close()
	return buf.Bytes()
}

func plugin(t *testing.T, name, version string) (Plugin, []byte) {
	t.Helper()
	data := tgz(t, map[string]string{name + "/plugin.json": fmt.Sprintf(`{"name":%q,"version":%q}`, name, version), name + "/plugin.php": "<?php"})
	sum := sha256.Sum256(data)
	p := Plugin{ID: 1, Name: name, Version: version, Title: "Hello", Description: "Says hello.", License: "Apache-2.0", Download: "https://nimvor.com/plugins/download/" + name + "-" + version + ".tar.gz", SHA256: hex.EncodeToString(sum[:]), Size: len(data)}
	p.Entry = json.RawMessage(fmt.Sprintf(`{"name":%q,"title":"Hello","version":%q,"description":"Says hello.","license":"Apache-2.0","download":%q,"sha256":%q,"size":%d}`, name, version, p.Download, p.SHA256, p.Size))
	return p, data
}

func TestKeyFileFormat(t *testing.T) {
	pub, priv, _ := ed25519.GenerateKey(nil)
	k, err := LoadKey([]byte(hex.EncodeToString(priv) + "\n"))
	if err != nil || !bytes.Equal(k.Public().(ed25519.PublicKey), pub) {
		t.Fatalf("a good key file was not read: %v", err)
	}
	for name, bad := range map[string]string{"empty": "", "short": "abcd", "not hex": strings.Repeat("zz", 64), "mismatch": hex.EncodeToString(append(priv[:32:32], make([]byte, 32)...))} {
		if _, err := LoadKey([]byte(bad)); err == nil {
			t.Errorf("%s: a bad key file was accepted", name)
		}
	}
}

func TestSiteAddress(t *testing.T) {
	for _, ok := range []string{"https://nimvor.com", "https://nimvor.com/", "http://127.0.0.1:8099", "", "http://localhost"} {
		if _, err := CleanSite(ok); err != nil {
			t.Errorf("%q refused: %v", ok, err)
		}
	}
	for _, bad := range []string{"http://nimvor.com", "ftp://x.test", "https://x.test/path", "javascript:alert(1)", "https://x.test@evil.test"} {
		if _, err := CleanSite(bad); err == nil {
			t.Errorf("%q accepted", bad)
		}
	}
}

func TestInspectRefusesWhatDoesNotMatchTheApproval(t *testing.T) {
	p, data := plugin(t, "hello", "1.0.0")
	if files, err := Inspect(p, 200, data); err != nil || len(files) != 2 {
		t.Fatalf("a good archive was refused: %v %v", files, err)
	}
	if _, err := Inspect(p, 404, data); err == nil {
		t.Error("an HTTP error was accepted")
	}
	if _, err := Inspect(p, 200, append(append([]byte{}, data...), 0)); err == nil {
		t.Error("a changed archive was accepted")
	}
	other, odata := plugin(t, "hello", "2.0.0")
	other.Version = "1.0.0" // approved as 1.0.0 but the file inside says 2.0.0
	if _, err := Inspect(other, 200, odata); err == nil {
		t.Error("a plugin.json that says another version was accepted")
	}
	link := tgz(t, map[string]string{"x/plugin.json": `{"name":"x","version":"1.0.0"}`}, tar.Header{Name: "x/evil", Typeflag: tar.TypeSymlink, Linkname: "/etc/passwd"})
	if _, _, err := ReadArchive(link); err == nil {
		t.Error("an archive with a link was accepted")
	}
	trav := tgz(t, map[string]string{"../x/plugin.json": "{}"})
	if _, _, err := ReadArchive(trav); err == nil {
		t.Error("an archive with .. was accepted")
	}
}

func TestVersionsCompareAsNumbers(t *testing.T) {
	if CompareVersions("1.10.0", "1.9.0") <= 0 || CompareVersions("1.0.0", "1.0.0") != 0 || CompareVersions("0.9.9", "1.0.0") >= 0 {
		t.Fatal("versions compared as text")
	}
}

// fakeSite is a stand-in for the plugin store: it checks the token, serves the approved list and archives, and verifies the posted signature.
type fakeSite struct {
	*httptest.Server
	pub       ed25519.PublicKey
	published string
	sig       string
}

func newFakeSite(t *testing.T, pub ed25519.PublicKey, plugins []Plugin, archives map[int][]byte) *fakeSite {
	f := &fakeSite{pub: pub}
	f.Server = httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "Bearer "+strings.Repeat("t", 40) {
			http.Error(w, "no", 403)
			return
		}
		switch {
		case r.URL.Path == "/api/v1/plugins/approved":
			_ = json.NewEncoder(w).Encode(map[string]any{"plugins": plugins})
		case strings.HasPrefix(r.URL.Path, "/api/v1/plugins/archive/"):
			var id int
			fmt.Sscanf(strings.TrimPrefix(r.URL.Path, "/api/v1/plugins/archive/"), "%d", &id)
			if a, ok := archives[id]; ok {
				_, _ = w.Write(a)
				return
			}
			http.NotFound(w, r)
		case r.URL.Path == "/api/v1/plugins/catalog" && r.Method == "POST":
			var in struct{ Catalog, Signature string }
			b, _ := io.ReadAll(r.Body)
			_ = json.Unmarshal(b, &in)
			sig, _ := base64.StdEncoding.DecodeString(in.Signature)
			if !ed25519.Verify(f.pub, []byte(in.Catalog), sig) {
				_ = json.NewEncoder(w).Encode(map[string]any{"ok": false, "problems": []string{"The signature does not match."}})
				return
			}
			f.published, f.sig = in.Catalog, in.Signature
			_ = json.NewEncoder(w).Encode(map[string]any{"ok": true})
		default:
			http.NotFound(w, r)
		}
	}))
	t.Cleanup(f.Close)
	return f
}

func TestLoadSignAndPublishEndToEnd(t *testing.T) {
	pub, priv, _ := ed25519.GenerateKey(nil)
	old, _ := plugin(t, "hello", "1.0.0")
	p, data := plugin(t, "hello", "1.1.0")
	p.ID = 2
	old.ID = 1
	site := newFakeSite(t, pub, []Plugin{old, p}, map[int][]byte{2: data})
	c := &Client{Site: site.URL, Token: strings.Repeat("t", 40)}
	list, err := c.Approved()
	if err != nil || len(list) != 1 || list[0].Version != "1.1.0" {
		t.Fatalf("only the newest version must be offered: %v %v", list, err)
	}
	cat, err := BuildCatalog(list)
	if err != nil || !strings.Contains(string(cat), `"download": "https://nimvor.com/plugins/download/hello-1.1.0.tar.gz"`) {
		t.Fatalf("catalog: %s %v", cat, err)
	}
	if err := c.Publish(cat, Sign(priv, cat)); err != nil || site.published != string(cat) {
		t.Fatalf("publish failed: %v", err)
	}
	// A signature from another key is refused by the site, and we say why.
	_, other, _ := ed25519.GenerateKey(nil)
	if err := c.Publish(cat, Sign(other, cat)); err == nil || !strings.Contains(err.Error(), "does not match") {
		t.Fatalf("a wrong signature must be reported: %v", err)
	}
	// A wrong token.
	bad := &Client{Site: site.URL, Token: strings.Repeat("x", 40)}
	if _, err := bad.Approved(); err == nil || !strings.Contains(err.Error(), "refused the signer token") {
		t.Fatalf("a wrong token must be reported: %v", err)
	}
}

func TestAnArchiveThatChangedOnTheSiteStopsEverything(t *testing.T) {
	pub, _, _ := ed25519.GenerateKey(nil)
	p, data := plugin(t, "hello", "1.0.0")
	data[len(data)-1] ^= 1
	site := newFakeSite(t, pub, []Plugin{p}, map[int][]byte{1: data})
	if _, err := (&Client{Site: site.URL, Token: strings.Repeat("t", 40)}).Approved(); err == nil || !strings.Contains(err.Error(), "does not match the approved checksum") {
		t.Fatalf("a changed archive must stop the run: %v", err)
	}
}

func mustB64(t *testing.T, s string) []byte {
	t.Helper()
	b, err := base64.StdEncoding.DecodeString(s)
	if err != nil {
		t.Fatal(err)
	}
	return b
}

func TestNoApprovedPluginsGivesAnEmptyListNotNull(t *testing.T) {
	pub, _, _ := ed25519.GenerateKey(nil)
	site := newFakeSite(t, pub, nil, nil)
	list, err := (&Client{Site: site.URL, Token: strings.Repeat("t", 40)}).Approved()
	if err != nil || list == nil || len(list) != 0 {
		t.Fatalf("want an empty, non-nil list: %v %v", list, err)
	}
	b, _ := json.Marshal(map[string]any{"plugins": list})
	if string(b) != `{"plugins":[]}` {
		t.Fatalf("encoded as %s", b)
	}
}

func TestTheSitesEntryIsCopiedIntoTheCatalogAsItIs(t *testing.T) {
	p, _ := plugin(t, "hello", "1.0.0")
	p.Entry = json.RawMessage(`{"name":"hello","version":"1.0.0","sha256":"` + p.SHA256 + `","price_usd":19.5,"category":"security","auth_fields":[{"name":"license_key","label":"Licence key","type":"password","required":true,"help":""}],"future_field":["x"]}`)
	cat, err := BuildCatalog([]Checked{{Plugin: p}})
	if err != nil {
		t.Fatal(err)
	}
	var d struct {
		Plugins []map[string]any `json:"plugins"`
	}
	if err := json.Unmarshal(cat, &d); err != nil || len(d.Plugins) != 1 {
		t.Fatalf("catalog: %s %v", cat, err)
	}
	e := d.Plugins[0]
	if e["price_usd"].(float64) != 19.5 || e["category"] != "security" || e["future_field"] == nil || e["auth_fields"] == nil {
		t.Fatalf("the entry was not copied whole: %v", e)
	}
	// A whole-number price stays a whole number (the site compares numbers, but the bytes should be the site's).
	p.Entry = json.RawMessage(`{"name":"hello","version":"1.0.0","sha256":"` + p.SHA256 + `","price_usd":19}`)
	cat, _ = BuildCatalog([]Checked{{Plugin: p}})
	if !strings.Contains(string(cat), `"price_usd": 19`) || strings.Contains(string(cat), "19.0") {
		t.Fatalf("number changed: %s", cat)
	}
	// An entry that is not for this plugin is refused, so nothing is signed that the signer did not look at.
	p.Entry = json.RawMessage(`{"name":"other","version":"1.0.0","sha256":"` + p.SHA256 + `"}`)
	if _, err := BuildCatalog([]Checked{{Plugin: p}}); err == nil {
		t.Error("an entry for another plugin was accepted")
	}
	p.Entry = json.RawMessage(`{"name":"hello","version":"1.0.0","sha256":"` + strings.Repeat("0", 64) + `"}`)
	if _, err := BuildCatalog([]Checked{{Plugin: p}}); err == nil {
		t.Error("an entry with another checksum was accepted")
	}
}

func TestWithoutTheSitesEntryNothingIsSigned(t *testing.T) {
	p, _ := plugin(t, "hello", "1.0.0")
	p.Entry = nil
	if _, err := BuildCatalog([]Checked{{Plugin: p}}); err == nil || !strings.Contains(err.Error(), "Deploy the site") {
		t.Fatalf("a catalog without the site's entry must not be made: %v", err)
	}
}
