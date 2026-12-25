# Container management (Docker and Podman): design and phases

Status: design, written before the code. Phases 1 and 2 are the first to be built.
Each later phase is built only after the previous one is reviewed.

## What this is

A native module for running and managing containers on a NimVor server, with
Docker or Podman, from the panel. It is not a documentation page and not a reverse-proxy
trick: the panel asks, the agent does, and every step is validated, audited and reversible,
like the rest of NimVor.

NimVor today has **no** container management. It only copes with containers
incidentally (its network features ignore Docker interfaces, the security checks treat the
`docker` group as privileged, disk monitoring skips `/var/lib/docker`). Native one-click
app installs and the Node.js/Python worker managers stay exactly as they are: containers
are an additional way to run software, never a replacement.

## Rules that shape the design

1. **The panel never runs a command.** It calls named agent actions (`container_runtime.*`,
   `container.*`, `image.*`, `volume.*`, `network.*`, `compose.*`).
2. **No arbitrary command execution.** The agent has two new allowlisted commands,
   `docker` and `podman`. Each is checked by a function (`containerAllowed` in `execx`)
   that accepts only the verbs NimVor uses with fixed argument shapes. A caller can never
   pass a free-form argument vector.
3. **Dangerous options are refused in the agent**, whatever the panel sends:
   `--privileged`, `--cap-add`, `--device`, `--pid=host`, `--ipc=host`, `--userns=host`,
   `--network=host`, `--security-opt`, `--volumes-from`, mounting the container socket,
   mounting `/`, `/etc`, `/proc`, `/sys`, `/dev`, `/root`, `/var/run` or NimVor's own
   directories, and `--add-host` to internal names. Compose files go through the same checks.
4. **Ports bind to `127.0.0.1` by default.** Publishing on a public address needs an explicit
   administrator approval that is recorded in the audit log. The website integration
   reaches containers through the local port.
5. **Bind mounts are confined.** A host path must lie inside the owner's website folder
   or a NimVor-managed container data folder (`/var/lib/nimvor/containers/<owner>/…`);
   it is resolved through `filesystem.Root` (no symbolic-link escapes).
6. **No data is removed silently.** Removing a container never removes its volumes unless the
   administrator ticks that, separately, in a confirmation that names them. Image removal
   refuses images that any container uses.
7. **Secrets are protected.** Environment values the user marks secret (and anything whose
   name looks like a password, token or key) are stored encrypted in the panel database,
   shown masked, never written to logs, jobs or the audit trail (`logging.Redact`), and
   passed to the agent through a file descriptor or an env file with mode 0600, never on a
   command line (which any local user could read in `ps`).
8. **Rootless is preferred, never forced.** Podman runs rootless per hosting account where
   the system supports it (user namespaces, `subuid`/`subgid`). Website accounts never get the
   Docker socket or the `docker` group: only the root-owned agent talks to the runtime, on
   behalf of an authorised panel user.
9. **Nothing is installed or changed without approval.** A runtime that already exists is
   detected and used as it is. Installation is an explicit administrator action that
   goes through the existing package-transaction path (`pkgs`), shows what will be installed,
   and is a job with a log.
10. **Detect → Backup → Validate → Apply → Verify**, with rollback. For containers this means:
    inspect the old container and keep its definition, create the new one under a temporary
    name, start it, check it, then swap. On failure the old container is restored.

## Platforms

| System | Docker | Podman |
|---|---|---|
| Ubuntu 22.04, 24.04 | `docker.io` from the distribution | `podman` from the distribution |
| Debian | unsupported platform as a whole | unsupported platform as a whole |
| AlmaLinux / Rocky / RHEL 9 | not in the base repositories: detected if present, never installed by NimVor | `podman` from AppStream |
| RHEL-family 10 (preview) | as above | `podman` from AppStream |

NimVor does **not** add Docker's own package repository or its signing key: that would
be installing third-party software of a kind this product has never done silently. A server
that already runs Docker CE is detected and managed. The architecture follows the runtime
(x86_64 and aarch64 where the distribution packages exist); aarch64 is untested here.

## Runtime abstraction

`agent/internal/containers` defines an `Engine` (id `docker` or `podman`, the command ID,
the systemd unit, the socket, rootful or rootless) and a `Capabilities` struct filled by detection
(compose available, rootless possible, cgroup v2, systemd cgroup driver, health checks,
pods). Every later feature asks the capability, not the engine name.

The two CLIs are close enough that one argument builder serves both; the few
differences (Podman has no daemon, `podman generate systemd` / quadlets for autostart,
`podman-compose` or `docker compose`) live behind the engine.

## Agent actions (named, typed, validated)

Phase 1–2: `container_runtime.detect`, `container_runtime.status`, `container_runtime.install`, `container_runtime.start`,
`container_runtime.stop`, `container_runtime.restart`, `container_runtime.enable`, `container_runtime.disable`.

Later: `container.list|create|start|stop|restart|pause|unpause|rename|remove|inspect|logs|stats|recreate`,
`image.list|search|pull|inspect|remove|prune`, `volume.create|list|inspect|remove|backup|restore`,
`network.create|list|inspect|connect|disconnect|remove`, `compose.validate|deploy|status|logs|start|stop|restart|pull|remove`.
All modifying actions are `Mutating: true` (behind the write gate). Long ones (install,
image pull, compose deploy, backup) are jobs (`jobs.Manager`) with a log and a result.

## Panel

- **Permissions:** runtime management is administrator only. Container management is a separate
  permission granted explicitly to an account or plan (default off), with a count limit in
  the plan (`PlanLimits`). Every container, volume, network and compose app has an owner;
  every operation checks it; an owner can never see or touch another owner's objects.
- **Database:** `container_runtimes` (detected runtime state, per server), then `containers`,
  `container_secrets`, `container_events`, `container_jobs` history, `compose_apps`,
  `container_templates` in the phases that need them. Migrations are idempotent
  (`CREATE TABLE IF NOT EXISTS`), numbered after `0113_mail_capture`.
- **Pages (final set):** dashboard, containers, create container, container details, images,
  volumes, networks, compose apps, catalog, runtime settings, deployment history, under a
  new "Containers" sidebar section. Style follows the existing pages. No inline scripts or
  styles; behaviour in `nimvor.js` or a page asset.
- **Templates:** the catalog reuses the application catalog structure (`resources/…/apps`):
  one definition file per template with image, version, required fields, volumes, ports,
  environment, resources and proxy settings.
- **Website integration:** a container can be attached to a website as its upstream:
  NimVor allocates a local port, writes a proxy site (existing proxy site type, WebSocket
  option), validates Nginx, reloads, and rolls back if validation fails.

## Phases

| # | Phase | Delivers |
|---|---|---|
| 1 | Architecture and runtime abstraction | `containers` package, command allowlist, capability model, this plan |
| 2 | Runtime detection and management | detect, status, install, start/stop/restart, enable on boot, panel runtime settings page, tests |
| 3 | Container lifecycle | list, create, start, stop, restart, pause, rename, remove, inspect |
| 4 | Image management | list, search, pull (job), remove, prune, usage (done); update with rollback and import/export follow with recreate |
| 5 | Volumes and networks | create, list, inspect, remove, backup and restore, connect and disconnect (done) |
| 6 | Creation wizard | steps, review with a server-side plan, copy, recreate with rollback (done) |
| 7 | Compose | validate, deploy with rollback, status, logs, update, remove; Docker only (done) |
| 8 | Application templates | 20 templates deployed as Compose applications, generated passwords, free local ports (done) |
| 9 | Website and proxy integration | publish on a domain (new or existing website), HTTPS upstreams, SSL, links (done) |
| 10 | Monitoring, logs, jobs | dashboard, per-container resources, live/filtered/downloadable logs, history of jobs and audit (done) |
| 11 | Testing, docs, release readiness | full suites, real-host test, readiness report (done) |

Release readiness (phase 11) includes real-host runs with Docker and with Podman on Ubuntu and
AlmaLinux, in the existing VM matrix. Nothing is merged, tagged or released without the
user's approval.

## Known limits, stated now

- Docker on RHEL-family systems is managed only if already installed.
- Rootless Podman needs user namespaces; hosts that disable them fall back to rootful
  Podman, which the status page says.
- Containers do not follow NimVor's per-account disk quotas; volumes have a size shown, and
  plan limits count containers, not bytes.
- aarch64 and suspend/resume of a laptop with running containers are not tested.
