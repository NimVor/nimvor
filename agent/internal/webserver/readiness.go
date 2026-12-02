package webserver

import (
	"encoding/json"
	"path/filepath"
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
	panel := ev.PanelStaged && ev.PanelSame != nil && *ev.PanelSame
	checks = append(checks, Check{ID: "panel_site", Name: "NimVor's own site is served by Apache the same way", Met: panel,
		Detail: ifElse(panel, "", "Stage the websites, start the staging Apache and compare it with Nginx.")})
	sites := ev.ProbeSites > 0 && ev.ProbeSame == ev.ProbeSites
	checks = append(checks, Check{ID: "sites_probed", Name: "Every staged website answers like it does on Nginx", Met: sites,
		Detail: ifElse(ev.ProbedAt == "", "Not compared yet.", ifElse(sites, "", itoa(ev.ProbeSites-ev.ProbeSame)+" of "+itoa(ev.ProbeSites)+" answer differently."))})
	for _, c := range []Check{
		{ID: "ssl_renewal", Name: "Certificate renewal works with Apache", Detail: "The renewal hook, the challenge path and the certificate pages are ready; the panel and host-name certificates are not, and no renewal has been run against Apache."},
		{ID: "snippets", Name: "Webmail, database tools and stream proxies are served by Apache", Detail: "Database tools, radio-stream addresses, webmail and the mail names are translated and staged; the panel's host-name site is not."},
		{ID: "protection", Name: "ModSecurity, traffic limits and allow/deny lists are carried over", Detail: "Password, WordPress and hotlink protection and the real visitor address are translated; allow and deny lists, country restrictions, traffic limits and ModSecurity are not."},
		{ID: "backup", Name: "The Nginx configuration is backed up before the switch", Detail: "The switch is not built yet."},
		{ID: "rollback", Name: "A failed switch restores Nginx and its configuration automatically", Detail: "The switch is not built yet."},
	} {
		checks = append(checks, c)
	}
	return checks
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
