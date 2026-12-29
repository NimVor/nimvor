package components

import (
	"testing"

	"github.com/NimVor/nimvor/agent/internal/sysmgr"
)

// packages.install refuses a whole batch when one name is not allowlisted,
// so a component package missing there stops the other packages too.
func TestEveryComponentPackageIsInstallable(t *testing.T) {
	for _, d := range defs {
		for _, p := range d.packages {
			if _, ok := sysmgr.Components[p]; !ok {
				t.Errorf("%s: package %s is not installable with packages.install", d.id, p)
			}
		}
	}
}
