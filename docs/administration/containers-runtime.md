# Containers: the runtime

**Containers → Runtime** shows which container runtime the server has and lets an administrator
control it. NimVor supports **Docker** and **Podman**. This is the first part of the container
module; creating and managing containers comes in the next phases (see
`docs/development/containers-plan.md`).

## What you see

For each runtime: whether it is installed, its version, its service (or, for Podman, its API
socket) and whether that starts at boot, the storage driver, the control-group driver and version,
whether it runs as root or rootless, whether Compose is available, and how many containers
(running and in total), images, volumes and networks it has.

A runtime that is installed but not answering (for example Docker's service is stopped) is shown
as such, with the reason the runtime gave.

## What you can do

| Action | What happens |
|---|---|
| Install | Added to the installation queue; installs `docker.io` or `podman` from the system's own package repositories. |
| Start, Stop, Restart | Runs `systemctl` on the runtime's units (`docker.service` and `docker.socket`, or `podman.socket`). Stopping or restarting a runtime that has running containers asks first, because it stops them. |
| Start at boot / Do not start at boot | `systemctl enable` / `disable` of the same units. |

Only server administrators see this page. Every action is written to the audit log.

## What NimVor will not do

- It never installs or changes a runtime that is already on the server unless you ask.
- It adds no third-party repository by itself. The one case where it adds one is when you install **Docker** on
  Debian 12 or 13 (their Docker Compose is missing or too old) or on AlmaLinux, Rocky Linux or RHEL 9 or 10 (which
  have only Podman): Docker's signed repository (`download.docker.com`) goes into
  `/etc/apt/sources.list.d/nimvor-docker-ce.sources` or `/etc/yum.repos.d/nimvor-docker-ce.repo`. On Debian nothing is
  installed if a package would have to be removed. A server already running Debian's `docker.io` is left alone: to
  host applications there, remove `docker.io` yourself (its containers stop) and install Docker from this page.
  On the RHEL family, Docker's `containerd.io` replaces the
  system's `runc` and `containerd` packages; if something installed still needs them, the installation stops and the
  repository file is removed. Podman can stay installed beside Docker. With `podman-docker` installed, remove that
  package first.
- Website accounts never get the Docker socket or the `docker` group.

## How it works (for developers)

The panel calls the agent actions `container_runtime.detect`, `.status`, `.install`, `.start`,
`.stop`, `.restart`, `.enable`, `.disable`. The agent runs `docker` and `podman` only with the
command lines listed in `agent/internal/execx/container.go`; any other argument shape is refused,
whatever the caller sends. Because the container commands need the runtime's socket (Docker) or
start containers themselves (Podman), they run as root in a transient unit started by PID 1, like a
package transaction, and not inside the agent's own sandbox.
