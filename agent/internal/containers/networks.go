package containers

import (
	"context"
	"encoding/json"
	"net"
	"sort"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// builtinNetworks come with the runtime and are never changed.
var builtinNetworks = map[string]bool{"bridge": true, "host": true, "none": true, "podman": true}

// Network is a runtime network. Only the ones NimVor created (Managed) can be changed or removed.
type Network struct {
	Engine     string      `json:"engine"`
	Name       string      `json:"name"`
	ID         string      `json:"id"`
	Driver     string      `json:"driver"`
	Internal   bool        `json:"internal"`
	Managed    bool        `json:"managed"`
	Builtin    bool        `json:"builtin"`
	Subnets    []string    `json:"subnets"`
	Gateways   []string    `json:"gateways"`
	Containers []NetMember `json:"containers"`
}

// NetMember is a container on a network.
type NetMember struct {
	Name string `json:"name"`
	IP   string `json:"ip"`
}

type networkJSON struct {
	Name     string            `json:"Name"`
	ID       string            `json:"Id"`
	Driver   string            `json:"Driver"`
	Internal bool              `json:"Internal"`
	Labels   map[string]string `json:"Labels"`
	IPAM     struct {
		Config []struct {
			Subnet  string `json:"Subnet"`
			Gateway string `json:"Gateway"`
		} `json:"Config"`
	} `json:"IPAM"`
	Containers map[string]struct {
		Name        string `json:"Name"`
		IPv4Address string `json:"IPv4Address"`
	} `json:"Containers"`
	// Podman names its address ranges differently (and reports no members; see addPodmanMembers).
	Subnets []struct {
		Subnet  string `json:"subnet"`
		Gateway string `json:"gateway"`
	} `json:"subnets"`
}

func (j networkJSON) network(engine string) Network {
	n := Network{Engine: engine, Name: j.Name, ID: shortID(j.ID), Driver: j.Driver, Internal: j.Internal, Managed: j.Labels["nimvor.managed"] == "true", Builtin: builtinNetworks[j.Name], Subnets: []string{}, Gateways: []string{}, Containers: []NetMember{}}
	for _, c := range j.IPAM.Config {
		if c.Subnet != "" {
			n.Subnets = append(n.Subnets, c.Subnet)
		}
		if c.Gateway != "" {
			n.Gateways = append(n.Gateways, c.Gateway)
		}
	}
	for _, c := range j.Subnets {
		if c.Subnet != "" {
			n.Subnets = append(n.Subnets, c.Subnet)
		}
		if c.Gateway != "" {
			n.Gateways = append(n.Gateways, c.Gateway)
		}
	}
	for _, c := range j.Containers {
		n.Containers = append(n.Containers, NetMember{Name: c.Name, IP: strings.SplitN(c.IPv4Address, "/", 2)[0]})
	}
	sort.Slice(n.Containers, func(a, b int) bool { return n.Containers[a].Name < n.Containers[b].Name })
	return n
}

func readNetworks(ctx context.Context, env *host.Env, e Engine, names []string) ([]Network, error) {
	var out []Network
	for len(names) > 0 {
		n := len(names)
		if n > 100 {
			n = 100
		}
		args := append([]string{"network", "inspect", "--format", "{{json .}}", "--"}, names[:n]...)
		names = names[n:]
		b, err := env.Runner.Run(ctx, e.ID, args...)
		if err != nil && len(b) == 0 {
			return nil, friendly("Could not read the networks.", host.Output(b), err)
		}
		for _, l := range lines(b) {
			var j networkJSON
			if json.Unmarshal([]byte(l), &j) == nil && j.Name != "" {
				out = append(out, j.network(e.ID))
			}
		}
	}
	if e.ID == Podman && len(out) > 0 {
		if err := addPodmanMembers(ctx, env, e, out); err != nil {
			return nil, err
		}
	}
	return out, nil
}

// addPodmanMembers fills in who is on each network from the containers: "podman network inspect" lists no members, so
// without this Disconnect did nothing and a network in use looked empty. Only NimVor's containers are listed; the runtime
// itself still refuses to remove a network another container uses.
func addPodmanMembers(ctx context.Context, env *host.Env, e Engine, networks []Network) error {
	cs, err := List(ctx, env, e)
	if err != nil {
		return err
	}
	for i := range networks {
		n := &networks[i]
		for _, c := range cs {
			if ip, ok := c.nets[n.Name]; ok {
				n.Containers = append(n.Containers, NetMember{Name: c.Name, IP: ip})
			}
		}
		sort.Slice(n.Containers, func(a, b int) bool { return n.Containers[a].Name < n.Containers[b].Name })
	}
	return nil
}

// ListNetworks returns every network the runtime has (the built-in ones are shown but never changed).
func ListNetworks(ctx context.Context, env *host.Env, e Engine) ([]Network, error) {
	if err := ready(ctx, env, e); err != nil {
		return nil, err
	}
	b, err := env.Runner.Run(ctx, e.ID, "network", "ls", "--format", "{{.Name}}")
	if err != nil {
		return nil, friendly("Could not list the networks.", host.Output(b), err)
	}
	var names []string
	for _, n := range lines(b) {
		if nameRe.MatchString(n) {
			names = append(names, n)
		}
	}
	list, err := readNetworks(ctx, env, e, names)
	if err != nil {
		return nil, err
	}
	sort.Slice(list, func(a, b int) bool {
		if list[a].Managed != list[b].Managed {
			return list[a].Managed
		}
		return list[a].Name < list[b].Name
	})
	if list == nil {
		list = []Network{}
	}
	return list, nil
}

func oneNetwork(ctx context.Context, env *host.Env, e Engine, name string) (Network, error) {
	if !nameRe.MatchString(name) {
		return Network{}, invalid("The network name may use letters, digits, dots, dashes and underscores.")
	}
	l, err := readNetworks(ctx, env, e, []string{name})
	if err != nil {
		return Network{}, err
	}
	if len(l) == 0 {
		return Network{}, actions.NotFound("There is no network named " + name + ".")
	}
	return l[0], nil
}

// checkNetwork lets a new container join the default bridge or a network NimVor created, nothing else.
func checkNetwork(ctx context.Context, env *host.Env, e Engine, name string) error {
	if name == "" || name == "bridge" || name == "none" || name == "podman" {
		return nil
	}
	n, err := oneNetwork(ctx, env, e, name)
	if err != nil {
		return err
	}
	if !n.Managed {
		return actions.Conflict("The network " + name + " was not created by NimVor, so containers are not attached to it. Create a NimVor network instead.")
	}
	return nil
}

// CreateNetwork makes a bridge network, optionally internal (no way out to the internet) and with a private subnet.
func CreateNetwork(ctx context.Context, env *host.Env, e Engine, name, subnet string, internal bool) (Network, error) {
	if err := ready(ctx, env, e); err != nil {
		return Network{}, err
	}
	if !nameRe.MatchString(name) || builtinNetworks[name] {
		return Network{}, invalid("Choose a network name with letters, digits, dots, dashes and underscores. bridge, host and none are taken.")
	}
	if subnet != "" {
		ip, nw, err := net.ParseCIDR(subnet)
		ones, _ := func() (int, int) {
			if nw != nil {
				return nw.Mask.Size()
			}
			return 0, 0
		}()
		if err != nil || ip.To4() == nil || !ip.IsPrivate() || ones < 8 || ones > 29 || nw.IP.String() != ip.String() {
			return Network{}, invalid("The subnet must be a private IPv4 range written with its network address, for example 10.77.0.0/24 (between /8 and /29).")
		}
	}
	if existing, _ := readNetworks(ctx, env, e, []string{name}); len(existing) > 0 {
		return Network{}, actions.Conflict("A network named " + name + " already exists.")
	}
	args := []string{"network", "create", "--driver", "bridge"}
	if internal {
		args = append(args, "--internal")
	}
	if subnet != "" {
		args = append(args, "--subnet", subnet)
	}
	args = append(args, "--label", execx.ManagedLabel, "--", name)
	if out, err := env.Runner.Run(ctx, e.ID, args...); err != nil {
		low := strings.ToLower(host.Output(out))
		if strings.Contains(low, "overlap") || strings.Contains(low, "pool overlaps") {
			return Network{}, actions.Conflict("That subnet overlaps another network or an address range this server uses. Choose another.")
		}
		return Network{}, friendly("The network could not be created.", host.Output(out), err)
	}
	return oneNetwork(ctx, env, e, name)
}

// Attach connects or disconnects a NimVor container to or from a NimVor network.
func Attach(ctx context.Context, env *host.Env, e Engine, network, container string, connect bool) (any, error) {
	if err := ready(ctx, env, e); err != nil {
		return nil, err
	}
	n, err := oneNetwork(ctx, env, e, network)
	if err != nil {
		return nil, err
	}
	if !n.Managed {
		return nil, actions.Conflict("Only networks NimVor created can be changed.")
	}
	if _, err := Inspect(ctx, env, e, container); err != nil {
		return nil, err
	}
	verb := "disconnect"
	if connect {
		verb = "connect"
	}
	member := false
	for _, m := range n.Containers {
		member = member || m.Name == container
	}
	if member == connect {
		return oneNetwork(ctx, env, e, network) // already as asked
	}
	if out, err := env.Runner.Run(ctx, e.ID, "network", verb, "--", network, container); err != nil {
		return nil, friendly("Could not "+verb+" the container.", host.Output(out), err)
	}
	return oneNetwork(ctx, env, e, network)
}

// RemoveNetwork removes a network NimVor created, when nothing is attached to it.
func RemoveNetwork(ctx context.Context, env *host.Env, e Engine, name string) (any, error) {
	if err := ready(ctx, env, e); err != nil {
		return nil, err
	}
	n, err := oneNetwork(ctx, env, e, name)
	if err != nil {
		return nil, err
	}
	if n.Builtin || !n.Managed {
		return nil, actions.Conflict("Only networks NimVor created can be removed.")
	}
	if len(n.Containers) > 0 {
		names := make([]string, len(n.Containers))
		for i, c := range n.Containers {
			names[i] = c.Name
		}
		return nil, actions.Conflict("Containers are still attached to this network: " + strings.Join(names, ", ") + ". Disconnect them first.")
	}
	if out, err := env.Runner.Run(ctx, e.ID, "network", "rm", "--", name); err != nil {
		return nil, friendly("The network could not be removed.", host.Output(out), err)
	}
	return map[string]any{"removed": name}, nil
}
