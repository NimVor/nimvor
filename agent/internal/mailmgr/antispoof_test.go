package mailmgr

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestOwnDomainsListsOnlyLocalDomains(t *testing.T) {
	d := Data{Domains: map[string]Domain{"b.example": {}, "A.example": {}, "relay.example": {}}, Routing: map[string]string{"relay.example": RouteRemote}}
	got := ownDomains(d)
	if got != spamMarker+"\na.example\nb.example\n" {
		t.Errorf("map = %q", got)
	}
	if ownDomains(Data{}) != spamMarker+"\n" {
		t.Error("an empty map is only the marker")
	}
}

func TestAntiSpoofRuleKeepsItsGuards(t *testing.T) {
	lua := antiSpoofLua()
	// Lua comments start with "--"; a "#" line is a syntax error for Rspamd's loader (seen on a real host).
	if !strings.HasPrefix(lua, "-- "+spamMarker+"\n") {
		t.Errorf("the rule must start with a Lua comment: %.60q", lua)
	}
	for _, want := range []string{
		spamMarker, antiSpoofSymbol, "/etc/rspamd/local.d/" + ownDomainsMap,
		"task:get_user()", "ip:is_local()", "DKIM_TRACE", "score = 8.0",
	} {
		if !strings.Contains(lua, want) {
			t.Errorf("rule lacks %q", want)
		}
	}
	if strings.Contains(rspamdFiles(Spam{AddHeader: 6, Reject: 15})[ownDomainsLua], antiSpoofSymbol) {
		t.Error("the rule is written although it is off")
	}
	if !strings.Contains(rspamdFiles(Spam{AddHeader: 6, Reject: 15, OwnDomainSpoof: true})[ownDomainsLua], antiSpoofSymbol) {
		t.Error("the rule is missing although it is on")
	}
}

func TestSpamConfigureOwnDomainSpoof(t *testing.T) {
	h, r := setup(t)
	h.Env.Cfg.SimulateCommands = true
	if _, err := call(t, r, "mail.configure", map[string]any{"hostname": "mail.example.com", "confirm_edit_package_config": true}); err != nil {
		t.Fatal(err)
	}
	if _, err := call(t, r, "mail.domain_add", map[string]any{"domain": "example.com"}); err != nil {
		t.Fatal(err)
	}
	os.MkdirAll(filepath.Join(h.Base, "etc/rspamd/local.d"), 0o755)
	os.WriteFile(filepath.Join(h.Base, "usr/bin/rspamd"), nil, 0o755)
	local := func(n string) string { return filepath.Join(h.Base, "etc/rspamd/local.d", n) }
	read := func(n string) string { b, _ := os.ReadFile(local(n)); return string(b) }

	// On: the rule and the domains are written.
	if _, err := call(t, r, "mail.spam_configure", map[string]any{"enabled": true, "add_header": 6, "reject": 15, "own_domain_spoof": true}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(read(ownDomainsLua), antiSpoofSymbol) || !strings.Contains(read(ownDomainsMap), "example.com\n") {
		t.Fatalf("rule or map missing:\n%s\n%s", read(ownDomainsLua), read(ownDomainsMap))
	}

	// A domain added later reaches the map without touching the rule.
	if _, err := call(t, r, "mail.domain_add", map[string]any{"domain": "second.org"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(read(ownDomainsMap), "second.org\n") {
		t.Errorf("map not updated:\n%s", read(ownDomainsMap))
	}

	// Saving the spam settings without the field keeps the choice.
	if _, err := call(t, r, "mail.spam_configure", map[string]any{"enabled": true, "add_header": 5, "reject": 15}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(read(ownDomainsLua), antiSpoofSymbol) {
		t.Error("the choice was lost")
	}

	// Off: NimVor's rule is emptied.
	if _, err := call(t, r, "mail.spam_configure", map[string]any{"enabled": true, "add_header": 5, "reject": 15, "own_domain_spoof": false}); err != nil {
		t.Fatal(err)
	}
	if strings.Contains(read(ownDomainsLua), antiSpoofSymbol) || !strings.HasPrefix(read(ownDomainsLua), "-- "+spamMarker) {
		t.Errorf("rule not switched off:\n%s", read(ownDomainsLua))
	}
}

func TestOwnDomainSpoofKeepsAForeignRule(t *testing.T) {
	h, r := setup(t)
	h.Env.Cfg.SimulateCommands = true
	if _, err := call(t, r, "mail.configure", map[string]any{"hostname": "mail.example.com", "confirm_edit_package_config": true}); err != nil {
		t.Fatal(err)
	}
	os.MkdirAll(filepath.Join(h.Base, "etc/rspamd/local.d"), 0o755)
	os.WriteFile(filepath.Join(h.Base, "usr/bin/rspamd"), nil, 0o755)
	own := filepath.Join(h.Base, "etc/rspamd/local.d", ownDomainsLua)
	os.WriteFile(own, []byte("-- the administrator's own rules\n"), 0o644)

	// Switched off: someone else's file is not touched.
	if _, err := call(t, r, "mail.spam_configure", map[string]any{"enabled": true, "add_header": 6, "reject": 15, "own_domain_spoof": false}); err != nil {
		t.Fatal(err)
	}
	if b, _ := os.ReadFile(own); !strings.Contains(string(b), "administrator's own") {
		t.Error("a file NimVor did not write was replaced")
	}
	// Switched on: replacing it needs confirmation.
	_, err := call(t, r, "mail.spam_configure", map[string]any{"enabled": true, "add_header": 6, "reject": 15, "own_domain_spoof": true})
	if code(err) != "conflict" {
		t.Fatalf("err = %v", err)
	}
	if _, err := call(t, r, "mail.spam_configure", map[string]any{"enabled": true, "add_header": 6, "reject": 15, "own_domain_spoof": true, "confirm_replace": true}); err != nil {
		t.Fatal(err)
	}
	if b, _ := os.ReadFile(own); !strings.Contains(string(b), antiSpoofSymbol) {
		t.Error("not replaced after confirmation")
	}
}
