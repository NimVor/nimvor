package modules

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

func treeHash(root string, skips ...string) string {
	h := sha256.New()
	var paths []string
	filepath.Walk(root, func(p string, info os.FileInfo, err error) error {
		if err == nil && info.Mode().IsRegular() && !anyContains(p, skips) {
			paths = append(paths, p)
		}
		return nil
	})
	sort.Strings(paths)
	for _, p := range paths {
		b, _ := os.ReadFile(p)
		fmt.Fprintf(h, "%s\n", p)
		h.Write(b)
	}
	return hex.EncodeToString(h.Sum(nil))
}

func anyContains(p string, skips []string) bool {
	for _, s := range skips {
		if s != "" && strings.Contains(p, s) {
			return true
		}
	}
	return false
}

// The local CA is separate from the public and custom certificate features:
// a full life cycle (create, issue, trust, renew, rotate, revoke, remove,
// delete) must leave the certificate store, the stored keys and everything
// else on the host exactly as it was, apart from the CA's own files and the
// one trust-store file.
func TestLocalCADoesNotTouchPublicOrCustomSSL(t *testing.T) {
	h := testhost.New(t)
	r := actions.NewRegistry(true)
	Register(r, h.Env, "test", true, All()...)
	call := func(name, params string) map[string]any {
		t.Helper()
		a, err := r.Lookup(name)
		if err != nil {
			t.Fatal(err)
		}
		res, err := a.Handler(context.Background(), json.RawMessage(params))
		if err != nil {
			t.Fatalf("%s: %v", name, err)
		}
		b, _ := json.Marshal(res)
		var m map[string]any
		json.Unmarshal(b, &m)
		return m
	}
	// A custom certificate's key and CSR made by the existing feature.
	call("ssl.csr_create", `{"names":["shop.example.com"],"self_signed_days":365}`)
	storeBefore, _ := json.Marshal(call("ssl.store", ""))
	keysBefore, _ := json.Marshal(call("ssl.keys", ""))
	tlsBefore, _ := json.Marshal(call("ssl.tls_get", ""))

	// Trust tool stand-in: the anchor file is the only thing it may add.
	tr := h.Env.M.Trust
	os.MkdirAll(filepath.Join(h.Base, filepath.Dir(tr.AnchorFile)), 0o755)
	os.MkdirAll(filepath.Join(h.Base, filepath.Dir(tr.Bundles[0])), 0o755)
	os.WriteFile(filepath.Join(h.Base, tr.Bundles[0]), []byte("#\n"), 0o644)
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id == tr.UpdateCommand {
			b, _ := os.ReadFile(filepath.Join(h.Base, tr.AnchorFile))
			os.WriteFile(filepath.Join(h.Base, tr.Bundles[0]), append([]byte("#\n"), b...), 0o644)
			return "", nil, true
		}
		return "", nil, false
	}

	skips := []string{"localca", tr.Bundles[0], tr.AnchorFile}
	hostTree := treeHash(h.Base, skips...)

	call("localca.create", `{}`)
	id := call("localca.issue", `{"names":["localhost","project.test"]}`)["id"].(string)
	call("localca.trust_install", `{"confirm":true}`)
	call("localca.renew", `{"id":"`+id+`"}`)
	call("localca.rotate", `{}`)
	call("localca.revoke", `{"id":"`+id+`"}`)
	call("localca.trust_remove", ``)
	call("localca.destroy", `{"confirm":"delete"}`)

	storeAfter, _ := json.Marshal(call("ssl.store", ""))
	keysAfter, _ := json.Marshal(call("ssl.keys", ""))
	tlsAfter, _ := json.Marshal(call("ssl.tls_get", ""))
	for name, pair := range map[string][2][]byte{"ssl.store": {storeBefore, storeAfter}, "ssl.keys": {keysBefore, keysAfter}, "ssl.tls_get": {tlsBefore, tlsAfter}} {
		if string(pair[0]) != string(pair[1]) {
			t.Errorf("%s changed:\n%s\n%s", name, pair[0], pair[1])
		}
	}
	// Everything else on the host is byte-for-byte as before: no Nginx,
	// Let's Encrypt, key or certificate file was touched.
	if got := treeHash(h.Base, skips...); got != hostTree {
		t.Error("the local CA life cycle changed files outside its own folder and the trust-store file")
	}
}
