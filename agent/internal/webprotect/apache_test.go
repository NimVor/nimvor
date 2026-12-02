package webprotect

import (
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/testhost"
)

func writeState(t *testing.T, h *testhost.Host, json string) {
	t.Helper()
	p := filepath.Join(h.Base, strings.TrimPrefix(h.Env.Cfg.StateDir, "/"), "webprotect.json")
	os.MkdirAll(filepath.Dir(p), 0o755)
	os.WriteFile(p, []byte(json), 0o600)
}

func TestPasswordProtectionKeepsItsPathsFilesAndTheCertificateExemption(t *testing.T) {
	h := testhost.New(t)
	writeState(t, h, `{"sites":{"a.test":{"password":[{"path":"/admin/","realm":"Staff","user":"u","hash":"x"},{"path":"/","realm":"All","user":"u","hash":"x"}]}}}`)
	p := Apache(h.Env, "a.test")
	root := strings.Index(p.Conf, `<LocationMatch "^/(?!\.well-known/acme-challenge/)">`)
	admin := strings.Index(p.Conf, `<LocationMatch "^/admin/">`)
	if root < 0 || admin < 0 || root > admin {
		t.Fatalf("the shorter path comes first so the longer one wins:\n%s", p.Conf)
	}
	for _, want := range []string{`AuthName "All"`, `AuthName "Staff"`, "AuthUserFile " + passwdPath(h.Env, "a.test", 1), "AuthUserFile " + passwdPath(h.Env, "a.test", 0), "Require valid-user"} {
		if !strings.Contains(p.Conf, want) {
			t.Errorf("lacks %q:\n%s", want, p.Conf)
		}
	}
	if strings.Join(p.Modules, ",") != "auth_basic,authn_core,authn_file,authz_core,authz_user" {
		t.Errorf("modules: %v", p.Modules)
	}
}

func TestWordPressHardeningIsTranslatedRuleByRule(t *testing.T) {
	h := testhost.New(t)
	writeState(t, h, `{"sites":{"a.test":{"wordpress":{"/blog/":["block_sensitive_files","block_xmlrpc","block_author_scans","no_php_in_uploads","no_php_in_includes","block_bad_bots"]}}}}`)
	p := Apache(h.Env, "a.test")
	for _, want := range []string{
		`wp-config\.php`, `<Location "/blog/xmlrpc.php">`, `(^|&)author=[0-9]`, `RewriteRule ^/blog/(index\.php)?$ - [F]`,
		`wp-content/uploads/.*\.(php[0-9]?|phtml|phar|pht)$`, `wp-includes/(?!js/tinymce/wp-tinymce\.php$|ms-files\.php$).*\.php$`,
		`sqlmap|nikto|wpscan`, "Require all denied",
	} {
		if !strings.Contains(p.Conf, want) {
			t.Errorf("lacks %q:\n%s", want, p.Conf)
		}
	}
}

func TestHotlinkProtectionAllowsNoReferrerTheSiteItselfAndTheListedSites(t *testing.T) {
	h := testhost.New(t)
	writeState(t, h, `{"sites":{"a.test":{"hotlink":{"allowed":["partner.example","*.cdn.example"],"extensions":["jpg","png"]}}}}`)
	p := Apache(h.Env, "a.test")
	for _, want := range []string{
		"RewriteCond %{HTTP_REFERER} ^https?://\n", `RewriteCond %{HTTP_REFERER}@@%{HTTP_HOST} !^https?://([^/:@]+)(:[0-9]+)?[^@]*@@\1(:[0-9]+)?$ [NC]`, `!^https?://partner\.example(:[0-9]+)?(/|$) [NC]`,
		`!^https?://([^/:]+\.)?cdn\.example(:[0-9]+)?(/|$) [NC]`, `RewriteRule ^(?!.*/\.).*\.(jpg|png)$ - [F,NC]`,
	} {
		if !strings.Contains(p.Conf, want) {
			t.Errorf("lacks %q:\n%s", want, p.Conf)
		}
	}
	var changed bool
	for _, f := range p.Findings {
		changed = changed || f.Level == "changed" && f.Feature == "Hotlink protection"
	}
	if !changed {
		t.Error("the Host-name approximation of server_names must be said")
	}
}

func TestWhatHasNoApacheEquivalentIsReportedNeverDropped(t *testing.T) {
	h := testhost.New(t)
	writeState(t, h, `{"global":[{"kind":"ip","value":"9.9.9.9","action":"deny"}],"sites":{"a.test":{"limits":[{"name":"x","match":"prefix","path":"/","rate":10,"unit":"s","burst":5,"enabled":true},{"name":"off","match":"prefix","path":"/a/","rate":1,"unit":"s","enabled":false}],"access":[{"kind":"ua","value":"bad","action":"deny"}],"countries":{"mode":"allow_only","codes":["NL"]}}}}`)
	p := Apache(h.Env, "a.test")
	got := ""
	for _, f := range p.Findings {
		if f.Level == "unsupported" {
			got += f.Feature + "|"
		}
	}
	for _, want := range []string{"Country restriction", "Traffic limits"} {
		if !strings.Contains(got, want) {
			t.Errorf("%s must be reported: %s", want, got)
		}
	}
	for _, f := range p.Findings {
		if f.Feature == "Traffic limits" && !strings.Contains(f.Message, "1 traffic limit ") {
			t.Errorf("only enabled limits count: %s", f.Message)
		}
	}
	if strings.Contains(got, "Allow and deny list") {
		t.Errorf("the lists are translated, not reported lost: %s", got)
	}
	if strings.Contains(p.Conf, "Countries") || strings.Contains(p.Conf, "limit_req") {
		t.Errorf("nothing is invented for what cannot be translated:\n%s", p.Conf)
	}
}

func TestAccessListsAreTranslatedWithAllowWinningAndTheMostSpecificNetworkDeciding(t *testing.T) {
	st := State{
		Global: []Access{{Kind: KindIP, Value: "10.0.0.0/8", Action: ActionDeny}, {Kind: KindIP, Value: "10.1.0.0/16", Action: ActionAllow}, {Kind: KindIP, Value: "10.1.2.0/24", Action: ActionDeny}},
		Sites:  map[string]*Site{"a.test": {Access: []Access{{Kind: KindUA, Value: "Good#Bot", Action: ActionAllow}, {Kind: KindURL, Value: "/secret", Action: ActionDeny}}, AccessStatus: 404}},
	}
	conf, findings := apacheAccess(st, "a.test")
	for _, want := range []string{
		`<Location "/">`, `Require expr "%{REQUEST_URI} =~ m#^/\.well-known/acme-challenge/#"`,
		"<RequireAll>\n            Require ip 10.1.0.0/16\n            Require not ip 10.1.2.0/24\n        </RequireAll>",
		`m#Good\x23Bot#i`, `Require expr "!(%{REQUEST_URI} =~ m#^/secret#)"`, "Require not ip 10.0.0.0/8", "Require not ip 10.1.2.0/24",
	} {
		if !strings.Contains(conf, want) {
			t.Errorf("lacks %q:\n%s", want, conf)
		}
	}
	var status bool
	for _, f := range findings {
		status = status || f.Level == "changed" && strings.Contains(f.Message, "404")
	}
	if !status {
		t.Error("a refusal status Apache cannot send must be said")
	}
	if c, _ := apacheAccess(State{}, "a.test"); c != "" {
		t.Errorf("no list, no rules: %s", c)
	}
}

func TestAPasswordIsStillAskedForWhenAnAccessListAllowsTheVisitor(t *testing.T) {
	h := testhost.New(t)
	writeState(t, h, `{"sites":{"a.test":{"access":[{"kind":"ip","value":"1.2.3.4","action":"allow"}],"password":[{"path":"/admin/","realm":"Admin"}]}}}`)
	p := Apache(h.Env, "a.test")
	if i, j := strings.Index(p.Conf, "<Location \"/\">"), strings.Index(p.Conf, "AuthType Basic"); i < 0 || j < 0 || i > j {
		t.Fatalf("the access rules come before the password section:\n%s", p.Conf)
	}
	if !strings.Contains(p.Conf, "AuthMerging And") {
		t.Errorf("the password must be met in addition to the access rules:\n%s", p.Conf)
	}
}

func TestAWebsiteWithoutProtectionHasNothingToTranslate(t *testing.T) {
	h := testhost.New(t)
	if p := Apache(h.Env, "plain.test"); p.Conf != "" || len(p.Findings) != 0 {
		t.Errorf("%+v", p)
	}
}
