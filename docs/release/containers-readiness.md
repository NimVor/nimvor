# Container management module: readiness report

Status: **the module is merged into `main`; the fixes found by the VM matrix are on `claude/containers-matrix`, not merged. Nothing has been tagged or released.**
Branch: `claude/containers`, from `main` at `d3279269`, one commit per phase (1–11).

## What was built

| Phase | Result |
|---|---|
| 1–2 | Runtime abstraction, detection and management of Docker and Podman (`container_runtime.*`): status, install through the install queue, start, stop, enable |
| 3 | Container lifecycle: list, inspect, create (job), start, stop, restart, pause, rename, remove, logs |
| 4 | Images: list, search, pull (job), remove, prune |
| 5 | Volumes (create, remove, backup, restore, with rollback) and networks (create, remove, attach, detach) |
| 6 | Creation wizard with a server-side plan, duplicate, recreate with automatic rollback |
| 7 | Docker Compose applications: edit, check, deploy with rollback, update, start, stop, remove |
| 8 | Twenty one-click applications deployed as Compose applications, with generated passwords |
| 9 | Publish a container or application on a domain through a reverse-proxy website, HTTPS upstreams, SSL |
| 10 | Dashboard, per-container resources, live/filtered/downloadable logs, history of tasks and audit events |
| 11 | This report, the real-host test, the installation note |

## How the rules were met

- **No arbitrary command.** The panel runs nothing. The agent allows `docker` and `podman` only through fixed argument shapes in `execx`, and every action is a named, typed one. A guard test fails the build if the panel calls an action that does not exist.
- **Only NimVor's own containers.** Every container carries `nimvor.managed=true`; the agent lists, measures and changes only those, and the panel also checks who owns the record.
- **Dangerous options are refused** (privileged, added capabilities, devices, host namespaces, host network, the runtime socket, system directories as mounts). Ports bind to `127.0.0.1` unless the person approves more.
- **Secrets.** Environment values travel in a root-only file that is deleted after creation. They are never in arguments, answers, the database or the audit log (names only). Generated passwords for catalog applications are shown once.
- **Detect → Backup → Validate → Apply → Verify.** Recreate, Compose updates, volume restore and publishing put the previous state back if the new one does not start and stay up, or if the web server refuses the configuration.
- **Write gate and audit.** Every modifying action is `Mutating: true` and audited; the read-only ones (list, inspect, logs, stats, overview, status) are not.
- **Strict CSP.** No inline script, style or handler; behaviour lives in `nimvor.js` keyed on `data-nim-*` attributes. The existing regression guard stays green.

## Verified

- Agent: `go test -race ./...` over the whole module passed (exit 0), and `go vet` is clean. The container packages are tested against a fake daemon that also checks every command against the allowlist.
- Panel: the whole PHPUnit suite passed (1762 tests, 28140 assertions), including per-page checks that survive an agent that omits empty fields, and permission checks for operator and customer roles.
- `make lint` (gofmt, vet, PHP lint, shell syntax) and the generated OpenAPI and plugin documentation (`--check`).
- Real Docker 29 and Compose 5 in a sandbox: create, inspect and logs; backup and restore; networks; recreate with a rollback; Compose validate, deploy, a bad update that rolls back, and remove; all 20 catalog templates validated and five deployed; an HTTPS upstream through real Nginx and Apache; stats, overview and disk use.
- A real-host test (`TestRealHostContainerLifecycle`, tag `realhost`) creates, measures, reads the log of and removes a container through the agent's own actions with the real runner. It skips where no runtime answers (on a CI machine it installs one first). It passed against a real Docker daemon and in the VM matrix below.
- Page script: the live log, filter, service switch, stats and dashboard were driven in Chromium with mocked requests (not committed).

## VM matrix (Docker and Podman on real systems)

The matrix starts with no runtime; `TestRealHostContainerLifecycle` installs one through the agent's own installer, then creates, measures, reads the log of, restarts, stops and removes a container.

| System | Runtime | Compose | Container test |
|---|---|---|---|
| Ubuntu 22.04, 24.04, 26.04 | Docker | 2.40.3 | passed |
| Debian 13 | Docker | 2.26.1 | passed |
| Debian 12 (not supported by NimVor) | Docker | none in its repositories | passed; an unrelated security (fail2ban) test fails on this image |
| AlmaLinux 9, 10; Rocky Linux 9, 10 | Podman | not used with Podman | passed |

Two faults it found, both fixed: Podman's monitor was killed with the unit that started the container, so stopping failed; and installing Docker did not add Compose or, on Debian 13, the `docker` command.

## Not verified, and why

1. **The agent's own sandbox.** The VM tests run on real systemd, so `docker` and `podman` go through the transient unit, but they are started by a test process, not by the sandboxed agent service.
2. **The catalog in the VM matrix.** The VM test deploys and removes a small Compose application, but none of the catalog templates.
3. **Podman** has run containers, volume backup and restore, image listing and networks (the real-host test). Publishing on a domain has not run against it. Compose and the catalog are Docker only. (An earlier version of this report wrongly said volume backups were refused for Podman.)
4. **Rootless runtimes** are not a goal: the agent uses the system runtime, run as root.
5. **MinIO** is not in the catalog (no verifiable image reachable from the sandbox). Uptime Kuma and Vaultwarden were validated but could not be deployed here (disk).

## Known limitations

- Only roles that see all accounts can hold the Containers permissions; customers and resellers cannot use the module.
- No CPU or memory graphs over time; figures are live.
- If the agent dies in the middle of a recreate, a `<name>-old` container stays until you settle it on the container's page.
- Container logs are shown as the program wrote them; secrets a program prints are not hidden.

## Before releasing

1. Try it once on a real server: Containers → Runtime → install, then create a container, publish it on a domain, recreate it.
2. Decide the version and the release text; the changelog has the entries under *Unreleased*.
