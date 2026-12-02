package streammgr

import (
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/testhost"
)

func TestTheApacheSnippetForwardsEachStreamsHTTPSAddressToItsLoopbackPort(t *testing.T) {
	h := testhost.New(t)
	if ApacheSnippet(h.Env) != "" {
		t.Error("no streams, nothing to include")
	}
	p := filepath.Join(h.Base, strings.TrimPrefix(statePath(h.Env), "/"))
	os.MkdirAll(filepath.Dir(p), 0o755)
	os.WriteFile(p, []byte(`{"streams":[{"id":"a1","port":8100,"mount":"/live","token":"tok123"},{"id":"b2","port":8101,"mount":"/stream","token":"tok456"}]}`), 0o600)
	s := ApacheSnippet(h.Env)
	for _, want := range []string{
		`ProxyPassMatch "^/radio/tok123()$" "http://127.0.0.1:8100/live$1" timeout=3600 flushpackets=on`,
		`ProxyPassMatch "^/radio/tok456()$" "http://127.0.0.1:8101/stream$1" timeout=3600 flushpackets=on`,
	} {
		if !strings.Contains(s, want) {
			t.Errorf("snippet lacks %q:\n%s", want, s)
		}
	}
	if strings.Contains(s, "0.0.0.0") || strings.Contains(s, "nginx") {
		t.Error("streams are only forwarded to the loopback address")
	}
}
