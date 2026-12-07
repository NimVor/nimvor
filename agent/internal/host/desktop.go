package host

import (
	"context"
	"path/filepath"
	"regexp"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/actions"
)

// A desktop or laptop (Ubuntu Desktop, Fedora Workstation, ...) is a
// computer somebody signs in to on a screen. Server hardening that is right
// for a hosting server (a process cap for every account, a ban on outgoing
// mail ports, root-only compilers, a firewall that denies what is not
// listed) breaks the graphical session or the person's own programs, so
// NimVor does not apply it there unless it is asked to.

// Desktop describes what was found.
type Desktop struct {
	// Desktop is true when a display manager is installed and either runs or
	// is the boot default. A server with a desktop installed that boots to the
	// text console (the Server → Graphical switch) is a server.
	Desktop        bool     `json:"desktop"`
	DisplayManager string   `json:"display_manager"` // unit name, "" when none
	Active         bool     `json:"active"`
	DefaultTarget  string   `json:"default_target"`
	Sessions       []string `json:"sessions"` // desktop sessions installed (GNOME, KDE Plasma, ...)
}

var displayManagerUnit = regexp.MustCompile(`^(gdm|gdm3|lightdm|sddm|lxdm|xdm)\.service$`)

// DetectDesktop reads the display manager, the boot target and the desktop
// sessions installed.
func (e *Env) DetectDesktop(ctx context.Context) Desktop {
	d := Desktop{Sessions: []string{}}
	if t, err := e.Root.Readlink("/etc/systemd/system/display-manager.service"); err == nil {
		if u := filepath.Base(t); displayManagerUnit.MatchString(u) {
			d.DisplayManager = u
		}
	}
	if d.DisplayManager == "" {
		for _, u := range []string{"gdm.service", "gdm3.service", "lightdm.service", "sddm.service"} {
			for _, dir := range []string{"/usr/lib/systemd/system", "/lib/systemd/system"} {
				if d.DisplayManager == "" && e.Root.Exists(filepath.Join(dir, u)) {
					d.DisplayManager = u
				}
			}
		}
	}
	if d.DisplayManager != "" {
		d.Active = e.UnitActive(ctx, d.DisplayManager)
	}
	if out, err := e.Runner.Run(ctx, "systemctl", "get-default"); err == nil {
		d.DefaultTarget = strings.TrimSpace(string(out))
	}
	for _, dir := range []string{"/usr/share/wayland-sessions", "/usr/share/xsessions"} {
		if ents, err := e.Root.ReadDir(dir); err == nil {
			for _, en := range ents {
				if n := en.Name(); strings.HasSuffix(n, ".desktop") {
					d.Sessions = append(d.Sessions, strings.TrimSuffix(n, ".desktop"))
				}
			}
		}
	}
	d.Desktop = d.DisplayManager != "" && (d.Active || d.DefaultTarget == "graphical.target")
	return d
}

// DesktopConflict is the answer of a hardening action that would break a
// desktop session. allow is the caller's explicit "I know" (allow_desktop).
func (e *Env) DesktopConflict(ctx context.Context, allow bool, what, why string) error {
	if allow {
		return nil
	}
	if d := e.DetectDesktop(ctx); d.Desktop {
		return actions.Conflict(what + " is not turned on because this computer runs a graphical desktop (" + d.DisplayManager + "): " + why + " Turn it on anyway only if nobody signs in on this screen (allow_desktop).")
	}
	return nil
}
