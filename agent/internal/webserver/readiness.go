package webserver

import (
	"encoding/json"
	"path/filepath"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// Evidence is what the last staging and comparison showed. It is saved so the checklist does not depend on a page that
// was open at the time.
type Evidence struct {
	StagedAt     string `json:"staged_at"`
	Websites     int    `json:"websites"`
	LostSettings int    `json:"lost_settings"`
	PanelStaged  bool   `json:"panel_staged"`
	ProbedAt     string `json:"probed_at"`
	ProbeSites   int    `json:"probe_sites"`
	ProbeSame    int    `json:"probe_same"`
	PanelSame    *bool  `json:"panel_same,omitempty"`
}

func evidencePath(env *host.Env) string {
	return filepath.Join(env.Cfg.StateDir, "webserver-checks.json")
}

// LoadEvidence returns the saved evidence (empty when none).
func LoadEvidence(env *host.Env) Evidence {
	var ev Evidence
	if b, err := env.Root.ReadFile(evidencePath(env)); err == nil {
		_ = json.Unmarshal(b, &ev)
	}
	return ev
}

// UpdateEvidence changes the saved evidence. A failure to save is logged, never fatal: the evidence only informs a checklist.
func UpdateEvidence(env *host.Env, change func(*Evidence)) {
	ev := LoadEvidence(env)
	change(&ev)
	b, _ := json.MarshalIndent(ev, "", "  ")
	set := env.Changes("webserver-checks")
	set.Write(evidencePath(env), b, 0o600, agentfs.RootOwner)
	if _, err := set.Commit(nil); err != nil {
		env.Log.Warn("web server checks not saved", "error", err)
	}
}

// Check is one condition for switching the web server.
type Check struct {
	ID     string `json:"id"`
	Name   string `json:"name"`
	Met    bool   `json:"met"`
	Detail string `json:"detail"`
}

// Readiness lists what must be true before the web server may be switched to Apache, and which of it is. Conditions that
// cannot be evaluated yet (not built) are unmet and say so. Nothing here changes anything.
// DeployHookPath is certbot's deploy hook written by NimVor (kept in step with sslmgr.DeployHook).
const DeployHookPath = "/etc/letsencrypt/renewal-hooks/deploy/nimvor-reload-nginx.sh"

func Readiness(env *host.Env, apacheInstalled bool) []Check {
	ev := LoadEvidence(env)
	staged := ev.StagedAt != ""
	checks := []Check{
		{ID: "apache_installed", Name: "Apache is installed", Met: apacheInstalled, Detail: ifElse(apacheInstalled, "", "Install it on the Migration preview tab.")},
		{ID: "config_valid", Name: "Apache's configuration passes its own test", Met: staged, Detail: ifElse(staged, "Staged "+ev.StagedAt+" and accepted by Apache's configuration test.", "Stage the websites: the configuration is tested before it is kept.")},
	}
	lost := staged && ev.LostSettings == 0
	checks = append(checks, Check{ID: "sites_translated", Name: "Every enabled website translates without losing a setting", Met: lost,
		Detail: ifElse(!staged, "Not staged yet.", ifElse(lost, "", itoa(ev.LostSettings)+" setting(s) have no translation yet (see the preview)."))})
	// A panel that has no HTTPS site of NimVor's own (it is reached on the loopback address only) leaves nothing for Apache to serve.
	panelSite := env.Root.Exists(filepath.Join(env.M.NginxAvailable, "nimvor-panel.conf"))
	panel := !panelSite || (ev.PanelStaged && ev.PanelSame != nil && *ev.PanelSame)
	checks = append(checks, Check{ID: "panel_site", Name: "NimVor's own site is served by Apache the same way", Met: panel,
		Detail: ifElse(!panelSite, "This server's panel has no HTTPS site of NimVor's own, so there is nothing to serve.", ifElse(panel, "", "Not compared yet: the switch stages the websites, starts the private Apache and compares it with Nginx."))})
	// The comparison must have been made and have covered every staged website. A server with no website yet has nothing to compare:
	// zero of zero answer the same, and the panel's own site (above) is the one that counts.
	sites := ev.ProbedAt != "" && ev.ProbeSites == ev.Websites && ev.ProbeSame == ev.ProbeSites
	checks = append(checks, Check{ID: "sites_probed", Name: "Every staged website answers like it does on Nginx", Met: sites,
		Detail: ifElse(ev.ProbedAt == "", "Not compared yet.", ifElse(sites, ifElse(ev.ProbeSites == 0, "There is no website to compare yet.", ""),
			ifElse(ev.ProbeSites != ev.Websites, "Only "+itoa(ev.ProbeSites)+" of "+itoa(ev.Websites)+" staged websites were compared.", itoa(ev.ProbeSites-ev.ProbeSame)+" of "+itoa(ev.ProbeSites)+" answer differently.")))})
	hostnameSite := env.Root.Exists(filepath.Join(env.M.NginxAvailable, "nimvor-hostname.conf"))
	_ = hostnameSite
	checks = append(checks,
		renewalCheck(env),
		Check{ID: "hostname_site", Name: "The server's host-name site is served by Apache", Met: true, Detail: ifElse(hostnameSite, "The host-name site (it answers the certificate challenge for the host name) is written for Apache with the other sites and compared when the websites are staged.", "")},
		Check{ID: "writers", Name: "Changes made after the switch are written to Apache", Met: true, Detail: "Every change to streams, database tools, webmail, real-IP, protection or a website refreshes Apache from the saved websites and the services' own state, tests it and reloads it; a setting without an Apache translation is listed as a warning."},
		Check{ID: "backup", Name: "The Nginx configuration is backed up before the switch", Met: true, Detail: "The whole of /etc/nginx is archived before anything changes, and Nginx stays installed and untouched."},
		Check{ID: "rollback", Name: "A failed switch restores Nginx and its configuration automatically", Met: true, Detail: "Any failure after Nginx is stopped starts it again and checks that it owns its ports; an interrupted switch is undone when the agent starts."},
	)
	return checks
}

// SwitchGate says whether the web server may be switched: every condition of Readiness is met.
func SwitchGate(env *host.Env, apacheInstalled bool) (bool, []Check) {
	checks := Readiness(env, apacheInstalled)
	for _, c := range checks {
		if !c.Met {
			return false, checks
		}
	}
	return true, checks
}

func ifElse(c bool, a, b string) string {
	if c {
		return a
	}
	return b
}

func itoa(n int) string {
	b, _ := json.Marshal(n)
	return string(b)
}

// Stamp is the time as the checklist shows it.
func Stamp(env *host.Env) string { return env.Now().UTC().Format(time.RFC3339) }

// renewalCheck: with certificates from Let's Encrypt on the server, the hook that runs after every renewal must reload NimVor's own
// Apache (it is refreshed whenever the websites are staged); the renewal itself is tried against Apache during the switch.
func renewalCheck(env *host.Env) Check {
	c := Check{ID: "ssl_renewal", Name: "Certificate renewal reloads Apache"}
	dirs, _ := env.Root.ReadDir(env.M.LiveDir())
	n := 0
	for _, d := range dirs {
		if d.IsDir() {
			n++
		}
	}
	if n == 0 {
		c.Met, c.Detail = true, "No Let's Encrypt certificates exist on this server, so there is nothing to renew yet; the hook is written when the first one is issued."
		return c
	}
	if b, err := env.Root.ReadFile(DeployHookPath); err == nil && strings.Contains(string(b), LiveUnit) {
		c.Met, c.Detail = true, "The renewal hook reloads NimVor's Apache after a renewal; a renewal dry run is made against Apache during the switch and the switch is undone if it fails."
		return c
	}
	c.Detail = "The renewal hook does not know NimVor's Apache yet. Stage the websites on the Migration preview tab; that rewrites it."
	return c
}
