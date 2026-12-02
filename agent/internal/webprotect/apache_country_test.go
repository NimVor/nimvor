package webprotect

import (
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/testhost"
)

const countryState = `{"geo":{"NL":["203.0.113.0/24","2001:db8::/32","192.0.2.5/32"]},"global":[{"kind":"ip","value":"198.51.100.7","action":"allow"}],"sites":{"deny.test":{"access_status":404,"countries":{"mode":"deny","codes":["NL"]},"access":[{"kind":"ua","value":"Good.Bot","action":"allow"},{"kind":"url","value":"/open","action":"allow"}]},"only.test":{"access_status":404,"countries":{"mode":"allow_only","codes":["NL"]}},"none.test":{}}}`

func TestARestrictionBecomesANetworksFileAndRulesThatAllowEntriesAndTheChallengeBeat(t *testing.T) {
	h := testhost.New(t)
	writeState(t, h, countryState)
	rules, files, findings := ApacheCountries(h.Env, "deny.test", "/etc/nimvor-apache-live")
	for _, want := range []string{
		`SecRule REQUEST_FILENAME "@beginsWith /.well-known/acme-challenge/" "id:600000,phase:1,pass,nolog,skipAfter:NVC_END_600000"`,
		`SecRule REMOTE_ADDR "@ipMatch 198.51.100.7" "id:600001`, // a single address has no /32: ModSecurity refuses it
		`SecRule REQUEST_HEADERS:User-Agent "@rx (?i)Good\.Bot"`, `SecRule REQUEST_FILENAME "@rx ^/open"`,
		`SecRule REMOTE_ADDR "@ipMatchFromFile /etc/nimvor-apache-live/countries/`, `deny,status:404,log,msg:'Country restriction'`,
	} {
		if !strings.Contains(rules, want) {
			t.Errorf("lacks %q:\n%s", want, rules)
		}
	}
	if len(files) != 1 {
		t.Fatalf("one networks file: %v", files)
	}
	for path, text := range files {
		if !strings.HasPrefix(path, "/etc/nimvor-apache-live/countries/") || text != "192.0.2.5\n2001:db8::/32\n203.0.113.0/24\n" {
			t.Errorf("%s:\n%s", path, text)
		}
	}
	for _, f := range findings {
		if f.Level == "unsupported" {
			t.Errorf("nothing is lost: %+v", f)
		}
	}
}

func TestAnOnlyTheseCountriesRestrictionNeverRefusesPrivateNetworks(t *testing.T) {
	h := testhost.New(t)
	writeState(t, h, countryState)
	rules, _, _ := ApacheCountries(h.Env, "only.test", "/i")
	if !strings.Contains(rules, `"!@ipMatchFromFile /i/countries/`) || !strings.Contains(rules, "status:404") {
		t.Errorf("refused unless in the file, with the website's status:\n%s", rules)
	}
	private := ""
	for _, l := range strings.Split(rules, "\n") {
		if strings.Contains(l, "@ipMatch 0.0.0.0/8") {
			private = l
		}
	}
	if !strings.Contains(private, "10.0.0.0/8") || !strings.Contains(private, "::1,") || strings.Contains(private, "/128") || !strings.Contains(private, "skipAfter") {
		t.Errorf("private networks skip the restriction (single addresses written without a prefix):\n%s", rules)
	}
}

func TestARestrictionWithoutKnownNetworksIsReportedLostNotWrittenEmpty(t *testing.T) {
	h := testhost.New(t)
	writeState(t, h, `{"sites":{"a.test":{"countries":{"mode":"deny","codes":["NL"]}}}}`)
	rules, files, findings := ApacheCountries(h.Env, "a.test", "/i")
	if rules != "" || files != nil || len(findings) != 1 || findings[0].Level != "unsupported" {
		t.Errorf("%q %v %v", rules, files, findings)
	}
	if r, f, fi := ApacheCountries(h.Env, "none.test", "/i"); r != "" || f != nil || fi != nil {
		t.Error("no restriction, no rules")
	}
}

func TestLimitExemptionsAreWrittenWithoutAPrefixLengthForSingleAddresses(t *testing.T) {
	h := testhost.New(t)
	writeState(t, h, `{"global":[{"kind":"ip","value":"198.51.100.7","action":"allow"}],"sites":{"a.test":{"limits":[{"name":"x","match":"prefix","path":"/","rate":5,"unit":"s","enabled":true}]}}}`)
	rules, _, _ := ApacheLimits(h.Env, "a.test")
	if !strings.Contains(rules, `@ipMatch 198.51.100.7"`) || strings.Contains(rules, "/32") {
		t.Errorf("ModSecurity refuses a /32 network:\n%s", rules)
	}
}
