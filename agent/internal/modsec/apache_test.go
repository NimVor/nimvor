package modsec

import (
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/testhost"
)

func put(t *testing.T, h *testhost.Host, path, text string) {
	t.Helper()
	p := filepath.Join(h.Base, path)
	os.MkdirAll(filepath.Dir(p), 0o755)
	if err := os.WriteFile(p, []byte(text), 0o644); err != nil {
		t.Fatal(err)
	}
}

func TestTheModuleMustBeInstalledForTheTranslation(t *testing.T) {
	h := testhost.New(t)
	if ModuleInstalled(h.Env) {
		t.Fatal("no module yet")
	}
	put(t, h, "/usr/lib/apache2/modules/mod_security2.so", "x")
	if ModuleInstalled(h.Env) {
		t.Error("mod_unique_id is needed too")
	}
	put(t, h, "/usr/lib/apache2/modules/mod_unique_id.so", "x")
	if !ModuleInstalled(h.Env) {
		t.Error("both modules are there")
	}
}

func TestTheSwitchesComeFromTheSameFileNginxIncludes(t *testing.T) {
	h := testhost.New(t)
	e := h.Env
	put(t, h, SitePath(e, "block.test"), RenderSite(Site{Mode: ModeOn, Disabled: []int{920350, 942100}}))
	put(t, h, SitePath(e, "watch.test"), RenderSite(Site{Mode: ModeDetect, Exclude: []string{"crs"}}))
	if got := ApacheSite(e, "block.test"); got != "    SecRuleEngine On\n    SecRuleRemoveById 920350 942100\n" {
		t.Errorf("blocking site:\n%s", got)
	}
	got := ApacheSite(e, "watch.test")
	if !strings.Contains(got, "SecRuleEngine DetectionOnly") || !strings.Contains(got, "SecRuleRemoveById 900000-999999") {
		t.Errorf("detecting site with the CRS removed:\n%s", got)
	}
	if ApacheSite(e, "off.test") != "" {
		t.Error("a website without a file has ModSecurity off")
	}
}

func TestTheRulesAreLoadedOnceWithTheEngineOffAndOnlyWhenTheyExist(t *testing.T) {
	h := testhost.New(t)
	e := h.Env
	if got := ApacheGlobal(e, "/d"); strings.Contains(got, "Include") || !strings.Contains(got, "SecDataDir /d\nSecRuleEngine Off\n") {
		t.Errorf("without ModSecurity only the engine and its folder:\n%s", got)
	}
	put(t, h, "/var/lib/nimvor-agent/modsec.json", `{"config":{"enabled":true}}`)
	if strings.Contains(ApacheGlobal(e, "/d"), "Include") {
		t.Error("the rules file does not exist yet")
	}
	put(t, h, filepath.Join(Dir(e), "main.conf"), "SecRuleEngine On\n")
	got := ApacheGlobal(e, "/d")
	if !strings.Contains(got, "Include "+filepath.Join(Dir(e), "main.conf")+"\nSecRuleEngine Off\n") {
		t.Errorf("rules included, then switched off globally:\n%s", got)
	}
}
