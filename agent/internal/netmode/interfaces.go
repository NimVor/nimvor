package netmode

import (
	"context"
	"encoding/json"
	"net/netip"
	"sort"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/netmgr"
)

// IfAddr is one IPv4 address of an interface.
type IfAddr struct {
	Address string `json:"address"`
	Prefix  int    `json:"prefix"`
	Subnet  string `json:"subnet"` // "192.168.1.0/24"
	Class   string `json:"class"`  // private, shared (100.64.0.0/10: carrier NAT, VPNs) or public
}

// Iface is a network interface with its IPv4 addresses.
type Iface struct {
	Name      string   `json:"name"`
	Addresses []IfAddr `json:"addresses"`
	Default   bool     `json:"default"` // carries the default route
	// Eligible: a physical-looking interface with a private address: what LAN mode can serve.
	Eligible bool `json:"eligible"`
}

// virtual interface names that are not a network the administrator means (containers, bridges, tunnels).
var virtualPrefixes = []string{"lo", "docker", "br-", "veth", "virbr", "vmnet", "vboxnet", "tun", "tap", "wg", "tailscale", "zt", "lxc", "lxd", "podman", "cni", "flannel", "cali", "kube", "dummy", "ifb", "bond_slave"}

func isVirtual(name string) bool {
	for _, p := range virtualPrefixes {
		if name == p || strings.HasPrefix(name, p) {
			return true
		}
	}
	return false
}

func classOf(a string) string {
	ip, err := netip.ParseAddr(a)
	if err != nil {
		return "public"
	}
	if ip.IsPrivate() {
		return "private"
	}
	if shared.Contains(ip) {
		return "shared"
	}
	return "public"
}

var shared = netip.MustParsePrefix("100.64.0.0/10")

// Interfaces lists the interfaces with IPv4 addresses (loopback, link-local and virtual interfaces left out), the
// one with the default route first.
func Interfaces(ctx context.Context, env *host.Env) ([]Iface, error) {
	addrs, err := netmgr.Addresses(ctx, env)
	if err != nil {
		return nil, err
	}
	def := defaultInterface(ctx, env)
	byName := map[string]*Iface{}
	var order []string
	for _, a := range addrs {
		if a.Family != 4 || isVirtual(a.Interface) {
			continue
		}
		ip, err := netip.ParseAddr(a.Address)
		if err != nil || ip.IsLoopback() || ip.IsLinkLocalUnicast() {
			continue
		}
		pfx := netip.PrefixFrom(ip, a.PrefixLen).Masked()
		i := byName[a.Interface]
		if i == nil {
			i = &Iface{Name: a.Interface, Default: a.Interface == def}
			byName[a.Interface] = i
			order = append(order, a.Interface)
		}
		ia := IfAddr{Address: a.Address, Prefix: a.PrefixLen, Subnet: pfx.String(), Class: classOf(a.Address)}
		i.Addresses = append(i.Addresses, ia)
		if ia.Class == "private" {
			i.Eligible = true
		}
	}
	out := make([]Iface, 0, len(order))
	for _, n := range order {
		out = append(out, *byName[n])
	}
	sort.SliceStable(out, func(i, j int) bool { return out[i].Default && !out[j].Default })
	return out, nil
}

func defaultInterface(ctx context.Context, env *host.Env) string {
	out, err := env.Runner.Run(ctx, "ip", "-j", "-4", "route", "show", "default")
	if err != nil {
		return ""
	}
	var routes []struct {
		Dev    string `json:"dev"`
		Metric int    `json:"metric"`
	}
	if json.Unmarshal(out, &routes) != nil || len(routes) == 0 {
		return ""
	}
	best := routes[0]
	for _, r := range routes[1:] {
		if r.Metric < best.Metric {
			best = r
		}
	}
	return best.Dev
}

// pickAddress chooses the private address LAN mode binds to: the requested one, else the interface's first.
func pickAddress(ifaces []Iface, name, address string) (Iface, IfAddr, bool) {
	for _, i := range ifaces {
		if i.Name != name {
			continue
		}
		for _, a := range i.Addresses {
			if a.Class != "private" {
				continue
			}
			if address == "" || a.Address == address {
				return i, a, true
			}
		}
	}
	return Iface{}, IfAddr{}, false
}
