package execx

import (
	"fmt"
	"path"
	"regexp"
	"strconv"
	"strings"
)

// The only places on the host a container may be given: its own data folders and the files that hold the
// environment it is created with (root-only, removed after the container is created).
const (
	ContainerRoot    = "/var/lib/nimvor-containers"
	ContainerDataDir = ContainerRoot + "/data"
	ContainerEnvDir  = ContainerRoot + "/env"
	// ManagedLabel marks every container NimVor created; NimVor touches no other container.
	ManagedLabel = "nimvor.managed=true"
)

// Container runtimes (Docker and Podman) are driven only through command
// lines NimVor builds itself. containerAllowed is the one place that decides
// which: an exact list of read-only shapes here, and the validated builders
// of the later container actions, which pass through the same function.
// Anything else, above all an option that gives a container the host
// (--privileged, --cap-add, --device, --pid=host, --network=host, a mount of
// the runtime's own socket ...), is refused whatever the caller sends.
//
// The command runs as root in a transient unit started by PID 1, like a
// package transaction (unconfined): Podman starts containers itself and Docker's
// client needs its socket, neither of which the agent's own sandbox allows. This
// is a deliberate, narrow exception, only for these two programs with these
// argument shapes.

var containerReadOnly = map[string]bool{
	"--version":                     true,
	"version --format {{json .}}":   true,
	"info --format {{json .}}":      true,
	"compose version --short":       true,
	"ps -a --format {{.State}}":     true,
	"images --format {{.ID}}":       true,
	"volume ls --format {{.Name}}":  true,
	"network ls --format {{.Name}}": true,
	// The containers NimVor created (their names; details come from inspect).
	"ps -a --filter label=nimvor.managed=true --format {{.Names}}": true,
}

// containerAllowed reports whether a docker or podman command line is one NimVor runs.
func containerAllowed(id string, args []string) bool {
	line := strings.Join(args, " ")
	// What this Compose can do; only Docker has it.
	if id == "docker" && line == "compose config --help" {
		return true
	}
	if containerReadOnly[line] {
		// "compose" is a Docker subcommand; Podman has no such thing built in.
		return !(id == "podman" && len(args) > 0 && args[0] == "compose")
	}
	if id == "podman" && len(args) > 0 && args[0] == "compose" {
		return false
	}
	return containerShape(args)
}

func containerErr(id string, args []string) error {
	return fmt.Errorf("%w: %s %s", ErrNotAllowed, id, strings.Join(args, " "))
}

var (
	ctrName     = regexp.MustCompile(`^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$`)
	ctrEnvName  = regexp.MustCompile(`^[A-Za-z_][A-Za-z0-9_]{0,127}$`)
	ctrLabelKey = regexp.MustCompile(`^[a-z0-9][a-z0-9._-]{0,62}$`)
	ctrImage    = regexp.MustCompile(`^[a-zA-Z0-9][a-zA-Z0-9._/:@-]{0,254}$`)
	ctrPublish  = regexp.MustCompile(`^(\d{1,3}(\.\d{1,3}){3}|\[[0-9a-fA-F:]+\]):(\d{1,5}):(\d{1,5})(/(tcp|udp))?$`)
	ctrRestart  = regexp.MustCompile(`^(no|always|unless-stopped|on-failure(:[0-9]{1,3})?)$`)
	ctrCPUs     = regexp.MustCompile(`^[0-9]{1,3}(\.[0-9]{1,2})?$`)
	ctrMemory   = regexp.MustCompile(`^[0-9]{1,7}[bkmgBKMG]$`)
	ctrUser     = regexp.MustCompile(`^[0-9]{1,10}(:[0-9]{1,10})?$`)
	ctrDuration = regexp.MustCompile(`^[0-9]{1,5}[smh]$`)
	ctrEnvFile  = regexp.MustCompile(`^` + ContainerEnvDir + `/[a-f0-9]{32}\.env$`)
	ctrTail     = regexp.MustCompile(`^[0-9]{1,4}$`)
	ctrVolume   = regexp.MustCompile(`^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,127}$`)
)

func plainText(v string, max int) bool {
	if v == "" || len(v) > max {
		return false
	}
	for _, r := range v {
		if r < 0x20 || r == 0x7f {
			return false
		}
	}
	return true
}

// absPath: a clean absolute path with no "..", ":" or control characters.
func absPath(p string) bool {
	if p == "/" {
		return true
	}
	return strings.HasPrefix(p, "/") && !strings.Contains(p, "..") && !strings.Contains(p, ":") && path.Clean(p) == p && plainText(p, 512)
}

func portOK(s string) bool {
	n, err := strconv.Atoi(s)
	return err == nil && n >= 1 && n <= 65535
}

// containerMount: "volume:/dir[:ro]" or "<data folder>/x:/dir[:ro|:rw]". Nothing else of the host can be mounted.
func containerMount(v string) bool {
	parts := strings.Split(v, ":")
	if len(parts) < 2 || len(parts) > 3 {
		return false
	}
	src, dst := parts[0], parts[1]
	if len(parts) == 3 && parts[2] != "ro" && parts[2] != "rw" {
		return false
	}
	if !absPath(dst) || dst == "/" {
		return false
	}
	if strings.HasPrefix(src, "/") {
		return strings.HasPrefix(src, ContainerDataDir+"/") && absPath(src)
	}
	return ctrVolume.MatchString(src)
}

// containerCreateAllowed accepts only a "create" built from the flags below with values of the shapes below,
// always carrying the managed label. A flag that gives a container the host (privileged, capabilities, devices,
// the host's namespaces, other security options, volumes from other containers, any other mount) is not on it.
func containerCreateAllowed(args []string) bool {
	managed, named := false, false
	i := 1
	for ; i < len(args); i++ {
		a := args[i]
		if a == "--" {
			i++
			break
		}
		if i+1 >= len(args) {
			return false
		}
		i++
		v := args[i]
		ok := false
		switch a {
		case "--name":
			ok, named = ctrName.MatchString(v), true
		case "--label", "-l":
			k, val, found := strings.Cut(v, "=")
			ok = found && ctrLabelKey.MatchString(k) && (val == "" || plainText(val, 256))
			if v == ManagedLabel {
				managed = true
			} else if strings.HasPrefix(k, "nimvor.") && k != "nimvor.owner" && k != "nimvor.site" && k != "nimvor.template" {
				ok = false
			}
		case "-e":
			ok = ctrEnvName.MatchString(v)
		case "--env-file":
			ok = ctrEnvFile.MatchString(v)
		case "-p":
			m := ctrPublish.FindStringSubmatch(v)
			ok = m != nil && portOK(m[3]) && portOK(m[4])
		case "-v":
			ok = containerMount(v)
		case "--network":
			ok = ctrName.MatchString(v) && v != "host"
		case "--restart":
			ok = ctrRestart.MatchString(v)
		case "--cpus":
			ok = ctrCPUs.MatchString(v)
		case "--memory":
			ok = ctrMemory.MatchString(v)
		case "--workdir":
			ok = absPath(v)
		case "--entrypoint":
			ok = plainText(v, 512)
		case "--user":
			ok = ctrUser.MatchString(v)
		case "--hostname":
			ok = ctrName.MatchString(v)
		case "--health-cmd":
			ok = plainText(v, 1024)
		case "--health-interval", "--health-timeout", "--health-start-period":
			ok = ctrDuration.MatchString(v)
		case "--health-retries":
			ok = ctrTail.MatchString(v)
		case "--security-opt":
			ok = v == "no-new-privileges"
		}
		if !ok {
			return false
		}
	}
	if !managed || !named || i >= len(args) || !ctrImage.MatchString(args[i]) {
		return false
	}
	for _, c := range args[i+1:] {
		if len(c) > 4096 {
			return false
		}
	}
	return true
}

func containerNames(args []string, min, max int) bool {
	if len(args) < min || len(args) > max {
		return false
	}
	for _, n := range args {
		if !ctrName.MatchString(n) {
			return false
		}
	}
	return true
}

var ctrSearch = regexp.MustCompile(`^[a-zA-Z0-9][a-zA-Z0-9._/-]{0,127}$`)

func imagesRefs(args []string, max int) bool {
	if len(args) < 1 || len(args) > max {
		return false
	}
	for _, r := range args {
		if !ctrImage.MatchString(r) {
			return false
		}
	}
	return true
}

// imageShape: inspect, remove one image (never forced) and prune only images without a name.
func imageShape(a []string) bool {
	if len(a) == 0 {
		return false
	}
	switch a[0] {
	case "inspect":
		return len(a) >= 5 && a[1] == "--format" && a[2] == "{{json .}}" && a[3] == "--" && imagesRefs(a[4:], 200)
	case "rm":
		return len(a) == 3 && a[1] == "--" && imagesRefs(a[2:], 1)
	case "prune":
		return len(a) == 2 && a[1] == "-f"
	}
	return false
}

// ComposeDir holds the Compose projects: one folder per project with its files.
const ComposeDir = ContainerRoot + "/compose"

var (
	ctrProject = regexp.MustCompile(`^[a-z0-9][a-z0-9_-]{0,39}$`)
	ctrService = regexp.MustCompile(`^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$`)
)

// composeShape: "compose -p NAME -f <project>/compose.yaml [-f <project>/nimvor-override.yaml] --project-directory
// <project> VERB": the files are always the project's own (or its staging folder for a check), and the verbs are the
// few NimVor uses. "docker compose" is Docker's; Podman has no such built-in command.
func composeShape(a []string) bool {
	if len(a) < 8 || a[0] != "-p" || !ctrProject.MatchString(a[1]) || a[2] != "-f" {
		return false
	}
	project := a[1]
	base := ComposeDir + "/" + project
	dir := base
	i := 3
	switch a[i] {
	case base + "/compose.yaml":
	case base + "/staging/compose.yaml":
		dir = base + "/staging"
	default:
		return false
	}
	i++
	if i+1 < len(a) && a[i] == "-f" {
		if a[i+1] != dir+"/nimvor-override.yaml" {
			return false
		}
		i += 2
	}
	if i+2 > len(a) || a[i] != "--project-directory" || a[i+1] != dir {
		return false
	}
	verb := strings.Join(a[i+2:], " ")
	switch verb {
	case "config --format json --no-env-resolution", "up -d --remove-orphans", "pull", "ps --all --format json", "start", "stop", "restart", "down --remove-orphans", "down --remove-orphans --volumes":
		return true
	}
	rest := a[i+2:]
	// logs --no-color --timestamps --tail N [service]
	if len(rest) >= 5 && rest[0] == "logs" && rest[1] == "--no-color" && rest[2] == "--timestamps" && rest[3] == "--tail" && ctrTail.MatchString(rest[4]) {
		rest = rest[5:]
		if len(rest) >= 2 && rest[0] == "--since" {
			if !ctrSince.MatchString(rest[1]) {
				return false
			}
			rest = rest[2:]
		}
		return len(rest) == 0 || (len(rest) == 1 && ctrService.MatchString(rest[0]))
	}
	return false
}

var ctrSince = regexp.MustCompile(`^([0-9]{1,5}[smhd]|[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(\.[0-9]{1,9})?Z)$`)

var ctrCIDR = regexp.MustCompile(`^[0-9]{1,3}(\.[0-9]{1,3}){3}/[0-9]{1,2}$`)

// volumeShape: create a labelled volume, list and inspect, remove one by name (never forced).
func volumeShape(a []string) bool {
	if len(a) == 0 {
		return false
	}
	switch a[0] {
	case "create":
		// A plain volume, or one restored for a Compose application with the labels Compose removes it by.
		if len(a) == 9 {
			project, ok := strings.CutPrefix(a[4], "com.docker.compose.project=")
			key, ok2 := strings.CutPrefix(a[6], "com.docker.compose.volume=")
			return ok && ok2 && a[1] == "--label" && a[2] == ManagedLabel && a[3] == "--label" && a[5] == "--label" && a[7] == "--" && ctrVolume.MatchString(project) && ctrVolume.MatchString(key) && a[8] == project+"_"+key
		}
		return len(a) == 5 && a[1] == "--label" && a[2] == ManagedLabel && a[3] == "--" && ctrVolume.MatchString(a[4])
	case "ls":
		line := strings.Join(a, " ")
		return line == "ls --filter label="+ManagedLabel+" --format {{.Name}}" || line == "ls --filter label=com.docker.compose.project --format {{.Name}}"
	case "inspect":
		return len(a) >= 5 && a[1] == "--format" && a[2] == "{{json .}}" && a[3] == "--" && volumeNames(a[4:], 100)
	case "rm":
		return len(a) == 3 && a[1] == "--" && ctrVolume.MatchString(a[2])
	}
	return false
}

func volumeNames(a []string, max int) bool {
	if len(a) < 1 || len(a) > max {
		return false
	}
	for _, n := range a {
		if !ctrVolume.MatchString(n) {
			return false
		}
	}
	return true
}

// networkShape: bridge networks only (optionally internal, with a subnet), always labelled; connect, disconnect and
// remove by name.
func networkShape(a []string) bool {
	if len(a) == 0 {
		return false
	}
	switch a[0] {
	case "create":
		i := 1
		if len(a) < 6 || a[i] != "--driver" || a[i+1] != "bridge" {
			return false
		}
		i += 2
		if i < len(a) && a[i] == "--internal" {
			i++
		}
		if i+1 < len(a) && a[i] == "--subnet" {
			if !ctrCIDR.MatchString(a[i+1]) {
				return false
			}
			i += 2
		}
		return len(a) == i+4 && a[i] == "--label" && a[i+1] == ManagedLabel && a[i+2] == "--" && ctrName.MatchString(a[i+3])
	case "ls":
		return strings.Join(a, " ") == "ls --filter label="+ManagedLabel+" --format {{.Name}}"
	case "inspect":
		return len(a) >= 5 && a[1] == "--format" && a[2] == "{{json .}}" && a[3] == "--" && containerNames(a[4:], 1, 100)
	case "connect", "disconnect":
		return len(a) == 4 && a[1] == "--" && containerNames(a[2:], 2, 2)
	case "rm":
		return len(a) == 3 && a[1] == "--" && containerNames(a[2:], 1, 1)
	}
	return false
}

func containerShape(args []string) bool {
	if len(args) == 0 {
		return false
	}
	switch args[0] {
	case "create":
		return containerCreateAllowed(args)
	case "start", "stop", "restart", "pause", "unpause":
		return len(args) == 3 && args[1] == "--" && containerNames(args[2:], 1, 1)
	case "rm":
		if len(args) == 3 {
			return args[1] == "--" && containerNames(args[2:], 1, 1)
		}
		return len(args) == 4 && args[1] == "-f" && args[2] == "--" && containerNames(args[3:], 1, 1)
	case "rename":
		return len(args) == 4 && args[1] == "--" && containerNames(args[2:], 2, 2)
	case "inspect":
		return len(args) >= 5 && args[1] == "--format" && args[2] == "{{json .}}" && args[3] == "--" && containerNames(args[4:], 1, 200)
	case "pull":
		return len(args) == 3 && args[1] == "--" && ctrImage.MatchString(args[2])
	case "search":
		return len(args) == 6 && args[1] == "--limit" && ctrTail.MatchString(args[2]) && args[3] == "--format" && args[4] == "{{json .}}" && ctrSearch.MatchString(args[5])
	case "image":
		return imageShape(args[1:])
	case "compose":
		return composeShape(args[1:])
	case "ps":
		// The containers of one Compose application (by NimVor's label), names only.
		return len(args) == 6 && args[1] == "-a" && args[2] == "--filter" && strings.HasPrefix(args[3], "label=nimvor.compose=") && ctrProject.MatchString(strings.TrimPrefix(args[3], "label=nimvor.compose=")) && args[4] == "--format" && args[5] == "{{.Names}}"
	case "volume":
		return volumeShape(args[1:])
	case "network":
		return networkShape(args[1:])
	case "cp":
		// A tar stream from standard input into a restore helper container: into the folder it has the volume at, or
		// from its root when the stream itself starts with that folder.
		if len(args) != 3 || args[1] != "-" || !strings.HasPrefix(args[2], "nimvor-restore-") {
			return false
		}
		name, dir, _ := strings.Cut(args[2], ":")
		return (dir == "/restore" || dir == "/") && ctrName.MatchString(name)
	case "logs":
		if len(args) == 6 && args[1] == "--tail" && ctrTail.MatchString(args[2]) && args[3] == "--timestamps" && args[4] == "--" && containerNames(args[5:], 1, 1) {
			return true
		}
		// ... with --since: a period back (10m) or a time as the log shows it (2026-09-01T12:00:00.123456789Z).
		return len(args) == 8 && args[1] == "--tail" && ctrTail.MatchString(args[2]) && args[3] == "--timestamps" && args[4] == "--since" && ctrSince.MatchString(args[5]) && args[6] == "--" && containerNames(args[7:], 1, 1)
	case "stats":
		return len(args) >= 5 && args[1] == "--no-stream" && args[2] == "--format" && args[3] == "{{json .}}" && args[4] == "--" && containerNames(args[5:], 1, 50)
	case "system":
		return len(args) == 4 && args[1] == "df" && args[2] == "--format" && args[3] == "{{json .}}"
	}
	return false
}
