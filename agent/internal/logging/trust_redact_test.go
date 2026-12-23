package logging

import (
	"strings"
	"testing"
)

func TestRedactRemovesPEMPrivateKeys(t *testing.T) {
	in := "import failed for -----BEGIN PRIVATE KEY-----\nMIGHAgEAMBMGByqGSM49\nabc\n-----END PRIVATE KEY----- on host"
	out := Redact(in)
	if strings.Contains(out, "MIGH") || strings.Contains(out, "abc") {
		t.Fatalf("key material survived: %q", out)
	}
	if !strings.Contains(out, "on host") || !strings.Contains(out, Redacted) {
		t.Errorf("unexpected result: %q", out)
	}
	ec := Redact("-----BEGIN EC PRIVATE KEY-----\nxyz\n-----END EC PRIVATE KEY-----")
	if strings.Contains(ec, "xyz") {
		t.Errorf("EC key survived: %q", ec)
	}
}
