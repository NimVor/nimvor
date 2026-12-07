package webprotect

import (
	"fmt"
	"net/netip"
	"sort"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/webserver"
)

// Traffic limits on Apache. Apache has no request limiter of its own and the modules that exist (mod_qos, mod_evasive) count per
// connection address and block the whole client, not one path, so the limits run as ModSecurity rules, which keep a counter per
// visitor address and rule in a collection, let it drain at the rule's rate, and answer only the matching path. The counter
// works like Nginx's limit_req with nodelay: the first burst+1 requests pass, then the visitor gets the limit's status until the
// counter has drained; rejected requests do not count. The rules need the ModSecurity engine on for the website (see the sites
// package, which switches it on and removes the Core Rule Set from a website that only uses limits).

const (
	// LimitRuleBase is the first rule ID of the limits (the Core Rule Set starts at 900000, custom rules end at 99999).
	LimitRuleBase  = 700000
	limitRuleBlock = 100
	// MaxLimitRuleSites bounds how many websites can have limits: each limit has a block of rule IDs.
	maxLimitOrdinal = (900000 - LimitRuleBase) / limitRuleBlock
)

func limitOrdinals(st State) map[string]int {
	var domains []string
	for d, s := range st.Sites {
		if hasEnabledLimit(s) {
			domains = append(domains, d)
		}
	}
	sort.Strings(domains)
	out := map[string]int{}
	n := 0
	for _, d := range domains {
		out[d] = n
		for _, l := range st.Sites[d].Limits {
			if l.Enabled {
				n++
			}
		}
	}
	return out
}

// ApacheLimits returns a website's traffic limits as ModSecurity rules (the inside of its virtual host), how many limits there
// are and what changed in the translation. The rules are "" when the website has no enabled limit.
func ApacheLimits(e *host.Env, domain string) (rules string, count int, findings []webserver.Finding) {
	st := Load(e)
	s := st.Sites[domain]
	if !hasEnabledLimit(s) {
		return "", 0, nil
	}
	find := func(level, msg string) {
		findings = append(findings, webserver.Finding{Feature: "Traffic limits", Level: level, Message: msg})
	}
	status := s.LimitStatus
	if !ValidLimitStatus(status) {
		status = 429
	}
	if status == 444 {
		status = 429
		find("changed", "Nginx closes the connection without an answer (444) when a limit trips; Apache answers 429 Too Many Requests.")
	}
	// Addresses that are never limited: the allow-listed ones (the most specific network decides, as for the access lists).
	var exempt []exemptNet
	if st.hasGlobal() {
		exempt = append(exempt, exemptNets(st.Global)...)
	}
	exempt = append(exempt, exemptNets(s.Access)...)

	ord := limitOrdinals(st)[domain]
	var b strings.Builder
	perUA := false
	for _, l := range s.Limits {
		if !l.Enabled {
			continue
		}
		if ord >= maxLimitOrdinal {
			find("unsupported", "There are too many traffic limits on this server to number their rules; this limit is not applied.")
			continue
		}
		count++
		id := LimitRuleBase + ord*limitRuleBlock
		ord++
		perUA = perUA || l.PerUA
		end := fmt.Sprintf("NVL_END_%d", id)
		rx := "^" + quoteRe(l.Path)
		if l.Match == "exact" {
			rx += "$"
		}
		period := 1
		if l.Unit == "m" {
			period = 60
		}
		fmt.Fprintf(&b, "    # Traffic limit %q: %d request(s) per %s from one address, burst %d\n", l.Name, l.Rate, map[string]string{"s": "second", "m": "minute"}[l.Unit], l.Burst)
		fmt.Fprintf(&b, "    SecRule REQUEST_FILENAME \"!@rx %s\" \"id:%d,phase:1,pass,nolog,skipAfter:%s\"\n", rx, id, end)
		if l.skipsStatic() {
			fmt.Fprintf(&b, "    SecRule REQUEST_FILENAME \"@rx (?i)\\.(%s)$\" \"id:%d,phase:1,pass,nolog,skipAfter:%s\"\n", staticExt, id+6, end)
		}
		// Certificates keep renewing whatever the limit.
		fmt.Fprintf(&b, "    SecRule REQUEST_FILENAME \"@beginsWith /.well-known/acme-challenge/\" \"id:%d,phase:1,pass,nolog,skipAfter:%s\"\n", id+1, end)
		next := id + 10
		for _, x := range exempt {
			if next >= id+limitRuleBlock-5 {
				find("review", "More allow-listed networks than a traffic limit can exempt were skipped.")
				break
			}
			if len(x.inner) == 0 {
				fmt.Fprintf(&b, "    SecRule REMOTE_ADDR \"@ipMatch %s\" \"id:%d,phase:1,pass,nolog,skipAfter:%s\"\n", x.net, next, end)
			} else {
				fmt.Fprintf(&b, "    SecRule REMOTE_ADDR \"@ipMatch %s\" \"id:%d,phase:1,pass,nolog,chain,skipAfter:%s\"\n        SecRule REMOTE_ADDR \"!@ipMatch %s\"\n", x.net, next, end, strings.Join(x.inner, ","))
			}
			next++
		}
		fmt.Fprintf(&b, "    SecAction \"id:%d,phase:1,pass,nolog,initcol:ip=%%{REMOTE_ADDR}_nvl%d\"\n", id+2, id)
		// ModSecurity drains in whole periods, so the counter is kept in units of 1/period of a request: a request adds
		// period units and every second drains rate units, which is a smooth drain of rate requests per period.
		fmt.Fprintf(&b, "    SecAction \"id:%d,phase:1,pass,nolog,setvar:ip.n=+0,deprecatevar:ip.n=%d/1\"\n", id+3, l.Rate)
		fmt.Fprintf(&b, "    SecRule IP:N \"@gt %d\" \"id:%d,phase:1,deny,status:%d,log,msg:'Traffic limit %s'\"\n", l.Burst*period, id+4, status, l.Name)
		fmt.Fprintf(&b, "    SecAction \"id:%d,phase:1,pass,nolog,setvar:ip.n=+%d\"\n    SecMarker %s\n", id+5, period, end)
	}
	if perUA {
		find("changed", "A limit that counts an address together with its browser identification counts the address alone on Apache (stricter).")
	}
	find("review", "Limits run as ModSecurity rules: the counter drains at the limit's rate like Nginx's, but is kept in ModSecurity's own store.")
	return b.String(), count, findings
}

type exemptNet struct {
	net   string
	inner []string // denied networks inside it, which are not exempt
}

// msNet writes a network the way ModSecurity's address matching reads it: a single address has no prefix length (it refuses /32 and
// /128).
func msNet(p netip.Prefix) string {
	if p.IsSingleIP() {
		return p.Addr().String()
	}
	return p.String()
}

// exemptNets is a list's effective allowed networks, each with the more specific denied networks inside it.
func exemptNets(list []Access) []exemptNet {
	seen := map[netip.Prefix]string{}
	for _, a := range list {
		if a.Kind != KindIP {
			continue
		}
		ps, err := ParseAddresses(a.Value)
		if err != nil {
			continue
		}
		for _, p := range ps {
			if old, ok := seen[p]; !ok || a.Action == ActionAllow && old != ActionAllow {
				seen[p] = a.Action
			}
		}
	}
	keys := make([]netip.Prefix, 0, len(seen))
	for p := range seen {
		keys = append(keys, p)
	}
	sort.Slice(keys, func(i, j int) bool { return keys[i].String() < keys[j].String() })
	var out []exemptNet
	for _, p := range keys {
		if seen[p] != ActionAllow {
			continue
		}
		x := exemptNet{net: msNet(p)}
		for _, q := range keys {
			if q != p && seen[q] == ActionDeny && q.Bits() > p.Bits() && p.Contains(q.Addr()) {
				x.inner = append(x.inner, msNet(q))
			}
		}
		out = append(out, x)
	}
	return out
}
