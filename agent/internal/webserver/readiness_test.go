package webserver

import (
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/testhost"
)

func byID(cs []Check) map[string]Check {
	m := map[string]Check{}
	for _, c := range cs {
		m[c.ID] = c
	}
	return m
}

func TestNothingIsMetOnAFreshHostExceptWhatIsInstalled(t *testing.T) {
	h := testhost.New(t)
	withPanelSite(t, h)
	m := byID(Readiness(h.Env, false))
	for id, c := range m {
		if c.Met && id != "backup" && id != "rollback" && id != "hostname_site" && id != "writers" && id != "ssl_renewal" {
			t.Errorf("%s must not be met before anything was staged or compared", id)
		}
	}
	if m["apache_installed"].Detail == "" {
		t.Error("an unmet check says what to do")
	}
}

func TestStagingAndComparingMeetTheChecksThatTheyProve(t *testing.T) {
	h := testhost.New(t)
	UpdateEvidence(h.Env, func(e *Evidence) {
		e.StagedAt, e.Websites, e.LostSettings, e.PanelStaged = Stamp(h.Env), 3, 0, true
	})
	yes := true
	UpdateEvidence(h.Env, func(e *Evidence) { e.PanelSame, e.ProbedAt, e.ProbeSites, e.ProbeSame = &yes, Stamp(h.Env), 3, 3 })
	m := byID(Readiness(h.Env, true))
	for _, id := range []string{"apache_installed", "config_valid", "sites_translated", "panel_site", "sites_probed"} {
		if !m[id].Met {
			t.Errorf("%s should be met: %+v", id, m[id])
		}
	}
}

func TestASettingThatWouldBeLostBlocksTheChecklistAndAnythingDifferentToo(t *testing.T) {
	h := testhost.New(t)
	withPanelSite(t, h)
	no := false
	UpdateEvidence(h.Env, func(e *Evidence) {
		e.StagedAt, e.LostSettings, e.PanelStaged, e.PanelSame = Stamp(h.Env), 2, true, &no
		e.Websites, e.ProbedAt, e.ProbeSites, e.ProbeSame = 4, Stamp(h.Env), 4, 3
	})
	m := byID(Readiness(h.Env, true))
	if m["sites_translated"].Met || !strings.Contains(m["sites_translated"].Detail, "2 setting(s)") {
		t.Errorf("%+v", m["sites_translated"])
	}
	if m["panel_site"].Met {
		t.Error("a panel that answers differently is not ready")
	}
	if m["sites_probed"].Met || !strings.Contains(m["sites_probed"].Detail, "1 of 4") {
		t.Errorf("%+v", m["sites_probed"])
	}
}

func TestTheSwitchGateStaysClosedWhileConditionsAreUnmet(t *testing.T) {
	h := testhost.New(t)
	yes := true
	UpdateEvidence(h.Env, func(e *Evidence) {
		e.StagedAt, e.Websites, e.PanelStaged, e.PanelSame, e.ProbedAt, e.ProbeSites, e.ProbeSame = Stamp(h.Env), 1, true, &yes, Stamp(h.Env), 1, 1
	})
	ok, checks := SwitchGate(h.Env, true)
	m := byID(checks)
	if ok || m["ssl_renewal"].Met {
		t.Errorf("certificate renewal has not been run against Apache, so the gate must stay closed: %+v", m)
	}
	for _, id := range []string{"backup", "rollback", "writers"} {
		if !m[id].Met {
			t.Errorf("%s is built", id)
		}
	}
}

func TestTheCapabilityMatrixIsConsistent(t *testing.T) {
	seen := map[string]bool{}
	for _, c := range Capabilities {
		if seen[c.ID] {
			t.Errorf("duplicate %s", c.ID)
		}
		seen[c.ID] = true
		if c.OpenLiteSpeed != NotIntegrated && c.ID != "htaccess" {
			t.Errorf("%s: OpenLiteSpeed is not integrated", c.ID)
		}
		if c.Nginx == "" || c.Apache == "" {
			t.Errorf("%s lacks a value", c.ID)
		}
	}
	for _, want := range []string{"vhost", "php", "panel", "dbtools", "streams", "ssl", "modsecurity", "realip", "htaccess"} {
		if !seen[want] {
			t.Errorf("capability %s missing", want)
		}
	}
}

func TestRenewalIsReadyOnlyWhenTheHookKnowsTheLiveApacheOnceCertificatesExist(t *testing.T) {
	h := testhost.New(t)
	certs := filepath.Join(h.Base, h.Env.M.LiveDir())
	os.RemoveAll(certs)
	if !byID(Readiness(h.Env, true))["ssl_renewal"].Met {
		t.Fatal("no certificates, nothing to renew")
	}
	os.MkdirAll(filepath.Join(certs, "shop.test"), 0o755)
	c := byID(Readiness(h.Env, true))["ssl_renewal"]
	if c.Met || !strings.Contains(c.Detail, "Stage the websites") {
		t.Fatalf("a certificate exists and the hook is old: %+v", c)
	}
	hook := filepath.Join(h.Base, DeployHookPath)
	os.MkdirAll(filepath.Dir(hook), 0o755)
	os.WriteFile(hook, []byte("systemctl reload nginx\n"), 0o755)
	if byID(Readiness(h.Env, true))["ssl_renewal"].Met {
		t.Fatal("a hook that does not name the live Apache is not enough")
	}
	os.WriteFile(hook, []byte("systemctl reload "+LiveUnit+"\n"), 0o755)
	if !byID(Readiness(h.Env, true))["ssl_renewal"].Met {
		t.Fatal("the hook reloads the live Apache")
	}
}

// A server with no website yet (found on a real AlmaLinux VPS) has nothing to compare but the panel: the comparison having run, with
// zero websites, must count, and a comparison that missed a staged website, or never ran, must not.
func TestAServerWithoutWebsitesCanBeSwitchedOnceTheComparisonRan(t *testing.T) {
	h := testhost.New(t)
	yes := true
	UpdateEvidence(h.Env, func(e *Evidence) {
		e.StagedAt, e.Websites, e.PanelStaged, e.PanelSame, e.ProbedAt, e.ProbeSites, e.ProbeSame = Stamp(h.Env), 0, true, &yes, Stamp(h.Env), 0, 0
	})
	if m := byID(Readiness(h.Env, true)); !m["sites_probed"].Met {
		t.Errorf("zero of zero websites answer the same: %+v", m["sites_probed"])
	}
	UpdateEvidence(h.Env, func(e *Evidence) { e.Websites, e.ProbeSites, e.ProbeSame = 3, 2, 2 })
	if m := byID(Readiness(h.Env, true)); m["sites_probed"].Met {
		t.Errorf("a staged website that was not compared must keep the gate closed: %+v", m["sites_probed"])
	}
	UpdateEvidence(h.Env, func(e *Evidence) { e.Websites, e.ProbedAt, e.ProbeSites, e.ProbeSame = 0, "", 0, 0 })
	if m := byID(Readiness(h.Env, true)); m["sites_probed"].Met {
		t.Errorf("a comparison that never ran proves nothing: %+v", m["sites_probed"])
	}
}

// withPanelSite gives the test host NimVor's own HTTPS site, which is what the "panel site" condition is about (without it there is
// nothing to serve and the condition is met).
func withPanelSite(t *testing.T, h *testhost.Host) {
	t.Helper()
	dir := filepath.Join(h.Base, strings.TrimPrefix(h.Env.M.NginxAvailable, "/"))
	if err := os.MkdirAll(dir, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(dir, "nimvor-panel.conf"), []byte("server { listen 8443 ssl; }\n"), 0o644); err != nil {
		t.Fatal(err)
	}
}

func TestAPanelWithoutAnHTTPSSiteLeavesNothingForApacheToServe(t *testing.T) {
	h := testhost.New(t)
	if m := byID(Readiness(h.Env, true)); !m["panel_site"].Met {
		t.Errorf("no panel site, nothing to compare: %+v", m["panel_site"])
	}
	withPanelSite(t, h)
	if m := byID(Readiness(h.Env, true)); m["panel_site"].Met {
		t.Errorf("a panel site that was not compared is not ready: %+v", m["panel_site"])
	}
}
