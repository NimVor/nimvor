package dnsmgr

import (
	"context"
	"fmt"
	"regexp"
	"strconv"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// A certificate for *.example.com is proved with a TXT record at _acme-challenge.example.com (the DNS-01 challenge). When NimVor serves the
// zone itself, the agent adds that record to the zone file and removes it afterwards, so a renewal needs nobody: certbot's hook asks the
// agent, the agent edits its own zone file. The record is added to the file's text, not to the panel's list of records, so the zone's
// other records are untouched; the panel's next full push of the zone leaves it out, which is right once the challenge is over.

// challengeTTL is short: the record is gone in a minute.
const challengeTTL = 60

var (
	serialHeadRe = regexp.MustCompile(`(?m)^; serial \d{1,10}$`)
	serialSOARe  = regexp.MustCompile(`(?m)^(\s+)\d{1,10}( ; serial)$`)
)

// ZoneFor finds the zone NimVor serves that contains name (the longest one) and name relative to it.
func ZoneFor(env *host.Env, name string) (zone, rel string, ok bool) {
	name = strings.ToLower(strings.TrimSuffix(name, "."))
	p := dnsPaths(env)
	if !configured(env, p) {
		return "", "", false
	}
	for _, z := range listZones(env, p) {
		if (name == z.Name || strings.HasSuffix(name, "."+z.Name)) && len(z.Name) > len(zone) {
			zone = z.Name
		}
	}
	if zone == "" {
		return "", "", false
	}
	if name == zone {
		return zone, "@", true
	}
	return zone, strings.TrimSuffix(name, "."+zone), true
}

// ChallengeTXT adds (or removes) the TXT record that proves control of domain at _acme-challenge.<domain>, in the zone NimVor serves
// for it. Several values may be present together (a certificate for example.com and *.example.com needs two). It changes nothing else.
func ChallengeTXT(ctx context.Context, env *host.Env, domain, value string, add bool) error {
	if strings.ContainsAny(value, "\"\\\r\n ") || value == "" || len(value) > 255 {
		return actions.InvalidParams("validation: not a challenge value")
	}
	zone, rel, ok := ZoneFor(env, "_acme-challenge."+domain)
	if !ok {
		return actions.Conflict("NimVor's DNS server does not serve a zone for " + domain + ". Add the zone on the DNS page and point the domain's name servers here, or use another DNS provider.")
	}
	mu.Lock()
	defer mu.Unlock()
	d := active(env)
	p := pathsFor(env, d)
	b, err := env.Root.ReadFile(p.zoneFile(zone))
	if err != nil {
		return actions.NotFound("The zone file of " + zone + " could not be read.")
	}
	text := string(b)
	line := fmt.Sprintf("%s\t%d\tIN\tTXT\t%s\n", rel, challengeTTL, quoteTXT(value))
	switch {
	case add && strings.Contains(text, line):
		return nil // already there
	case add:
		if !strings.HasSuffix(text, "\n") {
			text += "\n"
		}
		text += line
	case strings.Contains(text, line):
		text = strings.Replace(text, line, "", 1)
	default:
		return nil // already gone
	}
	serial := NextSerial(FileSerial(text), env.Now())
	text = serialHeadRe.ReplaceAllString(text, "; serial "+strconv.FormatUint(uint64(serial), 10))
	text = serialSOARe.ReplaceAllString(text, "${1}"+strconv.FormatUint(uint64(serial), 10)+"${2}")
	var secondaries []string
	for _, zi := range listZones(env, p) {
		if zi.Name == zone {
			secondaries = zi.Secondaries
		}
	}
	_, err = applyContent(ctx, env, zone, secondaries, text, serial)
	return err
}
