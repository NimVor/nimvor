package containers

// Docker on AlmaLinux, Rocky Linux and RHEL: their own repositories have no Docker, only Podman, so it comes from
// Docker Inc.'s signed repository, added when the administrator asks for Docker and never otherwise. dnf is not told
// to erase anything, but Docker's containerd.io declares that it replaces the distribution's runc and containerd.

import (
	"context"
	"fmt"
	"io"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/pkgs"
)

const dockerRepoFile = "/etc/yum.repos.d/nimvor-docker-ce.repo"

var dockerCEPackages = []string{"docker-ce", "docker-ce-cli", "containerd.io", "docker-buildx-plugin", "docker-compose-plugin"}

// dockerRepoDistro is the directory of download.docker.com/linux for this system, "" where NimVor does not add it.
// Docker publishes "centos" for the RHEL rebuilds and "rhel" for Red Hat's own.
func dockerRepoDistro(env *host.Env) string {
	info := env.Platform.Info()
	major, _, _ := strings.Cut(info.VersionID, ".")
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

// hasDockerRepo: the administrator (or an earlier installation) already has Docker's repository.
func hasDockerRepo(env *host.Env) bool {
	entries, err := env.Root.ReadDir("/etc/yum.repos.d")
	if err != nil {
		return false
	}
	for _, e := range entries {
		b, err := env.Root.ReadFile("/etc/yum.repos.d/" + e.Name())
		if err == nil && strings.HasSuffix(e.Name(), ".repo") && strings.Contains(string(b), "//download.docker.com/") {
			return true
		}
	}
	return false
}

// installDockerCE installs Docker and Compose from Docker's repository and starts them; a repository NimVor added is
// removed again when the packages do not install.
func installDockerCE(ctx context.Context, env *host.Env, e Engine, log io.Writer) error {
	added := false
	if !hasDockerRepo(env) {
		distro := dockerRepoDistro(env)
		fmt.Fprintf(log, "Adding Docker's repository (https://download.docker.com/linux/%s); DNF checks every package against Docker's signing key.\n", distro)
		if _, err := env.Writer.WriteFile(dockerRepoFile, []byte(dockerRepo(distro)), 0o644, agentfs.RootOwner); err != nil {
			return fmt.Errorf("write %s: %w", dockerRepoFile, err)
		}
		added = true
	}
	err := pkgs.Refresh(ctx, env, log)
	if err == nil {
		err = pkgs.InstallNative(ctx, env, log, dockerCEPackages)
	}
	if err != nil {
		if added {
			_, _ = env.Writer.Remove(dockerRepoFile)
		}
		return actions.Failed("The Docker installation failed, and NimVor's repository file is gone again. A conflict with an installed package (podman-docker, or a runc or containerd that something still needs) is named in the job log.", err.Error())
	}
	// Unlike the Debian packages, Docker's RPM neither enables nor starts the service.
	if err := systemctlUnits(ctx, env, "enable", e); err != nil {
		return actions.Failed("Docker was installed but could not be set to start with the server.", err.Error())
	}
	if err := systemctlUnits(ctx, env, "start", e); err != nil {
		return actions.Failed("Docker was installed but did not start.", err.Error())
	}
	return nil
}
