package platform

import "testing"

func TestTrustStorePerFamily(t *testing.T) {
	cases := map[string]struct{ id, cmd, anchorPrefix string }{
		"ubuntu": {"ubuntu", "update-ca-certificates", "/usr/local/share/ca-certificates/"},
		"debian": {"debian", "update-ca-certificates", "/usr/local/share/ca-certificates/"},
		"alma":   {"almalinux", "update-ca-trust", "/etc/pki/ca-trust/source/anchors/"},
		"rocky":  {"rocky", "update-ca-trust", "/etc/pki/ca-trust/source/anchors/"},
		"rhel":   {"rhel", "update-ca-trust", "/etc/pki/ca-trust/source/anchors/"},
	}
	for name, c := range cases {
		info := ParseOSRelease([]byte("ID=" + c.id + "\nVERSION_ID=\"9\"\n"))
		var p Platform
		if info.Family == "rhel" {
			p = rhelFamily{info: info}
		} else {
			p = debianFamily{info: info}
		}
		tr := p.Managed().Trust
		if tr.UpdateCommand != c.cmd {
			t.Errorf("%s: update command %q, want %q", name, tr.UpdateCommand, c.cmd)
		}
		if len(tr.AnchorFile) < len(c.anchorPrefix) || tr.AnchorFile[:len(c.anchorPrefix)] != c.anchorPrefix {
			t.Errorf("%s: anchor file %q", name, tr.AnchorFile)
		}
		if len(tr.Bundles) == 0 || tr.Name == "" {
			t.Errorf("%s: trust store incomplete: %+v", name, tr)
		}
	}
}

func TestGoArchSpelling(t *testing.T) {
	for in, want := range map[string]string{"amd64": "x86_64", "arm64": "aarch64", "riscv64": "riscv64"} {
		if got := goArch(in); got != want {
			t.Errorf("goArch(%s)=%s want %s", in, got, want)
		}
	}
}
