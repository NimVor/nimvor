package webprotect

import (
	"fmt"
	"net/netip"
	"sort"
	"strings"
)

// apacheAccess is a website's allow and deny lists (its own and the server-wide one) in Apache form. It reproduces the Nginx
// verdicts: an allow entry of any kind wins over every deny entry; inside one list an address is judged by the most specific
// network that holds it (allow wins between identical networks); browsers and URLs are matched as case-insensitive and prefix
// patterns; the certificate challenge path is always served. The access is checked for the whole website (Location "/"), so
// reverse-proxied websites are covered too.
func apacheAccess(st State, domain string) (conf string, findings []apacheFinding) {
	s := st.Sites[domain]
	var lists [][]Access
	if st.hasGlobal() {
		lists = append(lists, st.Global)
	}
	if s != nil && len(s.Access) > 0 {
		lists = append(lists, s.Access)
	}
	if len(lists) == 0 {
		return "", nil
	}
	var allow, deny []string // lines inside the two branches
	var denyIPs []string
	for _, list := range lists {
		a, d := apacheIPRules(list)
		allow = append(allow, a...)
		denyIPs = append(denyIPs, d...)
		for _, e := range list {
			switch e.Kind {
			case KindUA:
				rx := "%{HTTP_USER_AGENT} =~ m#" + exprRe(e.Value) + "#i"
				if e.Action == ActionAllow {
					allow = append(allow, fmt.Sprintf("        Require expr \"%s\"", rx))
				} else {
					deny = append(deny, fmt.Sprintf("            Require expr \"!(%s)\"", rx))
				}
			case KindURL:
				rx := "%{REQUEST_URI} =~ m#^" + exprRe(e.Value) + "#"
				if e.Action == ActionAllow {
					allow = append(allow, fmt.Sprintf("        Require expr \"%s\"", rx))
				} else {
					deny = append(deny, fmt.Sprintf("            Require expr \"!(%s)\"", rx))
				}
			}
		}
	}
	for _, d := range denyIPs {
		deny = append(deny, "            Require not ip "+d)
	}
	var b strings.Builder
	b.WriteString("    # Access lists\n    <Location \"/\">\n        <RequireAny>\n")
	b.WriteString("        Require expr \"%{REQUEST_URI} =~ m#^/\\.well-known/acme-challenge/#\"\n")
	for _, l := range allow {
		b.WriteString(l + "\n")
	}
	b.WriteString("        <RequireAll>\n            Require all granted\n")
	for _, l := range deny {
		b.WriteString(l + "\n")
	}
	b.WriteString("        </RequireAll>\n        </RequireAny>\n    </Location>\n")
	status := 403
	if s != nil && ValidAccessStatus(s.AccessStatus) {
		status = s.AccessStatus
	} else if ValidAccessStatus(st.GlobalStatus) {
		status = st.GlobalStatus
	}
	if status != 403 {
		findings = append(findings, apacheFinding{"Allow and deny list", "changed", fmt.Sprintf("Refused visitors are answered with %d on Nginx; Apache answers 403 (it cannot send another status or close the connection from an access rule).", status)})
	}
	findings = append(findings, apacheFinding{"Allow and deny list", "review", "Addresses are judged by the address Apache sees (the real visitor address when that setting is on), the same as on Nginx."})
	return b.String(), findings
}

type apacheFinding struct{ Feature, Level, Message string }

// exprRe quotes a pattern for an Apache expression regular expression written between # characters.
func exprRe(v string) string { return strings.ReplaceAll(quoteRe(v), "#", `\x23`) }

// apacheIPRules turns one list's address entries into the lines that grant access (an allowed network, less the more specific
// networks that are denied) and the networks that refuse it (a denied network is refused unless something else allows it, which
// the grant lines already cover).
func apacheIPRules(list []Access) (allowLines, denyNets []string) {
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
	for _, p := range keys {
		if seen[p] == ActionDeny {
			denyNets = append(denyNets, p.String())
			continue
		}
		var inner []string
		for _, q := range keys {
			if q != p && seen[q] == ActionDeny && q.Bits() > p.Bits() && p.Contains(q.Addr()) {
				inner = append(inner, q.String())
			}
		}
		if len(inner) == 0 {
			allowLines = append(allowLines, "        Require ip "+p.String())
			continue
		}
		allowLines = append(allowLines, "        <RequireAll>\n            Require ip "+p.String())
		for _, q := range inner {
			allowLines[len(allowLines)-1] += "\n            Require not ip " + q
		}
		allowLines[len(allowLines)-1] += "\n        </RequireAll>"
	}
	return allowLines, denyNets
}
