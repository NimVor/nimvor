package containers

// Docker from Docker Inc.'s signed repository, where the system's own packages cannot run applications: AlmaLinux,
// Rocky Linux and RHEL have only Podman, and Debian 12 and 13 have no new enough Docker Compose. It is added when the
// administrator asks for Docker and never otherwise. dnf is not told to erase anything, but Docker's containerd.io
// declares that it replaces the distribution's runc and containerd; on Debian an installation that would remove a
// package is refused.

import (
	"context"
	"fmt"
	"io"
	"net/http"
	"path"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/pkgs"
)

const (
	dockerRepoFile   = "/etc/yum.repos.d/nimvor-docker-ce.repo"
	dockerAptSources = "/etc/apt/sources.list.d/nimvor-docker-ce.sources"
	dockerAptKeyring = "/etc/apt/keyrings/nimvor-docker-ce.asc"
	dockerAptKeyURL  = "https://download.docker.com/linux/debian/gpg"
)

var dockerCEPackages = []string{"docker-ce", "docker-ce-cli", "containerd.io", "docker-buildx-plugin", "docker-compose-plugin"}

// dockerRepoDistro is the directory of download.docker.com/linux for this system, "" where NimVor does not add it.
// Docker publishes "centos" for the RHEL rebuilds and "rhel" for Red Hat's own. Ubuntu is not here: its own packages
// are enough.
func dockerRepoDistro(env *host.Env) string {
	info := env.Platform.Info()
	major, _, _ := strings.Cut(info.VersionID, ".")
	if info.ID == "debian" {
		if (major == "12" && info.Codename == "bookworm") || (major == "13" && info.Codename == "trixie") {
			return "debian"
		}
		return ""
	}
	if major != "9" && major != "10" {
		return ""
	}
	switch info.ID {
	case "almalinux", "rocky":
		return "centos"
	case "rhel":
		return "rhel"
	}
	return ""
}

func dockerRepo(distro string) string {
	base := "https://download.docker.com/linux/" + distro
	return "# Added by NimVor (Containers → Runtime): Docker Engine from Docker Inc.\n" +
		"[nimvor-docker-ce]\nname=Docker CE (added by NimVor)\nbaseurl=" + base + "/$releasever/$basearch/stable\n" +
		"gpgcheck=1\nenabled=1\ngpgkey=" + base + "/gpg\n"
}

// dockerAptSource is the deb822 source for Docker's repository on Debian.
func dockerAptSource(codename string) string {
	return "# Added by NimVor (Containers → Runtime): Docker Engine from Docker Inc.\n" +
		"Types: deb\nURIs: https://download.docker.com/linux/debian\nSuites: " + codename + "\nComponents: stable\n" +
		"Signed-By: " + dockerAptKeyring + "\n"
}

// hasDockerRepo: the administrator (or an earlier installation) already has Docker's repository.
func hasDockerRepo(env *host.Env) bool {
	dir, suffixes := "/etc/yum.repos.d", []string{".repo"}
	if env.Platform.PackageManager() == "apt" {
		dir, suffixes = "/etc/apt/sources.list.d", []string{".list", ".sources"}
	}
	entries, err := env.Root.ReadDir(dir)
	if err != nil {
		return false
	}
	for _, e := range entries {
		for _, suffix := range suffixes {
			if !strings.HasSuffix(e.Name(), suffix) {
				continue
			}
			b, err := env.Root.ReadFile(dir + "/" + e.Name())
			for _, line := range strings.Split(string(b), "\n") {
				if err == nil && !strings.HasPrefix(strings.TrimSpace(line), "#") && strings.Contains(line, "//download.docker.com/") {
					return true
				}
			}
		}
	}
	return false
}

// fromDockerRepo says whether Docker is installed here from Docker's repository rather than the system's own packages.
// Ubuntu never is; on Debian and the RHEL family it is wherever NimVor knows the repository.
func fromDockerRepo(env *host.Env) bool {
	return dockerRepoDistro(env) != "" || env.Platform.PackageManager() == "dnf" && hasDockerRepo(env)
}

// fetchDockerKey downloads Docker's armored signing key over a verified HTTPS connection; a test replaces it.
var fetchDockerKey = func(ctx context.Context) ([]byte, error) {
	req, _ := http.NewRequestWithContext(ctx, http.MethodGet, dockerAptKeyURL, nil)
	req.Header.Set("User-Agent", "NimVor")
	res, err := (&http.Client{Timeout: 60 * time.Second}).Do(req)
	if err != nil {
		return nil, fmt.Errorf("could not fetch %s: %w", dockerAptKeyURL, err)
	}
	defer res.Body.Close()
	b, err := io.ReadAll(io.LimitReader(res.Body, 1<<20))
	if err != nil || res.StatusCode != http.StatusOK || !strings.Contains(string(b), "BEGIN PGP PUBLIC KEY BLOCK") {
		return nil, fmt.Errorf("%s did not return a PGP public key (HTTP %d)", dockerAptKeyURL, res.StatusCode)
	}
	return b, nil
}

// addDockerRepo writes the repository; undo removes what it wrote.
func addDockerRepo(ctx context.Context, env *host.Env, log io.Writer) (undo func(), err error) {
	undo = func() {}
	if hasDockerRepo(env) {
		return undo, nil
	}
	distro := dockerRepoDistro(env)
	fmt.Fprintf(log, "Adding Docker's repository (https://download.docker.com/linux/%s); every package is checked against Docker's signing key.\n", distro)
	if env.Platform.PackageManager() == "dnf" {
		if _, err := env.Writer.WriteFile(dockerRepoFile, []byte(dockerRepo(distro)), 0o644, agentfs.RootOwner); err != nil {
			return undo, fmt.Errorf("write %s: %w", dockerRepoFile, err)
		}
		return func() { _, _ = env.Writer.Remove(dockerRepoFile) }, nil
	}
	key, err := fetchDockerKey(ctx)
	if err != nil {
		return undo, err
	}
	if _, err := env.Writer.MkdirAll("/etc/apt/keyrings", 0o755, agentfs.RootOwner); err != nil {
		return undo, err
	}
	undo = func() {
		_, _ = env.Writer.Remove(dockerAptSources)
		_, _ = env.Writer.Remove(dockerAptKeyring)
	}
	if _, err := env.Writer.WriteFile(dockerAptKeyring, key, 0o644, agentfs.RootOwner); err != nil {
		return undo, err
	}
	if _, err := env.Writer.WriteFile(dockerAptSources, []byte(dockerAptSource(env.Platform.Info().Codename)), 0o644, agentfs.RootOwner); err != nil {
		undo()
		return undo, err
	}
	return undo, nil
}

// aptWouldRemove names the packages an APT installation would remove.
func aptWouldRemove(ctx context.Context, env *host.Env, names []string) ([]string, error) {
	out, err := env.Runner.Run(ctx, "apt-get", append([]string{"-s", "install", "--no-install-recommends", "--"}, names...)...)
	if err != nil {
		return nil, fmt.Errorf("the installation could not be checked first: %s", host.Why(out, err))
	}
	var removed []string
	for _, line := range strings.Split(string(out), "\n") {
		if f := strings.Fields(line); len(f) > 1 && f[0] == "Remv" {
			removed = append(removed, f[1])
		}
	}
	return removed, nil
}

// installDockerCE installs Docker and Compose from Docker's repository and starts them; a repository NimVor added is
// removed again when the packages do not install.
func installDockerCE(ctx context.Context, env *host.Env, e Engine, log io.Writer) error {
	if missing := missingForDockerNetworking(env); len(missing) > 0 {
		list := strings.Join(missing, ", ")
		fmt.Fprintf(log, "Docker's networking needs what this system lacks: installing %s\n", list)
		if err := pkgs.InstallNative(ctx, env, log, missing); err != nil {
			return actions.Failed("Docker needs "+list+", which could not be installed, so Docker was not installed. Update the server, restart it and try again.", err.Error())
		}
	}
	undo, err := addDockerRepo(ctx, env, log)
	if err == nil {
		err = pkgs.Refresh(ctx, env, log)
	}
	if err == nil && env.Platform.PackageManager() == "apt" {
		var removed []string
		if removed, err = aptWouldRemove(ctx, env, dockerCEPackages); err == nil && len(removed) > 0 {
			err = fmt.Errorf("installing Docker would remove %s, so nothing was installed; remove them yourself if that is what you want", strings.Join(removed, ", "))
		}
	}
	if err == nil {
		err = pkgs.InstallNative(ctx, env, log, dockerCEPackages)
	}
	if err != nil {
		undo()
		return actions.Failed("The Docker installation failed, and NimVor's repository file is gone again. A conflict with an installed package is named in the job log.", err.Error())
	}
	// Docker's RPM neither enables nor starts the service; doing both is harmless where the package already did.
	if err := systemctlUnits(ctx, env, "enable", e); err != nil {
		return actions.Failed("Docker was installed but could not be set to start with the server.", err.Error())
	}
	if err := startDockerCE(ctx, env, e, log); err != nil {
		return actions.Failed("Docker was installed but did not start.", err.Error())
	}
	return nil
}

// missingForDockerNetworking lists the packages Docker's own package does not require but its networking does.
func missingForDockerNetworking(env *host.Env) []string {
	var out []string
	if p := missingKernelModules(env); p != "" {
		out = append(out, p)
	}
	// On the RHEL 10 family Docker's package asks for nftables only, while Docker and firewalld still call iptables.
	major, _, _ := strings.Cut(env.Platform.Info().VersionID, ".")
	if env.Platform.PackageManager() == "dnf" && major == "10" && !env.Root.Exists("/usr/sbin/iptables") && !env.Root.Exists("/usr/bin/iptables") {
		out = append(out, "iptables-nft")
	}
	return out
}

// missingKernelModules names the package to install when the running kernel lacks the module Docker's firewall rules
// match addresses with, or "". The RHEL 10 family keeps it in kernel-modules-extra, which cloud images leave out.
func missingKernelModules(env *host.Env) string {
	if env.Platform.PackageManager() != "dnf" || env.Root.Exists("/sys/module/xt_addrtype") {
		return ""
	}
	b, err := env.Root.ReadFile("/proc/sys/kernel/osrelease")
	release := strings.TrimSpace(string(b))
	if err != nil || release == "" {
		return ""
	}
	// Without a module index there is nothing to judge by.
	found := false
	for _, list := range []string{"modules.dep", "modules.builtin"} {
		l, err := env.Root.ReadFile(path.Join("/lib/modules", release, list))
		if err != nil {
			return ""
		}
		found = found || strings.Contains(string(l), "/xt_addrtype.ko")
	}
	if found {
		return ""
	}
	return "kernel-modules-extra-" + release
}

// startDockerCE starts Docker. A firewalld that was already running when the installation brought in iptables still
// refuses Docker's rules ("INVALID_IPV") until it is restarted, so that one case restarts it and tries once more.
func startDockerCE(ctx context.Context, env *host.Env, e Engine, log io.Writer) error {
	err := systemctlUnits(ctx, env, "start", e)
	if err == nil {
		return nil
	}
	out, jerr := env.Runner.Run(ctx, "journalctl", "-u", "docker", "-n", "30", "--no-pager")
	if jerr != nil {
		return err
	}
	fmt.Fprintf(log, "%s\n", out)
	if !strings.Contains(string(out), "INVALID_IPV") {
		return err
	}
	fmt.Fprintln(log, "firewalld has not noticed iptables yet: restarting it and starting Docker again")
	for _, args := range [][]string{{"try-restart", "--", "firewalld.service"}, {"reset-failed", "--", "docker.service"}} {
		if out, rerr := env.Runner.Run(ctx, "systemctl", args...); rerr != nil {
			fmt.Fprintf(log, "systemctl %s: %s\n", args[0], strings.TrimSpace(host.Output(out)))
		}
	}
	return systemctlUnits(ctx, env, "start", e)
}
