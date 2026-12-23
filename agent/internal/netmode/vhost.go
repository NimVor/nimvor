package netmode

import (
	"fmt"
	"net"
	"regexp"
	"strconv"
	"strings"
)

// The panel is reached through Nginx over HTTPS (nimvor-panel.conf, written by the installer). The panel's own PHP
// server always stays on 127.0.0.1; what a network mode decides is on which addresses Nginx listens for HTTPS.

// Listen is one "listen ... ssl;" line of the panel's site.
type Listen struct {
	Address string `json:"address"` // "" for every address
	IPv6    bool   `json:"ipv6"`
	Port    int    `json:"port"`
}

func (l Listen) String() string {
	switch {
	case l.Address == "" && !l.IPv6:
		return strconv.Itoa(l.Port)
	case l.Address == "":
		return "[::]:" + strconv.Itoa(l.Port)
	case l.IPv6:
		return "[" + l.Address + "]:" + strconv.Itoa(l.Port)
	}
	return l.Address + ":" + strconv.Itoa(l.Port)
}

var listenLineRe = regexp.MustCompile(`(?m)^([ \t]*)listen[ \t]+([^;\n]*?)[ \t]*;[ \t]*(?:#[^\n]*)?\n?`)

// parseListens returns the HTTPS listen lines of the panel's site, with the indentation of the first.
func parseListens(conf string) (ls []Listen, indent string, err error) {
	for _, m := range listenLineRe.FindAllStringSubmatch(conf, -1) {
		f := strings.Fields(m[2])
		if len(f) == 0 || !hasFlag(f[1:], "ssl") {
			continue
		}
		l, e := parseListenSpec(f[0])
		if e != nil {
			return nil, "", e
		}
		if len(ls) == 0 {
			indent = m[1]
		}
		ls = append(ls, l)
	}
	if len(ls) == 0 {
		return nil, "", fmt.Errorf("the panel's site has no HTTPS listen line")
	}
	return ls, indent, nil
}

func hasFlag(f []string, want string) bool {
	for _, x := range f {
		if x == want {
			return true
		}
	}
	return false
}

func parseListenSpec(s string) (Listen, error) {
	var l Listen
	if p, err := strconv.Atoi(s); err == nil { // "8443"
		l.Port = p
		return l, validPort(l.Port)
	}
	host, port, err := net.SplitHostPort(s)
	if err != nil {
		return l, fmt.Errorf("listen %q is not understood", s)
	}
	l.Port, err = strconv.Atoi(port)
	if err != nil {
		return l, fmt.Errorf("listen %q has no port", s)
	}
	switch host {
	case "*", "0.0.0.0":
		l.Address = ""
	case "::":
		l.Address, l.IPv6 = "", true
	default:
		ip := net.ParseIP(host)
		if ip == nil {
			return l, fmt.Errorf("listen %q has no address", s)
		}
		l.Address, l.IPv6 = ip.String(), ip.To4() == nil
	}
	return l, validPort(l.Port)
}

func validPort(p int) error {
	if p < 1 || p > 65535 {
		return fmt.Errorf("port %d is not valid", p)
	}
	return nil
}

// LAN mode does not bind one address: an address that disappears (DHCP, another network) would make Nginx's own
// configuration test fail ("Cannot assign requested address"), and with it every website change. Nginx listens as in
// public mode, and a guard refuses every client that is not this computer or on the chosen network. The guard is a geo
// map before the server block and one "if" at the server level (which runs before any location, even one that only
// returns); the firewall rule is the second wall.
var (
	lanMarkerRe = regexp.MustCompile(`(?m)^# nimvor-netmode: lan (\S+)\n`)
	lanGeoRe    = regexp.MustCompile(`(?s)# nimvor-netmode: lan \S+\ngeo \$nimvor_panel_lan \{.*?\n\}\n\n?`)
	lanIfRe     = regexp.MustCompile(`(?m)^[ \t]*# nimvor-netmode: only the LAN\n[ \t]*if \(\$nimvor_panel_lan = 0\) \{ return 403; \}\n`)
	subnetRe    = regexp.MustCompile(`^(\d{1,3}\.){3}\d{1,3}/\d{1,2}$`)
)

// lanSubnetOf returns the network of the site's LAN guard, or "".
func lanSubnetOf(conf string) string {
	if m := lanMarkerRe.FindStringSubmatch(conf); m != nil && subnetRe.MatchString(m[1]) {
		return m[1]
	}
	return ""
}

// withLANGuard returns conf with the LAN guard for subnet ("" removes it).
func withLANGuard(conf, subnet, indent string) string {
	conf = lanGeoRe.ReplaceAllString(conf, "")
	conf = lanIfRe.ReplaceAllString(conf, "")
	if subnet == "" {
		return conf
	}
	geo := "# nimvor-netmode: lan " + subnet + "\ngeo $nimvor_panel_lan {\n    default 0;\n    127.0.0.0/8 1;\n    ::1/128 1;\n    " + subnet + " 1;\n}\n\n"
	i := strings.Index(conf, "server {")
	if i < 0 {
		return conf
	}
	conf = conf[:i] + geo + conf[i:]
	// The "if" goes right after the last HTTPS listen line.
	ms := listenLineRe.FindAllStringSubmatchIndex(conf, -1)
	last := -1
	for _, m := range ms {
		f := strings.Fields(conf[m[4]:m[5]])
		if len(f) > 0 && hasFlag(f[1:], "ssl") {
			last = m[1]
		}
	}
	if last < 0 {
		return conf
	}
	guard := indent + "# nimvor-netmode: only the LAN\n" + indent + "if ($nimvor_panel_lan = 0) { return 403; }\n"
	return conf[:last] + guard + conf[last:]
}

// Binding is what the listen lines amount to.
type Binding struct {
	// Kind is "localhost" (loopback only), "lan" (loopback and one private address), "all" (every address),
	// "address" (specific addresses that are not private) or "unknown".
	Kind      string   `json:"kind"`
	Port      int      `json:"port"`
	Addresses []string `json:"addresses"` // what is bound; "*" for every IPv4 address, "[::]" for every IPv6 address
	// Subnet is the network a "lan" binding accepts connections from, besides this computer.
	Subnet string `json:"subnet,omitempty"`
}

func isLoopback(a string) bool { ip := net.ParseIP(a); return ip != nil && ip.IsLoopback() }

// classify reads the listen lines.
func classify(ls []Listen) Binding {
	b := Binding{Kind: "unknown"}
	if len(ls) == 0 {
		return b
	}
	b.Port = ls[0].Port
	var nonLoop []string
	wildcard := false
	for _, l := range ls {
		switch {
		case l.Address == "" && !l.IPv6:
			b.Addresses, wildcard = append(b.Addresses, "*"), true
		case l.Address == "":
			b.Addresses, wildcard = append(b.Addresses, "[::]"), true
		default:
			b.Addresses = append(b.Addresses, l.Address)
			if !isLoopback(l.Address) {
				nonLoop = append(nonLoop, l.Address)
			}
		}
	}
	switch {
	case wildcard:
		b.Kind = "all"
	case len(nonLoop) == 0:
		b.Kind = "localhost"
	case len(nonLoop) == 1 && classOf(nonLoop[0]) == "private":
		b.Kind = "lan"
	default:
		b.Kind = "address"
	}
	return b
}

// classifyConf is classify, aware of the LAN guard.
func classifyConf(conf string, ls []Listen) Binding {
	b := classify(ls)
	if b.Kind == "all" {
		if s := lanSubnetOf(conf); s != "" {
			b.Kind, b.Subnet = "lan", s
		}
	}
	return b
}

// wantListens are the listen lines of a mode.
func wantListens(mode string, port int, ipv6 bool) []Listen {
	switch mode {
	case "localhost":
		ls := []Listen{{Address: "127.0.0.1", Port: port}}
		if ipv6 {
			ls = append(ls, Listen{Address: "::1", IPv6: true, Port: port})
		}
		return ls
	default: // lan and public: as the installer writes it (LAN mode adds the guard)
		ls := []Listen{{Port: port}}
		if ipv6 {
			ls = append(ls, Listen{IPv6: true, Port: port})
		}
		return ls
	}
}

// rewriteListens replaces the HTTPS listen lines with ls, in the place of the first, keeping everything else.
func rewriteListens(conf string, ls []Listen) (string, error) {
	_, indent, err := parseListens(conf)
	if err != nil {
		return "", err
	}
	var block strings.Builder
	for _, l := range ls {
		block.WriteString(indent + "listen " + l.String() + " ssl;\n")
	}
	first := true
	out := listenLineRe.ReplaceAllStringFunc(conf, func(m string) string {
		sub := listenLineRe.FindStringSubmatch(m)
		f := strings.Fields(sub[2])
		if len(f) == 0 || !hasFlag(f[1:], "ssl") {
			return m
		}
		if first {
			first = false
			return block.String()
		}
		return ""
	})
	return out, nil
}
