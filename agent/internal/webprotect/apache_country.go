package webprotect

import (
	"fmt"
	"net/netip"
	"path/filepath"
	"sort"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/webserver"
)

// Country restrictions on Apache. NimVor resolves a country to its networks itself, so no GeoIP module is needed: the networks of the
// restriction's countries are written to a file and ModSecurity's address matching, which keeps them in a prefix tree, decides
// (checked with 300,000 networks and IPv6). Like Nginx, an allow entry of any kind in the access lists beats the restriction, the
// certificate challenge is always served, and private networks are never refused by an "only these countries" restriction.

const (
	// CountryRuleBase is the first rule ID of the country rules (below the limits' range).
	CountryRuleBase  = 600000
	countryRuleBlock = 100
	maxCountryOrd    = (LimitRuleBase - CountryRuleBase) / countryRuleBlock
	// CountriesDir is the folder of the networks' files inside an Apache instance's folder.
	CountriesDir = "countries"
)

func countryOrdinals(st State) map[string]int {
	var domains []string
	for d, s := range st.Sites {
		if s != nil && s.Countries != nil {
			domains = append(domains, d)
		}
	}
	sort.Strings(domains)
	out := map[string]int{}
	for i, d := range domains {
		out[d] = i
	}
	return out
}

// ApacheCountries returns a website's country restriction as ModSecurity rules, the networks file they read (path to contents) and
// what changed. instance is the folder of the Apache instance the files are written into. The rules are "" without a restriction.
func ApacheCountries(e *host.Env, domain, instance string) (rules string, files map[string]string, findings []webserver.Finding) {
	st := Load(e)
	s := st.Sites[domain]
	if s == nil || s.Countries == nil {
		return "", nil, nil
	}
	find := func(level, msg string) {
		findings = append(findings, webserver.Finding{Feature: "Country restriction", Level: level, Message: msg})
	}
	ord := countryOrdinals(st)[domain]
	if ord >= maxCountryOrd {
		find("unsupported", "There are too many country restrictions on this server to number their rules; this one is not applied.")
		return "", nil, findings
	}
	c := s.Countries
	// The networks of the restriction's countries (what Nginx's map uses), one per line.
	seen := map[string]bool{}
	var prefixes []string
	for _, code := range c.Codes {
		for _, p := range st.Geo[code] {
			pf, err := netip.ParsePrefix(p)
			if err != nil {
				continue
			}
			if !seen[p] {
				seen[p] = true
				prefixes = append(prefixes, msNet(pf.Masked()))
			}
		}
	}
	if len(prefixes) == 0 {
		find("unsupported", "The networks of the chosen countries are not known to the agent, so the restriction cannot be written. Save the restriction again in the panel.")
		return "", nil, findings
	}
	sort.Strings(prefixes)
	file := filepath.Join(instance, CountriesDir, countrySetID(c)+".txt")
	files = map[string]string{file: strings.Join(prefixes, "\n") + "\n"}

	status := 403
	if ValidAccessStatus(s.AccessStatus) {
		status = s.AccessStatus
	} else if ValidAccessStatus(st.GlobalStatus) {
		status = st.GlobalStatus
	}
	if status == 444 {
		status = 403
		find("changed", "Nginx closes the connection without an answer (444) for a refused visitor; Apache answers 403.")
	}
	id := CountryRuleBase + ord*countryRuleBlock
	end := fmt.Sprintf("NVC_END_%d", id)
	skip := func(n int, target string) string {
		return fmt.Sprintf("id:%d,phase:1,pass,nolog,skipAfter:%s", n, end)
	}
	var b strings.Builder
	label := "refuse " + strings.Join(c.Codes, " ")
	if c.Mode == CountryAllowOnly {
		label = "allow only " + strings.Join(c.Codes, " ")
	}
	fmt.Fprintf(&b, "    # Country restriction: %s\n", label)
	n := id
	fmt.Fprintf(&b, "    SecRule REQUEST_FILENAME \"@beginsWith /.well-known/acme-challenge/\" \"%s\"\n", skip(n, end))
	n++
	// An allow entry of any kind in the access lists beats the restriction.
	var lists [][]Access
	if st.hasGlobal() {
		lists = append(lists, st.Global)
	}
	lists = append(lists, s.Access)
	for _, list := range lists {
		for _, x := range exemptNets(list) {
			if n >= id+countryRuleBlock-3 {
				find("review", "More allow-listed entries than a country restriction can exempt were skipped.")
				break
			}
			if len(x.inner) == 0 {
				fmt.Fprintf(&b, "    SecRule REMOTE_ADDR \"@ipMatch %s\" \"%s\"\n", x.net, skip(n, end))
			} else {
				fmt.Fprintf(&b, "    SecRule REMOTE_ADDR \"@ipMatch %s\" \"id:%d,phase:1,pass,nolog,chain,skipAfter:%s\"\n        SecRule REMOTE_ADDR \"!@ipMatch %s\"\n", x.net, n, end, strings.Join(x.inner, ","))
			}
			n++
		}
		for _, a := range list {
			if a.Action != ActionAllow || n >= id+countryRuleBlock-3 {
				continue
			}
			switch a.Kind {
			case KindUA:
				fmt.Fprintf(&b, "    SecRule REQUEST_HEADERS:User-Agent \"@rx (?i)%s\" \"%s\"\n", quoteRe(a.Value), skip(n, end))
				n++
			case KindURL:
				fmt.Fprintf(&b, "    SecRule REQUEST_FILENAME \"@rx ^%s\" \"%s\"\n", quoteRe(a.Value), skip(n, end))
				n++
			}
		}
	}
	deny := fmt.Sprintf("id:%d,phase:1,deny,status:%d,log,msg:'Country restriction'", id+countryRuleBlock-2, status)
	if c.Mode == CountryAllowOnly {
		// Private networks are never refused.
		var private []string
		for _, p := range privateRanges {
			if !seen[p] {
				if pf, err := netip.ParsePrefix(p); err == nil {
					private = append(private, msNet(pf))
				}
			}
		}
		fmt.Fprintf(&b, "    SecRule REMOTE_ADDR \"@ipMatch %s\" \"%s\"\n", strings.Join(private, ","), skip(n, end))
		fmt.Fprintf(&b, "    SecRule REMOTE_ADDR \"!@ipMatchFromFile %s\" \"%s\"\n", file, deny)
	} else {
		fmt.Fprintf(&b, "    SecRule REMOTE_ADDR \"@ipMatchFromFile %s\" \"%s\"\n", file, deny)
	}
	fmt.Fprintf(&b, "    SecMarker %s\n", end)
	find("review", "The networks of the chosen countries are written to a file Apache's ModSecurity reads into memory (tens of megabytes for a large country list).")
	return b.String(), files, findings
}
