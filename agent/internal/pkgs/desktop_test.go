package pkgs

import (
	"reflect"
	"testing"
)

func TestADesktopInstallationThatTouchesTheSessionIsRecognised(t *testing.T) {
	sim := `Reading package lists...
Inst libc6 [2.39-0ubuntu8.3] (2.39-0ubuntu8.4 Ubuntu:24.04/noble-updates [amd64])
Inst libgtk-3-0t64 [3.24.41-4ubuntu1.1] (3.24.41-4ubuntu1.2 Ubuntu:24.04/noble-updates [amd64])
Inst nginx (1.24.0-2ubuntu7 Ubuntu:24.04/noble [amd64])
Inst php8.3-cli [8.3.6-0ubuntu0.24.04.1] (8.3.6-0ubuntu0.24.04.2 Ubuntu:24.04/noble [amd64])
Inst libssl3t64 [3.0.13-0ubuntu3.4] (3.0.13-0ubuntu3.5 Ubuntu:24.04/noble [amd64])
Remv gnome-shell-extension-ubuntu-dock [72~ubuntu5.24.04.3]
Remv libfoo:amd64 [1.0]
`
	removed, upgraded := DesktopRisk(sim)
	if !reflect.DeepEqual(removed, []string{"gnome-shell-extension-ubuntu-dock", "libfoo"}) {
		t.Fatalf("removed = %v", removed)
	}
	if !reflect.DeepEqual(upgraded, []string{"libc6", "libgtk-3-0t64"}) {
		t.Fatalf("upgraded = %v (new packages, PHP and an unrelated library are no risk)", upgraded)
	}
	if r, u := DesktopRisk("Inst nginx (1.24.0 Ubuntu [amd64])\nInst nginx-common (1.24.0 Ubuntu [amd64])\n"); len(r)+len(u) != 0 {
		t.Fatalf("new packages: %v %v", r, u)
	}
}
