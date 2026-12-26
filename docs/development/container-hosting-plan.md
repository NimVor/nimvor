# Container hosting: multi-tenant plan

This plan extends the existing container module (`docs/development/containers-plan.md`,
shipped as phases 1–11) so that hosting customers can run approved applications. It is
written against the code as it is, not as if nothing existed.

## What exists

| Area | Exists today | Missing |
|---|---|---|
| Runtimes | Docker and Podman detection, install, start/stop/restart, enable at boot; Compose with Docker | choosing a default runtime, runtime configuration editing. **Podman Compose is not supported** |
| Admin containers | create wizard, lifecycle, logs, inspect, recreate with rollback, rename, remove, env, ports, limits | suspend, transfer of ownership |
| Images, networks, volumes | admin pages; volume backup and restore (admin) | volume expansion (the runtimes have no per-volume size) |
| Catalog | 20 templates fixed in code, deployed as Compose applications | editable catalog, versions, per-plan availability, enable/disable, deprecation |
| Domains and SSL | publish on a reverse-proxy website, Let's Encrypt, WebSockets, links | customer domain ownership checks for containers |
| Monitoring | dashboard, per-container figures, live logs, history | per-customer views, graphs over time, log redaction |
| Ownership | each container and application has an owner; only owner or all-scope roles reach it | customers cannot hold the permission at all |
| Limits | per container CPU and memory chosen by the admin | plan limits, quota enforcement |
| Updates and backups | image update through recreate; volume backups | application-level update and backup, schedules, retention |

## Decisions that make tenancy safe

1. **Customers deploy catalog applications only.** No images, YAML, commands, mounts,
   ports, networks or capabilities of their own. Everything a container gets comes from a
   template an administrator enabled.
2. **One application is one Compose project** with a system-generated name. Compose gives
   each project its own network and prefixes its volumes, so applications do not share
   either.
3. **Access is opt-in twice:** the plan's feature list must turn on *Containers* (off by
   default, also for existing plans), and the plan must allocate containers and memory.
   For containers, **0 means none**, not unlimited.
4. **Quotas are reserved in the panel database before anything is deployed**, inside a
   transaction that takes the write lock first, so two requests at once cannot both pass.
5. **The agent checks the owner again.** A request made for a tenant carries the owner's
   id, and the agent acts only on objects labelled with it.
6. **Ports listen on 127.0.0.1**; a website in front is the only way in from outside.
7. **Docker only for tenants** (Compose). Podman stays available to administrators.

## Risks that remain, stated now

- Containers run under a root-owned runtime. A flaw in the kernel or runtime that lets a
  process out of a container affects the whole server. Curated templates reduce this; they
  do not remove it.
- A published port on 127.0.0.1 can be reached by any local account, including another
  customer's website code, and many applications let the first visitor finish their setup.
  Restricting each tenant port to the web server (firewall owner matching) is therefore part
  of phase 2 and **customers cannot deploy until it works**. If it cannot be done reliably,
  only applications that are created already protected by a password are offered.
- A container can reach the internet and services this server offers on its public
  addresses, like a website can.
- Per-volume size limits are not enforced by Docker's default storage: persistent storage
  quotas are measured and block new deployments, they cannot stop an application from
  writing.

## Data model

Existing tables stay: `containers`, `compose_apps`, `container_sites`, `users`, `plans`,
`feature_lists`, `websites`, `agent_jobs`, `audit_logs`. No second customer, domain or
package table.

| New | Purpose |
|---|---|
| `plans` columns | containers, running containers, CPU, memory, storage, backup space, domains |
| `container_catalog` | per template: offered to customers, deprecated, resources it reserves |
| `plan_container_apps` | which applications a plan allows (none listed = all offered ones) |
| `compose_apps` columns | template, version, reserved CPU, memory and containers, suspended |

Later phases add `container_backups` and `container_updates` when they are built.

## Phases

| # | Phase | Delivers |
|---|---|---|
| 1 | Data model and quota rules | migration, plan fields, catalog policy, quota reservation, tests |
| 2 | Agent for tenants | owner check on every tenant action, resource limits and hardening written into each service, loopback access restricted to the web server, suspend (done) |
| 3 | Administrator controls | accounts view, suspend, transfer, default runtime, account suspension and termination (done) |
| 4 | Catalog management | enable per application, resources, versions, per-plan availability, deprecation, plan allocations; review of every template for tenant use (done) |
| 5 | Customer panel and wizard | *My Containers*, deploy with real job progress, lifecycle, logs with redaction, delete with confirmation; proxy-target guard (done) |
| 6 | Domains, networking, storage | own domains only, SSL, storage view, plan storage and domain caps (done). Customer-managed networks and extra volumes are not offered: the catalog defines both |
| 7 | Limits and monitoring | usage against the plan, graphs over time, alerts, output filter, deployment history (done). Network and disk figures are current only, not graphed |
| 8 | Backups and updates | application backup and restore, schedules, retention, approved updates with rollback (done). Backups stay on the server; logical database dumps are not made, the application is stopped for a whole file copy instead |
| 9 | Testing and release readiness | cross-tenant tests, real-host runs, documentation, report (done; see `container-hosting-readiness.md` for what is not built) |

Not planned, with the reason: **MinIO** (no verifiable image to pin), **Podman Compose**
(a third-party tool NimVor does not install), **volume expansion** (no per-volume size in
the runtimes), **arbitrary catalog entries written in the panel** (a free-form template is
arbitrary container configuration; new applications ship as reviewed templates, and the
panel controls their availability and settings).

Each phase is committed on its own with a report. Nothing is merged, tagged or released
without approval.

## Phase 2: what the agent does for a tenant application

- **Marked on disk.** `tenant.json` in the project folder records the owner, the limits per service and the published ports. An unreadable record stops every action instead of dropping the restrictions.
- **Owner check.** A request carrying `tenant_owner` sees only that account's applications; others look as if they do not exist.
- **Limits and hardening** are written into the override file for every service: CPU, memory, 512 processes, `no-new-privileges`, log rotation. The application's own file may not set any of these, replicate services, use outside networks or volumes, or publish anything but a fixed port from 1024 on `127.0.0.1`.
- **Ports.** nftables rejects connections to a tenant's port from every account except root and the web server's (`www-data`, `nginx`, `apache`). The rules are loaded before the application starts; the agent reloads them within 20 seconds if a firewall reload removes them.
- **Suspend and resume** are administrator actions; the owner cannot start a suspended application.

Still open from this phase:

- **After a reboot** containers may start a few seconds before the agent loads the rules again.
- **A website that proxies to a local port** is served by the web server, which the rule lets through. Since phase 5 the panel refuses a website of one account whose proxy target or backend is another account's application port, never hands out a port a website already points at, and Apache blocks proxying to local addresses from `.htaccess`.

## Phase 4: catalog review

**Added after a real deployment:** Joomla, Drupal, Matomo, Wiki.js, Paperless-ngx. All 15 templates that accounts may be offered were deployed with the tenant limits and hardening and answered on their port. Ghost, n8n and Paperless-ngx listen on IPv4 explicitly (they failed on a host without IPv6). Metabase needs 2 GB.

**Not added:**

| Application | Reason |
|---|---|
| BookStack, Mealie | they start with a published default password |
| Home Assistant | needs the host network |
| Forgejo | its registry could not be reached from the build environment, so nothing could be verified |

**Not built:** icon upload (the panel has no file-upload handling for it) and writing new templates in the panel (decided: templates are reviewed code).
