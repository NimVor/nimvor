# Container management module: readiness report

Status: **ready for your review. Nothing has been merged, tagged, released or opened as a pull request.**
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
- A real-host test (`TestRealHostContainerLifecycle`, tag `realhost`) creates, measures, reads the log of and removes a container through the agent's own actions with the real runner. It skips where no runtime answers. It passed here against a real Docker daemon; it has **not** run in the CI VM matrix.
- Page script: the live log, filter, service switch, stats and dashboard were driven in Chromium with mocked requests (not committed).

## Not verified, and why

1. **The real systemd path.** `docker` and `podman` run as root in a transient unit outside the agent's sandbox. The sandbox used here has no systemd, so that path has not been exercised. The VM matrix will, once it runs the real-host test with a runtime installed (this branch does not add a step that installs one, so the test skips there until it does).
2. **The CI VM matrix** (Ubuntu 22.04/24.04/26.04, AlmaLinux and Rocky 9/10) has not run on this branch.
3. **Podman** has never run for real. Its output keys are handled and tested against recorded shapes, and Compose, the catalog and volume backups are refused for Podman by design.
4. **Rootless runtimes** are not a goal: the agent uses the system runtime, run as root.
5. **MinIO** is not in the catalog (no verifiable image reachable from the sandbox). Uptime Kuma and Vaultwarden were validated but could not be deployed here (disk).

## Known limitations

- Only roles that see all accounts can hold the Containers permissions; customers and resellers cannot use the module.
- No CPU or memory graphs over time; figures are live.
- A `<name>-old` container can be left behind if the agent dies in the middle of a recreate.
- Container logs are shown as the program wrote them; secrets a program prints are not hidden.

## Before merging

1. Let CI run on the branch (agent, panel, smoke, e2e).
2. Add a step to the VM matrix that installs Docker (and, on one image, Podman) and runs `go test -tags realhost ./internal/containers`.
3. Try it once on a real server: Containers → Runtime → install, then create a container, publish it on a domain, recreate it.
4. Decide the version and the release text; the changelog has one line per phase under *Unreleased*.
