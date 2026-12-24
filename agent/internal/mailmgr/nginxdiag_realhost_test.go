//go:build realhost

package mailmgr

import (
	"os/exec"
	"testing"
)

// nginxDiagnostics is deferred at the top of the real-host tests that talk to the host's Nginx. When the test has failed
// it logs what Nginx looked like at that moment (before the tests' own clean-up restores anything): whether it runs,
// what listens on 80 and 443, its error log and the listen and server_name lines it loaded. Those tests failed together
// on shared CI runners with "connection refused" or a 404 from the default server, and the cause was not visible.
func nginxDiagnostics(t *testing.T) {
	if !t.Failed() {
		return
	}
	for _, c := range []string{
		"systemctl is-active nginx; pgrep -a nginx | head -5; cat /run/nginx.pid",
		"ss -ltnp | grep -E ':(80|443) ' | cut -c1-200",
		"tail -n 25 /var/log/nginx/error.log",
		"journalctl -u nginx --no-pager -n 15 -o cat",
		"nginx -T 2>&1 | grep -E '^# configuration file|^\\s*listen |^\\s*server_name ' | head -60",
	} {
		out, _ := exec.Command("sh", "-c", c).CombinedOutput()
		t.Logf("nginx diagnostics (%s):\n%s", c, out)
	}
}
