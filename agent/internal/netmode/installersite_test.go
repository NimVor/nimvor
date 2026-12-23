package netmode

import (
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
)

// installerSite renders the panel's Nginx site with the installer's own function (installer/lib/profiles.sh).
func installerSite(t *testing.T, bind string, ipv6 string, subnet string) string {
	t.Helper()
	lib, _ := filepath.Abs("../../../installer/lib")
	script := `source "` + lib + `/desktop.sh"; source "` + lib + `/profiles.sh"; ` +
		`BIND=` + bind + ` PORT_HTTPS=8443 PORT_PANEL=8090 PORT_TERMINAL=8091 CERT=/c.pem KEY=/k.pem IPV6=` + ipv6 + ` SUBNET=` + subnet + ` nv_render_panel_site`
	out, err := exec.Command("bash", "-c", script).Output()
	if err != nil {
		t.Skipf("bash or the installer library is not available here: %v", err)
	}
	return string(out)
}

// The site the installer writes for a profile is one this package reads back as the same mode, and changing the mode
// from the panel afterwards edits it cleanly (no second guard, no lost lines).
func TestInstallerSitesAreRecognisedAndChangeable(t *testing.T) {
	cases := []struct {
		bind, ipv6, subnet, kind string
	}{
		{"all", "1", "", "all"},
		{"all", "0", "", "all"},
		{"localhost", "1", "", "localhost"},
		{"localhost", "0", "", "localhost"},
		{"lan", "1", "192.168.1.0/24", "lan"},
		{"lan", "0", "10.0.0.0/8", "lan"},
	}
	for _, c := range cases {
		conf := installerSite(t, c.bind, c.ipv6, c.subnet)
		ls, _, err := parseListens(conf)
		if err != nil {
			t.Fatalf("%v: %v", c, err)
		}
		b := classifyConf(conf, ls)
		if b.Kind != c.kind || b.Port != 8443 || b.Subnet != c.subnet {
			t.Errorf("%v: read back as %+v", c, b)
		}
		if c.bind == "lan" {
			if got := lanSubnetOf(conf); got != c.subnet {
				t.Errorf("%v: subnet %q", c, got)
			}
			// Applying the same guard again changes nothing; removing it leaves the all-address site.
			if again := withLANGuard(conf, c.subnet, "    "); again != conf {
				t.Errorf("%v: the guard is not recognised as the one NimVor writes:\n%s\n--- vs ---\n%s", c, conf, again)
			}
			plain := withLANGuard(conf, "", "    ")
			if strings.Contains(plain, "nimvor-netmode") || noBlank(plain) != noBlank(installerSite(t, "all", c.ipv6, "")) {
				t.Errorf("%v: removing the guard does not give the all-address site", c)
			}
		}
		// Widening or narrowing from the panel rewrites only the listen lines.
		to, err := rewriteListens(conf, wantListens("localhost", 8443, c.ipv6 == "1"))
		if err != nil || !strings.Contains(to, "listen 127.0.0.1:8443 ssl;") || strings.Contains(to, "listen 8443 ssl;") {
			t.Errorf("%v: narrowing: %v\n%s", c, err, to)
		}
	}
}

// noBlank drops empty lines: the all-address site keeps the empty line earlier installers left where the IPv6 line is missing.
func noBlank(s string) string {
	var out []string
	for _, l := range strings.Split(s, "\n") {
		if strings.TrimSpace(l) != "" {
			out = append(out, l)
		}
	}
	return strings.Join(out, "\n")
}
