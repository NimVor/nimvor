package main

import (
	"os"
	"regexp"
	"testing"
)

// Go 1.21 to 1.23 (Ubuntu 24.04 ships 1.22) download the toolchain named by the go line of go.mod. "go 1.24" names a
// release that does not exist, so the installer's build failed with "toolchain not available": the line must carry
// the patch number.
func TestGoModNamesADownloadableRelease(t *testing.T) {
	for _, f := range []string{"../../go.mod", "../../../tools/plugin-signer/go.mod"} {
		b, err := os.ReadFile(f)
		if os.IsNotExist(err) && f != "../../go.mod" {
			continue // release archives leave the tools out
		}
		if err != nil {
			t.Fatal(err)
		}
		if !regexp.MustCompile(`(?m)^go 1\.[0-9]+\.[0-9]+$`).Match(b) {
			t.Errorf("%s: the go line needs a full version such as 1.24.0", f)
		}
	}
}
