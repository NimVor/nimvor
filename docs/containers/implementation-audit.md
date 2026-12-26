# Container hosting: implementation audit

Taken from the repository at the start of the completion programme (commit `b3cce429`). **Completed** means built
and covered by a test; a run on a real server is noted where there was one. Later work updates
[production-readiness.md](production-readiness.md), not this file.

## Where things live

| Part | Path |
|---|---|
| Agent: runtimes, containers, Compose, tenants, app backups | `agent/internal/containers/` |
| Agent: remote storage (S3, SFTP, FTPS, Google Drive, local folder), encryption, backup key | `agent/internal/backup/` |
| Panel services | `panel/app/Services/Container*.php`, `BackupService.php` (remote storages) |
| Panel pages | `panel/resources/views/containers/`, routes `/containers/*` and `/my-containers/*` |
| Schema | migrations `0114`–`0122` |

## State by area

| Area | Completed | Partially | Missing | Untested | Blocked |
|---|---|---|---|---|---|
| Runtimes | Docker and Podman detection, containers, images, volumes, networks | Applications (Compose) need Docker Compose | Podman Compose for applications | Docker's own packages on Debian and RHEL | |
| Catalog | 25 reviewed templates; availability, resources, versions and text set by an administrator | Categories fixed in code | Creating or editing templates, icons, Forgejo, BookStack, Mealie, Home Assistant | | Some images have no verifiable tag, or need host networking (Home Assistant) |
| Deployment | One form, real job log, automatic cleanup | | Resource choice, review step, named stages, domain at deployment | Simultaneous requests from two processes | |
| Plans and quotas | Counts, CPU, memory, storage, backup space, domains; reserved in one transaction | Storage blocks new deployments only | Volume expansion | | Hard per-volume limits need filesystem quotas the runtimes do not offer |
| Administrator pages | Containers, Compose, images, volumes, networks, runtime, history, monitor, catalog, accounts (suspend, transfer), account backups | No pagination | Editing a tenant application's resources and variables | | |
| Customer pages | List, deploy, application page, logs, storage, domains, backups, updates, start settings | One long page per application | Menu sections, tabs, resource usage charts | | |
| Configuration | Settings read at each start, domain publish and unpublish | | Resources, restart policy, health checks, ports | | |
| Updates | Approved versions, safety backup, restore on failure, plan can forbid | | Automatic policies, release notes, history page | | Application database migrations cannot be undone except from the backup |
| Backups | Settings and volumes, schedule, retention, plan space, restore with safety copy | | **Copies off the server**, encryption, download, remote retention, recovery onto a new server | Schedules over real time | |
| Domains and SSL | Reverse proxy, Let's Encrypt, WebSocket, redirect | Nextcloud accepts only a domain given at deployment | | A real public certificate and its renewal | A public domain and server are needed for that test |
| Startup | Port rules restored by the agent; services restart themselves | | Rules loaded **before** the runtime starts | Unexpected power loss, runtime failure | |
| Monitoring | Usage history, health, alerts for stopped, unhealthy, restarting and storage | | CPU/memory thresholds, network use, configurable alerts | Alerts over real time | |
| Isolation | Owner checked in panel and agent; hardened services; private ports; audit log | | | Review by someone other than the author | |
| Operating systems | Applications on Ubuntu 22.04, 24.04, 26.04 (x86_64) | Container management on all nine systems | Applications on Debian, AlmaLinux, Rocky, RHEL | ARM64 | No RHEL subscription for tests |

## What is reused, not rebuilt

Remote storages (credentials encrypted in the panel, connection test, SFTP host-key pinning), the authenticated
AES-256-GCM backup stream and its exportable key, the agent's job system, and notifications for failed jobs.
S3-compatible storage already covers Amazon S3, Cloudflare R2, Backblaze B2 and Wasabi.
