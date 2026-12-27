# Container hosting: readiness

**Superseded by [docs/containers/production-readiness.md](../containers/production-readiness.md).** Kept as the record of the first real-server run.

State of the multi-tenant container module against its requirements. Not merged, not released.

## Verified

- **On an installed server** (Ubuntu 24.04 with systemd, run in a privileged container, installed by `install.sh`): deployment by a customer, publishing with a certificate from a local test authority (Pebble), HTTPS and redirect, WebSocket upgrade, settings change, the plan's domain limit, backup, restore by an administrator, suspend and resume, and a restart of the server, with the port rules back.

- **Isolation:** every `/my-containers/{id}` route is called as another account in a test that reads the route list; all answer "not found" and the agent is not asked anything. The agent checks the owner again.
- **Quotas:** reserved inside a database transaction that takes the write lock first.
- **Real hosts (CI virtual machines):** the container lifecycle test passes on all nine supported systems. The part that deploys a tenant application, limits it, backs it up, restores it and undoes a failed update runs only where applications can run: Ubuntu 22.04, 24.04 and 26.04.
- **Catalog:** the 15 templates accounts may be offered were deployed with tenant limits and answered on their port (phase 4).

## Where it does not run

Applications for accounts need Docker with a recent Compose. With distribution packages that is Ubuntu only; not Debian 12 or 13, AlmaLinux or Rocky. See [Containers](../administration/containers.md#which-servers-can-run-applications).

## Required, and not built

| Requirement | State |
|---|---|
| Customer changes every setting after deploying | only those the application reads at each start; passwords and names are changed inside the application |
| Wizard: resource choice, review step, named progress steps, domain during deployment | one form and the job's real log; resources are fixed per application; publishing comes afterwards |
| Separate *My Containers* menu entries (Storage, Domains, Backups, Usage) | pages of each application instead |
| Administrator adds applications, edits templates, ports, volumes, dependencies, health checks or registries | templates are reviewed code; the panel sets availability, resources, approved versions and text |
| Application icon upload | missing |
| Forgejo, BookStack, Mealie, Home Assistant | not in the catalog (unverifiable image, default password, host network) |
| Podman Compose | not supported |
| Editing runtime configuration | not offered |
| Expanding a volume | not possible: the runtimes have no per-volume size. Storage is measured and blocks new deployments only |
| Pagination | long lists are not paginated |
| Database tables per concept in the requirements | fewer tables; volumes, networks and versions live in the runtime or the templates |

## Known limit of publishing

Nextcloud accepts a published domain only if it was entered at deployment.

## Not tested

- Publishing with a certificate from Let's Encrypt itself on a public domain, and a certificate renewal.
- Scheduled backups and usage alerts over real time (tested against a simulated agent).
- Truly simultaneous deployments from two processes.
- Docker's own packages on Debian or the RHEL family.

## Known risks

- Containers run under a root-owned runtime; a kernel or runtime escape affects the server.
- After a reboot, containers may start a few seconds before the port rules are loaded again.
- Backups stay on the same server.
- A plan or a runtime problem found after deployment does not stop applications that are already running.
