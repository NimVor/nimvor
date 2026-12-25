package containers

import (
	"fmt"
	"net"
	"path"
	"regexp"
	"sort"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/execx"
)

// A Compose file is checked after Docker Compose itself has read it (config --format json): the YAML, the
// variables, anchors and merges are Compose's to resolve, and what is left is checked here against an allowlist.
// Everything not on the lists is refused, so a key added to Compose later is refused until NimVor learns it.

var composeTop = map[string]bool{"name": true, "services": true, "networks": true, "volumes": true, "secrets": true, "configs": true}

var composeServiceKeys = map[string]bool{
	"image": true, "command": true, "entrypoint": true, "environment": true, "env_file": true, "ports": true, "expose": true,
	"volumes": true, "networks": true, "depends_on": true, "restart": true, "healthcheck": true, "labels": true, "working_dir": true,
	"user": true, "hostname": true, "domainname": true, "container_name": true, "deploy": true, "mem_limit": true, "memswap_limit": true,
	"mem_reservation": true, "cpus": true, "cpu_shares": true, "cpu_quota": true, "cpu_period": true, "cpuset": true, "pids_limit": true,
	"ulimits": true, "stop_signal": true, "stop_grace_period": true, "init": true, "read_only": true, "tmpfs": true, "extra_hosts": true,
	"dns": true, "dns_search": true, "dns_opt": true, "tty": true, "stdin_open": true, "profiles": true, "platform": true,
	"pull_policy": true, "secrets": true, "configs": true, "logging": true, "scale": true, "shm_size": true, "links": true,
	"annotations": true, "security_opt": true, "network_mode": true, "privileged": true, "mac_address": true, "oom_score_adj": true,
}

var (
	serviceRe     = regexp.MustCompile(`^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$`)
	projectRe     = regexp.MustCompile(`^[a-z0-9][a-z0-9_-]{0,39}$`)
	containerNmRe = regexp.MustCompile(`^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$`)
)

// ComposeCheck is what the file would do.
type ComposeCheck struct {
	Errors          []string `json:"errors"`
	Warnings        []string `json:"warnings"`
	Services        []string `json:"services"`
	Ports           []string `json:"ports"`
	ExternalNetwork []string `json:"-"`
	ExternalVolume  []string `json:"-"`
}

func asMap(v any) map[string]any {
	m, _ := v.(map[string]any)
	return m
}

func asList(v any) []any {
	l, _ := v.([]any)
	return l
}

func str(v any) string {
	s, _ := v.(string)
	return s
}

// insideProject: a host path a service may mount or read: the project's own folder or its own data folder.
func insideProject(project, p string) bool {
	if !path.IsAbs(p) || path.Clean(p) != p || strings.Contains(p, "..") {
		return false
	}
	return strings.HasPrefix(p, execx.ComposeDir+"/"+project+"/") || strings.HasPrefix(p, execx.ContainerDataDir+"/"+project+"/")
}

func checkCompose(cfg map[string]any, project string, allowPublic bool) ComposeCheck {
	r := ComposeCheck{Errors: []string{}, Warnings: []string{}, Services: []string{}, Ports: []string{}}
	bad := func(format string, a ...any) { r.Errors = append(r.Errors, fmt.Sprintf(format, a...)) }
	for k := range cfg {
		if !composeTop[k] {
			bad("The top-level key %q is not supported.", k)
		}
	}
	services := asMap(cfg["services"])
	if len(services) == 0 {
		bad("The file defines no services.")
	}
	vols, nets := asMap(cfg["volumes"]), asMap(cfg["networks"])
	names := make([]string, 0, len(services))
	for n := range services {
		names = append(names, n)
	}
	sort.Strings(names)
	for _, name := range names {
		r.Services = append(r.Services, name)
		svc := asMap(services[name])
		who := "Service " + name
		if !serviceRe.MatchString(name) {
			bad("%s: the service name is not valid.", who)
		}
		keys := make([]string, 0, len(svc))
		for k := range svc {
			keys = append(keys, k)
		}
		sort.Strings(keys)
		for _, k := range keys {
			if !composeServiceKeys[k] {
				bad("%s: %q is not supported (NimVor refuses options that give a container access to the host, and builds).", who, k)
			}
		}
		if str(svc["image"]) == "" {
			bad("%s: an image is required (building images is not supported).", who)
		}
		if p, ok := svc["privileged"].(bool); ok && p {
			bad("%s: privileged containers are not allowed.", who)
		}
		switch nm := str(svc["network_mode"]); {
		case nm == "", nm == "none", nm == "bridge", strings.HasPrefix(nm, "service:"):
		default:
			bad("%s: network_mode %q is not allowed (host and other containers' networks are refused).", who, nm)
		}
		for _, o := range asList(svc["security_opt"]) {
			if s := str(o); s != "no-new-privileges" && s != "no-new-privileges:true" {
				bad("%s: security_opt %q is not allowed.", who, s)
			}
		}
		if cn := str(svc["container_name"]); cn != "" && !containerNmRe.MatchString(cn) {
			bad("%s: container_name is not valid.", who)
		}
		for k := range asMap(svc["labels"]) {
			if strings.HasPrefix(k, "nimvor.") {
				bad("%s: labels starting with nimvor. are NimVor's own.", who)
			}
		}
		if lg := asMap(svc["logging"]); lg != nil {
			if d := str(lg["driver"]); d != "" && d != "json-file" && d != "local" && d != "none" {
				bad("%s: logging driver %q is not allowed.", who, d)
			}
		}
		if dep := asMap(svc["deploy"]); dep != nil {
			if res := asMap(dep["resources"]); res != nil {
				if rs := asMap(res["reservations"]); rs != nil && rs["devices"] != nil {
					bad("%s: device reservations (GPUs) are not allowed.", who)
				}
			}
		}
		for _, pv := range asList(svc["ports"]) {
			p := asMap(pv)
			ip := str(p["host_ip"])
			pub := fmt.Sprintf("%v", p["published"])
			if pub == "" || pub == "<nil>" {
				pub = "(random)"
			}
			r.Ports = append(r.Ports, fmt.Sprintf("%s: %s:%s → %v", name, ifEmpty(ip, "0.0.0.0"), pub, p["target"]))
			if !isLoopback(ip) && !allowPublic {
				bad("%s: port %v would be reachable from other computers. Write it as \"127.0.0.1:%v:%v\", or approve public ports.", who, pub, ifEmpty(pub, "8080"), p["target"])
			}
		}
		for _, vv := range asList(svc["volumes"]) {
			v := asMap(vv)
			switch t := str(v["type"]); t {
			case "volume":
				src := str(v["source"])
				if src != "" {
					if _, declared := vols[src]; !declared {
						bad("%s: the volume %q is not declared under volumes.", who, src)
					}
				}
			case "tmpfs":
			case "bind":
				if !insideProject(project, str(v["source"])) {
					bad("%s: the host folder %q cannot be mounted. Use a named volume, or a folder inside the project (for example ./data).", who, str(v["source"]))
				}
			default:
				bad("%s: a %q mount is not allowed.", who, t)
			}
		}
		for _, e := range asList(svc["env_file"]) {
			if f := str(asMap(e)["path"]); !insideProject(project, f) {
				bad("%s: the env_file %q must be inside the project folder.", who, f)
			}
		}
		for n := range asMap(svc["networks"]) {
			if _, declared := nets[n]; !declared && n != "default" {
				bad("%s: the network %q is not declared under networks.", who, n)
			}
		}
	}
	for _, n := range sortedKeys(nets) {
		nw := asMap(nets[n])
		if ext, _ := nw["external"].(bool); ext {
			r.ExternalNetwork = append(r.ExternalNetwork, ifEmpty(str(nw["name"]), n))
			continue
		}
		if d := str(nw["driver"]); d != "" && d != "bridge" {
			bad("Network %s: the driver %q is not allowed.", n, d)
		}
		if len(asMap(nw["driver_opts"])) > 0 {
			bad("Network %s: driver options are not allowed.", n)
		}
		if nm := str(nw["name"]); nm != "" && nm != project+"_"+n {
			bad("Network %s: it must use the name %s_%s.", n, project, n)
		}
		for _, c := range asList(asMap(nw["ipam"])["config"]) {
			if sub := str(asMap(c)["subnet"]); sub != "" {
				if _, ipn, err := net.ParseCIDR(sub); err != nil || !ipn.IP.IsPrivate() {
					bad("Network %s: the subnet %q must be a private range.", n, sub)
				}
			}
		}
		for k := range asMap(nw["labels"]) {
			if strings.HasPrefix(k, "nimvor.") {
				bad("Network %s: labels starting with nimvor. are NimVor's own.", n)
			}
		}
	}
	for _, n := range sortedKeys(vols) {
		v := asMap(vols[n])
		if ext, _ := v["external"].(bool); ext {
			r.ExternalVolume = append(r.ExternalVolume, ifEmpty(str(v["name"]), n))
			continue
		}
		if d := str(v["driver"]); d != "" && d != "local" {
			bad("Volume %s: the driver %q is not allowed.", n, d)
		}
		if len(asMap(v["driver_opts"])) > 0 {
			bad("Volume %s: driver options are not allowed (they can mount any folder of the server).", n)
		}
		if nm := str(v["name"]); nm != "" && nm != project+"_"+n {
			bad("Volume %s: it must use the name %s_%s.", n, project, n)
		}
	}
	for _, kind := range []string{"secrets", "configs"} {
		m := asMap(cfg[kind])
		for _, n := range sortedKeys(m) {
			x := asMap(m[n])
			if ext, _ := x["external"].(bool); ext {
				bad("%s %s: external %s are not supported.", strings.Title(kind), n, kind)
			}
			if f := str(x["file"]); f != "" && !insideProject(project, f) {
				bad("%s %s: the file %q must be inside the project folder.", strings.Title(kind), n, f)
			}
			if x["environment"] != nil {
				bad("%s %s: reading a variable of the server is not allowed.", strings.Title(kind), n)
			}
		}
	}
	if len(r.Services) > 0 {
		for _, n := range names {
			svc := asMap(services[n])
			if svc["restart"] == nil && asMap(svc["deploy"])["restart_policy"] == nil {
				r.Warnings = append(r.Warnings, fmt.Sprintf("Service %s has no restart policy: it will not start again after a reboot or a crash.", n))
			}
			img := str(svc["image"])
			tag := img[strings.LastIndex(img, "/")+1:]
			if img != "" && (!strings.ContainsAny(tag, ":@") || strings.HasSuffix(tag, ":latest")) {
				r.Warnings = append(r.Warnings, fmt.Sprintf("Service %s uses an image without a fixed version.", n))
			}
		}
	}
	return r
}

func sortedKeys(m map[string]any) []string {
	out := make([]string, 0, len(m))
	for k := range m {
		out = append(out, k)
	}
	sort.Strings(out)
	return out
}

func ifEmpty(s, d string) string {
	if s == "" {
		return d
	}
	return s
}

// textRefusals: constructs refused before Compose reads the file, because Compose would read other files for
// them (include, extends) or run programs of the host (provider). They are also checked in the resolved file.
var textRefusals = []struct {
	re  *regexp.Regexp
	msg string
}{
	{regexp.MustCompile(`(?m)^\s*include\s*:`), "“include” is not supported: put everything in this one file."},
	{regexp.MustCompile(`(?m)^\s*extends\s*:`), "“extends” is not supported: put everything in this one file."},
	{regexp.MustCompile(`(?m)^\s*provider\s*:`), "“provider” services are not supported."},
}

func checkComposeText(yaml string) []string {
	var out []string
	for _, t := range textRefusals {
		if t.msg != "" && t.re.MatchString(yaml) {
			out = append(out, t.msg)
		}
	}
	return out
}
