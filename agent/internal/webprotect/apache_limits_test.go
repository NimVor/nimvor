package webprotect

import (
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/testhost"
)

func TestALimitBecomesACounterThatDrainsAtItsRateAndOnlyRefusesItsOwnPath(t *testing.T) {
	h := testhost.New(t)
	writeState(t, h, `{"global":[{"kind":"ip","value":"10.0.0.0/8","action":"allow"},{"kind":"ip","value":"10.9.0.0/16","action":"deny"}],"sites":{"a.test":{"limit_status":503,"limits":[{"name":"login","match":"prefix","path":"/login","rate":6,"unit":"m","burst":2,"enabled":true},{"name":"api","match":"exact","path":"/api","rate":2,"unit":"s","burst":0,"enabled":true},{"name":"off","match":"prefix","path":"/x","rate":1,"unit":"s","enabled":false}]}}}`)
	rules, n, findings := ApacheLimits(h.Env, "a.test")
	if n != 2 {
		t.Fatalf("only enabled limits count: %d", n)
	}
	for _, want := range []string{
		`SecRule REQUEST_FILENAME "!@rx ^/login" "id:700000,phase:1,pass,nolog,skipAfter:NVL_END_700000"`,
		`SecRule REQUEST_FILENAME "@beginsWith /.well-known/acme-challenge/"`,
		`SecRule REMOTE_ADDR "@ipMatch 10.0.0.0/8" "id:700010,phase:1,pass,nolog,chain,skipAfter:NVL_END_700000"`, `SecRule REMOTE_ADDR "!@ipMatch 10.9.0.0/16"`,
		`initcol:ip=%{REMOTE_ADDR}_nvl700000`, `setvar:ip.n=+0,deprecatevar:ip.n=6/1`,
		`SecRule IP:N "@gt 120" "id:700004,phase:1,deny,status:503`, `setvar:ip.n=+60`,
		`SecRule REQUEST_FILENAME "!@rx ^/api$" "id:700100,`, `SecRule IP:N "@gt 0" "id:700104,phase:1,deny,status:503`, `setvar:ip.n=+1"`,
	} {
		if !strings.Contains(rules, want) {
			t.Errorf("lacks %q:\n%s", want, rules)
		}
	}
	if strings.Contains(rules, "/x") {
		t.Error("a disabled limit writes nothing")
	}
	var review bool
	for _, f := range findings {
		review = review || f.Level == "review"
		if f.Level == "unsupported" {
			t.Errorf("nothing is lost here: %+v", f)
		}
	}
	if !review {
		t.Error("the different store must be said")
	}
}

func TestALimitThatNginxAnswersWithoutAReplyAndOneCountedPerBrowserAreSaidToChange(t *testing.T) {
	h := testhost.New(t)
	writeState(t, h, `{"sites":{"a.test":{"limit_status":444,"limits":[{"name":"x","match":"prefix","path":"/","rate":5,"unit":"s","burst":1,"per_ua":true,"enabled":true}]}}}`)
	rules, _, findings := ApacheLimits(h.Env, "a.test")
	if !strings.Contains(rules, "status:429") {
		t.Errorf("444 has no Apache equivalent:\n%s", rules)
	}
	var closed, ua bool
	for _, f := range findings {
		closed = closed || f.Level == "changed" && strings.Contains(f.Message, "444")
		ua = ua || f.Level == "changed" && strings.Contains(f.Message, "browser identification")
	}
	if !closed || !ua {
		t.Errorf("both differences must be said: %+v", findings)
	}
}

func TestRuleIDsDoNotCollideBetweenWebsites(t *testing.T) {
	h := testhost.New(t)
	writeState(t, h, `{"sites":{"a.test":{"limits":[{"name":"x","match":"prefix","path":"/","rate":5,"unit":"s","enabled":true}]},"b.test":{"limits":[{"name":"x","match":"prefix","path":"/","rate":5,"unit":"s","enabled":true}]}}}`)
	a, _, _ := ApacheLimits(h.Env, "a.test")
	b, _, _ := ApacheLimits(h.Env, "b.test")
	if !strings.Contains(a, "id:700000,") || !strings.Contains(b, "id:700100,") || strings.Contains(b, "id:700000,") {
		t.Errorf("each limit has its own block of rule IDs:\nA:\n%s\nB:\n%s", a, b)
	}
}

func TestNoLimitsNoRules(t *testing.T) {
	h := testhost.New(t)
	if r, n, f := ApacheLimits(h.Env, "none.test"); r != "" || n != 0 || len(f) != 0 {
		t.Errorf("%q %d %v", r, n, f)
	}
}

func TestStaticFilesAreNotCountedUnlessAskedFor(t *testing.T) {
	st := State{Sites: map[string]*Site{"a.test": {Limits: []Limit{
		{Name: "all", Match: "prefix", Path: "/", Rate: 5, Unit: "s", Enabled: true},
		{Name: "files", Match: "prefix", Path: "/", Rate: 5, Unit: "s", Enabled: true, CountStatic: true},
		{Name: "login", Match: "exact", Path: "/x.png", Rate: 5, Unit: "s", Enabled: true},
	}}}}
	out := renderLimitsHTTP(st)
	if n := strings.Count(out, `"~*\.(jpe?g|png`); n != 1 {
		t.Fatalf("static skip lines = %d, want 1 (counting rule and exact rule keep files)\n%s", n, out)
	}
	if !(Limit{Match: "prefix"}).skipsStatic() || (Limit{Match: "prefix", CountStatic: true}).skipsStatic() || (Limit{Match: "exact"}).skipsStatic() {
		t.Fatal("skipsStatic wrong")
	}
}
