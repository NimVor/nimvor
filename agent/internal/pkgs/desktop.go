package pkgs

import (
	"regexp"
	"strings"
)

// On a desktop or laptop the graphical session stands on a few dozen
// packages: the C library, systemd, D-Bus, PAM, GNOME and its GTK libraries,
// Wayland and Xorg, the graphics and network stacks, the kernel and boot
// loader. Installing a NimVor component must neither remove a package nor
// upgrade or replace one of these (a security update of them is the person's
// own, through the system's updater, followed by a restart).
var desktopCritical = regexp.MustCompile(`^(libc6|libc-bin|libc6-.*|libstdc\+\+6|libgcc-s1|systemd|systemd-.*|libsystemd.*|udev|libudev.*|dbus|dbus-.*|libdbus-.*|libpam.*|login|passwd|gdm3|gdm|lightdm|sddm|gnome-.*|libgnome.*|libgtk.*|gir1\.2-.*|libglib2.*|libgdk.*|libcairo.*|libpango.*|libmutter.*|mutter.*|libwayland.*|wayland.*|xserver-xorg.*|xorg.*|xwayland|libx11.*|libxcb.*|libdrm.*|libgl1.*|libegl.*|libgbm.*|mesa-.*|libmesa.*|nvidia-.*|libnvidia-.*|linux-image.*|linux-modules.*|linux-generic.*|grub.*|shim.*|network-manager.*|libnm0|netplan.*|polkitd|libpolkit.*|accountsservice|libaccountsservice.*|ubuntu-desktop.*|ubuntu-session|pipewire.*|libpipewire.*|pulseaudio.*|plymouth.*|apparmor|snapd|ubuntu-drivers-common)$`)

var aptPlanLine = regexp.MustCompile(`(?m)^(Inst|Remv) (\S+)( \[[^\]]*\])?`)

// DesktopRisk reads `apt-get -s install` output and returns the packages the
// installation would remove and the critical desktop packages it would
// upgrade (an "Inst" line with the old version in brackets). New packages are
// not a risk.
func DesktopRisk(simulation string) (removed, upgraded []string) {
	for _, m := range aptPlanLine.FindAllStringSubmatch(simulation, -1) {
		name, _, _ := strings.Cut(m[2], ":")
		switch {
		case m[1] == "Remv":
			removed = append(removed, name)
		case m[3] != "" && desktopCritical.MatchString(name):
			upgraded = append(upgraded, name)
		}
	}
	return removed, upgraded
}
