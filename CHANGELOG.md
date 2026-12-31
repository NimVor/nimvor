# Changelog

All notable changes to NimVor are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

## [2.56.0] - 2026-12-31

Debian 13 is supported as a preview. It is not yet recommended for production, and Debian 12 stays unsupported.

### Added

- Debian 13 is a preview system: it installs without `--force-unsupported`, the installer says it is a preview, and administrators see a warning on the dashboard. It is not yet recommended for production. Debian 12 stays unsupported.

### Fixed

- On Debian, two of the system's own services no longer fail on a NimVor server: the Roundcube cleanup timer (NimVor's webmail has its own configuration) and, after a reboot, the ClamAV signature updater.
- Installing a profile (or the Fail2ban component) on a server without `python3-systemd` failed with "not an installable component", and Redis, Memcached, the firewall, Fail2ban, ClamAV and Certbot were not installed either.

## [2.55.4] - 2026-12-30

Compose application volumes can be backed up, and Podman containers start again after a reboot. On Podman, recreate containers set to "Unless stopped" once with "Always" after updating.

### Fixed

- The volumes of a Compose application, including one deployed from the catalog, could not be backed up or restored from Volumes ("no volume that NimVor manages"). They are now listed there with NimVor's other volumes.
- Podman containers did not start again after a reboot. NimVor now turns on `podman-restart.service` and saves "Unless stopped" as "Always" for Podman, so a container you had stopped also starts after a reboot. Containers made earlier with "Unless stopped" need to be recreated once with "Always".

## [2.55.3] - 2026-12-29

Fail2ban now blocks banned addresses on Debian servers without `iptables`. On such a server, apply the Fail2ban settings again after updating.

### Fixed

- The panel's `composer.lock` matches `composer.json` again, so building a release no longer warns that it is out of date. No package versions change.
- Fail2ban listed addresses as banned without blocking them on Debian and Ubuntu servers that have no `iptables` (a standard Debian 12). NimVor now bans with `nftables` there. On such a server, apply the Fail2ban settings again after updating.

## [2.55.2] - 2026-12-29

A packaging fix so the release can be published. The panel and agent are unchanged from 2.55.1.

### Fixed

- Release archives could not be built, so no release was published on GitHub after 2.15.4: the billing modules' test files are now left out of the archives.

## [2.55.1] - 2026-12-29

Fail2ban works on Debian 12 again, and removing a container application is easy to find.

### Fixed

- Fail2ban settings could not be applied on Debian 12, which writes SSH logins only to the systemd journal. The SSH jail now reads them there, and the Fail2ban component installs `python3-systemd`, which this needs.
- On AlmaLinux, Rocky Linux and RHEL the repeat-offender and Nginx jails were pointed at the journal and never saw their log files.
- Applying the Fail2ban settings now reports a jail that did not start.
- Removing a container application was hard to find. *Remove* is now in the application's header, in the *More* menu of its card and in the list of containers.

## [2.55.0] - 2026-12-28

A simpler containers area: two pages instead of fifteen, one dashboard per application, local domains as part of Add website, container limits in the hosting plan, and your own catalog applications. Updating adds two database migrations and does not install or change a container runtime. Customers and resellers can no longer add names under `.test`, `.localhost`, `.internal`, `.lan`, `.example` or `.home.arpa`; names they already have keep working.

### Changed

- **The containers area is two pages instead of fifteen.** *Dashboard* has tabs for applications, containers, images, volumes, networks and activity; *Settings* has general, runtime, catalog, backup destinations, account backups and recovery. Tabs, filters and page numbers stay in the address, so Back and reload keep them.
- **Each application has one dashboard** with tabs for overview, containers, configuration, resources, domains and SSL, storage, environment, logs, backups, updates and activity. Suspend, resume, resize and transfer are done there.
- **Local domains are part of Add website.** An administrator who types a name ending in `.test`, `.localhost`, `.internal`, `.lan`, `.example` or `.home.arpa` is asked whether it is a local domain; the answer is never assumed. Local websites are listed with the others (filter *All / Public / Local*, badge *Local*) and managed from the website's Settings, including HTTPS with the local CA (new agent action `localca.install`; the key never leaves the server). The *Local domains* sidebar entry is gone; the page stays, reached from Websites.
- **Only administrators can create local domains.** Customers and resellers are refused names under those endings, and public certificates are not requested for local websites.
- **Container allocations are set in the hosting plan.** New plan and Edit plan have a *Container hosting* tab; the separate *Plan allocations* page is gone and its address opens *Plans*.
- **A customer's account page lists their applications** with their use against the plan and backup space. An administrator can deploy for the customer, change an application's limits, suspend and resume there.
- **Container tables are sorted and paged** on the server, with a choice of rows per page. Applications have a *More* menu; adding a domain, backups, environment variables and limits open in windows; logs can be narrowed to errors.
- **Container settings have Defaults, Networking and Storage tabs:** restart policy and start for a new container, its default network, and what happens to an account over its storage.
- **Administrators can add their own catalog applications** (a Compose file that passes NimVor's check), duplicate any application, and edit or delete the ones they added. Built-in ones cannot be changed.
- **Compose applications are shown as applications**, with status, containers, owner, domain, CPU, memory, storage and start, stop and restart. The list of single containers also lists the containers of applications.
- **My Containers shows the same application cards as the administrator**, with use against the plan, start, stop and restart, and Storage and Backups are tabs of an application.
- **Images are chosen in a window**, from the create-container form or the Images page: downloaded images, a Docker Hub search, a tag, and download with the job's own progress.
- **The catalog settings are cards** with search, category and status filters, sorting and pages, one-button offer and withdraw, and a tabbed editor that also shows each template's images, storage, ports, health checks and settings.
- **A hosted application's overview shows its last backup, schedule and available update**, and saving a plan that allocates containers without turning the Containers feature on now says so.

### Fixed

- The Containers page said "No containers yet" while a Compose application was running.
- A finished deployment could go on showing as *Deploying* in application lists until the application was opened.

## [2.54.0] - 2026-12-27

Container applications for hosting accounts: off-server backups and disaster recovery, My Containers views, resource limits, and Docker installation on Debian, AlmaLinux and Rocky Linux. It also includes 2.53.0, which was not tagged. Updating does not install or change a container runtime.

### Changed

- Containers: installing Docker on AlmaLinux, Rocky Linux and RHEL 10 first adds the kernel modules Docker needs to start, and restarts a firewalld that still refuses its rules. On version 10 it also installs iptables, which Docker's package no longer asks for.

- Containers: a domain an administrator publishes for an account's application now becomes that account's website and counts against its plan.

- Containers: *My Containers* has views of domains, storage, backups, resource use and deployment history across applications, and an application's page is in tabs.

- Containers: owners are told when an application keeps using all of its CPU limit, and administrators are notified of new releases of the applications they offer.

- Containers: on Debian 12 and 13, AlmaLinux, Rocky Linux and RHEL 9 and 10, *Containers → Runtime* can install Docker and Docker Compose from Docker's repository, which applications in containers need there.

- Monitoring alerts when Docker or Podman is set to start with the server but does not answer.
- The container catalog settings show when an application's project has a newer release than the approved version.
- Fixed: the BookStack template did not report the version it ships with.

### Fixed

- Changing a stopped application's settings started it without checking the plan's limit of running containers.
- After a reboot, the rules that keep container applications' local ports private are loaded before the container runtimes start (nimvor-tenant-ports.service).

### Added

- Containers → Accounts can be searched, filtered by state and is paged; an administrator can change an application's CPU and memory there.
- BookStack in the application catalog. Its published default administrator is replaced with the chosen one before the web application first starts.
- Deploying an application: choose CPU and memory per container within the plan, pick a domain (with HTTPS) that is published when the deployment finishes, and review everything first. Nextcloud is told the domain when it is installed. CPU and memory can be changed later.
- Container storage warnings at 70, 85, 95 and 100% of the plan, and an administrator setting (Containers → Plan allocations) that also stops an account's applications while it is over. Nothing is deleted.
- Application backups can be copied off the server (S3-compatible, SFTP, FTPS, Google Drive or a mounted folder): encrypted, read back and checked, with retention per storage. Copies can be restored, and an application a server no longer has can be recovered from one (Containers → Backup destinations and Recovery). Administrators decide whether accounts may download or delete their backups.

### Fixed

- On a server where certbot had never run, the first certificate got no renewal hook, so Nginx was not reloaded when it renewed.
- Publishing a containerised application whose certificate could not be issued now says where to try again.

### Added — Containers for hosting accounts: readiness

- **My Containers:** accounts can change settings an application reads again, such as its address, after deploying.
- **Containers → Account backups:** administrators take, restore, delete and schedule backups of accounts' applications.
- The application list of **My Containers** can be searched and filtered by category.
- On a server whose Docker Compose cannot run applications, **My Containers** and **Containers → Runtime** say so, and nothing is deployed.
- The audit log records how each container, volume and image operation ended, with its job id.

### Added — Containers for hosting accounts: backups and updates

- **My Containers → Backups:** back up an application with its data, on demand or daily/weekly with retention, and restore it.
- Updates to versions approved in the catalog, with a safety backup; a version that does not stay up is undone, data included.
- **Plan allocations:** backup space (0: no backups) and whether accounts may update.

### Added — Containers for hosting accounts: usage and alerts

- **My Containers:** state, health, restarts and use of each container; CPU and memory over 24 hours or 7 days; use against the plan; deployment history; output filtering.
- Notifications when an application is down, keeps restarting, is close to its memory limit, or the account's container storage is almost used up.
- **Containers → Accounts:** what each application is using now.

### Added — Containers for hosting accounts: domains and storage

- **My Containers:** publish a running application on your own domain, with an HTTPS certificate; see how much storage its volumes use.
- **Plan allocations:** container storage (MB, checked when deploying) and number of application domains.

### Security — Containers

- An account without the reverse-proxy site types cannot change where a proxy website forwards to.
- A suspended application can no longer be started by deploying it again.

### Fixed
- **Containers: older Docker Compose.** Applications need a Docker Compose that can check a file without reading its `env_file` paths; Debian 13's 2.26 cannot, and now says so instead of failing with "unknown flag". Ubuntu's current Compose (2.40) works.
- **Containers: networks on Podman.** The Networks page showed no subnets and no members for Podman, and Disconnect did nothing: Podman reports both differently from Docker. They are now read correctly.

### Added
- **Containers: My Containers for hosting accounts.** A customer whose plan includes it (the *Containers* feature, off by default, plus a container and memory allocation) deploys approved catalog applications, follows the deployment, starts, stops, restarts and deletes them and reads their output with secrets removed. NimVor chooses the name, local ports and limits. A website of one account can no longer point at another account's application port, and Apache websites that read .htaccess can no longer proxy to this server's local addresses. A plan's container CPU and memory now count every container of an application.
- **Containers: catalog management and five more applications.** Containers → Catalog settings decides which applications hosting accounts may deploy, what each container reserves, its wording, approved versions and deprecation; Containers → Plan allocations gives plans their containers, CPU, memory and application list. Joomla, Drupal, Matomo, Wiki.js and Paperless-ngx join the catalog. Ghost, n8n and Paperless-ngx now also start on servers without IPv6.
- **Containers for hosting accounts: administrator controls.** Containers → Accounts shows what each account runs against its plan and lets an administrator suspend, resume or transfer an application. Suspending an account stops its applications and resuming it brings them back; terminating it removes them and their data, and an account with applications cannot simply be deleted. A default runtime for the create wizard is set under Containers → Runtime. (Accounts get applications only once the customer pages ship.)
- **Containers for hosting accounts: agent support.** A tenant application gets CPU, memory and process limits and hardening, belongs to one account on every action, keeps its local port closed to every account but root and the web server (nftables), and can be suspended and resumed by an administrator. New agent actions `compose.suspend` and `compose.resume`. No page uses this yet.
- **Containers for hosting accounts: groundwork.** Database fields for what a plan allocates in containers, which catalog applications are offered to customers and what each application reserves. Nothing changes for anyone yet: customers cannot deploy until the later phases of [the plan](docs/development/container-hosting-plan.md).
- **Containers: settling an interrupted replacement.** If the agent stops while a container is being recreated, the earlier container stays as `<name>-old`. The container's page now says so and offers to keep the current one or go back to the earlier one. Environment files (which hold secrets) left behind by such an interruption are removed at the next creation.

## [2.53.0] - 2026-12-25

Containers: a native Docker and Podman module in the panel, and a fix for installing from source with Ubuntu's Go. Updating does not install a container runtime or change one that is already there, and only administrators can use the Containers pages: other roles need the new Containers permissions, which only roles that see all accounts can be given.

### Added
- **Containers: release readiness (phase 11 of the container module).** A readiness report (`docs/release/containers-readiness.md`) listing what was built, what was verified and what was not, an installation note on the optional container runtime, and a `realhost` test that creates, measures, reads the log of and removes a real container through the agent's own actions (it skips where no runtime answers).
- **Containers: monitoring, live logs and history (phase 10 of the container module).** The Containers page opens with a dashboard per runtime (counts by state with unhealthy ones called out, CPU, memory, network, disk use and what can be freed, the busiest containers) that refreshes itself, plus search, a state filter and paging. A running container's page shows its resources (CPU, memory against its limit, network, disk, processes) every 5 seconds, and its log can be followed live, filtered, resized and downloaded, for Compose applications per service; following stops after ten minutes or when the tab is hidden. **Containers → History** lists the deployments and long tasks with their logs and the audit trail of the container features. New read-only agent actions `container.stats` and `container.overview` (one `docker stats --no-stream` and one `system df`, fixed argument shapes), and `--since` on the log actions (a period or a timestamp, nothing else). See [Containers](docs/administration/containers.md).
- **Containers: publish on a domain (phase 9 of the container module).** On a container's or Compose application's page, "Publish on this domain" creates a reverse-proxy website to its published 127.0.0.1 port, or retargets an existing reverse-proxy website (the web server's configuration is checked first and the website is put back if it refuses), chooses the port and whether the application speaks HTTP or HTTPS, and can request a Let's Encrypt certificate (a failure leaves the website working over HTTP). The association is remembered and shown, can be unlinked, and removing a container or application names the websites left pointing at it. Reverse-proxy websites can now target an application's own HTTPS on this computer (`https://127.0.0.1:port`, certificate not verified) on both Nginx and Apache, not combined with a pool of backends; WebSocket upgrades were already passed through. A real Nginx was run in front of a real self-signed HTTPS backend. See `docs/administration/containers.md`.
- **Containers → Catalog: one-click applications (phase 8 of the container module).** Twenty ready-made applications (WordPress, Nextcloud, Ghost, Gitea, PostgreSQL, MariaDB, MySQL, Redis, MongoDB, Adminer, phpMyAdmin, n8n, Uptime Kuma, Grafana, Prometheus, Jellyfin, Vaultwarden, RabbitMQ, Node-RED, Metabase), searchable and by category, each with its description, pinned image versions, needs, storage and a short form. Passwords are generated and shown before deploying; local ports on 127.0.0.1 are chosen for you (new agent action `container.free_ports`); a template is deployed as a Compose application, with the same checks, job and rollback. Compose files now also report a published port that something else already listens on. All twenty were checked through Docker Compose and NimVor's checks, and five were deployed for real. MinIO is left out (no verifiable pinned image); Podman is not supported for templates yet. See `docs/administration/containers.md`.
- **Containers → Applications: Docker Compose (phase 7 of the container module).** Edit a `compose.yaml` and its `.env`, check it (Docker Compose reads it, then NimVor checks what it resolved against an allowlist: no privileged mode, capabilities, devices, host network or namespaces, host folders outside the application's own, build, volume or network driver options, foreign networks or volumes, `include`, `extends` or `provider`; ports need an explicit address, loopback unless approved), and deploy it as a job. Every service is labelled as NimVor's; the application is watched until every service stays up. A failed first deployment is stopped and its files kept; a failed update goes back to the previous files and is started again. Start, stop, restart, update images, service status, log, and remove (volumes kept unless a separate box is ticked and the name typed). The `.env` is write-only: names are shown, `NAME=*****` keeps a value, values are never shown or audited. Docker only (Podman has no built-in compose). New agent actions `compose.validate|list|status|logs|deploy|start|stop|restart|update|remove`, a `compose_apps` table, and one fixed command shape per verb in `execx`. See `docs/administration/containers.md`.
- **Containers: creation wizard, plan, copy and recreate (phase 6 of the container module).** Create container is now a wizard (basics, network and ports, storage and environment, resources and advanced in advanced mode, review). The review asks the server what would happen without changing anything (new agent action `container.plan`: name, ports, storage, network, image present or to be downloaded) and shows warnings and notes; Create appears only without errors. **Make a copy** pre-fills the wizard from an existing container (its own empty storage, no environment values). **Change and recreate** (agent action `container.recreate`, a job) replaces a container by a new one with the same storage and environment and a newer image, other ports, restart policy, limits or network: the old one is stopped and set aside, the new one must stay up, and if anything fails the new one is removed and the old one is put back and started. Environment values are read back only inside the agent and pass through a root-only file; settings the image sets itself are not pinned. See `docs/administration/containers.md`.
- **Containers → Volumes and Networks (phase 5 of the container module).** Volumes: create, list with the containers that use each, delete (only when unused, with the name typed; backups are kept), back up to a root-only archive in `/var/lib/nimvor-containers/backups` (links are stored, never followed) and restore into a new volume or, confirmed, an existing one through a short-lived helper container that keeps file owners (the archive is checked first; a failed restore removes what it created). Volumes a new container asks for are created with NimVor's label, and existing volumes NimVor did not create are refused. Networks: create bridge networks (optionally internal, with a private subnet), connect and disconnect NimVor's containers, remove an unattached one; the runtime's own and other tools' networks are shown but never changed, and new containers can only join the default network or one NimVor created. New agent actions `volume.list|inspect|create|remove|backup|restore|backups|backup_remove` and `network.list|inspect|create|connect|disconnect|remove`, each with fixed command shapes in `execx`. See `docs/administration/containers.md`.
- **Containers → Images (phase 4 of the container module).** Lists the images in Docker's or Podman's store with their size, age and the NimVor containers that use them; searches the registry; downloads an image (a job; running containers keep the image they were created from); removes an image no NimVor container uses (never forced; the runtime's own refusal is explained); and cleans up images that have no name and no container (named images are never removed that way). New agent actions `image.list|inspect|search|pull|remove|prune`, each with a fixed command shape in `execx`. Registry login, tag listing, import/export and update-with-rollback are not part of this phase. See `docs/administration/containers.md`.
- **Containers: create and manage containers (phase 3 of the container module).** Containers → Containers lists the containers created through NimVor and creates, starts, stops, restarts, pauses, renames and removes them, and shows their log, details (published ports, storage, limits, health, environment variable names) and creation progress. Ports listen on 127.0.0.1 unless a public address is approved with two boxes; environment values go to the container through a root-only file that is deleted right after and are never stored, shown or audited (names only); a container can never get privileged mode, capabilities, devices, the host's network or namespaces, other security options, other containers' storage, a host folder outside NimVor's data folders, or the runtime's socket. The agent only shows and changes containers carrying NimVor's label. Removing a container keeps its volumes and data folders. New permissions `containers.view` and `containers.manage` (no role has them by default; only whole-server roles can be given them), a `containers` table for ownership, and agent actions `container.list|inspect|logs|create|start|stop|restart|pause|unpause|rename|remove`. See `docs/administration/containers.md`.
- **Containers: runtimes.** Installing Docker from the panel also installs Docker Compose version 2 and, on Debian 13, the separate `docker` command, when the system's repositories offer them; Compose applications and the catalog need Docker.
- **Containers → Runtime: Docker and Podman detection and control (first part of the container module).** A new "Containers" section shows whether Docker and Podman are installed, their version, service state, storage and control-group drivers, rootless or root, Compose, and how many containers, images, volumes and networks each has. An administrator can install a runtime (from the system's own package repositories, through the installation queue), start, stop, restart it and set whether it starts at boot; stopping or restarting a runtime with running containers asks first. NimVor never changes a runtime that is already installed unless asked, and does not add Docker's own repository (on AlmaLinux, Rocky Linux and RHEL it offers Podman, and detects Docker CE if you installed it). The agent runs `docker` and `podman` only with fixed command lines (`execx/container.go`), as root outside its own sandbox like a package transaction. New agent actions `container_runtime.*`; design and phases in `docs/development/containers-plan.md`, page described in `docs/administration/containers-runtime.md`. Creating and managing containers follows in later phases.

### Tests
- **A page must still show when the agent leaves out its empty fields.** The agent omits every empty JSON field (`omitempty`), which a page's usual test data never does; that is how the Network access page broke on a real server in 2.52.1. A new test takes each new page's usual agent output, removes the fields the agent's Go structures can omit (read from the agent's sources, so new fields are covered by themselves), all at once and one at a time, and fails on any notice, warning or error. It covers Network access, Local domains, Mail inbox, Sleep and recovery and Local CA.

### Fixed
- **Installing from source with Ubuntu's Go.** On a system with Go 1.21 to 1.23 (Ubuntu 24.04 ships 1.22) the installer stopped at "Building agent from source" with `download go1.24 for linux/amd64: toolchain not available`: `go.mod` now names a full Go version that can be downloaded.

## [2.52.2] - 2026-12-23

### Fixed
- **Server → Network access showed "500 Unexpected error" on a real server.** The page read the name of the program using the panel's port as if it were always present; the agent leaves it out when it cannot see the name (it runs in a sandbox), which is the case for the panel's own Nginx socket. The page now treats an unknown name as no conflict and still warns when another program is named. A test sends the listener exactly as the agent does.

## [2.52.1] - 2026-12-23

### Fixed
- **Updating a server that once ran the earlier remote-fetch build stopped at the database step** with "table fetched_files already exists" (2.50.0 and 2.52.0 both create that table in migration 0112, which such a server already has from the earlier build's migration 0070). The migration now creates the table and its index only if they are missing; the two definitions are identical.

## [2.52.0] - 2026-12-23

Local development server work (network access modes, local domains, a development mail inbox, Git and Python tools, sleep recovery, installation profiles) and the fixes found while validating it on real servers.

### Release notes
- **Installation profiles** choose how a new installation is reached: `desktop-dev` and `local-server` serve the panel on this computer only, `lan-server` on this computer and one private network, `public-server` on every address. The installer only suggests a profile (`desktop-dev` on a desktop, `local-server` on a private server); `public-server` is never chosen unless typed.
- **Local SSL** (from 2.51.0) gives the panel and sites certificates from a local certificate authority that the system trusts, so `https://localhost` and local domains open without warnings.
- **Network access controls** (Server → Network access) switch between this computer only, one chosen network and everywhere, checked from the server itself and undone automatically if the check fails.
- **Compatibility:** existing installations are not changed by an upgrade or reinstall; the panel keeps the reach it had. Without an install profile the installer behaves as before.
- **Platforms:** Ubuntu 22.04 and 24.04 and AlmaLinux/Rocky Linux/RHEL 9 are supported; Ubuntu 26.04 and RHEL-family 10 are previews. Debian 12 and 13 stay unsupported (the installer refuses them without `--force-unsupported`).
- **Not tested:** aarch64, a real laptop sleeping and waking (the clock jump was simulated), and upgrades from versions older than 2.50.0. See `docs/release/2.52.0-readiness.md`.

### Added
- **Installation profiles.** `install.sh --install-profile=desktop-dev|local-server|lan-server|public-server|custom` (`--list-install-profiles`) sets the panel's reach and server setup from one named, explained choice. The installer suggests a profile from what it finds (a desktop session, public or private addresses) and asks on a terminal; it never applies one, or changes who can reach the panel, by itself. The panel's Nginx site is written by one function whose output for the old behaviour is byte for byte unchanged, and its localhost and LAN forms are the ones Server → Network access writes and reads back. A reinstall keeps who can reach the panel. The dashboard's Local environment card shows the profile. See `docs/installation/README.md`.
- **Sleep and recovery (Server → Sleep and recovery) and a Local environment dashboard card.** NimVor notices when the computer wakes from sleep (always recorded) and, only when turned on, follows the panel's network address and restarts managed services that crashed: only failed, boot-enabled web server, PHP-FPM, database and cache units, at most three times an hour each, never SSH, the panel or a website's own programs. The optional dashboard widget shows how the panel is reached, local domains, the mail inbox, port conflicts and what recovery did. See `docs/administration/sleep-and-recovery.md`.
- **Git checkout and Python environments for websites.** The Git tab shows the real state of the checkout (branch, ahead/behind, changed files, remotes with credentials hidden, branches, history) and can fetch, fast-forward pull and switch branches (refused with uncommitted changes unless confirmed). Python websites can create a `.venv` with the system's or a NimVor-managed Python, install packages or a project requirements file (package requests can never become pip options) and remove them, all as the website's account. See `docs/administration/developer-tools.md`.
- **Development mail inbox (Server → Mail inbox).** A small SMTP server on the loopback address that keeps every message and delivers none, with a searchable inbox (headers, text, HTML in a sandboxed frame without scripts or remote pictures, attachments as safe downloads, `.eml` download). A PHP website's mail can be captured per website (Advanced tab, administrators); with the inbox off its mail fails instead of being delivered. Off until turned on. See `docs/administration/mail-inbox.md`.
- **Local domains (Server → Local domains).** Names such as `project.test` that open this computer: exact names through a marked block of `/etc/hosts`, wildcards (`*.shop.test`) through a dnsmasq that already answers this computer's lookups (never faked in the hosts file, no resolver is installed or changed), conflict checks, a check that the name resolves after each change with automatic restore, and one-click certificates from the local CA. See `docs/administration/local-domains.md`.
- **Network access modes (Server → Network access).** Choose whether the panel is reachable from this computer only, from this computer and one chosen network, or from everywhere. Nothing changes on existing installs until an administrator applies a mode. Changes are validated, firewall-aware, verified and rolled back on failure; LAN mode follows DHCP address changes. See `docs/administration/network-modes.md`.

### Fixed
- **A reinstall stopped silently when the panel was served on this computer only.** The installer did not read the HTTPS port from a site that listens on a loopback address, and `nimvor url` did not either. Both read it now, and `nimvor url` says "this computer only".
- **Server → Network access refused every change on a real server** with "Port … is in use by another program" because the agent, running in its sandbox, is shown no program name for the panel's own Nginx socket. The panel's own port is no longer called a conflict.
- **Network access followed the wrong address on a computer with several private addresses.** After the chosen address changed (DHCP), the panel moved to the interface's first private address, which could be on another network. It now follows the address in the same network, the only private address if there is one, and otherwise stays as it is and says why.
- **A mail inbox data race** (found by CI) when the inbox is restarted or stopped while a connection opens.
- **The upgrade test failed on an unprivileged runner** (the upgrade script wrote to a fixed system folder); the folder is overridable like the script's other paths. Two other tests were made independent of the machine (a backup drill truncation message, an Nginx check that binds port 80).

## [2.51.0] - 2026-12-23

### Fixed
- **Several form controls did nothing.** The Cloudflare "Always HTTPS" and "Proxied" switches (server and website), the app manager switch and the SSL/TLS → Services provider list submitted through inline `onchange` handlers, which the Content-Security-Policy blocks. They now use the panel's `data-nim-autosubmit` handler, and a test forbids inline event handlers in views.

### Added
- **Local certificate authority (SSL/TLS → Local CA).** A private CA for development names: create or import one, issue certificates for `localhost`, `127.0.0.1`, `::1`, private addresses and names such as `project.test` or `*.shop.test`, renew, revoke (CRL) and replace the CA (the old one is archived and every certificate is reissued). By default the CA can sign only local names (critical name constraints), so a leaked key cannot impersonate a public site. "Trust on this server" adds the CA to the system trust store with the distribution's own tool (`update-ca-certificates` on Ubuntu and Debian, `update-ca-trust` on AlmaLinux, Rocky Linux and RHEL) and reports it trusted only after the system bundle is read and contains it; otherwise the change is undone. Steps for Firefox, Chromium-family browsers, Windows, macOS, Android and iOS are shown on the page. The CA key never leaves the server, is kept out of configuration backups, and PEM keys are redacted from agent logs. NimVor touches only the one trust-store file it created: a certificate it did not install at that path is never overwritten or removed. Administrators only. Agent actions `localca.*`; the platform adapters gained a trust-store description and the CPU architecture. Validated on Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL userlands (x86_64 and emulated aarch64) and with Chromium; see `docs/development/local-ca-validation.md`. Debian 12 and 13 join the CI VM matrix (not a supported platform yet). See also `docs/administration/local-ca.md`.

## [2.50.0] - 2026-12-22

### Added
- **Backups: a "Remote fetched files" tab.** *Fetch a remote file* opens a window for an SFTP or FTPS server (host, port, user name, password or SFTP private key, and the file's path or its full `sftp://`, `ftp://` or `ftps://` address). The server's SSH host key or FTPS certificate key is asked for and shown first; only after you confirm it is the login sent, and the agent connects only to a server with exactly that key. The file is fetched by a job into the agent's own folder of fetched files (`<backup folder>/fetched`, root-only, one flat folder, never overwriting), stopping before the disk falls below the free-space reserve; the list shows *Fetching…*, *Completed* (size, SHA-256) or *Failed* (reason). Every row has a delete button, and rows can be ticked for **Delete selected**; both ask for confirmation, then remove the file and its record. The login is used for that one transfer and is not stored, logged or audited; plain FTP is not offered. Administrators only. New agent actions `backup.fetch_probe`, `backup.fetch_remote` (job) and `backup.fetched_delete`, so upgrade the panel and the agent together.

## [2.49.0] - 2026-12-22
### Added
- **What each account uses, through the API** (`GET /usage/accounts`, optionally `?user_id=`): disk space and this month's bandwidth in MB, and the counted resources (websites, databases, email accounts, subdomains, ...), each with the plan's limit. They are the figures the panel itself shows and enforces. Both billing modules (WHASOLS, WHMCS) now write real disk and bandwidth usage into the billing system and show it in the client area; against an older panel they keep the old way (counts and limits only).

### Changed
- **A one-time sign-in link now replaces only the password.** Before, a link signed the customer in without asking for their second factor (or for the verification of a new address). Now an account with two-factor sign-in is sent on to its code page, and a new address to its emailed code, exactly as after a correct password. No bypass is left. Links made by 2.48.x servers that are still unused behave the same way after the update.
- **Plugins now hear the events the scheduler raises.** `nimvor schedule:run` loads the enabled plugins at the start of every pass, so `backup.completed` and `backup.failed` reach plugin listeners whichever process notices the result. (The routes and menu entries a plugin adds there go to a router nobody uses.)

### Fixed
- **`backup.completed` and `backup.failed` carried the backup as it was before the result was saved** (status still `running`, no error text, no size). They now carry the saved row. Plugins that read the row again keep working.

## [2.48.1] - 2026-12-22
### Added
- **WHMCS server module** (`integrations/whmcs`): create, suspend, resume, upgrade, change the password of and terminate hosting accounts from WHMCS through the REST API, a client area (plan, usage, quick actions: email, database, subdomain, FTP, HTTPS, backup), one-click sign-in (NimVor 2.48.0 or later), an admin services tab with live account data, import of existing accounts, and the same safeguards as the WHASOLS module (safe to repeat, never touches another customer's website, backup before terminating, secrets kept out of the module log). Written against the public WHMCS module interface; tested against a fake and a real NimVor panel, not yet inside WHMCS. The API client is now shared with the WHASOLS module.

## [2.48.0] - 2026-12-13
### Added
- **One-time sign-in links through the API** (`POST /users/{id}/login-link`), for a billing system's "open control panel" button. The link signs the customer in as a normal session of their account, works once and for one minute, is stored only as a hash, is never made for administrators or for suspended or turned-off accounts, and a reseller can make one only for their own customers. Making and using a link are audited; wrong tries from one address are slowed down. It does not ask the customer's own two-factor code again (the billing system vouched for them). New migration `0111_login_links`. The billing-platform module uses it for single sign-on.
- Billing-platform server module (`integrations/whasols`): create, suspend, resume, upgrade, change the password of and terminate hosting accounts through the REST API, a client area with usage against the plan and quick actions (email, database, subdomain, FTP, HTTPS, backup), and admin buttons. Safe to repeat; refuses to touch another customer's website; backs up before terminating. No single sign-on (the API has no sign-in link), and no disk or bandwidth figures. Tested against a fake panel (`tests/run.php`) and a real panel.
- Documentation: the roadmap had not been updated since 1.0.0; it now lists what each release series brought and what is still unproven on real servers.
- Plugin developer guide (`docs/plugins/development`, 21 pages): architecture, manifest, every `PluginContext` method, routes, permissions, the real events, the agent API and its action list (generated by `scripts/plugin-docs.php`), database, settings, audit, licensing, views, security, publishing, a reference with the known limits. Three new complete example plugins (`example-backup-notifier`, `example-activity-log`, a fuller `example-licensed`). Tests keep the guide true: the PHP in it is linted, the event list is compared with what the panel raises, the generated pages must be current.
- Plugin store (nimvor.com): a plugin may be uploaded as `.tar.gz`, `.zip` or a plain `.tar`; it is converted to the one `.tar.gz` that is reviewed, signed and served. `.tar.xz` is not accepted. Documented in `docs/plugins`.

## [2.47.2] - 2026-12-11
### Changed
- **A plugin installed by hand now gets a clear explanation instead of a bare refusal.** The store never replaces or removes a plugin it did not install (it has no `.nimvor-store` marker), which is unchanged. The panel now checks this before downloading anything, and the error, the agent's message and the plugin's details window all say what to do: disable the plugin, remove its folder as root (`sudo rm -rf /opt/nimvor/plugins/<name>`, shown in the window and easy to select) and install it from the store. The Update button is not offered for such a plugin, since it could not work. The plugin's saved settings stay.

## [2.47.1] - 2026-12-10
### Fixed
- **Plugin signer: it could sign a catalog without the icon, screenshots, price and category.** When the site did not give the signer a catalog entry (a site not yet updated), the signer built an older, shorter entry from the bare list, and the panel's store then showed no pictures. The signer (and `scripts/plugin-catalog.php sync`) now refuses and says to deploy the site's latest version first. Nothing is signed from a bare list any more.

## [2.47.0] - 2026-12-10
### Added
- **A new Plugin store page.** Search at the top; filters for category, free or paid, and status (installed, update available, not installed); sorting by recently updated, name or price. Each plugin is a card with its icon (or a coloured initial), a green **Installed** ribbon, its price in US dollars or **Free**, an **Update** marker, and **View details** in the middle of the card on hover. The details window has a slider of screenshots that advances by itself (and stops for people who asked their system for less motion), the description, what is new, category, tags, licence, size, the NimVor version it needs, the checksum, and **Install**, **Update** or **Uninstall** at the bottom. It works on a phone too.
- **Paid and licensed plugins.** `plugin.json` can declare `price_usd` and an `auth` form (`fields`: name, label, type, required, help); the archive then carries an `auth.php` returning `function (array $values): bool|string`. The panel builds the form from the declared inputs, passes only those values to the plugin's own function, and lets the plugin be enabled only after it returns `true`. The values are not kept; wrong attempts are limited; the authentication is forgotten when the plugin is removed. The Plugins list shows "needs authentication" with an **Authenticate** button. `plugins/example-licensed` is a complete example.
- **Store fields in the signed catalog:** `category`, `tags`, `price_usd`, `auth_fields`, `icon`, `screenshots` (served from nimvor.com), `changelog` and `updated`. The signed catalog is still checked entry by entry on the site against what a reviewer approved, and the plugin signer copies the entry the site gives it as it is.
### Changed
- The store page may load pictures from `https://nimvor.com` (its content policy lists that origin on this page only); the panel accepts picture addresses only under `https://nimvor.com/plugins/media/`.

## [2.46.3] - 2026-12-10
### Fixed
- **Pages added by an installed plugin were in the sidebar but not found by the search (Ctrl+K).** The search listed only the panel's own pages. An enabled plugin's pages now appear in it under **Plugins** (only for people allowed to open them), and searching the page's name or "plugin" finds them.

## [2.46.2] - 2026-12-10
### Fixed
- **"Update now" in the update window stopped with "this checkout is pinned to a release (detached HEAD), so there is no branch to pull".** A server installed or updated from a release tag has no branch, and `installer/update.sh` (what the button runs) gave up; only `sudo nimvor update` handled it. `update.sh` now hands such a checkout to `nimvor update`, which fetches the newest release tag, backs up, checks it out and reinstalls. If the `nimvor` command is missing it says how to reinstall. A server that still has the older script must update once with `sudo nimvor update`; the button works from then on.

## [2.46.1] - 2026-12-10
### Fixed
- **The Plugin store showed a red "The catalog could not be fetched (HTTP 404)" before the first plugin was published.** A store that answers 404 for its catalog has nothing signed yet; the page now says "No plugin has been published to the store yet" in a neutral box. Other failures are still reported as errors.
- **Plugin signer: with no approved plugin the page stopped with "Cannot read properties of null".** It now says the key and the site are fine and that no plugin is approved yet.

## [2.46.0] - 2026-12-10
### Added
- **NimVor plugin signer** (`tools/plugin-signer`, built with `make signer`): a small program for the maintainer's own computer that replaces the command line for signing the plugin catalog. It opens a page on `127.0.0.1` (guarded by a one-time code, a strict content policy and a check of the host name and origin), loads what the reviewers approved from nimvor.com, downloads every archive and checks size, SHA-256 and the `plugin.json` inside, shows each plugin with its files and what is new, and signs after a typed `yes`. The secret key is read from a file on that computer and never leaves it; the token is kept in memory only. Its signatures verify with the PHP tool and in panels.
- The plugin store documentation describes how developers submit a plugin (icon, screenshots, what is new) and how the maintainer signs.

## [2.45.1] - 2026-12-10
### Fixed
- **"Update now" (and "Undo last update") said "The last update stopped: Confirm your password to continue".** An update always asks for the password to be confirmed again, and the panel answered correctly, but the browser script ignored the answer's redirect and showed it as a failed update. Every request the panel makes from the page now sends you to the password confirmation when it is needed, which returns you to the page you were on; click Update now again afterwards.

## [2.45.0] - 2026-12-10
### Added
- **Plugin store at nimvor.com.** The panel now reads the signed catalog from `https://nimvor.com/plugins/catalog.json` and accepts downloads from `nimvor.com` (besides GitHub). Developers submit plugins on the site, maintainers review and approve them, and `scripts/plugin-catalog.php sync` (new) pulls the approved archives, shows each one, signs after a typed `yes` with the offline secret key and uploads the catalog. The secret key never touches the website.

## [2.44.1] - 2026-12-10
### Changed
- **The project's plugin-catalog public key is built into the panel** (`PluginCatalogService::PROJECT_KEYS`, an Ed25519 key; the secret key stays offline with the maintainer). The Plugin store therefore trusts the project's signed catalog on every install without any setup; it still shows the catalog only when its signature verifies, and a server can add keys of other publishers in `/etc/nimvor/plugin-keys`.

## [2.44.0] - 2026-12-10
### Added
- **A "New" badge** in the menu and the search on the pages that came with the last two updates applied to this panel. The panel now records the versions it has run (`version_history`); a page is New when it was added after the version that was installed before the second-last update. Pages are listed with their version in `NewFeatures::SINCE`.
- **The search (Ctrl+K) finds pages that were in no menu**: the Redis key browser, MongoDB browser, database browser, PostgreSQL SQL window, browser, backups and monitor, name servers, IP address ranges and moving websites between addresses, live/accounts/faults/settings of resource usage, telemetry, themes, Feature Manager, new migration, new role, certificate signing request and appearance, under *More pages*.

### Changed
- **Sending reputation** is now in the Email menu, and **Plugin store** in the Plugins menu (they were only reachable from a button).

## [2.43.0] - 2026-12-10
### Added
- **Plugin store** (Administration → Plugins → Plugin store). Lists the plugins of a catalog and installs, updates or removes them. Because a plugin is PHP that runs inside the panel with an administrator's power, the store is closed until a publisher key is trusted and installs nothing a trusted key has not signed: the catalog has an Ed25519 signature, each plugin's SHA-256 and size are checked by the panel and again by the agent, which unpacks only plain files and folders and installs them as root's own. An installed plugin stays off until enabled; plugins put there by hand are never replaced or removed. New agent actions `plugins.install` and `plugins.remove`. `scripts/plugin-catalog.php` makes keys, adds plugins to a catalog and signs it. The project has not published a catalog key yet, so on a standard install the store says it is closed; to use your own catalog put its public key in `/etc/nimvor/plugin-keys`.

## [2.42.2] - 2026-12-10
### Fixed
- **Every reinstall left a full copy of the panel behind.** `sudo nimvor update` and `reinstall` move the running panel to `/opt/nimvor/panel.old.<time>` and nothing removed it, so a server updated often kept one copy per update (nine on one server). The installer now keeps only the newest and removes the older ones, touching only folders of exactly that name.

### Removed
- `docs/release/site-updates-2.35-2.42.md`: the texts it held are now on nimvor.com.

## [2.42.1] - 2026-12-10
### Fixed
- **"The newest version could not be looked up" on an installation updated with `sudo nimvor update`.** That command leaves the source checkout on the release's tag (no branch), and the update check only knew how to follow a branch. It now compares such an installation with the newest published release (as versions, so v2.9.0 is not newer than v2.42.0): up to date, or an update is available, with the version numbers shown. A development build that is not at a release is not told to "update" backwards.

## [2.42.0] - 2026-12-10
### Added
- **Sending reputation** (Email → Sending reputation, administrators). Beyond the DNS records of each domain it checks the server itself: whether its IPv4 address has a reverse name that is the mail host name, whether that name points back at the address, and whether the address is on the Spamhaus, Barracuda, SpamCop or SORBS blocklists, with the reason and where to ask for removal. A blocklist that refuses the lookup is shown as Unknown, never as clean.

## [2.41.0] - 2026-12-10
### Added
- **One action for several websites.** The websites list (table view) has a checkbox on every row and a bar above it: choose websites, then **Back up now (files and databases)** or **Renew the HTTPS certificate** for all of them. Each website is checked as for a single action (one you cannot reach is "not found"), and one that cannot take it, such as a renewal where HTTPS is off, is skipped with the reason while the others go on. Backups are limited to 100 websites per request, renewals to 25.

## [2.40.0] - 2026-12-10
### Added
- **Installation queue history.** The queue window has a **History (30 days)** tab with every finished install and update (up to 200), including the end of its output, which is kept with the task, so a failure can still be read after the agent has forgotten the job. A **Copy output** button copies what is shown.

## [2.39.0] - 2026-12-10
### Added
- **The backup copy off the server is checked, not just the one on it.** A website backup stored in remote storage (S3, SFTP, FTPS, Google Drive, mounted disk) now has **Check off-server copy**: the agent downloads the stored copy, ignores the one still on the server, verifies checksums, decrypts and reads every archive and dump to its end, and removes the download (agent action `backup.drill` with `remote_only`). Before, a check used the local copy whenever it was still there, so a missing or damaged copy off the server went unnoticed until a restore. About once a week the scheduler checks the newest remote backup of every website that has one and sends a notification when a copy fails. The result is shown beside the local check on the backup list.

## [2.38.0] - 2026-12-10
### Added
- **A backup before every update, and one click to undo it.** `sudo nimvor update` (and the update window) now back up the installed panel, agent, services, configuration and database first (checksummed; the last three are kept). `sudo nimvor rollback`, or **Undo last update** in the top-bar update window and on the update page, restores them after verification and a warning that panel changes since then are lost from the panel. New `sudo nimvor snapshots` lists the backups, and `installer/upgrade.sh --snapshot` makes one. The first update to this version cannot be backed up; later ones are. `NIMVOR_NO_SNAPSHOT=1` skips the backup.

## [2.37.0] - 2026-12-09
### Changed
- **Updates go through the installation queue too.** Updating a PHP version, "Check for PHP updates", "Check for updates" and "Repair packages" on the Packages page now add a task to the queue instead of opening a window, so they never run at the same time as an install or another update.

## [2.36.0] - 2026-12-09
### Changed
- **More installs go through the installation queue.** Installing PHP versions, the mail server, the spam filter (Rspamd), Memcached, Icecast, the FTP server (pure-ftpd) and BIND now adds a task to the queue (count beside the logo) instead of opening a window, so they run one after another with everything else. (SHOUTcast, which downloads and installs in one step, stays as it was.)

## [2.35.0] - 2026-12-09
### Changed (licence)
- **NimVor is now licensed under the Apache License 2.0** (it was MIT). New: `NOTICE` (attributions), `TRADEMARKS.md` (the name and logos are not licensed by the code licence), a licence and "Free forever" section in the README, and a licence and patent section in `CONTRIBUTING.md` (no CLA). Releases up to 2.34.x stay available under MIT.

### Added
- **Installation queue.** A count beside the logo (server administrators) shows the installs waiting or running; click it for the queue on the left and the output of the selected task on the right. Installing a component, "Install updates" and PHP extension installs/removals (including ionCube) are added to the queue instead of opening a window; tasks run one after another, the count goes down as each finishes, a failed task can be retried and a waiting one removed. Queued tasks go on even when no page is open (the scheduler advances the queue). Switching a PHP extension on or off stays immediate.


### Changed
- **Commands people are told to run are the short ones.** The update window and page say `sudo nimvor update`, and the messages that told people to run the installer by its path now say `sudo nimvor reinstall --public-https` and so on. New: `sudo nimvor reinstall [options]` runs the installer again with the options given and `sudo nimvor uninstall [--purge]` removes NimVor; both find the recorded source folder themselves.

### Removed
- The `website/` folder (the nimvor.com site) now lives in its own repository, `nimvor-site`; its workflow and the icon generator that wrote into it are gone from this one.

## [2.34.0] — 2026-12-09

### Changed
- **Related website pages are tabs of one menu entry.** *Security* now carries the pages that were separate entries — Web firewall, Traffic protection, IP, browser & URL lists, Country restrictions — and the *Security headers*, which moved there from the old "Headers & cache" page. *Settings* carries *Manual settings* (the old Advanced page). The pages keep their addresses and permissions; the sidebar, the section header and the website dashboard show one entry (or tile) for each group, and the tab strip at the top of every page of a group moves between them.
- **Cache manager** (new, replaces the separate Redis and Memcached entries and the cache half of "Headers & cache"): three tabs. *Redis* shows how the website connects (host, port, its own user and key prefix), makes or renews the website's Redis user (the password is shown once) and has the *Open Redis browser* button; *Memcached* shows the connection details; *Cache settings* holds the browser-cache and page-cache rules.
- **One "Check for updates" icon** in the top bar replaces the change log and feedback icons (the NimVor version in the bar opens the same window). The window says whether NimVor is up to date or a newer version is available (with the installed and the newest version), can look it up again, and lets an administrator start the update and follow its output (the panel restarts during it; the window keeps polling). Its footer has *Submit feedback* and *View change logs*. The icon shows a dot while an update is waiting.

## [2.33.0] — 2026-12-09

### Added
- **Staging copy for websites without a database** (Website → Staging). Makes `staging.<domain>` under the website's account and copies the files into it; the copy's own Staging page pushes the files back over the live website after the live name is typed, and the live website's page refreshes the copy. The agent's new `sites.clone_files` action refuses a website whose files hold database settings (WordPress, Joomla, Laravel `.env` and the like): a files-only copy would go on using the live database. A restore point of whatever is overwritten is saved first; files are streamed by `tar` as each website's own account. WordPress keeps its own staging tool.
- **Outgoing webhooks** (Administration → Webhooks), for billing systems and other automation. Account events (`account.create`, `account.suspend`, `account.unsuspend`, `account.plan_change`, `account.terminate`, `user.create`, `user.delete`, `website.create`, `website.delete`) are posted as JSON to the addresses an administrator lists, each signed with `X-NimVor-Signature: sha256=HMAC-SHA256(secret, timestamp + "." + body)`. Only public https addresses are accepted (a name that resolves to a private, loopback or link-local address is refused, redirects are not followed), the secret is shown once and kept encrypted, and a receiver that does not answer 2xx is retried after 1 min, 5 min, 30 min, 2 h and 6 h. Events are queued when they happen and sent by the scheduler, so a slow receiver never slows the panel. The inbound half (creating, suspending, changing the plan of and deleting accounts) is the existing REST API.
- **Update-available notice for installed applications.** Installed applications whose newest version is published in a public feed (WordPress's own version check, and the GitHub releases of Gitea, ClickHouse, Cloudreve and Gopeed) get an *Update available: x.y.z* badge on the Installations list and the Installed apps page. The scheduler checks the feeds every twelve hours; it only tells, never changes files, shows nothing for an application without a feed or an installation whose version is not known, and never offers a pre-release.
- **Roll back a Git deployment.** The deployment history (Website → Git) has a *Roll back* button on every earlier successful deployment. The agent's new `deploy.rollback` action checks that commit out again (a forced, detached checkout of a full 40-character hash; the branch itself is not moved) and runs the post-deploy commands again so dependencies and builds match the old code. The next deployment returns to the branch's latest commit. The rollback is recorded in the history and the audit log.
- **Log-based alerts.** The website's owner is notified (once per website and hour) when a pass of the website's logs shows a burst of server errors (at least 10 responses with HTTP 5xx and at least a quarter of the requests) or at least 3 PHP fatal or parse errors. The agent now counts the fatal and parse errors the website's PHP error log gained since the previous sample (warnings and notices are not counted).
- **Outage and recovery notifications.** The website checks (which already ran on a schedule and fed the dashboard) now raise a notification, and an email for errors, when a website fails two checks in a row (no answer or HTTP 5xx), and another when it answers again. One failed check is not an outage; each outage and each recovery is reported once. The owner and the administrators see them.
- **Restore drill** (Backups → *Check* on a completed website backup). The agent's new `backup.drill` action fetches every part (from remote storage when it is not on the server), verifies its checksum, decrypts and decompresses it and reads it end to end: the file archive is walked entry by entry and must end with its end marker, a database dump must be a finished dump (an archive or dump that was cut short is reported). Nothing is written to the website or its databases, so it is safe on a live site. The result (*checked on …* or what failed) is kept on the backup.
- **Usage report** (Hosting → Usage report). Each hosting account's use against its plan (disk, bandwidth for the month, websites, databases and the other plan limits) in one table, with a CSV download for billing; resellers see their own customers. Cells that a spreadsheet could read as a formula are neutralised.
- **Customer onboarding.** An optional welcome email (Settings → *Send a welcome email to new users*, off by default) with the panel address, the first steps and the name servers; it never contains the password. A customer's Websites page shows a *Getting started* checklist (add a website, HTTPS, first backup, two-factor sign-in) until every step is done.
- **Screenshots for the installer, uploaded in the panel** (Application Manager). Each application has an *uploaded* list where an administrator adds JPEG, PNG, WebP or GIF pictures (checked by content, at most 2 MB and 8 per application); they show in the application's *View details* slider next to any shipped in `panel/public/assets/img/apps/shots/`. They are kept in the panel's data folder, so upgrades keep them, and served only to signed-in users of the installer.
- **Sign-in alerts** (Security → Security policies). When on, a user is told by email when their account signs in from an IP address it has not used before. The sign-in is not blocked and the account's first sign-in is not reported. (Requiring two-factor sign-in per role already exists on the same page.)
- `scripts/capture-app-shots.js`: captures the installer's screenshots from a demo installation of an application into `panel/public/assets/img/apps/shots/<slug>/`.

## [2.32.0] — 2026-12-09

### Added
- **Installed applications page** (Websites → Installed apps). One list of every application the installer put on the websites you can see, with its website, folder, version, database, install date and status, a search box, a link to the website and a *Manage* link to that website's Applications page (where it can be removed). Customers see their own websites, resellers their customers', administrators all of them. Failed and removed installations are not listed.

## [2.31.0] — 2026-12-09

### Added
- **Remove an installed application.** The *Installations* list on a website's Applications page has a Remove button per finished installation. The visitor types the website's name; a backup of the website's files and databases is taken first, and if it fails nothing is removed. When the backup has succeeded the application's files move to the website's trash (restorable from the file manager; the folder stays), its database and database user are dropped (unless another installation uses them), a service the installer created for it is stopped and removed, and a document root that pointed at the app's own web folder goes back to `public_html`. Every step is audited (`app.remove_start`, `app.remove_result`).

## [2.30.2] — 2026-12-09

### Fixed
- **Apache page cache could store nothing.** mod_cache keeps its lock folder in `/tmp/mod_cache-lock` unless told otherwise; when another account had made that folder first, every cached request logged "Could not create a cache lock directory" and the page cache silently did nothing. The private Apache now keeps the lock in its own run folder (`CacheLockPath`). Found by running the rendered virtual host on a real Apache.

### Added
- Real-Apache tests (Event MPM, `mod_proxy_fcgi`, `mod_cache_disk`) for `.htaccess` (rewrites and headers work with *Common directives*, are never read by default, and a forbidden `Require` closes the folder with 500) and for the page cache (hit, miss, and no caching for query strings, sign-in cookies, listed or sensitive paths and Authorization).

## [2.30.1] — 2026-12-09

### Fixed
- **Installer hover layer.** The layer with *View details* and *Review what it will do* now covers the whole card (Install button included), with equal-width centred buttons and a lighter, blurred backdrop.

## [2.30.0] — 2026-12-09

### Added
- **Application installer, extended.** Every application card now shows its logo; a search box finds applications by name or by what they do across all categories; hovering a card (or focusing it with the keyboard) shows two buttons over it, *View details* and *Review what it will do*. *Review what it will do* now opens in a window instead of a separate page. *View details* opens a window with a screenshot slider (when screenshots are present), the description, author, website, PHP versions and extensions, space required, first release, licence and features, with the Install button at the bottom. Facts that are not recorded are left out, never guessed. Screenshots are files in `panel/public/assets/img/apps/shots/<slug>/`.

## [2.29.4] — 2026-12-09

### Fixed
- **Backend pools did not reuse their connections.** A pooled website asked for `keepalive`, but the shared Connection header map sent `Connection: close` with every request, so Nginx opened a new connection to a backend for each request (40 requests opened 40 connections). A pooled website now has its own map that sends no `Connection: close` (and still passes `upgrade` for WebSockets); 40 requests now open a handful.

### Tested
- Backend pools and Java websites are now tested for real. `internal/sites/upstream_traffic_test.go` runs a real Nginx with the generated configuration in front of local backends: requests are shared, a stopped backend causes no failed request, the backup answers only when the others are down, a recovered backend takes requests again, weights split 3:1, a visitor stays on one backend, and connections are reused. `internal/javae2e` runs a real Tomcat 10, deploys a `.war` with `tomcat.deploy`, checks the website through a real Nginx (served at the root, session cookie scoped to `/`, 404 for unknown paths), redeploys a new version, refuses another website's archive and a context outside the applications folder, and removes the application. Both are skipped where Nginx, Java or Tomcat is not installed.

## [2.29.3] — 2026-12-08

### Fixed
- **A refused registration is no longer repeated at every scheduler pass.** While the central service refused a registration (422), the panel registered again at every pass, and each try counted against the installation's limit of 5 per hour, so the installation ended up on "429: this installation sent too many reports within an hour" long after the cause was fixed. After a refusal the panel now waits an hour before registering again (turning telemetry off and on again clears the wait). On the website, `bin/site telemetry:limits --uuid=<installation id> [--clear]` shows and resets one installation's counters.

## [2.29.2] — 2026-12-08

### Added
- **Check telemetry from the command line** (over SSH): `sudo nimvor telemetry:status` shows whether it is on, the installation id, whether it is registered, the last answer, the last problem and each queued report with how often it was tried and when it tries next; `sudo nimvor telemetry:send` sends what is waiting now (without waiting for the back-off) and prints each answer, for example `telemetry: register sent`, or `refused (422 invalid_report, agent_version)`, then the same status. It refuses to run while telemetry is off.

## [2.29.1] — 2026-12-08

### Fixed
- **Telemetry refused with "422 invalid_report" on every try.** A panel whose agent did not answer in time sent an empty agent version, which the central service refused as invalid, so the registration was dropped each pass and the panel stayed "Registered: not yet". The panel now leaves the agent version out when it has none, the service accepts a report without one (deploying the website fixes panels that are already installed), and the message names the field the service refused (for example "422 invalid_report, agent_version").

### Changed
- **Website: a news bar above the menu.** The newest blog post on the left (70%) with its date, and on the right (30%) GitHub, "A WhaSys family project" (linking to whasys.com) and a Sponsor button; stacked on phones. It is on every page, kept for five minutes, and falls back to the line about the MIT licence when there is no post yet.
- **Website: the Supported services page lists every product on its own.** Email and DNS were one box each naming four programs; Postfix, Dovecot, OpenDKIM, Rspamd and Roundcube, and BIND, NSD, Knot DNS and PowerDNS now have a page each (the old boxes became *Email hosting* and *DNS hosting* and link to them). Security had two boxes while the panel has twenty security pages: SSH access, Security audit, ModSecurity, ClamAV, File integrity, TLS audit, Vulnerability advisories, Shell access, Security policies, Two-factor sign-in, Anti-intrusion, Compiler access, SMTP restrictions, Outgoing connections, Brute-force protection, Website access lists, Password strength, Fork bomb protection, Traceroute control, SELinux and live kernel patching (KernelCare, Canonical Livepatch, kpatch) are listed. Certificates now show ZeroSSL, Buypass Go, Wildcard certificates, Custom certificates and CSRs and Cloudflare next to Let's Encrypt; also HTTP/3, FTP and SFTP (Pure-FTPd, OpenSSH), Backups (with S3-compatible storage and Google Drive), FFmpeg and systemd. Each has its own tile (`scripts/make-catalog-icons.php`), three steps, an audience and questions. Corrected: the Firewall box said UFW only (NimVor manages UFW or firewalld), the Apache box said the page cache is not translated (it is, since 2.21.0), and Nginx and Tomcat list HTTP/3, backend pools and Java sites. Website content only: deploy the website; nothing changes on servers.

## [2.29.0] — 2026-12-08

### Added
- **Fleet overview** (Server → *Fleet overview*, administrators who manage servers): every server NimVor manages on one page. Totals (servers online, websites, open alerts, average CPU and memory), then one row per server with its status and agent version, CPU with a 24-hour history line, memory, disk, load, services up, websites, open alerts, and *Open* to work on that server. Servers that need attention are marked and say why (agent not answering, version mismatch, no metrics for several minutes, critical alerts); open alerts of all servers are listed below. The figures are what the scheduler already records for each server (status check, metrics sample, alerts), so the page asks no server anything and stays fast when one is down; *Check all now* asks every remote server for its health and updates the status. Panel only; no migration; audited as `server.check_all`.

### Fixed
- A hosting customer's own *Add website* request that carried an `owner_id` (the owner list is for resellers) was refused since 2.28.0 with "Choose one of your own customers"; it is ignored again, a customer owns what they create. The API test for suspending was updated to the rule from 2.28.0: a reseller may suspend and resume their own customers.

## [2.28.0] — 2026-12-08

### Added
- **Sign in as another account.** An administrator can open the panel as any other account, and a reseller as one of their own customers: *Sign in as* in the user list, and *Sign in as owner* on a website's page (it opens that website). No password is needed. A bar at the top says whom you are and has *Return to my account*; the session also ends by itself after an hour. It is audited at both ends (`account.impersonate`, `account.impersonate_end`) and every action in between is recorded under the real person. While it lasts, the borrowed account's password, two-factor sign-in, security keys, API tokens and sessions cannot be changed, nobody can be terminated or have roles edited, and a second sign-in as a third account is refused. A suspended or turned-off account cannot be entered.
- **Resellers add websites for their customers.** The *Add website* form offers the reseller's own customers as the owner. The website is created as that customer: the customer's plan, site types, limits and system account apply and it appears in their account.
- **Resellers suspend and resume their own customers**, and can resume only a suspension they made themselves (an administrator's stays with administrators; migration 0102 records who suspended).
- **Feature lists for resellers' plans.** An administrator marks a feature list *Resellers may use this list on their own plans* (migration 0103); a reseller then picks it on a plan. Their customers get what the list and the reseller's own plan both include, so a reseller can never give more than they have.
- **SSL/TLS for resellers.** SSL hosts, AutoSSL, Certificates and Keys and CSRs are open to resellers, limited to their own and their customers' websites: certificates and keys are listed, downloaded and deleted only when their names are those websites', *Run AutoSSL* runs only for them, a CSR is made only for their websites' names. The TLS configuration and the services' certificates stay with administrators.

## [2.27.0] — 2026-12-08

### Added
- **Root file manager** (Server → *Root file manager*, administrators only): every website's folder under one root. The first part of a path is the website's domain; the root lists the websites as folders. Everything below a website is handled by that website's own file manager (the same agent actions), so its ownership rules, protected folders (`public_html`, `logs`, …), trash and audit entries apply unchanged, and nothing outside the websites folder can be reached. A website's own folder cannot be deleted, renamed or replaced from here (that is done as a website), and a file cannot be moved or copied from one website to another (download and upload, or use each website's manager). The trash, file history and search-and-replace stay in the website's own manager. The ordinary file manager is unchanged. Panel only; no migration; audited as `files.*` against the website.

## [2.26.0] — 2026-12-08

### Added
- **Backend pool for reverse-proxy websites** (website → *Backend pool*): list several local copies of the application and NimVor spreads the requests over them (round robin, least connections, or on Nginx by visitor), skips a copy that fails for a while and tries the next, and uses `backup` copies only when the others are down. Weights, failure count, skip time, kept-open connections and an optional health page are settable; *Check now* connects to each backend and shows which answer and how fast. Written as an Nginx `upstream` block or an Apache `mod_proxy_balancer` set, checked with `nginx -t` / `apache2 -t`, previous file kept on failure. Local addresses only. Apache has no 5xx failover and no visitor-sticky mode (the capability table says so). New agent action `sites.upstream_health`; migration 0101; audited as `website.upstream`. Needs agent 2.26.0.
- **Java (Tomcat) websites** (*Add website* → *Java (Tomcat)*): a website whose application runs in Apache Tomcat. It is a reverse proxy to Tomcat's loopback connector; the *Application name in Tomcat* (the context; `ROOT` serves it at the website's root) is the path of the target, and NimVor rewrites the application's cookies so a session works at the website's root. Each name belongs to one website (applications share one Tomcat). The website's *Java (Tomcat)* page shows Tomcat's state and deploys a `.war` from the website's own folder: the agent action `tomcat.deploy` resolves the path (symlinks followed first), refuses anything outside that website's folder, copies the archive beside Tomcat's applications and renames it into place (replacing the running version); `tomcat.undeploy` removes only archives deployed this way. Tomcat's own pages (`manager`, `host-manager`, `docs`, `examples`) cannot be used as names. Off by default for customers (feature *Create Java (Tomcat) sites*); needs Tomcat installed and running. Audited as `java.deploy`, `java.undeploy`.

### Fixed
- A reverse-proxy target with a path (`http://127.0.0.1:8080/app`) now always gets the trailing slash Nginx needs (`/app` would have turned `/a` into `/appa`), and the application's path-scoped cookies are mapped to `/` on Nginx and Apache.

## [2.25.0] — 2026-12-08

### Fixed
- **Telemetry stuck on "Registered: not yet" with "answered 429".** The central service's limits were rejecting registrations without saying which one, and its hourly budget for new installations (300) was also used up by installations that were merely asking again (a lost answer, a retry loop), so one noisy sender could keep every real installation out for the hour. The budget now counts new installations only. The 429 answer names the limit that was hit (`limit`) and how long to wait (`retry_after`), and the panel shows the reason and the time of the next try ("answered 429 (many new installations are registering at the moment); the next try is at 18:20 UTC") and waits as long as the service says (10 minutes to a day). `bin/site telemetry:limits [--ip=ADDR] [--clear]` on the website shows what the limits have counted and can reset them.

## [2.24.0] — 2026-12-08

### Added
- **HTTP/3 (QUIC) on Nginx** (Server → Web server → *HTTP/3 (QUIC)*): one switch for every HTTPS website. It needs Nginx 1.25.1 or newer built with the HTTP/3 module and UDP 443 open, and the card says which is missing: the Nginx version (Ubuntu 24.04's 1.24 is too old) or the module, and whether the firewall allows UDP 443 (NimVor shows it and never changes the firewall). A single snippet, `/etc/nginx/nimvor-http3.conf` (QUIC listeners, `http3 on`, `quic_retry on` and an `Alt-Svc` header), is included by every HTTPS website after the TLS profile; a default server owns the one `reuseport` QUIC socket nginx wants per address and refuses unknown names; websites written before this get the include added. Browsers switch by themselves and a network that blocks UDP keeps using HTTP/2. Checked with `nginx -t`, reloaded, restored on failure; SELinux is told about UDP 443. Not available on Apache (the capability matrix says so). New actions `webserver.http3`, `webserver.http3_set`; audited as `webserver.http3`. Needs agent 2.24.0; no migration. Not run against a QUIC-capable Nginx in testing (the build host has Nginx 1.24).

## [2.23.0] — 2026-12-08

### Added
- **Wildcard certificates** (website → *SSL* → *Wildcard certificate*): one certificate for `example.com` and `*.example.com`, issued with the DNS challenge (the only one a wildcard can use) and renewed automatically. Choose where the domain's DNS is: **this server's DNS** (the zone is served by NimVor's DNS server: the agent adds the `_acme-challenge` TXT record to the zone file, checks, loads and verifies it like any zone change, and removes it afterwards) or **Cloudflare** (the website's own API token from its Cloudflare page, or the server's; the token is kept on the server, mode 0600, so renewals need no panel). certbot runs `nimvor-agent acme-dns-hook auth|cleanup`, which only asks the running agent (`ssl.dns_challenge`); the agent refuses any domain whose wildcard certificate was not set up here. New actions `ssl.wildcard_issue`, `ssl.dns_credentials`, `ssl.dns_challenge`. The certificate replaces the website's own and its subdomain websites switch to it (one with an uploaded certificate keeps it). An ordinary *Issue certificate* is refused while a wildcard is active, because it would drop the wildcard names. Needs agent 2.23.0; no migration. Audited as `ssl.wildcard`.

## [2.22.0] — 2026-12-08

### Added
- **Sitemap discovery** (website → *Sitemap* → *How the list is built* → *By visiting its pages*), for websites whose pages a script makes (WordPress, frameworks with a front controller): they have no file per page, so the file-based sitemap listed only the home page. The agent (`files.sitemap` with `mode: discover`, a job with a progress log) opens the website's own pages from the server itself (this machine's address with the website's name, so nothing leaves the server and a certificate that is expired or self-signed does not matter), follows their links, and lists what it finds. It goes one page at a time with a pause, waits out a traffic limit's answer (429 or 503, honouring `Retry-After`) and asks again instead of failing, and stays on the website: other sites, query strings, files that are not pages, `rel="nofollow"` links, redirects to another host, `noindex` pages, addresses `robots.txt` disallows and a page whose canonical address is another page are left out. It also reads the website's own sitemap, when it has one, for addresses no link leads to. Limits: *Most pages to visit* (100 to 50,000, default 5,000) and a time limit (10 minutes), and it says when it stopped early. The panel starts it as a tracked job, shows the progress link, and reads the result when the job has finished (also on every scheduler pass, so a scheduled discovery is never lost). Migration `0100_sitemap_discovery`.

### Fixed
- **A generated `sitemap.xml` no longer hides a sitemap the website's application serves.** A file in the document root is answered before the application, so writing one over a WordPress or framework sitemap replaced the real list with a short one (it happened on nimvor.com: 1 page). Before writing, the agent now asks the website for `/sitemap.xml`; if the application answers with a sitemap of its own it refuses, unless *Replace a sitemap.xml that NimVor did not create* is on. This applies to both modes.

## [2.21.0] — 2026-12-08

### Added
- **Apache: `.htaccess` files, per website** (website → *Advanced* → *.htaccess files (Apache)*). *Ignored* stays the default, so a website behaves the same on Nginx and Apache. *Common directives* lets Apache read rewrites and redirects, headers, error pages, expiry and index settings (what WordPress, Laravel, Joomla and most applications need) and refuses access rules (`Require`) and PHP settings in the file, so a file inside the website cannot replace NimVor's access lists or password protection. *Every directive* allows everything (`AllowOverride All`). Nginx never reads `.htaccess`, so the migration preview says the rules stop working if the website goes back to Nginx. Migration `0099_site_htaccess`; audited as `website.htaccess`.
- **Apache: page cache for PHP websites.** The per-website page cache now works on Apache (mod_cache_disk) with the same rules as Nginx: nothing is served from the cache or stored in it for signed-in visitors, sensitive or listed paths, query strings, cookies or non-GET requests, and responses that set a cookie or say private are not stored. Checked on Apache 2.4.58 against a backend that varies its answers, which showed that both the request header and the no-cache variable are needed (with the header alone a signed-in visitor's page replaced the cached one). Apache has no size limit for the folder, so the agent removes pages past their lifetime and keeps each website's cache under 256 MB (`/var/cache/nimvor-apache-cache`). The header is `X-Cache` (HIT or MISS); `X-Page-Cache` says BYPASS. *Empty the cache* clears both engines' caches.

### Changed
- **Apache follows the server-wide TLS configuration** (SSL/TLS → TLS configuration): protocols, the Mozilla intermediate ciphers and session tickets are written as Apache's server-level SSL directives, so the panel, websites, webmail and mail host names follow it, as they follow the Nginx snippet. Changing the profile while Apache is the web server re-renders the live Apache instance and puts the previous profile back if it refuses it. Before, Apache used its own defaults and the panel's site was fixed to TLS 1.2/1.3.
- **Certificates of the panel and the server's host name work with Apache**: choosing, issuing or reverting one edits the Nginx site and then refreshes the live Apache instance, which serves the same certificate, the host-name challenge site and the TLS profile. The web server page no longer lists these three as "Not translated yet". Issuing a certificate through Apache has not been run against Let's Encrypt.

## [2.20.0] — 2026-12-08

### Added
- **Sitemap for every website** (website → *Sitemap*): *Generate now*, or automatic generation every day or week from the scheduler pass. The agent action `files.sitemap` builds `sitemap.xml` from the website's own files, so no request reaches the web server and no traffic limit, country rule, firewall or login can block it. It lists pages with their modified date, leaves out hidden and system folders, `noindex` pages, addresses `robots.txt` disallows and the customer's own list, can list PHP scripts and extra addresses, adds a `Sitemap:` line to `robots.txt` without touching the rest, splits above 50,000 addresses into numbered files with an index, and never replaces a `sitemap.xml` NimVor did not write unless asked. Migration `0098_sitemaps`; audited as `sitemap.generate` and `sitemap.settings`. Needs agent 2.20.0.
- **Website (docs platform P6):** every page in the sitemap is now tested for its own title and description, a canonical address, one main heading, described images and the page language; the support, contact and resources pages got their own descriptions.

## [2.19.2] — 2026-12-08

### Fixed
- **File manager: deleting more than 500 files failed with "paths: 1–500 entries".** The panel now sends large deletions to the agent in batches of 500 and adds up the result, so any selection can be deleted (to the trash or permanently). Compressing a selection (one archive, so it cannot be split) now accepts up to 5000 entries.

## [2.19.1] — 2026-12-08

### Fixed
- **The website no longer answers 500 when a deploy skipped its migrations.** If a page needs a column or table that a pending migration adds (for example `0010_telemetry_confirmation` after a deploy whose `migrate` step failed), the first such query now applies the pending migrations once and carries on. Migrations only add, so applying them early is safe. Running `php bin/site migrate` remains the normal way; this is the safety net.

## [2.19.0] — 2026-12-08

### Changed
- **Telemetry: an installation counts only after its first authenticated heartbeat.** Registering gives a token; the first valid heartbeat sent with it *confirms* the installation (`confirmed_at`), later ones set `last_heartbeat_at`. Nothing else confirms: not the registration, not a report of another kind, not an invalid heartbeat, not a wrong token. Retries and lost answers change nothing. Migration `0010_telemetry_confirmation` adds the two columns (filled in from the heartbeats already stored) and the security log; sites without a terminal import `database/sql/0010_telemetry_confirmation.sql`. The protocol is unchanged, so existing telemetry-enabled installations keep working.
- **Statistics are kept apart and labelled.** *Confirmed* (first heartbeat received), *active* (confirmed, a heartbeat in the last 30 days) and *pending* (registered, no heartbeat) are separate numbers everywhere. The home page, `/resources/stats` and the monthly chart show **telemetry-confirmed installations** only, say that they are a lower bound and not the number of NimVor servers, and never include pending registrations. The reports of older installers are no longer added to them; the page says how many are stored. "New" and the monthly chart follow the first heartbeat, not the registration.
- **Admin → Telemetry** shows confirmed, active (7 days and the period), pending, expired, stopped, heartbeats in 24 hours and 7 days, newly confirmed per day, registrations per day (a burst without confirmations stands out), versions, and suspicious activity.

### Added
- **Protection against automated registration.** A registration is limited per address (10 a day) and overall (300 an hour), refused when it claims a NimVor older than 1.10.0 (the first release with a telemetry client), and refused with `503 busy` while 5000 registrations wait for a first heartbeat. A wrong token does not confirm and 30 of them an hour from one address are refused. Repeated registration of one id is noticed.
- **A 14-day security log** of the few requests that look like abuse (limit reached, wrong or guessed token, impossible version, repeated registration, malformed request): time, kind, endpoint, the sender's address, a 16-character hash of the installation id and a short note, at most 20 rows per address and hour, readable by website administrators only and never public. Installation records still hold no address.
- `php bin/site telemetry:maintain` removes registrations that never sent a first heartbeat after 14 days (never a confirmed installation), the security log after 14 days and the older detail by the existing retention periods, prints and records a summary (shown under Admin → Telemetry), and can be run again at any time.
- Tests for the whole lifecycle (`TelemetryLifecycleTest`), the public numbers and the 30-day window, and, in the panel, for the queue left behind while telemetry is off.

### Fixed
- **The telemetry count on nimvor.com was inflated.** On nimvor.com 829 of 862 "servers" were registrations that never sent a heartbeat. They are no longer counted and are deleted after 14 days. Telemetry on the panel side was already correct: with it off, nothing is registered, queued or sent and no id is made.

## [2.18.1] — 2026-12-08

### Fixed
- **Website: the public installation count included registrations that never became installations.** The telemetry `register` call needs no proof that a real server is behind it, and the statistics counted every registration. On nimvor.com 829 of 862 "servers" were registrations that had never used their token and never sent a heartbeat (some claimed version 1.9.0, which has no telemetry client). The home page and `/resources/stats` now count an installation only after it has used its token once (its first heartbeat, within a day of opting in). **Admin → Telemetry** counts the same way and shows the unconfirmed registrations as their own figure. `php bin/site telemetry:maintain` deletes registrations that never confirmed after 14 days. The published number will drop to the real one.

## [2.18.0] — 2026-12-08

### Added
- **Website: the questions and answers page is now a knowledge base** (`/resources/community`). 182 answers in 14 categories (General & Getting Started, Installation & System Requirements, Desktop & Laptop Installation, Server Management, Web Servers, Websites & PHP, Applications, Databases, Email & DNS, Security, Backups & Updates, Migration, Troubleshooting, Community & Development): the 47 original answers plus 135 new ones on Nginx and Apache files, PHP-FPM pools and limits, SSL for websites, cron jobs, database users and remote access, SPF, DKIM and DMARC, firewall recovery, malware scans, monitoring, migration and restoring, the `nimvor` command and common errors. Every new answer was written from the panel, agent, installer and documentation sources; 44 of them say plainly what could not be checked on a live server. Instant search over questions, answers, commands and keywords with highlighting and the category of each hit, category navigation, an animated accordion, popular questions, related pages, copy buttons on commands, and version, system and limitation notes where they matter. Every question has a link (`#question-id`); the old topic anchors still work.
- **Website: "Was this helpful?" on every answer**, with no account or cookie (`POST /api/v1/qa/feedback`; migration `0009_qa_feedback` stores only the question, yes or no and the time; one vote per visitor and question per day). **Admin → Q&A votes** lists the least helpful answers first. A site without a terminal imports `database/sql/0009_qa_feedback.sql`; without the table the first vote applies the pending migrations once.
- Question and answer pages carry structured data (FAQPage) only for answers that were fully checked.

### Fixed
- **Website: Debian was named as a supported system** in the old answer and in the guides. The installer supports Ubuntu 22.04 and 24.04 and AlmaLinux, Rocky Linux and RHEL 9 (previews: Ubuntu 26.04, RHEL family 10) and refuses anything else unless `--force-unsupported` is given. The guides and answers now say so.
- **Website: the application guides said removing an installation is a confirmed step in NimVor.** The panel has no remove action for installed applications; the guides now say to delete the files and the database yourself.
- **Website: the backups article** said schedules could be monthly and that account backups include mailboxes; schedules are daily or weekly and email is not in account backups.
- **Website: accessibility.** The "FREE" tag of the announcement bar had too little contrast, and the announcement bar and the contact button sat outside any landmark. An automated check (axe, WCAG 2.1 A and AA) now finds nothing on the questions page at desktop and phone width.

## [2.17.2] — 2026-12-07

### Added
- **Website: every service, application and add-on has its own icon.** The lists, the guide headers and the related-guide cards no longer show one shared lightning bolt. There are 85 PNG tiles in `website/public/assets/img/{services,apps,addons}/`: the project's own mark where an open-licensed one exists (Simple Icons, CC0; devicon, MIT), otherwise a tile drawn for this site (a line icon for the add-ons and a few services, the initials for the other applications). Sources are in `website/public/assets/img/README.md` and on `/credits`; icons of the panel whose authors are not yet credited are not used. `CatalogIconsTest` fails when an entry has no icon.

### Fixed
- **Website: long paths and addresses in inline code no longer widen the page on a phone** (11 pages scrolled sideways).

## [2.17.1] — 2026-12-07

### Fixed
- **Website: layout leftovers from the dark restyle on the home page.** The three numbered cards touched each other and the left edge with hairlines above and below, the numbered list rows had no spacing, and the "Join the community" button turned white with white text on hover. Cards now have gaps and padding (also on phones), and the button stays violet with white text.

## [2.17.0] — 2026-12-07

### Added
- **Website: a documentation platform.** One guide per service (20), feature group (17), application (53) and add-on (12), 102 in all, kept as Markdown in `website/content/guides/` and shown at `/services/<slug>`, `/features/<slug>`, `/apps/<slug>` and `/addons/<slug>`: left menu, on-page contents, breadcrumbs, previous and next, related guides, FAQ, version and system notes, steps, tabs, callouts, highlighted code with copy buttons, and real panel screenshots. Search (`/docs/search`) covers guides and the project documentation together, grouped by Services, Features, Apps, Add-ons and Documentation.
- **Website: guides checked against the code.** The hand-written guides give the real files, commands, ports and panel menu labels; each carries a status (`verified`, or `partial` with a note saying what was not checked on a live server). Structured data (breadcrumbs, FAQ), unique titles and descriptions, canonical links and sitemap entries for every guide, with `GuideLinksTest` guarding links, metadata and sitemap coverage.
- **Website: 19 more real screenshots of the panel** (Runtimes, Migrations, Roles, Hosting plans, Create account, Radio streaming, PostgreSQL, MongoDB, Memcached, Database tools, SSL/TLS services, Malware scan, Anti-Intrusion, Secure Kernel, Web terminal, WordPress, Backups remote storage, API tokens), captured from a test server and placed in the guides they illustrate.
- Website README: how to write a guide.

### Changed
- **Website: the whole site is dark** (deep navy with violet accents and glass-style cards), including the home, features, install, support, Q&A, sign-in and account pages. The guides menu starts closed on phones so the article comes first.
- **The traffic limit form starts with 20 requests per second and a burst of 40** (it was 10 and 0), and suggests the rule name `whole-site`: a page load is a burst, and a burst of 0 refused the second request that arrived at the same moment.

### Fixed
- **Website: `site.js` had a syntax error** (a duplicated `else` in the copy handler), so tabs, copy buttons and filters did not run. Search snippets no longer show escaped apostrophes.

## [2.16.1] — 2026-12-07

### Added
- **Website: a product page for everything NimVor works with.** Every service (20), feature group (17), application (53, generated from the installer's own catalog, `/apps`) and add-on (12: ModSecurity, ionCube, phpMyAdmin, Adminer, Roundcube, WordPress Toolkit, page cache, web terminal, code editor, Anti-Intrusion, malware scans, Secure Kernel; `/addons`) now has the same page: hero, facts, what you get, how it works, how NimVor stays safe, who it is for, advantages and things to know, questions (with FAQ markup for search engines) and related pages.
- **Website: questions and answers at `/resources/community`.** A searchable page of 47 short answers by topic (getting started, desktops, web servers, websites and PHP, databases, email and DNS, security, backups, troubleshooting, community); the source, known problems and contributing links stay on it.
- **Website: eight new articles** (installing on a desktop or laptop, traffic limits and static files, what happens to other websites when you switch to Apache, keeping database tools safe, updating from the command line, the application installer, Tomcat, what the server profiles set up), and the get-started, home and support pages now cover desktops, `sudo nimvor update` and `sudo nimvor url`.

### Fixed
- **The API description (`openapi.json`) is rebuilt** with the traffic limits' new `count_static` field; 2.16.0 shipped it stale, which its own test caught.

### Changed
- **Website: the services carousel is replaced** by a search box and category chips over equal tiles (no sideways scrolling); Services in the menu opens Supported services, Applications and Add-ons.

## [2.16.0] — 2026-12-07

### Added
- **Installing on a desktop or laptop (Ubuntu Desktop and the like).** The installer and the agent now tell a computer somebody signs in to on a screen (a display manager is installed and runs or is the boot default) from a server. On a desktop: no server profile is applied (`--profile=…` needs `--as-server`); every package installation is simulated first and refused, installing nothing, when it would remove a package or upgrade or replace one the graphical session stands on (C library, systemd, D-Bus, PAM, GNOME/GTK, Wayland/Xorg, graphics drivers, kernel, NetworkManager), including later installs from Server → Components; the panel is served at the computer's local address (`https://192.168.1.100:8443/`, `--local-only` keeps it on 127.0.0.1) and the new `sudo nimvor url` prints the current address after DHCP or a network change (several interfaces: the one in use first, virtual ones left out; no network: 127.0.0.1). New `server.graphical` field `desktop`, `installer/lib/desktop.sh`, `tests/integration/desktop.sh`.

### Fixed
- **GNOME stopped working after installing NimVor on Ubuntu Desktop.** Root cause: the full server profile turned on *Shell Fork Bomb Protection* (`/etc/security/limits.d/90-nimvor-forkbomb.conf`, 200 soft / 300 hard `nproc` for every account from UID 1000), and a desktop session needs more processes and threads than that, so its services could no longer start after the next sign-in. On a desktop the agent now refuses that protection, SMTP restrictions and root-only compilers (`allow_desktop` overrides), the setup wizard leaves the hardening, security defaults, kernel settings, automatic upgrades and firewall steps alone, and installing or updating sets an existing NimVor process cap on a desktop aside (`….disabled-by-nimvor`). See Troubleshooting for the recovery steps.

### Fixed
- **Traffic limits no longer count images, style sheets, scripts and fonts.** A limit on `/` counted every file of a page, so a page with many images used up its own allowance and the rest answered 429. Static files are now skipped on Nginx and Apache unless the rule has *Also count images, style sheets, scripts and fonts* ticked (`count_static` in the API); a rule for exactly one file still applies to that file.

## [2.15.7] — 2026-12-07

### Added
- **A warning before switching to Apache about websites NimVor did not create.** Apache's configuration is written only for the websites NimVor manages, so websites that exist only in hand-written Nginx files would stop being served. The Web Server page now lists them and asks for a confirmation before *Switch to Apache*; the agent refuses the switch without it (`accept_unmanaged`). The way back to Nginx asks nothing.

### Security
- **Adminer's raw `adminer.php` is no longer reachable.** The file accepted any database server (only `index.php` pins the local one). Both Nginx and Apache now answer 404 for it, and an existing installation gets the rule when the agent starts. Verified on a real test server on Apache and on Nginx, with the tool still working through `index.php`.

## [2.15.6] — 2026-12-07

### Fixed
- **The dashboard, the Websites list and other pages follow the web server that is serving.** After a switch they still showed Nginx. The Web server card and tile on the dashboard now describe Apache (running, configuration test) and link to Server → Web Server; the chip beside *Add site* on the Websites list names the active server and its version (and says that websites found in Nginx's configuration are not served while Apache is); the Nginx page, the per-website Nginx window and the TLS page say that Apache is the web server and that only what NimVor translates reaches the websites; and statements that were plainly wrong while Apache serves ("Nginx serves every website; there is no Apache", "how long Nginx took to answer") are corrected. The pages ask the agent which server is active on every load, so they follow a switch at once (the dashboard card is cached for up to half a minute). New `WebEngineService` and `$this->webEngine()` for views.
- **Website: the public statistics now count installations that opted in to telemetry.** The page only read the reports old installers sent without asking, which no installer sends any more, so a new installation never changed the numbers (its README said the telemetry was included; it was not). Registered, not unregistered, installations are now added to the totals, versions, systems, processors and months. Only servers that answered yes to the telemetry question (or turned it on under Settings → Telemetry) are counted, so the numbers are lower bounds.

## [2.15.5] — 2026-12-07

### Fixed
- **Switching to Nginx no longer ends with "The panel could not be reached. Check the connection and try again."** The switch itself worked, but on a server with few websites it takes about a second and stops the web server that serves the panel while the browser is still loading the page with the progress window, so that request failed. The switch now waits a few seconds before the cut-over (and says so in its log), and if the connection drops anyway during a web server switch the page shows "Reconnecting to the panel…" and returns by itself as soon as the panel answers. Found on a real AlmaLinux VPS.

## [2.15.4] — 2026-12-03

### Fixed
- **A server with no website yet can be switched to Apache.** The condition "Every staged website answers like it does on Nginx" required at least one website to have been compared, so on a server with none the switch stopped at step 6 even though the preparation (including the comparison of the panel's own site) had passed. It now requires that the comparison ran and covered every staged website, and zero of zero counts. Found on a real AlmaLinux VPS.
- **A panel with no HTTPS site of its own no longer blocks the switch.** With the panel reached on the loopback address only there is nothing for Apache to serve, so "NimVor's own site is served by Apache the same way" is met instead of waiting for a comparison that cannot be made.

## [2.15.3] — 2026-12-03

### Fixed
- **Switching to Apache on AlmaLinux, Rocky and RHEL: SELinux was not told about every port the private Apache uses.** The SELinux step allowed 8088, 8443 and 8444 but not 8445, the private HTTPS port, so the start failed with "Permission denied: could not bind to address 127.0.0.1:8445". The step now allows every staging port, and a test checks that whatever the staging ports are, each one is allowed.
- **The private Apache no longer restarts itself in a loop when it fails** (that hid the reason and ended in "start request repeated too quickly"). It stays down, a failure left by an earlier attempt is cleared before a new start, and the log shown with a failure is only the last minute's. The web server's own unit still restarts on failure.

## [2.15.2] — 2026-12-03

The web server switch is one button that checks each step in turn, and it now works on AlmaLinux, Rocky and RHEL (found on a real AlmaLinux VPS).

### Changed
- **One button switches the web server, one checked step at a time.** The Engines tab now has only *Switch to Apache* (or *Switch to Nginx*). The switch runs every step itself and shows `Step n of 10` in its log: install Apache, prepare SELinux, write and test every website and the panel on a private copy, start it and check it keeps running, compare it with Nginx, check the remaining conditions, write the live configuration, archive Nginx, cut over, verify. It stops at the first step that fails, with the reason, and Nginx keeps serving until the cut-over. The manual Install, Stage, Start, Compare and Remove staging buttons are gone.

### Fixed
- **Switching to Apache on AlmaLinux, Rocky and RHEL.** SELinux only lets web servers listen on its `http_port_t` ports, so the private Apache on 8088 and 8444 was refused and exited at once while the panel still said "started". The switch now allows those ports and `httpd_can_network_connect`.
- **Starting the private Apache after it was stopped failed with "DefaultRuntimeDir must be a valid directory".** systemd removes the service's runtime folder whenever it stops; Apache's configuration test now creates it.
- **The private Apache no longer collides with the panel's port.** Its HTTPS test port was 8443, where NimVor's own HTTPS site listens after a default `--public-https` install, so any server with an HTTPS website failed the start. It uses 8445, and anything else on a staging port is named before the start.
- **"Started" now means still running.** A start is reported only if the service is still up a moment later; otherwise its log is shown.
- **The progress window no longer says "Job not found"** for the web server switch, the Apache install and the Tomcat install: the panel did not register those jobs.
- **`sudo nimvor …` works on AlmaLinux, Rocky and RHEL.** The installer put the command in `/usr/local/bin`, which `sudo` does not search on the RHEL family (`secure_path`), so `sudo nimvor update` said "command not found". The installer now also links it from `/usr/bin` (never over a file that is not its own link), and the uninstaller removes the link.

## [2.15.1] — 2026-12-03

### Fixed
- **The setup wizard's "Spam filter, port 465 and greylisting" step no longer fails with "the marking score must be 1–50…".** Before the spam filter or greylisting was ever set up the agent reports 0 for the scores and delays, and the wizard only used its defaults for values that were missing, so it sent 0 and was refused. It now keeps saved values only when they are valid and otherwise uses the usual ones (mark at 6, reject at 15; greylisting 5 minutes, 240 minutes, 4320 minutes). Found on a real VPS.

## [2.15.0] — 2026-12-03

Multi web server: NimVor can run Apache instead of Nginx (verified switch, automatic return to Nginx), Tomcat for Java applications, guarded removal of installed services, and fixes found by testing all of it on a real server.

### Added
- **Remove an installed service.** MongoDB, PostgreSQL, MariaDB, Redis, Memcached, the FTP server, BIND, Tomcat, ClamAV and Fail2ban have a *Remove…* button (Components page, and on the MongoDB, PostgreSQL and Web Server pages) that first shows the plan: the packages and services, the databases the server holds and what stays on disk. The service is stopped and the packages removed, never purged, so its data and configuration stay and installing it again finds them. A server that holds databases (or cannot be asked what it holds) is removed only after the administrator ticks that the data stays on disk unreachable and types the component's name; the package manager may remove only these packages (when others need them nothing is removed and they are named); if the removal fails the services that were running are started again. New agent actions `components.remove_plan` and `components.remove`.
- **Switching the web server, with verification and automatic rollback.** The Engines tab can switch from Nginx to NimVor's own Apache instance (and back) as a background task, but only when every condition of the checklist is met, which is not the case yet (certificate renewal, the host-name site and the post-switch writers are still open). Apache is written and tested while Nginx serves, Nginx's whole configuration is archived, every website and the panel are asked the same thing before and after, and Nginx is started again on any failure or difference; an interrupted switch is undone when the agent starts. Verified end to end on this machine with real Nginx and Apache (success, Apache that will not start, going back, and recovery after an interruption), with a stand-in for systemd. New agent action `webserver.switch`. Checked on a real server (the real installer, PHP-FPM, Tomcat and the panel under a real systemd): Nginx to Apache and back worked, and the check found and fixed: port ownership unreadable by the agent's limited privileges, the certificate-challenge folder answering 403 on Apache, upload limits not applied to PHP and proxied requests, PATH_INFO and X-Real-IP missing, the web terminal and radio-stream proxy rules sending the wrong path to their backends, Apache opening port 443 and every address when no website needed it, and several stale or false messages on the Web Server and website pages. Tomcat can be installed from the Web Server page's Java tab (`tomcat.install`: the distribution's package, connectors set to 127.0.0.1 before it is started) and a Tomcat whose connector is reachable from outside can be restricted to 127.0.0.1 with one button (`tomcat.restrict_to_loopback`: server.xml is checked as XML, changed in one step, Tomcat restarted and the old file put back if it does not come up). A website's own security-header policy and browser-cache rules (static lifetime, dynamic mode, bypass paths) are now translated for Apache and no longer count as lost settings; checked on Apache 2.4.58. Allow and deny lists (server-wide and per website; allow wins, the most specific network decides, a password section still applies) are translated too, checked on Apache 2.4.58; refused visitors get 403 there. ModSecurity carries over too: the same rule files (main, OWASP CRS, custom) run in Apache's `mod_security2` with each website's mode and removed rules, checked on Apache 2.4.58 with the Core Rule Set; a website that uses it is reported as losing it when the module is not installed. Traffic limits are translated as ModSecurity counter rules (a per-address counter that drains at the limit's rate like Nginx's `limit_req`, only the limit's path refused, allow-listed addresses exempt), checked on Apache 2.4.58; they need Apache's ModSecurity module and cannot refuse anything on a website where ModSecurity only detects. Country restrictions are translated too (no GeoIP module: the networks NimVor already holds for each country are written to a file ModSecurity matches in a prefix tree; allow entries, the certificate challenge and private networks beat the restriction as on Nginx), checked on Apache 2.4.58 with 300,000 networks and IPv6. The per-website Nginx tuning (timeouts, download rate, compression), the bandwidth-limit page (sent with 503: Apache does not know 509) and the response-time log (in milliseconds, which the resource monitor now reads) are translated as well, and a PHP script or proxied request now gets the same read timeout as on Nginx (script limit plus ten seconds, 300 seconds) instead of Apache's 60 seconds. Only the page cache, the FastCGI buffer size and free-form Nginx directives have no Apache translation. Certificate renewal reaches the live Apache: the renewal hook now reloads NimVor's Apache (it is rewritten when the websites are staged), the checklist item is met once the hook knows it (or when there are no certificates), and the switch tries a renewal dry run on Nginx first and again on Apache, going back to Nginx if one that worked before now fails. The server's host-name site (the certificate challenge for the host name) is translated for Apache and staged with the other sites. While Apache is the web server, a change to streams, database tools, webmail, the real visitor address, a website's protection or a website refreshes the live Apache from the saved websites and the services' own state (tested and reloaded; a refusal undoes the change), settings without an Apache translation are shown as warnings, and going back to Nginx first writes Nginx's configuration again for every saved website.
- **Server → Web Server.** A page that shows which web server runs the websites (Nginx, still the default and the only one NimVor builds website configuration for), who owns ports 80 and 443, the state, version and memory of Nginx, Apache HTTP Server and OpenLiteSpeed (the last two are only detected, never installed or configured), each website's web server and runtime, and Tomcat as an independent Java runtime behind a reverse proxy, with a warning when its connector is reachable from outside. NimVor now refuses to start Nginx while another web server holds port 80 or 443. New read-only agent actions `webserver.status` and `tomcat.status`; Tomcat's service can be started and stopped under Services. Existing websites are untouched. A *Migration preview* tab shows the Apache virtual host each website would get and lists every Nginx-only setting that cannot be translated (read-only, new agent action `sites.apache_preview`; checked against Apache 2.4.58). An *Apache staging instance* can be installed (program and modules only, no service started), loaded with the translated websites, started on `127.0.0.1:8088` and `8443` and compared with Nginx request by request; it also stages NimVor's own HTTPS site (the panel and its web terminal WebSocket, with a visitor-supplied `X-Forwarded-For` removed) and compares it with Nginx, reporting what is not translated yet; a checklist of the conditions for switching the web server and a feature matrix (what Nginx, Apache and OpenLiteSpeed each do with each feature) are on the Engines tab, with the evidence saved by staging and comparing; it never uses port 80 or 443 and is checked with Apache's own configuration test before it is kept (new agent actions `webserver.apache_install`, `webserver.stage_*`; verified end to end against Apache 2.4.58). Installing OpenLiteSpeed, switching the web server and the apply/rollback part of the migration wizard are not part of this release.

### Changed
- **The real visitor address behind Cloudflare has an Apache translation.** `mod_remoteip` takes the address from `CF-Connecting-IP` only for connections from the listed networks (Cloudflare's published ones by default), globally like the Nginx file; staged as `realip.conf` and removed again when the setting is off. Checked on Apache 2.4.58 with a trusted network, an untrusted one and the setting off, and a visitor-sent `X-Forwarded-For` is still removed before the panel sees it.
- **Website protection has an Apache translation, as far as it goes.** Password protection (the same password files, longest path wins, certificate checks exempt), WordPress hardening (sensitive files, xmlrpc, author scans, PHP in uploads and includes, bad bots) and hotlink protection are rendered for Apache and every rule was checked against Apache 2.4.58 (including a `$6$` password hash). Allow and deny lists, country restrictions, traffic limits and the server-wide list have no Apache equivalent yet and the preview counts, per website, what would not apply; ModSecurity is reported too. Hotlink protection compares the referrer with the requested Host name, not the configured names (said in the preview).
- **The database tools and radio-stream addresses have Apache translations.** phpMyAdmin/Adminer (only a tool's front PHP files run through the tools' PHP-FPM pool; any other `.php` file answers 404; dot files, settings, libraries and temporary folders and data extensions are refused) and each stream's `/radio/<token>` (forwarded to its loopback port, unbuffered) are written in Apache form into the staged panel site and reported as translated. Checked on Apache 2.4.58 for the routing, the refusals and an unbuffered stream; PHP itself was not run through Apache. Webmail and the mail names have Apache translations too (Roundcube runs only `index.php` through its PHP-FPM pool; dot files, documentation, data extensions and every other `.php` are refused; HTTP redirects to HTTPS but leaves the certificate challenge alone), staged as extra virtual hosts and checked on Apache 2.4.58 the same way.
- **Certificates follow the active web server.** The certbot renewal hook reloads whichever of Nginx, Apache or httpd is running (each only after its own configuration test), so it needs no change when the web server is switched, and the certificate pages read the active engine's virtual hosts (a new reader for Apache's). The panel's and the host-name certificates are still Nginx-only and are listed as such.
- **Website apply and delete go through the web engine.** The website's virtual host is written by a backend for the active engine: Nginx exactly as before, and an Apache backend (virtual host in `sites-available`, enabled by link, modules loaded by the file itself behind `<IfModule !x_module>`) that validates with Apache's own test, reloads Apache and rolls back on refusal. It is not reachable while the switch is unavailable; the generated file was checked on Apache 2.4.58 (configuration test, a served page, dot files refused).
- **The web server is an engine inside the agent.** Validating and reloading "the web server" after a website or certificate change now goes through one interface (`host.WebEngine`) with Nginx as its implementation, unchanged in behaviour; an Apache implementation exists behind it but cannot be selected yet. A test lists the packages that still call Nginx by name, so the list can only shrink.

### Fixed
- **Components and Web Server pages follow the active web server.** With Apache serving, the Web server component said "Nginx serves the websites… Not running: nginx.service", and the Web Server overview explained Nginx. Both now describe and check Apache's service. Found while taking screenshots on a real server.
- **Website:** the supported-services carousel no longer shows a scrollbar (the arrows, touch and keyboard still scroll it); Apache HTTP Server and Apache Tomcat have service pages, the Websites and Server features mention the web-server choice and service removal, and two new guides with panel screenshots cover switching the web server and removing an installed service.
- **The known Apache differences are documented** (Administration → Web Server), each checked on a real server: error-page looks, `OPTIONS /`, `PATH_INFO`, the statuses of encoded traversal and NUL bytes, and the traffic-limit prerequisites.
- **Traffic limits now answer on Apache.** ModSecurity kept the limits' counters in a folder under `/etc`, which the Apache service's sandbox (`ProtectSystem=full`) makes read-only, so nothing was ever stored and no request was limited. The counters now live in `/var/lib/nimvor-apache-live/modsec-data` (and `/var/lib/nimvor-apache/modsec-data` for the staging instance). On a real server a limit of 5 requests a minute now answers `200` then `429` on Apache exactly as it does on Nginx, and country restrictions and ModSecurity blocks (SQL injection, XSS, traversal, scanner) give the same answers on both engines.
- **Apache is never reloaded with a configuration that does not pass its test.** The service's reload now runs `apache2 -t` first; before, a bad file reloaded with `systemctl reload` made Apache exit. (NimVor itself always validated first.)
- **The installer no longer tightens `/etc/ssl/private`.** It created the panel's private-key folder with `install -d -m 0700`, which on Debian and Ubuntu changed the system folder from 0710 to 0700, so daemons of the `ssl-cert` group (PostgreSQL, with its default TLS key) could no longer start. An existing folder is left alone, and an install or upgrade puts back 0710 where an earlier install had set 0700. Found while testing the removal of PostgreSQL on a real server.

## [2.14.0] — 2026-12-02

Internet radio hosting grows up: streams get their own host names and ports, plans decide what customers may do with them and how much, and the website gains a page for every feature and supported service, six new guides and a Releases page that is easy to scan.

### Added
- **Website: a page for every feature, supported services and credits.** Each feature on the Features page opens its own page (overview, key capabilities, how it works, benefits, options, related features, breadcrumbs). A new Supported services page has a scrolling row of the software NimVor works with and a page for each, marked fully integrated, optional or host technology, with only what NimVor really does; a Credits page names where the logos and icons come from (devicon, Simple Icons, Dashboard Icons and Flaticon), and six guides cover the new panel features. Feature and service pages show real screenshots of the panel (captioned as a read-only demonstration server), and the version lines of MongoDB, Node.js and Python state what NimVor actually installs. The Releases page is now one expandable row per version, with a one-sentence overview and categories named New features, Improvements, Bug fixes and Security updates.
- **Streams with their own host name and port, and plan permissions.** A stream can have its own domain (given out only when its DNS points at the server, otherwise the server's host name is the fallback, with the DNS state explained) and a port from 8100 to 8998 that an administrator can change (the firewall rule follows). The stream page shows the full connection details and the DNS and firewall requirements. Plans control whether customers create and delete streams, start/stop, change settings, see connection details and player codes, and how many streams they may have; everything is enforced on the server and customers only see their own streams.
- **Radio plan limits, alerts and more of the dashboard.** Plans get *Radio: listeners per stream* and *Radio: monthly traffic (MB)* (0 = unlimited); the customer's stream page shows a usage ring, notifications are raised at 80 % and 100 % of the traffic, when a stream stops and when its broadcaster disconnects, and an administrator cannot set more listeners than the plan allows. The dashboard has per-server cards (streams, listeners, traffic today, trend against the day before, start/stop all), a column for today's traffic, a customer-name filter, a Listen button for stations on air and a bar chart of listeners. Copy buttons for every connection detail, an optional station logo in the public player and up to four extra Icecast mountpoints per stream. Migration 0096.
- **Radio services for customers, a public player and real statistics.** Extends the Streaming Manager. Administrators get a dashboard (services, broadcasting now, listeners, traffic) and a searchable, sortable, filterable table of all streams with customer, host, port, mount, format, bitrate, listeners and traffic, plus a page per stream with settings, a 24-hour listener chart and the server's log. Customers get *Radio* (plan feature *Internet radio*): their own streams only, start/stop/restart, name, format and bitrate, the source password on request, and a **player generator** with preview and a copy button for an iframe embed code. Each stream has an HTTPS address (`/radio/<token>`, forwarded by Nginx so browsers do not block it) and a public, embeddable player page at `/player/<token>` that needs no sign-in, never autoplays, handles offline and failing streams and is rate-limited. Listeners, bitrate and traffic are what the streaming server reports (Unavailable otherwise), sampled on the scheduler pass and kept for 62 days. New agent actions `streams.stats` and `streams.logs`; new permission `radio.use`; migration 0095.
- **Streaming Manager.** A new *Streaming* page (Hosting) installs and runs internet-radio servers for website accounts, in the tabs *SHOUTcast Server* and *Icecast Server*. Icecast comes from your distribution's packages (EPEL on AlmaLinux and Rocky Linux). SHOUTcast DNAS is proprietary: NimVor downloads it from shoutcast.com only after you accept its licence, over HTTPS, and unpacks only the server program. Each stream is one service running as the account, with its own port (8100–8998), passwords, listener limit, configuration file and log folder; administrators start, stop, restart, give new passwords and delete it, and the stream's firewall port is opened when it is created and closed when it is deleted. Passwords are shown only on request and each view is recorded in the audit log. New agent actions `streams.status`, `streams.create`, `streams.update`, `streams.control`, `streams.remove`, `streams.secrets` and `streams.install_shoutcast`; new permission `streaming.manage`.

## [2.13.0] — 2026-12-01

### Added
- **Web terminal on by default, with a switch.** After an HTTPS install the terminal is on; root shells stay off until an administrator turns them on. *Web terminal* (now with the tabs *Open sessions* and *Terminal*) has switches for the terminal and for root shells, saved after the administrator confirms the password; turning one off closes the sessions that depend on it. A terminal icon at the top of the panel, before the feedback button, opens it. New agent action `terminal.configure`.
- **Refuse forged mail from your own domains.** *Email → Spam filter* has a new switch. Mail that claims to come from a domain hosted on this server but arrives from elsewhere without a matching DKIM signature scores 8 points in Rspamd, so it goes to Junk (or is refused with the usual scores). Signed-in users, mail from the server itself and properly signed mail are never affected. NimVor writes its own rule and domain list in Rspamd's `local.d`, validates the configuration before restarting and asks before replacing a `rspamd.lua` of yours. (`mail.spam_configure` takes `own_domain_spoof`.)
- **PostgreSQL databases open in Adminer.** Next to *Browse*, *SQL* and *Backups* on the PostgreSQL page, a database's row has an *Open Adminer* button (for people who manage it) that signs Adminer in to that database in a new tab. It needs the PostgreSQL extension in Adminer's PHP (*PHP → version → Extensions → PostgreSQL (pgsql, PDO)*); the *Database tools* page says whether it is there and what to do, and the button only appears when it is. Each sign-in uses a role of its own per database (`nimvor_t_<hash>`, a fresh random password, expiring after two hours by the server's own `VALID UNTIL` and locked with its sessions ended by the scheduler) that may connect to that one database only and acts as the database's owner inside it, so what Adminer creates belongs to the owner. It cannot become another role, create roles, run server programs or read server files, and it is refused for maintenance databases and for owners with administrative or server-access rights; databases on a registered remote server are not opened. phpMyAdmin stays MySQL and MariaDB only, and the MySQL and MariaDB sign-in is unchanged (`dbtools.signon` gains `engine`, default `mysql`; `dbtools.status` reports `postgres.supported` for an installed Adminer). The PostgreSQL sign-in roles are hidden from the role lists. The built-in PostgreSQL browser already covered databases, tables, views, columns, indexes, SQL, row insert/update/delete and database and user management, and is unchanged.

### Changed
- **New sign-in and password-reset screens.** A split layout with the brand and a short description on the left, the form on the right, the NimVor version at the bottom left and links to News, Documentation, Donation and the API reference at the bottom right. The reset page now names the command as `sudo nimvor user:password <username>`.
- **Secure Kernel is its own page.** The kernel and live kernel patching section of *Server → Server settings* is now *Server → Secure Kernel*, a page of its own in the Server group of the sidebar, with the tabs *Kernel and restart* (the running against the newest installed kernel, the kernel updates waiting, and whether a restart is required, optional or not needed, with the reasons and caveats) and *Live patching* (the providers, their status and how a token or key is handled). The Server page keeps the restart schedule and the plain "a restart is required" notice, now with a link to the new page. Registering a key, enabling Livepatch and *Update patches now* return to the new page. An address such as `/server/kernel#kernel-tab-livepatch` opens its tab. A restart that cannot be fully assessed is no longer shown as a confident green "no restart needed": the page says what it cannot report, once.

### Changed
- **A website's PHP settings page is organised in tabs.** *Website → PHP & settings* showed five sections one under the other; they are now tabs: *Version and limits*, *PHP directives*, *Process profile* and *Configuration files* (the address follows the tab, so a reload or a link such as `…/php#php-config` returns to it, and a refused directive reopens its own tab). The version, limits and directives are still one form with one **Save and apply** button, shown on both of its tabs.

## [2.12.0] — 2026-12-01

- **More service logos.** Let's Encrypt (certificates, certbot), Memcached, the DNS server, the malware scanner, fail2ban, the FTP server, the mail server and the firewall now show their own picture on the dashboard's Software tiles and their hover cards, like Nginx and the databases already did. Services without a picture keep their ordinary icon (`panel/public/assets/img/services/`, mapped in `View::LOGOS`).
- **Live kernel patching: *Update patches now* reports what KernelCare confirms.** The action is offered, and accepted, only for an installed KernelCare that has reported a patch state (registered); `server.livepatch` marks it with `can_update`. `server.livepatch_update` keeps the existing fields and adds `update`: the client's filtered output, its state before and after, and `confirmed`, true only when KernelCare itself says patches are applied for the running kernel. The page no longer says "patches updated" after a clean exit; it says what KernelCare reports and that nothing is assumed applied otherwise.
- **Live kernel patching: NimVor no longer installs any provider client.** The `snap install canonical-livepatch` path is removed (the agent's allowlist no longer contains `snap`), so NimVor never installs, downloads, upgrades or removes KernelCare, Canonical Livepatch or kpatch; the administrator does that with each provider's official instructions. NimVor still detects the clients, reads their status and hands a token or key to a client that is already installed. When a client is missing the Server page says so and links the provider's official documentation (`docs_url` in `server.livepatch`), shows no token form, and `server.livepatch_enable` refuses with the same instructions. The "Install and enable" button is now "Enable" and only appears once the client is installed. Tests guard that no setup, update, registration or status check runs an install command, and that no source names one.
- **Live kernel patching: security and correctness review.** *Kernel detection:* a kernel counts only when the package database lists it as installed (`dpkg-query` `ii`; `rc`/`iU` ignored; `rpm -q kernel-core kernel`) **and** its image and ramdisk are in `/boot`, so a leftover or unrelated image, a missing image, a rescue kernel or another flavor (`-aws`, `-lowlatency`) can no longer be taken for the newest bootable kernel; without a package listing the `/boot` files are shown marked *unconfirmed*; a running kernel no package provides is reported. A Red Hat family live patch for `5.14.0-427.13.1` no longer counts for `5.14.0-427.20.1`. *Restart detection:* each OS indicator says whether it could be read (`update-notifier-common` on the Debian family, `needs-restarting` on the Red Hat family); when nothing that sees causes other than the kernel could be read, a kernel-only restart is **required** (*other_causes_unknown*), never optional, and the caveat is shown. *Credentials:* the transient unit no longer carries the token in its description or the journal, the panel's agent client hides parameters from stack traces, a secret longer than 64 KiB of unbroken output can no longer be half-written when split, and the page states what is **not** protected (root can always read the running command; other accounts can unless `/proc` uses `hidepid`) and that no provider's stdin/file mechanism is verified. Unverified and listed in `docs/administration`: real-host behavior on Debian, AlmaLinux, Rocky Linux and RHEL, the GRUB default entry, and all vendor-specific output and support claims.
- **Live kernel patching: provider status in nine states, kernel and restart intelligence, and secret redaction.** Each provider now shows one of nine states (not installed, installed but disabled, enabled but not registered, registered but disconnected, connected and operational, patch available, patch applied, unsupported kernel, provider error), named only from what the provider itself confirmed; when nothing was confirmed it says "status not confirmed" and claims nothing. The Server page shows the **running kernel against the newest installed kernel** (from `/boot`), the **kernel updates waiting**, and whether a restart is **required, optional or not needed** with the reasons, using each operating system's own indicator (`/run/reboot-required` on the Debian family, `needs-restarting -r` on the Red Hat family). A restart is only *optional* when the kernel alone asks for it and a provider confirms patches for the running kernel; any other reason keeps it required, and live patching is never described as replacing a restart. A *Provider information* table lists client version, connection, last check, last patch, CVEs and unapplied updates, each marked **"Not reported by NimVor yet"** where NimVor does not read it (provider-specific reading and the OS support matrix are not yet verified against the vendors' documentation, so nothing is asserted). A token or key is now removed from everything its provider's client prints, from errors and from the job log (`execx.RunRedacted`). NimVor never restarts the server by itself (it also never installs, downloads or removes a provider client, see the next entry). `server.livepatch` returns the new fields; the existing ones are unchanged.

## [2.11.0] — 2026-11-30

### Added
- **Live kernel patching (KernelCare and Canonical Livepatch).** *Server → Server settings → Live kernel patching* shows whether KernelCare, Canonical Livepatch or kpatch is applying patches to the running kernel. When one covers it and only the kernel asks for a restart, the dashboard and the Server page now say **a restart is optional** instead of "a restart is needed" (a restart asked for by libc, systemd and the like is still shown as needed). An administrator can install Livepatch and enable it with an Ubuntu Pro token, register a KernelCare licence key (KernelCare itself is installed with TuxCare's installer) and fetch KernelCare patches now; the token or key is never logged, audited or stored. Agent actions `server.livepatch`, `server.livepatch_enable`, `server.livepatch_update`; `server.settings` also reports `reboot_kernel_only`.
- **Website resource monitoring.** *Websites → Resource usage* ranks the websites by CPU, memory, disk I/O, requests, traffic, errors and faults (period, sort, search, only-with-faults), and each website has a *Resource usage* page with 1-hour, 24-hour, 7-day and 30-day charts for CPU, memory, disk I/O, PHP workers, requests, traffic and errors, the account's limit counters and a list of **faults** (a limit was actually hit: CPU throttled, memory limit reached, a process killed for lack of memory) and **warnings** (90 % of a limit). It rides on the existing monitoring pass with one new read-only agent action, `sites.metrics`: the PHP-FPM workers of each website's own pool (CPU time, memory as PSS, disk bytes; sampled), the website's own access log (requests, status classes, bytes sent) and the cgroup v2 counters of the account's slice (shared by the account's websites, and labelled so). Anything not measured is a gap, never a zero. **Not shown, deliberately:** PHP-FPM active/idle/queue (the pools have no status page), response times (the access log has no request time) and per-website database activity (not reliably attributable). Limits are only read, never changed. Retention is configurable (Settings → Monitoring); API: `GET /api/v1/websites/{id}/resources` and `/api/v1/resources/ranking`. **The opt-in recorders are on the new Resource usage → Settings tab and are on after a new server setup.** PHP-FPM status, response times and database activity moved from the ranking to a *Settings* tab (administrators only) that also shows the retention. The server setup has a new step, *Website resource monitoring* (web and full profiles, after the services start), that switches all three on; one that cannot be (no logrotate, MySQL, a stopped service) is reported and left off, never a failed setup. A server that is already running is not changed by an update. **Database activity per website, and disk wait.** An administrator can switch on MariaDB's per-user statistics (the `userstat` setting, through the database server settings) under Resource usage: every database user belongs to one website, so the statements, their execution time and the rows read are that website's own; charts, a *DB queries* column and a sort in the ranking. Accounts with resource limits also record *disk wait* (how long their processes waited for the disk, from the kernel's pressure counters) as a warning, a *Disk wait* column in the Faults table and in Current usage. A website's page now lists what is measured, what is switched off (with the switch) and what is not available and why, instead of a list of what is missing. Database migration 0093; agent action `db.user_stats`. **Per-account usage.** *Resource usage → Accounts* ranks the accounts (the customers who own websites) by what their websites used (CPU, memory, disk I/O, requests, traffic, errors, database queries) with their limits and faults (the account's own, counted once), and each account has a page with the summed charts, its slice, its websites and its faults; `GET /api/v1/resources/accounts`. **Resource usage has four tabs: Websites, Accounts, Current usage and Faults.** *Current usage* is a live table refreshed in the page (5/10/30/60 s, pause, refresh now, search, top N, at-or-near-a-limit filter, sortable columns): each website's PHP-worker CPU, memory and disk I/O, PHP workers, requests per minute, and the account's memory against its limit, IOPS and processes, with a red or amber status when a limit was hit or is at 90 % (it uses its own live sampler, so the stored history is untouched). *Faults* counts faults (limit hit) and warnings (90 %) per website and resource (CPU, memory, killed for lack of memory, processes, PHP workers) for a timeframe, with filters. The website charts show the account's CPU and memory limits as dashed lines and have a 4-hour view. **Response times (opt-in):** administrators can switch on a second, small log per website with Nginx's request time (the access logs and their format are not touched). One log-format file, one logrotate rule (refused without logrotate) and one added `access_log` line per website's Nginx file, checked with `nginx -t` before one reload, hand-edited files left alone, everything put back on failure and reversible byte for byte. The monitor then records average and slowest response times and the share over one and three seconds; charts, an *Avg response* column and a sort in the ranking. **PHP-FPM status (opt-in):** administrators can switch on PHP-FPM's status page under Resource usage, which adds one line to each website's PHP pool (checked with `php-fpm -t` before a reload, hand-edited pools left alone, everything put back on failure, reversible byte for byte). With it on, the monitor records busy and idle workers, the request queue, accepted and slow requests, and a *PHP-FPM limit reached* fault when a pool hit its `pm.max_children`. Agent and panel change (database migrations 0090, 0091, 0092 and 0093): upgrade both with `sudo nimvor update`. See `docs/monitoring/website-resources.md`.
- **Code editor.** Opening a file in the File Manager now opens a real code editor (CodeMirror 6, loaded only on that page): syntax highlighting for PHP, HTML, CSS, JavaScript, TypeScript, JSON, XML, YAML, SQL, Markdown, Bash, Python, Go, INI, Apache and NGINX configuration; folding, multiple cursors, find and replace with regular expressions, go to line, minimap, sticky scroll, themes, and basic PHP completion with hover documentation. Several files open in tabs next to a file tree, with Quick open (Ctrl+P), a command palette (Ctrl+Shift+P), a split editor, breadcrumbs, drag a file onto the editor, and a status bar with language, the website's PHP version, encoding, line endings, indentation and save state. **Saving is safe:** a file changed on the server meanwhile is never overwritten silently (Reload from disk keeping your version, Compare, or Save anyway), writes are atomic, and the previous content is kept as a version (default the last 10 for 7 days, set in *Settings → General*, "Code editor" items) that can be compared, downloaded or restored. **PHP:** *Syntax check* runs `php -l` of the website's own PHP version as the website's account on the editor text (never executing it), optionally before every save. **Search and replace across the website** with filters and excluded folders, a preview, and a version kept for every replaced file. Settings are stored per user. Agent actions `files.history_list`, `files.history_read`, `files.history_restore`, `files.grep`, `files.replace`, `files.lint`; database migration 0094. Not included: a PHP code formatter (JSON is formatted, other languages only get whitespace tidied), full PHP IntelliSense, and an embedded terminal (the website terminal opens in a new tab). See `docs/administration/README.md`, *Code editor*.
- **PHP-FPM profiles.** *PHP → PHP x.y → PHP-FPM* shows what the server has (memory, CPU cores, website pools of that version and the average memory of its running PHP workers) and offers Small, Standard and High profiles worked out from it: a ceiling on all PHP processes (a share of memory divided by one worker's size, so a traffic spike cannot push the server into swap), the emergency-restart and control-timeout values and the log level. It recommends one for the server's memory, shows which is in use and flags values you changed as Customized. Applying uses the validated, reversible `php-fpm -t` + reload path; the profile is worked out again on the server, never taken from the browser. Agent: `php.fpm_get` also returns `detected`.
- **Per-website PHP process profiles.** *Website → PHP & settings → Process profile* (administrators) offers Low traffic (on demand), Balanced (dynamic) and High traffic (static) for one website's pool, with the number of processes worked out from the website's share of the PHP version's process ceiling, its account's plan memory limit and the size of a worker; it shows which profile is in use or Customized. Applying goes through the existing validated website update and changes only the process-manager fields.
- **Database performance profiles and a workload check.** *Databases → Database server → Settings* offers **Small** (2–4 GB), **Standard** (8 GB) and **High performance** (16 GB+) profiles. Each fills the form with starting values calculated from the detected memory and the open files limit: the InnoDB buffer pool stays in 512 MB–1 GB, 2–4 GB, or 40–55% of the memory (never above 55%, always leaving room for PHP-FPM, Nginx, Redis, mail and the system), and connections, caches, temporary table sizes, I/O capacity and threads follow. A profile only fills the form; the page shows the selected profile, marks every field you changed as *customized*, and shows the profile's value and the value in use beside each field. The **Workload check** shows the version, memory and uptime, separates cumulative counters (reset on restart) from snapshots, calls the InnoDB figure the buffer-pool read *miss ratio*, and recommends nothing until the server has run for 24 hours. New settings: InnoDB I/O capacity and its maximum, read and write threads (restart), statistics on metadata queries. Saving is checked by the agent, not the form: an empty field keeps the saved value (a *Reset* button goes back to the server's own), the maximum I/O capacity may not be below the capacity, the buffer pool may not exceed 85% of the memory, the open tables cache must fit the open files limit, restart-only changes are listed, and risky values are explained and confirmed first. Agent and panel change: upgrade both with `sudo nimvor update`.

### Changed
- **Dashboard: Top processes is gone, Software spans the full width and shows only what is installed.** The Top processes widget is removed (the Processes page under Monitoring has the full list). The Software widget now uses all 12 columns by default (change it in the widget's size menu; a size you saved earlier is kept) and no longer shows "Not installed" tiles: software that is missing is installed from the Components page.
- **Database server, PHP, Firewall, fail2ban and Malware scanner tiles show details on hover**, like DNS, Email and the web server: the database's version, uptime, connections against the limit, slow queries, cache hit ratio and size; PHP-FPM's state per version; the firewall's and fail2ban's state with failed SSH sign-ins, banned addresses and jails; the malware scanner's state and signature version. Each card has links to where the part is managed and needs the same permission as the matching page.

### Fixed
- **Disk quotas could not be turned on after an earlier failed attempt.** `quotacheck` could not rewrite an immutable `aquota.user` (it now runs with `CAP_LINUX_IMMUTABLE`, for that helper only) and refused to start while a half-written `aquota.user.new` from a failed run was left at the mount point (the agent now removes that one file first). Re-running *Turn on disk quotas* finishes and updates `/etc/fstab`.
- **Database server settings refused sizes shown as "32 MB".** The form shows sizes with a unit and space ("32 MB", "4 GB") but the server accepted only "32M", so saving gave "max_heap_table_size: a size from 1M to 64G". Both spellings are accepted now and written as "32M"; a size that only differs in spelling from the saved one is not sent again. Agent and panel change: upgrade both with `sudo nimvor update`.
- **`nimvor help`, `nimvor version` and an unknown command now answer.** Help lists every command (including `update`, `schedule:run` and `setup:apply`), `nimvor version` prints the installed version, and an unknown command says so, shows the help and exits with status 2 instead of printing nothing. Help and version work even when the database or agent is unreachable. The monitoring pass is `sudo nimvor schedule:run`.

## [2.10.0] — 2026-11-27

A step-by-step website wizard, settings hints in tooltips, service logos and windows for Create website and Nginx. Panel only (the agent's only change is its version number): upgrade with `sudo nimvor update`; no database migration.

### Changed
- **A new website is created step by step.** *Create website* (page and window) is a four-step wizard with a progress bar: **1 Type** (cards for PHP, Static, Node.js, Python, Reverse proxy; a click moves on), **2 Domain and owner** (domain, aliases and who owns the website), **3 Settings** (PHP version or runtime and port, document root; nothing advanced is asked: the system user comes from the domain, the PHP limits (memory, upload size, execution time) and the process count come from the selected PHP version's php.ini and PHP-FPM settings on the PHP page, with the recommended security profile, and all can be changed later on the website's own pages), **4 Review** (a summary, "open the app installer afterwards" and *Create website*). *Next* checks the step before moving on, *Back* keeps what was entered, and the site is only created on the last step. The form fields and their checks are the same. PHP versions are choice buttons.
- **Who owns a new website.** An administrator creating a website in the wizard must say who it belongs to: an **existing customer** (a list), a **new customer account** (created together with the website: email, a login named after the domain unless given, a generated password shown once, the default plan; if the website is refused the login is removed again), or **no customer** (administrators only). Nothing is chosen for them. A hosting customer's or reseller's websites belong to the signed-in user, shown on the form and not asked. The REST API and other callers are unchanged.
- **Service logos instead of generic icons.** Cards that name a piece of software now show its own logo (PNG): the Software tiles (Nginx, PHP, MariaDB, Redis, MongoDB), the Nginx and database chips, the application-type cards of the new-website wizard (PHP, Node.js, Python), the Components page, the hover cards and the Nginx / database windows. Software without a logo keeps its icon. The files, their sources and licences are listed in `panel/public/assets/img/services/README.md`.
- **Create website, Add site and Nginx open in windows.** *Create website* on the dashboard and *Add site* on the websites list open the four-step wizard in a window instead of a separate page (a refused field is marked in the window, a good submit goes to the new website; the page `/websites/new` still works, and Ctrl-click opens it). The *Nginx* chip on the websites list opens Nginx in a window with **Start / Stop**, Restart, Reload and Test at the top and the server-wide tuning below; hovering the chip shows Nginx's state. The website type cards of the wizard are cards with a logo tile, the type's name and a line about it; the Nginx logo is the clear "N" mark (readable in the small chip). The new-website window has one header, no second frame and its buttons are aligned (Back on the left, Next or Create website on the right; the Create button no longer shows on every step). The database server settings window has one header only (the second *Settings* header is gone). There is one shared window for all of these on every page.
- **Field explanations are tooltips.** The long helper lines under settings inputs are replaced by a small info icon beside the field's label: the explanation shows on hover, on keyboard focus and when the icon is clicked or tapped, and Escape (or a click elsewhere) closes it. The text stays in the page for screen readers (`aria-describedby`) and Tweak Settings still finds settings by it. It is one reusable component (`View::hint()`, `assets/js/nimvor.js`) used by the shared form field, the settings pages (Settings, Basic WebHost Settings, Tweak Settings, Customer panel themes, Database server settings, Password strength) and about fifty fields across the panel. The technical variable names stay visible in muted text, and security warnings, notices about destructive actions, consequences (such as a restart) and short section notes stay visible.

### Fixed
- **Nginx tuning fields could not be edited.** The shared form field printed an empty `disabled` attribute when a page passed `disabled => null`, which disabled the fields (Server → Nginx tuning); it now leaves out an attribute that has no value.

## [2.9.0] — 2026-11-26

A tidier, tabbed dashboard and easier database tools. Panel only (the agent's only change is its version number): upgrade with `sudo nimvor update`; no database migration. Hard-refresh the browser afterwards. If you saved a dashboard layout, use Customize → Restore default to see the new widths.

### Changed
- **Databases list: fewer buttons per row.** Each database shows **Browse** and a **More** menu holding phpMyAdmin, Adminer, Permission, Import, Dump and Delete, so the row no longer runs off the edge of the table.
- **Database tools in the sidebar.** Databases → Database tools (phpMyAdmin, Adminer) is now listed under Databases in the admin sidebar.
- **More tabbed dashboard widgets.** *Alert center* and *Needs attention* are one widget, **Alerts and attention**, with an **Alerts** tab and a **Needs attention** tab (each tab only for those who may see it). *Databases* has the charts (**Connections and statements**) in its first tab, then a tab for **MariaDB / MySQL** and one for **PostgreSQL** (only for the servers that are installed). *Backup health*, *Disk*, *Recent activity* and the new alerts widget are half width (6 columns) by default; widths you saved yourself are kept.
- **Fewer, tabbed dashboard widgets.** The Network card is gone from the dashboard (the *Traffic* and *Performance history* widgets show the network). *Top processes* has **By CPU** and **By memory** tabs and is a medium (4-column) widget. *Website health*, *Website statistics* and the *Websites* widget are now one **Website statistics** widget with the tabs **Overview** (online, failing, uptime), **Slowest websites**, **Created per month** and **Websites** (by state, HTTPS, PHP versions, certificates). *Traffic* has **Overview** and **Websites usage** tabs, and *Request trends* has **Counts and chart** and **Busiest websites** tabs; both are half-width. There is a new **Half** (6-column) width in Customize and in arrange mode. A saved layout that lists a removed widget keeps working; widths you saved yourself are kept.
- **A tidier dashboard: details on hover.** The dashboard widgets *DNS & mail*, *Redis & Memcached*, *SSL certificates* and *Nginx & PHP-FPM* are gone; the same information now shows in a card when the pointer rests on the matching Software tile (DNS server and Email each get their own, Redis and Memcached each get their own, Let's Encrypt gets the certificates, Web server gets Nginx and PHP-FPM), with links to the pages that manage it. The separate *Backups* widget is gone too (*Backup health* already shows backups). A saved layout that listed them keeps working.
- **Database server settings in a window.** Clicking the database server chip (for example "MariaDB 10.11") on the Databases page, or the settings button of the Database server tile on the dashboard, opens the server's settings in a window instead of leaving the page. The full page, `/databases/server/settings`, is still there.

### Added
- **phpMyAdmin is installed with the panel.** The `full` and `web` server profiles now include a phpMyAdmin step (the same verified install as Databases → Database tools), so every database has its sign-in link on a fresh server. It is skipped, with the reason, when phpMyAdmin is already there or the panel has no NimVor HTTPS address (`--public-https`), and a failure never fails the setup. `install.sh --no-phpmyadmin` (also `nimvor setup:apply --no-phpmyadmin`) turns it off.

## [2.8.1] — 2026-11-26

A faster dashboard and working phpMyAdmin and Adminer sign-in. Panel and agent: upgrade both with `sudo nimvor update` (no database migration; the panel restarts with eight workers and the scheduler's sweep corrects the database tools' files within minutes).

### Changed
- The panel's web server now runs eight worker processes instead of four (`PHP_CLI_SERVER_WORKERS=8` in `nimvor-panel.service`), so more of the dashboard's requests run at the same time. It applies to existing servers at their next `nimvor update`, which regenerates the unit and restarts the panel; websites are not affected (they run in PHP-FPM).

### Fixed
- **A faster dashboard.** The dashboard asked for its widgets, live figures and top bar all at once, and PHP's session lock made those requests wait for one another (27 requests of 0.3 s took 8.7 s, the last one waiting for all the rest). Read-only background requests now let go of the session as soon as the user is checked: the same burst takes 1.9 s. The widgets also load through a small queue (the ones on screen first, four at a time), widgets far off screen no longer refresh in the background, and the top bar stops polling on the dashboard (which already updates its load figures).
- **One-click sign-in to phpMyAdmin and Adminer showed "404 Not Found".** The web server only ran a tool's front PHP files when their name had letters, digits and underscores, and the sign-in page is `nimvor-signon.php`. The pattern now allows a hyphen. Servers that already have the tools get the corrected configuration by themselves: the scheduler's sweep (every few minutes) rewrites the tools' Nginx snippet and PHP-FPM pool when they differ from what NimVor now writes, validated with `nginx -t` and `php-fpm -t` and rolled back if either refuses it.
- **phpMyAdmin showed its page but nothing responded to clicks.** Its JavaScript fetches its text strings from `js/messages.php`, a PHP file the web server refused to run; it now runs (that one file only). **Adminer's one-click sign-in landed on Adminer's sign-in page:** Adminer ignores a sign-in post that has no CSRF token, and the one-click sign-in page has none to send. Adminer's front page (NimVor's wrapper) now skips that check only for a post the browser reports as same-origin; a post from another site still needs the token. Servers that already have the tools get the corrected files from the scheduler's sweep (it now also rewrites the files NimVor generates inside an installed tool, never the vendor's files or phpMyAdmin's configuration).

## [2.8.0] — 2026-11-26

Mail names that turn themselves on, phpMyAdmin and Adminer with one-click sign-in, a step-by-step website wizard and ClickHouse in the app installer. Panel and agent: upgrade both with `sudo nimvor update` (two database migrations, 0087 and 0089; the agent restarts and learns the `dbtools.*` actions). phpMyAdmin and Adminer need the panel to be served by NimVor's own Nginx site (`--public-https`) and are installed by an administrator under Databases → Database tools.

### Added
- **ClickHouse** in the app installer (*testing* status, so only administrators can install it until you have tried it). It runs as a service behind a reverse-proxy website, checked against the SHA-256 GitHub reports for its release file, with only its HTTP interface on the local port and one login whose password is stored hashed. Database migration 0089.
- **One-click sign-in to phpMyAdmin and Adminer:** the tool's name next to a database opens it already signed in to that database, with a short-lived account that can reach that database only (new agent actions `dbtools.signon`, `dbtools.signon_sweep`; the scheduler locks the accounts after two hours).
- **Database tools:** an administrator can install phpMyAdmin and Adminer (Databases → Database tools) as alternatives to the built-in database browser. They are downloaded and checksum-verified, kept read-only, run in a PHP-FPM pool and account of their own, and served on the panel's HTTPS address under `/dbtools/`. Users get an "open in" link next to *Browse* on each database and sign in with a database user. New agent actions `dbtools.status`, `dbtools.install`, `dbtools.remove`; the installer's panel site now includes `/etc/nginx/nimvor-dbtools.d/*.conf`.
- Mail names (`mail.<domain>`, `webmail.<domain>` with their own certificate) now turn on by themselves: at once when the domain's DNS zone is hosted on this panel (the two records are added to the zone), otherwise a scheduler job checks every few minutes, for 7 days, and turns them on as soon as the names point to this server. Domains that already exist without mail names are covered too. Names an administrator turned off stay off. Setting *Mail names for email domains* (on by default). Database migration 0087.

### Changed
- Creating a website is now a four-step wizard (what you are hosting, domain, settings, review) with a progress bar. The form fields, validation and what is created are unchanged, and the page still works without JavaScript. The last step can open the app installer straight after the website is created. After a validation error the wizard opens at the step with the problem.

## [2.7.0] — 2026-11-25

Four more one-click applications: the CRMs EspoCRM and SuiteCRM, and the programs Cloudreve and Gopeed. All four start in *testing* status, so only administrators can install them until you have tried them and reviewed them in the app catalog. Panel and agent: upgrade both with `sudo nimvor update` (a database migration adds the catalog rows; the agent restarts and learns to read GitHub's SHA-256 of a release file). Cloudreve and Gopeed need a reverse-proxy website: create one first, then open its Apps page.

### Added
- **Cloudreve and Gopeed in the app installer.** Two single programs, installed like Gitea: downloaded from their GitHub releases, verified (Cloudreve against its `checksums.txt`, Gopeed against the SHA-256 GitHub reports for the file; the install refuses without one), run as a service under the website's account behind its reverse proxy and listening on its loopback port only. Cloudreve asks for no login (the first account you register on it becomes its administrator); Gopeed gets one generated login whose password is shown once and kept only in its private `config.json`. Both start in *testing* status: administrators only until a real-server run proves them. New manifest integrity kind `release-digest`.
- **EspoCRM and SuiteCRM in the app installer.** Both are downloaded from their GitHub releases and staged with a new database; the website is served from the `public` folder and each application's own web installer finishes setup. They start in *testing* status: only administrators can install them until they are proven on a real server (Server → Apps → catalog).

## [2.6.0] — 2026-11-25

A richer dashboard and top bar, and swap memory management. Panel and agent: upgrade both with `sudo nimvor update` (the agent restarts and gains the new `swap.*` actions; changing swap needs write mode, like every other change). Hard-refresh the browser afterwards. If you saved a dashboard layout, open Customize and turn on the Software widget (Restore default does it too).

### Changed
- Windows (modals) have a light header (`#f6f8f8`, grey `#555` title, a 1px `#ccc` line under it; the close icon stays red), and the sidebar is teal (`#115f5a`) with a `#ccc` edge; its muted text and active row were adjusted to stay readable on it.
- The top bar no longer shows the operating system (it is in the server card on hover). The Software widget is eight columns wide by default, its status is a bar across the top of each tile, and its buttons float over the tile on hover so tiles keep their height.

### Removed
- The Services and Server dashboard widgets: the Software widget and the host name in the top bar replace them. Saved dashboard layouts keep working.

### Added
- **Dashboard tiles show details on hover.** Rest the pointer on the CPU, memory, disk or load tile (click or Enter on touch and keyboard) for a card: the processor and the load of each core, the busiest processes, where memory goes, disk space and inode use with where the space is spent, and a link to scan and clean up. Read-only, from the same data as the monitoring page.
- **Software widget.** The parts of the server (web server, PHP, databases, caches, mail, FTP, security tools) as tiles with a green Running or red Stopped ribbon; on hover each shows Start, Stop or Restart icons (the words are their tooltips) for those who may manage services, its settings page, and an Install link to Components for what is missing.
- **Server details in the top bar.** Hovering the host name shows the server card (host, system, kernel, CPU, uptime, agent, with update, restart-all and restart-server for administrators).
- **Change log on the version number.** Clicking the NimVor version in the top bar opens a Change Logs window with a search box, a filter by kind of change (Added, Changed, Fixed, Removed) and a timeline of the last ten releases (the installer now keeps `CHANGELOG.md` beside the panel).
- **Feedback.** A feedback button in the top bar opens a window; Send opens a new issue on the project's GitHub page with the text filled in, so nothing leaves the server unseen.
- **Swap memory.** Server → Swap shows the swap in use and creates, resizes or removes the swap file (`/swapfile`, or Ubuntu's `/swap.img`); the dashboard's Memory card links to it. New agent actions `swap.status`, `swap.set` and `swap.remove`. The new file is built beside the old one and swap is switched over, `/etc/fstab` is updated and the result verified, with the previous swap put back if a step fails. It is refused when the file system cannot hold swap, the disk is too full, or free memory could not take back what is in swap. See [Swap](docs/administration/README.md#swap).
- **Terminal quick action** on the administrator's dashboard (it needs the web terminal to be switched on in the agent, as before).

## [2.5.1] — 2026-11-25

Fixes for the file manager and the permission repair, and a new look for windows. Panel and agent: upgrade both with `sudo nimvor update`. A website whose files are owner-only (and so answers 403) is repaired with *Advanced → File permissions → Check → Repair*.

### Fixed

- **Repair permissions now fixes a website that answers 403 because its files are owner-only (`0600`).** A website unpacked with owner-only modes (every file 0600, folders 0700) was reported as "in order", because 0600 files were all treated as private on purpose, and nginx could not read any page. In the website's document root the check and the repair now also find files the web server can neither read nor (for folders) enter, and give them `0644`/`0755` (keeping the owner's execute bit). What is private on purpose is still left alone: names starting with a dot (`.env`, `.htpasswd`, `.git`, `.user.ini`; `.well-known` and `.htaccess` are public), `wp-config.php`, `config.php`, `settings.php`, `local.php`, `database.php`, key and database files (`.key`, `.pem`, `.sqlite`, `.sql` …), and everything outside the document root.
- **File manager: one question when copying or moving onto names that already exist.** Before, "Replace?" was asked again for every file. The manager now looks at the destination once and asks a single question naming all the files that would be replaced; the old ones go to the Trash. Cancelling does nothing.

### Changed

- **Windows (modals) have a teal header**: background `#0f766e`, white title, a red (`#ff0000`) close icon and a 3px `#134e4a` line under the header, in the light and dark themes.
- **File manager: a loader while it works.** Delete, compress, extract, copy and move now cover the manager with a spinner and what is happening ("Copying…", "Extracting…"), until the work is done, instead of only a line of text at the bottom.

## [2.5.0] — 2026-11-25

The public REST API now also covers a website's security headers and cache rules, which completes the per-website settings. Panel only; the agent's only change is its version number. Upgrade with `sudo nimvor update`.

### Added

- **API: a website's security headers and cache rules** (7 new endpoints, in the API reference): read them with the choices each accepts (`GET /websites/{id}/web-policy`); change the framing policy, Content-Security-Policy (also report-only), Referrer-Policy, Permissions-Policy and HSTS (`PATCH …/web-policy/headers`); change the browser cache rules, paths that are never cached, the Nginx page cache and Brotli (`PATCH …/web-policy/cache`); empty the page cache (`POST …/web-policy/cache/purge`); and go back to the defaults for one section or both (`DELETE …/web-policy[/headers|/cache]`). Only the fields sent change. The same service as the web page runs, so the same validation applies (HSTS only for a website with working HTTPS, preload rules, CSP checks), the web server configuration is checked before it is reloaded, and a refused change is undone.

## [2.4.0] — 2026-11-24

API tokens now carry chosen permissions and only administrators and resellers have the API; the website settings join the API; the profile page is in tabs; the panel footer links to the website; the file manager can replace on copy and move (a small agent change); and the website gains reviews, social links, blog covers and a new menu layout. Upgrade the panel and agent with `sudo nimvor update`; the website needs `bin/site migrate` (migration 0008).

### Added

- **Website: reviews.** A *Reviews* page (`/reviews`) and a small reviews section on the home page. Visitors can send a review (captcha, a hidden bot field and a per-address limit apply); it is shown only after an administrator publishes it under *Admin → Reviews*, where reviews copied from Trustpilot or sent by customers can also be added by hand. With none published, the home page shows an invitation instead of anything made up.
- **Website: social icons and a Trustpilot link in the footer.** *Admin → Settings* holds the YouTube, Facebook, X and Reddit addresses (an icon shows only for an address that is set; each must be on the platform's own domain) and the Trustpilot page that "Review us on Trustpilot" opens (default `https://www.trustpilot.com/review/nimvor.com`).
- **Website: every blog post has a cover image**, on the blog list and at the top of the article: the one set for the post (new *Cover image* field, or `image:` in a guide's header), else the first picture in its text, else a cover the site draws. Upgrade: migration `0008` (`bin/site migrate`, or `website/database/sql/0008_reviews_post_images.sql` on a host without a terminal).
- **API: a website's own settings** (9 new endpoints, in the API reference): read and change names (aliases), document-root folder, upload limit, proxy address, directory listing and uptime checks (`GET`/`PATCH /websites/{id}/settings`); re-apply a website's configuration (`POST …/reapply`); check and repair the permissions of its files (`GET …/permissions`, `POST …/permissions/repair`); manage environment variables (`GET`/`PATCH …/env`: `set` and `unset`, **values are write-only**, the API lists names only); and read and change the runtime of a Node.js or Python website (`GET`/`PATCH …/runtime`). The same services as the web interface run, so the same validation, check-before-reload and rollback apply. `SiteEnvService` gained `change()` (set/unset without rewriting the whole file). Security headers and cache rules follow in a later change.

### Changed

- **The panel footer links to the website** (Privacy policy, News, Documentation, Donation, API) on the right, and no longer carries the "Open-source server control panel" text.
- **API tokens have permissions, and only administrators and resellers have the API.** A token is created with the permissions it may use, chosen in groups on *Profile → API tokens* (Hosting, Server, Security, Administration), or *Everything*; it never has more than its owner, and managing includes viewing. A call outside a token's permissions answers `403 scope_missing` and names the permission. Hosting customers can no longer create or use tokens (`403 api_not_available`); the token page is not shown to them, and tokens they made earlier stop working (nothing is deleted). Existing tokens of administrators and resellers keep working as *Everything*.
- **The profile page is in tabs** (Account, Security, API tokens) instead of one long page; an address such as `/profile#two-factor` opens the right tab.
- **Website menus.** *About us* is its own menu item after *Support*; *Sponsors* and *Community & source* moved from *Resources* to *Support*; *Reviews* joined *Resources*. The footer follows.

### Fixed

- **File manager: copying or moving onto a name that is taken now offers to replace it.** Before, the operation stopped with an "already exists" error. The manager now asks "Replace it?"; on yes, the existing file or folder is moved to the website's trash (restorable) and the copy or move goes ahead. The agent actions `files.copy` and `files.rename` take an `overwrite` flag for this; a file cannot replace itself, something inside it, or a top-level website folder.

## [2.3.0] — 2026-11-24

The public REST API now also covers the server-wide allow/deny list. Panel only; the agent's only change is its version number. Upgrade with `sudo nimvor update`.

### Added

- **API: the server-wide allow/deny list** (6 new endpoints, in the API reference, server administrators only): read the list that applies to every website on the server (`GET /security/access-list`), add or change an entry (`POST`), remove one by its kind and value (`DELETE ?kind=&value=`), choose what a refused visitor gets (`PUT …/status`), import entries from text, merging or replacing (`POST …/import`) and export the list as text (`GET …/export`). They call `AccessListService` with no website, as the web interface does: every entry is validated, the web server configuration is checked before it is reloaded, a refused change is undone, the list holds at most 1000 entries and every change is audited. A website's own list is under `/websites/{id}/access-list`. This completes the web protection part of the API; the ModSecurity firewall and mail server administration were added in 2.1.0 and 2.2.0.

## [2.2.0] — 2026-11-24

The public REST API now also covers the mail server's administration, and the scheduler no longer walks every website's files on every pass (the cause of `nimvor-agent` using 20% CPU or more in bursts on servers with a website that has no folder). Upgrade with `sudo nimvor update`; it applies one database migration (0083) and changes the panel only (the agent's only change is its version number).

### Added

- **API: mail server administration** (21 new endpoints, in the API reference, server administrators only): read the mail queue and one message's headers and act on queued messages (`/mail/admin/queue`: delete, retry, requeue, hold, release, flush), read the mail server's status and change Postfix and Dovecot settings (`/mail/admin/server`, only the settings sent), the latest log lines, a troubleshooter that traces how mail for an address is delivered, mailbox permission repair and delivery reports; greylisting (`/mail/admin/greylisting`: settings, trusted hosts, trusted mail providers and updating their ranges, the records and cleaning them up) and the outgoing sending limits per website account (`/mail/admin/sending-limits`: change limits, reset an account). They call the same services as the web interface: the queue, status, settings, troubleshooter and report logic moved out of `MailAdminController` into `MailAdminService`, greylisting out of `MailGreylistController` into `MailGreylistService`, and `MailRateService` now records its own audit entries, so both interfaces validate and audit alike; the mail server still checks every Postfix/Dovecot change and puts the previous values back when it refuses. The web pages behave as before.

### Fixed

- **The scheduler no longer walks every website's files again on every pass.** Disk use is meant to be measured at most once an hour, but the check compared the number of measured websites with the number of websites: one website without a measured row (its folder missing on the server, a measurement that failed or timed out) made the panel ask the agent to measure all websites again on every 5-minute pass, so `nimvor-agent` sat at 20% CPU or more in bursts while it stat-ed every file. The panel now remembers when each website's disk use was last asked for (`websites.usage_checked_at`, migration 0083), whatever the answer was, marks it before asking so a stopped or timed-out pass does not repeat, and only asks for the websites that are due. A new website is measured on the next pass without walking the others. Only the panel changes; `sudo nimvor update` applies the migration.

## [2.1.0] — 2026-11-24

The public REST API now also covers the ModSecurity web application firewall (see below). No agent change; upgrade with `sudo nimvor update`.

### Added

- **API: ModSecurity web application firewall** (15 new endpoints, in the API reference): for server administrators, read the state (`GET /security/modsec`: connector, Core Rule Set, custom rules), change the server-wide settings (`PATCH`: on/off, detection only, paranoia level, thresholds, custom rules on/off), list, add, replace and delete custom rules (`/security/modsec/rules`, a rule is addressed by position and SHA-256 so a rule edited meanwhile is never overwritten), read the events, update the rule packages, install the Nginx connector or the Core Rule Set and roll an installation back (background jobs, `202` + `job_id`); and for a website, read and set its mode (`/websites/{id}/modsec`: off, detection only, on) and its events. An owner sets the mode of their own website; switching rule vendors or single rules off is for administrators (`422` for others). The calls go through `ModSecurityService`, so Nginx checks every change and the previous configuration is kept when it refuses; the custom-rule editing moved out of `ModSecurityController` into the service, and the web page behaves as before.

## [2.0.1] — 2026-11-24

Version files only: the `v2.0.0` tag was published one commit before its version bump, so it still reports 1.10.1. 2.0.1 is the same code with the right version. Use 2.0.1 (everything described under 2.0.0 applies).

## [2.0.0] — 2026-11-24

**The public REST API is now documented and covers the panel.** About 150 endpoints (users and accounts, DNS, email and filters, cron, FTP/SFTP, HTTPS, backups, firewall, PHP, services, databases, subdomains/addons/redirects, workers, application installer, web protection) are described in an OpenAPI 3.1 file served at `/api/v1/openapi.json` and in the API reference on the website. Every endpoint calls the same services as the web interface, so the same validation, limits, audit and rollback apply. The version moves to 2.0.0 for this milestone; no agent change, and existing 1.x installations upgrade with `sudo nimvor update`.

**API behaviour change:** a refusal based on a rule (not on input) now answers `409 rejected` (was `400`), and a missing item `404 not_found`, as the API description says. Clients that matched on `400` for such refusals should handle `409`.

### Added

- **API: web protection of a website** (12 new endpoints, in the API reference): request-rate limits (`/websites/{id}/traffic-limits`: list, add or replace by name, switch on/off, delete, and what an over-limit visitor gets), the allow/deny list of addresses, browsers and URLs (`/websites/{id}/access-list`: read, add, delete, refusal answer, import from text) and the country restriction (`/websites/{id}/countries`: read, set to refuse or allow only selected countries, or off). They call `SiteTrafficService`, `AccessListService` and `SiteCountryService` like the web interface, so every rule is validated before the server is asked, the website's web server configuration is checked before it is reloaded, a refused change is undone, a suspended account's protection cannot be changed, and a country restriction needs the address database to be loaded.
- **API: application installer** (4 new endpoints, in the API reference): list the applications the token's user may install (`GET /apps`), a website's installations with their result (`GET /websites/{id}/apps`), check what an install would do without changing anything (`GET …/apps/{app}/plan`) and install one (`POST …/apps/{app}`, optionally into one of the website's subdomains with `target_id`). They call `AppInstallerService` like the web interface: the application must be offered to that user and fit the website's type, input is validated before the database is created, only one install per folder runs at a time, a failed start removes what it created, and the generated administrator password is returned once and never audited. The install runs in the background and answers `202` with a `job_id`.
- **API: background workers** (6 new endpoints, in the API reference): list (with what systemd reports), show, create, change only what is sent, restart and delete a website's workers (`/websites/{id}/workers`). They call `WorkerService` like the web interface: the name, one-line command, folder, runtime, restart policy, copies, memory limit and `KEY=value` variables are validated before the server is asked, the plan's worker limit applies, and a change the server refuses is undone. The values of a worker's environment variables are never returned (only their names) and never written to the audit log.
- **API: subdomains, addon domains and redirects** (7 new endpoints, in the API reference): list and create a website's subdomains (`/websites/{id}/subdomains`, optionally with an `A` record in the parent's DNS zone) and addon domains (`/websites/{id}/addons`, optionally with `www`), and list, add and delete its redirects (`/websites/{id}/redirects`). They call `WebsiteService::createChild` and `RedirectsService` like the web interface, so names are validated, plan limits apply, the web server configuration is checked before it is reloaded and a refused change is undone. A subdomain or addon domain is a website of its own: its id works with the other `/websites/{id}` endpoints, including `DELETE`.
- **API: email filters, auto-responder and routing** (7 new endpoints, in the API reference): read a mailbox's filters and auto-responder (`GET …/mailboxes/{mailbox}/filters`), add, replace, switch on/off and delete a filter (by its position), set the auto-responder (`PUT …/responder`) and set a domain's mail routing (`PUT /mail/domains/{id}/routing`: local, backup or remote). They call `MailFilterService`/`MailService` like the web interface; the conditions, actions, redirect addresses and responder dates are checked before anything reaches the mail server (a mailbox can have at most 50 filters), and a customer only reaches the mailboxes of their own email domains. The mail server's own administration (queue, greylisting, sending limits) is not in the API yet.
- **API: databases, database users and privileges** (10 new endpoints, in the API reference): read one database with who may use it, delete it (its name as `confirm`), dump it (returns a `job_id`), set what a user may do in it (`PUT /databases/{id}/grants/{user}`: all, readwrite, readonly or none), and list, create, show and delete database users, reset their password and let a user connect from another host (`/database-users…`). They call `DatabaseService` like the web interface: names are validated and prefixed for hosting customers, plan limits and the provider's remote-host setting apply, generated passwords are returned once and never audited, and another account's databases and users answer `404`. The stored-password "reveal" is not offered. Fixed along the way: a hosting customer could create a database user whose name was only their account prefix (an empty name); it is now refused in the web interface too.
- **API: services** (4 new endpoints, in the API reference, services permissions needed): list the server's services (`GET /services`), NimVor's own services, start, stop, restart, reload, enable or disable one (`POST /services/control`) and restart one of NimVor's services (administrators). The logic moved out of `ServicesController` into `ServiceControlService`, so the web interface and the API validate the unit and operation the same way and leave the same audit record (failures included); the agent still controls only the services on its allowlist and never SSH. A restart of the web server or of NimVor itself answers `202` and happens a few seconds later.
- **API: PHP settings of a website** (5 new endpoints, in the API reference): read (`GET /websites/{id}/php`: version, limits, process manager, `php.ini` directives and what PHP really uses), change only what is sent (`PATCH`: version, memory, upload size, execution time, the `ini` directives; administrators also the process limits, hardening and security profile), reload PHP-FPM, check the website's own `php.ini`/`.user.ini` now and clear the directives set through the panel. They call `WebsiteService` like the web interface, so the pool is checked with `php-fpm -t` and the previous settings are restored if the server refuses the change. A hosting customer who sends an administrator-only setting gets a `422` naming it instead of having it ignored.
- **API: firewall** (9 new endpoints, in the API reference, security permissions needed): read the firewall (`GET /security/firewall`: rules, SSH port, protected panel rule, pending change), turn it on or off, add or delete a rule, read and set the flood and connection protections, and keep or undo the change that waits for confirmation (`GET /security/pending`, `POST /security/confirm`, `POST /security/undo`). They call `SecurityService` like the web interface, so every change is applied under the agent's guard and **undone automatically after two minutes unless confirmed**, and the agent still refuses to remove SSH or the panel's own port. Changes answer `202` with the `pending` change to confirm.
- **API: backups, restore and schedules** (6 new endpoints, in the API reference): read one backup with its parts (`GET /websites/{id}/backups/{backup}`), delete it, restore it (`POST …/restore`: the website's domain as `confirm`, `files` and/or named `databases`; a safety backup of the current files is taken first; returns a `job_id`) and list, add or delete a website's automatic backup schedules (administrators only for changes). Scheduled copies and schedules stay hidden from accounts that may not see automatic backups, now also in the existing `GET /websites/{id}/backups` list, which used to include them. The API reference also documents the backup `status` correctly (`completed`, not `complete`). Spec files may now add methods to a path another file started; the builder fails on a duplicate operation (an SSL spec had silently replaced the existing issue-certificate operation).
- **API: HTTPS of a website** (5 new endpoints, in the API reference): read a website's HTTPS state with its certificate (`GET /websites/{id}/ssl`: mode, names, issuer, expiry, days left, auto-renewal), install your own certificate (`PUT …/ssl/custom`; the pair is checked on the server first and the private key is never returned or logged), renew now (`POST …/ssl/renew`), change force-HTTPS, HSTS and security headers (`PATCH …/ssl/options`, only what is sent) and turn HTTPS off, optionally deleting the certificate (`DELETE …/ssl`). They call `SslService` like the web interface, so the web server configuration is checked before it is reloaded and a refused certificate changes nothing. Issuing a Let's Encrypt certificate (`POST …/ssl`) already existed.
- **API: FTP and SFTP** (6 new endpoints, in the API reference): list, create, change and delete a website's FTP accounts (`/websites/{id}/ftp[/{name}]`; a generated password is returned once, a given one never echoed) and read or change its SFTP access (`/websites/{id}/sftp`: enable, authorized keys, password login). The account logic moved out of the web controller into `FtpAccountService`, so the interface and the API validate names, folders and passwords, apply the 25-account and plan limits, and audit identically; an account only ever reaches its own website's folders.
- **API: cron jobs** (7 new endpoints, in the API reference): list, add, show, change (only what is sent, `enabled: false` pauses), delete, run now (returns a `job_id`) and read the recent runs (start, end, exit code, output) of a website's cron jobs. They call `CronService` like the web interface: the schedule (five fields or `@daily`-style) and the one-line command are validated, the server's cron file is rewritten and the change is undone when the server refuses it, jobs run as the website's system account, the plan's limits apply, and a suspended account's jobs do not run.
- **API: email** (13 new endpoints, in the API reference): host or stop hosting email for a domain (with its DKIM key and the DNS records it needs), add the missing records to the domain's zone, check them as the internet sees them, and manage mailboxes (create with a generated or given password, change quota or password, delete with the address as confirmation) and aliases (including the catch-all). They call `MailService` like the web interface, so addresses are checked, the plan's mailbox and quota limits apply, passwords meet the server's policy and are returned only once when generated, and a customer only reaches the domains of their own websites. Filters, auto-responders, routing and the mail server's own administration stay in the web interface for now.
- **API: DNS zones and records** (16 new endpoints, in the API reference): list, create (optionally with the usual records), show, change settings, delete (with the zone's name as confirmation), reload, export and import a zone file; list, add, replace, delete and bulk turn on/off/delete records; and DNSSEC status, enable and disable (administrators only). They call `DnsService` like the web interface: records are checked per type, a CNAME conflict is refused, nothing changes when the DNS server refuses the zone, and a hosting customer only sees and creates the zones of their own websites. The reference page now also merges `allOf` schemas.
- **API: users, hosting accounts and plans** (11 new endpoints, in the API reference): `GET/POST /users`, `GET/PATCH/DELETE /users/{id}`, `POST /accounts` (the login, plan, options and first website in one step, with a generated password returned once), `POST /users/{id}/suspend` and `/unsuspend`, `PUT /users/{id}/plan`, `POST /users/{id}/terminate` (needs `"confirm": "TERMINATE"`) and `GET /plans`. They call the same services as the web interface, so its rules hold: nobody can hand out a role with permissions they lack, the last active administrator stays, nobody deletes or disables themselves, and a reseller only sees and manages their own customers. Two-factor resets and role editing stay in the web interface. A rule-based refusal now answers `409` (was `400`) and a missing item `404 not_found`, as the API description says.
- **API reference on the website** (`/api-reference`, linked from the Resources menu and the footer): the panel API's introduction (authentication, responses, long operations, limits), every endpoint grouped by area with its method, path, required permission, parameters, request body fields, response fields and examples (also as a `curl` command), the shared errors, and a search. It is generated from the API's OpenAPI description and read from the repository, so it stays in step with the released code and needs no website deployment when the API changes. The panel now serves that description at `/api/v1/openapi.json` (`/api/v1/openapi.yaml` returns the same document); it describes the 17 existing endpoints completely (they were summaries only) and is built from `panel/resources/api/spec/*.php` with `bin/build-openapi`. A test fails when the committed file is stale, when a route has no operation, or when the permission differs from the router's. See `docs/api/README.md`.
- Firewall: **the panel's own port is protected.** Its allow rule (for example 8443) shows a "Panel" badge and "Protected" instead of a Delete button, deleting it is refused even through the API, and a deny or reject rule that would close the panel's port for everyone (a single port, a range that includes it) is refused; blocking single addresses is still allowed. The port is read from the panel's web server site, so it follows a changed panel port. A background check every minute **restores the panel's rule if it disappears** (someone ran `ufw delete` by hand, a firewall was reset); it does nothing while the firewall is off or a change awaits confirmation, and does not widen a panel that was opened to chosen addresses only.

### Fixed

- **Changing the SSH port could be reported as done while SSH refused connections.** The change is now applied in a safe order and only counts once SSH has really answered: the port must not be in use, a firewall NimVor does not manage (plain nftables or iptables) that would drop it stops the change with instructions, UFW/firewalld are opened first and the rule is checked, `sshd -t` and the effective settings are checked, then the daemon is told (a plain `sshd` is reloaded and restarted once if needed; under `ssh.socket` the socket gets one listener per address family, IPv4 and IPv6, and is restarted, or only configured when it is enabled but stopped), and finally the new port must be a listening socket with an SSH greeting on `127.0.0.1`, `::1` and the server's own addresses. If any step fails, the previous SSH settings, the socket file and the firewall rule are put back, and the message says when even the old port stays silent. The panel now tells the administrator to open a new SSH connection from their own computer before confirming (the server cannot test the firewalls in front of it). Brute force protection and the firewall status now use the port SSH really listens on under socket activation. The agent may now run `nft list ruleset` and `iptables -S INPUT` / `ip6tables -S INPUT` (read-only). The reported refusal was an IPv6-only socket: the old socket drop-in kept Ubuntu's `BindIPv6Only=ipv6-only` while dropping the IPv4 listener. **The old port's firewall rule is removed when you confirm the change** (it used to stay open for good). **fail2ban's sshd jail now follows the SSH port** (before, the new port had no brute force protection and bans stayed on port 22). See `docs/administration/ssh-port.md`.

### Changed

- Website: the **product tour video on the home page is new**: five minutes on version 1.10.1 (dashboard widgets, a new account and website, the customer's `php.ini` and `.user.ini`, monitoring, SSL, backups, databases, security, migration, themes and settings), with captions and a **voice narration** (an AI-generated voice) over quiet background music (the captions still carry everything, so sound is optional). Recorded on a demo server with sample data.

## [1.10.1] — 2026-11-23

Version files only: 1.10.0 was tagged one commit before its version bump, so it still reported 1.9.0. 1.10.1 is the same code with the right version. Use 1.10.1.

## [1.10.0] — 2026-11-23 (tagged before its version bump; use 1.10.1)

Per-website `php.ini` and `.user.ini`, dashboard top cards as widgets with request trends, a ticket system, captcha on every public form, opt-in telemetry, and a setting for the administrator password prompt.

### Added

- Websites: **`php.ini` and `.user.ini` per website**, applied automatically. A `.user.ini` is read by PHP-FPM itself (the plan's memory, upload, time and error settings are now plain values so it can change them; administrators can lock them again per website). A customer's `php.ini` is read as text, checked line by line and written into that website's own pool, then PHP-FPM is reloaded gracefully, only when the result changed and only for that PHP version; changes (created, edited, renamed, deleted) are noticed within seconds without an Apply button. Locked settings (`open_basedir`, temp folders, `disable_functions`, error log, mail) cannot be changed by either file. The website's PHP page shows both files, what happened to every line, the effective values with their source and the last detected change; "Reset website overrides" clears only the panel's own directives. New agent actions `sites.phpconfig` and `sites.phpconfig_scan`; verified against a real PHP-FPM. See `docs/administration/php-config.md`.
- Dashboard: the four top cards (CPU, Memory, Disk, Load) and the Server, Services and Websites cards are now **widgets in the registry**, so they can be moved, hidden, resized and permission-gated like the rest; the default layout looks the same. New **Request trends** widget: requests over the last 24 hours, change against the day before, error share and the busiest sites, counted from the websites' own access logs (shown as not available where there are no readable logs).
- Website tickets: administrators can **delete** a ticket (with all its messages) from the ticket page or in bulk from the list, after a confirmation. The captcha is now asked on every public form for everyone, signed in or not (contact, build services, sign in, register, a new ticket from an account, and a visitor's reply by the private link), and the filter row of the ticket list stays on one line.
- Telemetry (phase 3 of 3, panel and installer): **Settings → Telemetry**, off by default. An administrator turns it on, sees exactly what the next reports would contain (read from this server), and can turn it off, unregister or have everything deleted at the central service. Reports (registration, a daily heartbeat and health report, a weekly inventory and feature counts) are queued and sent by the scheduler with exponential back-off and jitter, never while a page loads; the token is stored encrypted; nothing is sent or generated, not even the installation id, before opting in. Audited as `telemetry.enable/disable/unregister/delete` (migration 0082).
- Website: a **check in front of the public forms** (sign in, register, contact, build services). The default is a small self-checked question with signed, single-use, expiring tokens (nothing goes to a third party, works without JavaScript); `CAPTCHA_PROVIDER` switches to Cloudflare Turnstile or hCaptcha (the Content-Security-Policy widens only for the chosen one) or off. A form that cannot be checked is refused.
- Telemetry (phase 2 of 3, agent): the read-only action `telemetry.collect` returns the facts of an opt-in report: operating system (name, version, architecture, kernel major.minor, virtualisation, init system), CPU cores, memory and disk size, installed components with their major.minor version and running state, and service, update and certificate health. It reads coarse facts only (no host name, address, domain, path or user) and sends nothing by itself; the panel asks for it only after its administrator opts in (next phase). Contract: `docs/telemetry/README.md`.
- Telemetry (phase 1 of 3, website): the central, opt-in reporting interface `/api/v1/telemetry/*` (register, heartbeat, inventory, features, health, unregister; token per installation, validation against allow-lists, idempotent event ids, rate limits, schema versioning, deletion on request) with normalised storage, a retention command (`bin/site telemetry:maintain`) and the developer dashboard Admin → Telemetry (charts, filters, CSV export, N/A instead of invented numbers). Contract and privacy statement: `docs/telemetry/README.md`. Nothing is sent by any installation yet; the agent collector and the panel's consent page follow.
- Website: an **advanced ticket system** replaces the simple contact messages. Tickets have a number, category, priority, status, owner and a conversation thread; visitors follow a ticket through a private link, clients under Account → Tickets, and administrators under Admin → Tickets (filters, search, bulk actions, internal notes, canned replies, first-response statistics, automatic closing of resolved tickets with `bin/site tickets:maintain`). Optional email notifications (`MAIL_FROM`, `MAIL_NOTIFY`). Old messages are migrated (`0006_tickets`); the old `/account/messages` and `/admin/messages` addresses redirect.
- Websites: an **Uptime checks** switch (website → Advanced → Monitoring) to leave a website out of the dashboard's HTTP checks, uptime figures and uptime alerts, for sites that are meant to be offline or cannot be reached from the server itself. Panel-only (migration 0081, nothing on the server changes); earlier results are kept, an open alert for the site closes at the next monitoring pass, and the Website health widget says how many sites are left out. Audited as `website.monitoring_on` / `website.monitoring_off`.
- `sudo nimvor update`: one short command that brings an installation to the newest release from any older version, with its database migrations (`--check` only reports, `--version X.Y.Z` picks a release, `--branch NAME` follows development). It works with a checkout pinned to a release or without a local `main`. The installer records the source folder in `/etc/nimvor/source`.
- Website: **Patreon sponsors**. Admin → Sponsors can copy the active patrons of the Patreon campaign (name, public profile link, monthly pledge; no email address) next to GitHub's sponsors and the ones added by hand, edit or hide any sponsor, and switch the GitHub, Patreon and manual sources on or off for the public Sponsors page. The "Support on Patreon" button shows once a Patreon page address is set. Needs `PATREON_ACCESS_TOKEN`; adds migration 0005 (with an SQL file for sites without a terminal).
- Dashboard: **Arrange** mode. Drag a widget by its card to move it, drag its right edge (or use the S / M / L / Full buttons, or the arrow keys on the edge) to change its width; every change is saved at once, per user. Alt + arrow keys move a focused widget. The Customize dialog stays for showing and hiding widgets and for touch screens.
- Dashboard: a refresh interval per widget (only on request, 30 seconds, 1, 5 or 15 minutes) in the Customize dialog; without a choice the widget's own default applies. Automatic refreshes pause while arranging.

### Changed

- Security: a signed-in administrator is **no longer asked for their password again** when creating or changing users, accounts, roles, API tokens or security policies (the confirmation sent people back to the page they came from, not to the action). The check is now a setting, **Settings → Security → Ask administrators for their password before account changes**, off by default; turn it on to keep the 15-minute confirmation. Adding SSH keys and starting a NimVor update always ask, because they give root access.
- The installer no longer sends an anonymous report when it finishes. Telemetry is opt-in: `--telemetry` / `--no-telemetry`, or a question on a terminal (default no; scripts, `--yes` and `nimvor update` are never asked and keep an earlier answer). `installer/telemetry.sh` now only records the answer and install/upgrade events locally.
- Dashboard: the Small width is now narrower than Medium at every page width (it was wider than Medium between 1000 and 1360 px).
- Website: the features page covers Dashboard 2.0 (arrangeable widgets, real website checks, security and SSL overview, database and cache overviews, capacity forecast, history charts, alert center) and `nimvor update`.
- Website: two new guides, "Read and arrange the dashboard" and "Set up alerts and thresholds", with screenshots of the panel.
- Website: the short `curl … | sudo bash` command is no longer shown on the home page, the release pages or the install page's "short version" card; the install page's command builder is the one place that builds an install command. The builder no longer asks about ports, questions, resuming, HTTPS or the other installer options: `--yes`, `--resume` and `--public-https` are always in the command (the agent-only mode has no panel HTTPS), and the "More options" section is gone. Release pages point to `sudo nimvor update`.

## [1.9.0] — 2026-11-22

Dashboard 2.0: the administrator dashboard is now a set of widgets you can show, hide, reorder and resize, with real website checks, security, SSL, database, cache, backup, update, DNS and mail, deployment and WordPress widgets, a capacity forecast, history charts, and an alert center with acknowledge and resolve. The audit, what shipped, how it was tested and what is left are in [docs/release/dashboard-2.0-report.md](docs/release/dashboard-2.0-report.md). This release adds four database migrations (0077 to 0080: layouts and cache, website checks, alert acknowledgement, chart history) and two read-only agent actions (`sites.probe`, `php.fpm_health`), so the agent is restarted by the update.

### Added

- **Dashboard widgets you can arrange (step 1 of Dashboard 2.0).** The dashboard's *Needs attention*, *Disk* and *Backups* cards are now widgets in a registry, with a **Customize** window to show or hide each one, move it up or down and choose its width. The layout is saved per user, with *Restore default*. A widget added in a later release appears on its own without touching a saved layout. Each widget is allowed only for those who may see it, its data is kept for a few seconds so refreshes do not repeat the measurement, and a widget that cannot be measured says so instead of showing zeros. The audit of what each planned widget can already use, and the order they arrive in, is in `docs/development/dashboard-2.0.md`.
- **Top processes widget.** The five busiest processes by CPU and by memory (name, PID, user, CPU, memory, state), loaded after the page and refreshed every 15 seconds while the tab is open. Stopping or killing a process stays on the Processes page, with its confirmation.
- **Website health widget (step 2 of Dashboard 2.0).** Every five minutes the scheduler asks each enabled website for its home page, on the server itself with the website's name in the Host header (new read-only agent action `sites.probe`; redirects are not followed, 8 sites at a time, 10 s timeout). The widget shows websites, online, offline, 5xx and 4xx counts, uptime over 24 hours, the five slowest websites with the average response time, the last success and failure, and which websites are failing now and since when. 401/403 count as online (the server answers). Nothing is shown as zero before the first check, an agent that may not open connections records nothing instead of a false "down", results are kept for 14 days, and **Check now** is limited to once a minute.
- **Security overview and SSL certificates widgets (step 3 of Dashboard 2.0).** *Security overview* shows the firewall, fail2ban, malware scanner, ModSecurity and brute force protection state, failed SSH sign-ins (today and over seven days), failed panel sign-ins in the last 24 hours, banned addresses, and how many findings the security audit has (high severity separately). *SSL certificates* shows certificates valid, expiring within your warning days and expired, whether automatic renewal runs, the five nearest expiries, and websites that serve HTTPS without a certificate for their name. A source that cannot be read shows N/A, never "all clear", and the widgets are only for people who may see Security or SSL.
- **Database, cache and web stack widgets (step 4 of Dashboard 2.0).** *Databases* shows MariaDB/MySQL (version, uptime, connections against the limit, slow queries, InnoDB cache hit ratio, temporary tables on disk, databases and size) and PostgreSQL (connections, statements waiting on locks, long-running statements, cache hit ratio). *Redis & Memcached* shows memory against the limit, hit ratio, clients, evictions and keys. *Nginx & PHP-FPM* shows whether Nginx runs and its configuration test passes, and for each PHP version your websites use, whether PHP-FPM runs and how often a pool ran out of workers, was busy or had a worker crash in the last 24 hours. The last comes from a new read-only agent action, `php.fpm_health`, which reads only the end of the PHP-FPM log. Values that cannot be measured say N/A; Nginx request rates are not shown because they need a status module NimVor does not enable.
- **Backup health, System updates, DNS & mail, Deployments and WordPress widgets (step 5 of Dashboard 2.0).** *Backup health* shows how many enabled websites have a completed backup in the last seven days (and names those without), the latest failure and its reason, schedules (and failing ones), copies kept off the server and encryption; it says plainly that test restores are not tracked. *System updates* shows updates waiting, security updates and whether a restart is needed. *DNS & mail* shows the nameserver and its zones, the mail services and the mail queue with deferred messages. *Deployments* shows the last seven days, any running now and the latest failure. *WordPress* shows installs with an out-of-date core, plugin and theme updates and open issues from the last scan. No new agent action; unreadable values show N/A.
- **Capacity forecast and Traffic widgets (step 6 of Dashboard 2.0).** *Capacity forecast* estimates when the fullest disk would be full and when memory would reach 95% at the current pace, and compares CPU and load with the week before. It needs about a week of measurements and a steady trend: with less it says how many days it has, and a scattered or falling series gets "no clear trend" or "not growing" instead of a date. *Traffic* shows network in and out over the last 24 hours (transferred, average and peak, estimated from the five-minute samples) and the five websites that sent the most this month. Requests per second and visitors are not collected, and the widget says so.
- **Alert center (step 7 of Dashboard 2.0).** A new *Alert center* widget shows open alerts by severity (critical, warning, information) with what was resolved in the last 24 hours, and lets an administrator **acknowledge** an alert (it stays open, shown dimmed and not counted) or **resolve** it by hand (if the problem is still there within a day it comes back as the same acknowledged alert, without a new notification). Both actions are recorded in the audit log. New alerts: a website that fails its health checks several times in a row (or answers slowly), a website with a backup schedule but no recent backup, security updates waiting, deferred mail, and the fullest disk forecast to fill soon. Every threshold is a setting under Settings → Monitoring (0 turns a rule off), and an alert whose source cannot be read stays open instead of being reported as resolved.

- **Charts on the dashboard.** A new *Performance history* widget draws CPU, memory (with swap), load (1, 5 and 15 minutes) and network traffic over the last hour, 6 hours, 24 hours or 7 days, with the live reading beside the chart and a tooltip with the exact values on hover. *Disk* now shows a donut per filesystem and the fullest disk over seven days, *Traffic* a network chart, *Databases* connections and statements per second, and two new widgets, *Website statistics* (active, disabled and suspended websites, HTTPS use, websites created per month) and *Service health* (running, stopped and failed services, and how many ran over time). The charts are drawn from what the monitor really recorded (no fake or back-filled history): swap, the 5- and 15-minute load, service availability and database activity are recorded from this release on (migration 0080), and a chart with too little history says so instead of drawing. No charting library is added. HTTP request trends are not collected, so none are shown.

### Changed

- **A tidier dashboard.** The widgets now share one grid that follows the width of the page (so it also adapts to the sidebar): rows are filled (eight wide + four narrow, then four small tiles) instead of leaving holes, a lone last card takes the full row on medium screens, and the phone layout is one column. Every widget has a compact header (title on the left; link, time of the measurement and refresh on the right) and no footer, key figures use one consistent style (big number, small muted label) instead of boxed or oversized tiles, tables inside widgets are compact with aligned numbers, and *Top processes* shows its CPU and memory tables side by side when there is room. The welcome strip and the CPU, memory, disk and load tiles are slightly more compact. Saved layouts keep their order and sizes; only the default order changed.

### Fixed

- **The Databases widget showed an error when PostgreSQL was installed.** It read PostgreSQL monitor fields that do not exist (`blks_hit`, a list of lock waits); it now uses the cache hit ratio per database and the number of lock waits the monitor really reports.
- The capacity forecast test no longer depends on the time of day it runs.

## [1.8.5] — 2026-11-21

Website pictures now work on a real server (1.8.4 let the browser be installed, but it could not take a picture yet). The browser's working folder is where the service that starts it can see it, a website with its own IP address is photographed at that address, a website that only answers on HTTP is no longer upgraded to HTTPS, and a failed picture says why. Nothing else changes.

### Fixed

- **A website without HTTPS got no picture.** Chrome upgrades `http://` to `https://` by itself, so a website that only answers on port 80 failed after its HTTPS try. The browser now opens each page exactly as asked.
- **A website with its own IP address got no picture ("connection refused").** The browser was pointed at this server's loopback address, where a website with its own address is not served (its Nginx `listen` names that address). The browser is now pointed at the website's own address first (then loopback), and the command gate allows only the loopback address or one of this server's own addresses.
- **A failed website picture now says why.** Each try (HTTPS, then HTTP) reports how the browser ended, why its picture file could not be used, and what is in its folder (name, owner, size), besides the browser's own last lines.
- **The browser never started when taking a website's picture.** The agent made the browser's working folder in its own private `/tmp`, which the system service that starts the browser (as the website's account) cannot see, so it failed at once with "exit status 1". The folder is now under `/run/nimvor-run`, where both see it.

## [1.8.4] — 2026-11-21

Fixes for the website pictures (the browser install, and where its button is) and for tall windows. This release also contains everything listed under 1.8.3 below: that version was tagged but never published, because one of its release tests (an SFTP login on Ubuntu 24.04) failed and the release workflow publishes only when every system passes. The test now retries as its SSH step already did.

### Fixed

- **Installing the browser for website pictures failed with "path is not managed by NimVor".** The agent's list of files it may write did not include Google Chrome's key and repository file. It does now, and a test checks the install's files against that list.
- **"Install the browser" could not be found.** The button for the website pictures was only on the card view, which administrators do not see by default. It now also shows above the table and on a website's own page.
- **Tall windows (such as PHP-FPM in the Websites list) cut off their Save button.** Windows that wrap their header, body and buttons in a form did not scroll inside themselves, so on a small screen the buttons were out of reach. Every window now keeps its title and buttons in view and scrolls only the middle.

## [1.8.3] — 2026-11-20 (tagged, never published; included in 1.8.4)

Dashboard widgets and a tile for every website page, pictures of each website's home page, Site health and Disk usage pages, a more complete full-server install, and several fixes (time zone, kernel settings after reboot, update flag, package index).

### Added

- **A picture of each website's home page on its card.** The first letter on a website's card (and on its page) is replaced by a picture of its home page, with a refresh icon that takes a new one without leaving the page. A headless browser opens the site's own address mapped to this server (no DNS or CDN involved) as the website's own account inside the same service sandbox used for its other commands, so a hostile page can do no more than the site's PHP already can; only a fixed command line is allowed (`execx` checks every flag, the one host and the private `/tmp` names). The picture is scaled to 640 px and kept as a small JPEG; the panel only remembers which websites have one. One picture per website every 30 seconds. The browser is Google Chrome from Google's own signed repository (the distributions ship Chromium as a snap, which cannot run in a service's sandbox); an administrator installs it with one button on the Websites page (about 300 MB; 64-bit Intel/AMD servers only). New agent actions `screenshot.status`, `screenshot.install`, `screenshot.capture` and `screenshot.get`.
- **Site health (Websites → Site health) and a dashboard widget.** One page lists every website with what needs attention, worst first: switched off, no HTTPS, no recent backup, malware found, old PHP, and email DNS records (MX, SPF, DKIM, DMARC) that are missing, duplicated, out of date or too permissive. Each problem links to where it is fixed, and missing email records of a zone hosted on this panel can be added with one button. The administrator dashboard shows a "Websites needing attention" card with the counts per kind. Domains whose DNS is hosted elsewhere (for example Cloudflare) are not checked, because their records cannot be read from the panel.
- **Disk usage page (Server → Disk usage).** The filesystems with their space and inode use, a scan of where the space goes (websites, mailboxes, NimVor backups, logs, databases, caches, temporary files), each website's size and share, and the largest files with a size limit you choose (10 MB to 1 GB). Files can be deleted in bulk from a website's folder, NimVor's backups, logs and temporary files (never from mailboxes, databases or system folders); active logs are emptied instead of removed so their service keeps writing. The panel only deletes files listed in the latest scan and the agent checks every path again (inside an allowed place, a regular file, no link leading out), and each removal is audited. New agent actions `disk.filesystems`, `disk.scan` (a background job) and `disk.remove`.
- **A full server is set up completely by the installer.** The *full* profile now also installs the helper tools (zip, unzip, acl, auditd, AWStats), applies the host name given with `--hostname`, installs and turns on webmail (Roundcube), the spam filter, sending on port 465 and greylisting, and turns on Anti-intrusion (website accounts logged and protected, the recommended programs blacklisted). The *web* profile gets the helper tools and Anti-intrusion. Each step leaves what is already set up alone, so running the setup again is safe.
- **New websites start with statistics and Anti-intrusion on.** AWStats is turned on where it is installed, and the website's account joins Anti-intrusion while that is switched on (email with DKIM was already added where the server hosts email).
- **The host name certificate is used at once.** When Let's Encrypt issues the certificate for the server's host name, the panel and the mail server switch to it; no need to press *Use* for each. A certificate chosen earlier for one of them stays.

### Changed

- **The dashboard shows widgets instead of the "Tools & settings" icon grid.** The grid repeated the sidebar and filled the page; the sidebar and Ctrl+K still reach every page, and the quick-actions strip stays. New widgets: **Needs attention** (Site health counts and expiring certificates), **Disk** (filesystems with a red bar when nearly full, and the biggest places from the latest Disk usage scan) and **Backups** (completed, failed in the last 7 days, running, last completed, websites without a recent backup).
- **"A NimVor update is available" stayed on after updating.** The answer is kept for six hours, so a server updated to the newest version kept showing the update button until the next refresh. The scheduler now notices that the installed version changed and checks again at its next run (within five minutes).
- **Measuring a website's disk usage showed "Job not found" in the task window.** The measurement ran and its result appeared, but the panel did not register the job it started, so the progress window could not follow it. It is registered now (also for the new Server → Disk usage scan, which opens the window too).

### Fixed

- **A website's dashboard did not show tiles for newer pages.** Pages added to the website menu later (Site health, Security, Malware scan, Traffic protection, IP, browser & URL lists, Country restrictions, Traffic report, Environment, Disk usage, Memcached, Cloudflare, the Node.js/Python runtime) were in the sidebar but had no tile. Every menu page now has a tile; the other themes already built theirs from the menu.
- **The System page showed the old time zone after it was changed.** It read Debian's `/etc/timezone`, which `timedatectl` does not update; it now reads `/etc/localtime` first (the Server settings tab already showed the right zone).
- **Kernel security settings went back after a restart.** Some services change a setting after the system applied its files (Ubuntu's apport sets `fs.suid_dumpable = 2`), so the recommended value was undone at every boot. A small unit, `nimvor-sysctl.service`, applies NimVor's saved settings once more after boot (installed by the installer and the upgrade).
- **Package index refresh failed when a repository changed its description (webmail and other installs).** `apt-get update` refuses, in unattended runs, a repository whose Label, Version, Suite or Codename changed. The Ondřej PHP PPA's label became "PPA for PHP (deprecated)", so installing webmail (and anything else that refreshes the index) stopped with "the package manager failed [UNKNOWN]". The agent now runs `apt-get update --allow-releaseinfo-change`. Signatures are still checked; only the descriptive release fields may change.
- **Website: the step-by-step guides did not appear after a deploy.** They had to be loaded into the blog by hand. They now load by themselves when the blog is first opened after a deploy (new or changed guides only; posts written or edited under Admin are never replaced).

## [1.8.2] — 2026-11-18

Visitors' own addresses behind Cloudflare, Nginx restarts from the panel that no longer end in "Failed to fetch", and the website's own Releases page and an updated Features page.

### Fixed

- **Restarting Nginx from the panel ended with "Failed to fetch".** The panel is served through Nginx, so restarting it cut the connection that was carrying the answer to the restart. The configuration is still tested first (and a bad one refused at once); the restart now follows the answer by two seconds, the panel says so, and the agent starts Nginx again if the restart fails. A reload (which keeps connections) is unchanged.

### Added

- **Visitor addresses behind Cloudflare (Server → Cloudflare).** Websites whose DNS is on Cloudflare with the orange cloud see every visitor at one of Cloudflare's addresses, so traffic limits, IP and country lists, the access log and PHP's `REMOTE_ADDR` treated visitors as a handful of proxies (all of them counted together). A new switch makes Nginx take the visitor's own address from the `CF-Connecting-IP` header, trusted only when the connection comes from one of Cloudflare's published networks (a built-in list, which *Update Cloudflare's networks* replaces with Cloudflare's current one). Written once at http level in `nimvor-00-realip.conf`, checked with `nginx -t` and rolled back if Nginx refuses it. Nginx accepts `real_ip_header` only once, so real_ip settings added by hand (or by another tool) conflict: the card lists them with their file and line before you press the switch, and the error names them if Nginx refuses. Networks wider than /8 (IPv4) or /16 (IPv6) are refused. New agent actions `realip.status` and `realip.set`.

- Website: the site's own **Releases** page (`/resources/releases`) instead of a link to GitHub's. It is written from `CHANGELOG.md` and the GitHub releases: the latest release with its downloads and highlights, a timeline of every version with what was added, changed, fixed and secured, a filter by version series, a page for each version (every change in full, downloads, an install command for that version, the code changes since the previous release) and the upcoming changes. The last good copy is kept when GitHub cannot be reached.

### Changed

- Website: the **Features** page covers what has been added since it was written (website protection, PostgreSQL and the database browsers, moving to NimVor from other panels and backups, DNS name server choice and DNSSEC, customer panel themes, page cache) and announces the latest release.
- Website: the footer reads "© Copyright <current year> NimVor" with "Powered by TPLix · Hosted on NimVor", and its Releases link goes to the new page.

## [1.8.1] — 2026-11-17

Importing backups from DirectAdmin, HestiaCP and VestaCP, a Videos section and step-by-step guides on the website, and fixes that make the AlmaLinux and Rocky test servers pass the whole real-host suite (1.8.0 never published because they did not).

### Added

- Website: **step-by-step guides** in the blog, with a screenshot of the panel for each step: accounts and websites, DNS,
  SSL and TLS, email, WordPress, backups, firewall, ModSecurity, Node.js and Python, cron jobs and workers, components,
  server management and moving accounts from another panel. Blog posts can now show pictures from the site's own
  `assets/blog` folder (nothing from other sites). The guides ship in `website/content/blog/` and are loaded with
  `bin/site blog:import` or Admin → Blog → Load the guides; posts written or edited by hand are never overwritten.
  Migration `0004_post_source` (with its SQL file for sites without a terminal).

- Website: a **Videos** section. Administrators add videos under Admin → Videos, either as a YouTube link (embedded with
  `youtube-nocookie.com`, the only frame host the Content-Security-Policy allows) or as an uploaded MP4/WebM with an
  optional cover picture (checked by content, stored outside the web root, served with range support). Public list by
  category at `/resources/videos`, one page per video, drafts, edit, hide and delete (which deletes the files), sitemap
  entries and a privacy-policy paragraph. Migration `0003_videos` (with its SQL file for sites without a terminal).

- Migration: backup archives of **DirectAdmin** (`user.RESELLER.USER.tar.gz`) and **HestiaCP / VestaCP**
  (`USER.DATE.tar`) can be imported like the cPanel `cpmove` file, without any SSH login. The panel that made the
  backup is recognised after unpacking; websites, databases, mailboxes, forwarders and cron jobs are described and
  copied by the same engine. Inner archives (Hestia's per-domain files and mail) are opened with the same path
  confinement. Experimental, tested on synthetic backups.

### Fixed

- **Spam filter (Email → Spam filter).** Turning it on now waits up to a minute for Rspamd to listen (it was 15 seconds), and when it still does not answer the message says whether the Rspamd service is running and shows the last lines of its log.
- **Mail configuration on SELinux servers.** Before configuring, NimVor restores the policy's SELinux labels on Postfix's and Dovecot's own folders, so Postfix can create its lock and queue files where a package left them with the wrong label.
- **Tests.** The AlmaLinux 9/10 and Rocky 9/10 test servers create and label Postfix's folders and Rspamd's service account before the services start, and the SSH migration real-host tests make sure the local sshd accepts password logins (and print its settings when a login is refused).

## [1.8.0] — 2026-11-16

Website protection grows: traffic limits, IP, browser and URL lists, country restrictions and a traffic report for every website, and Anti-Intrusion for the programs service and website accounts may run. Every change to the web server is checked with `nginx -t` and rolled back if Nginx refuses it.

### Added

- **Traffic report per website (Websites → Traffic report).** Requests per hour, refused or limited requests (403, 429, 444), the busiest and most refused addresses and URLs, browsers most refused, a country ranking and ModSecurity's latest events, for 24 hours, 3 or 7 days, with a Deny button for an address. New read-only agent action `webreport.site` (the website's own access log, query strings dropped).
- **Country restrictions per website (Websites → Country restrictions).** Refuse visitors from selected countries, or serve only visitors from them, using the DB-IP country database Brute Force Protection already keeps. The panel sends each country's ranges, the agent renders one Nginx `geo` variable per distinct country set in `nimvor-00-protect.conf`, checked with `nginx -t` and rolled back if refused. Private addresses and addresses allowed in the website's lists are always served; certificate renewal is never refused. New agent action `protect.countries`.
- **IP, browser and URL lists (Websites → IP, browser & URL lists; Security → Website Access Lists).** Allow and deny entries by address (single, network or range, IPv4 and IPv6), browser (User-Agent contains) and URL (path starts with), per website and server-wide, with a note, text import and export, and the answer to a refused visitor (403, 404 or no answer). An allow entry always wins; allowed addresses are never counted by traffic limits; certificate renewal is never refused. Rendered with Nginx `geo` and `map` in `nimvor-00-protect.conf`, checked with `nginx -t` and rolled back if refused. New agent actions `protect.access`, `protect.access_global`, `protect.access_global_status`.
- **Traffic limits per website (Websites → Traffic protection).** Rules of requests per second or minute from one address (optionally address plus browser) to a folder, an exact URL or the whole website, with a burst, above which Nginx answers 429, 503 or closes the connection. Rendered with Nginx's `limit_req` (one zone and key map per rule in `nimvor-00-protect.conf`), checked with `nginx -t` and rolled back if refused; certificate renewal is never limited. New agent action `protect.limits`.
- **Anti-intrusion (Security → Anti-Intrusion).** Choose service accounts (`www-data`, `mysql`, `redis`, …) and website accounts and, for each, turn on **Log** (every program it starts, and every refused start, recorded through the audit system and shown on a Program log tab) and **Protection** (a **blacklist** of programs the account may not run, enforced with an ACL entry on each program file; every other program keeps working, so protected sites do not break). A master switch, a program blacklist with a list of suggested tools (`nc`, `nmap`, `tcpdump`, `strace`, …) and an operation log complete it. Turning anything off removes exactly what NimVor added; package updates and agent restarts re-apply it. New agent actions `intrusion.status`, `intrusion.executions`, `intrusion.configure` and `intrusion.blacklist`; `auditd` and `acl` are offered as installable components. See the administration guide for what a blacklist does and does not stop.

### Fixed

- **A built agent binary was in the repository.** `agent/nimvor-agent` (27 MB) was committed with 1.7.0 by mistake; it is removed and ignored. Release builds are unchanged (`make build` writes `dist/`).
- **Flaky real-host tests.** The SFTP and shell tests now reload sshd themselves on systemd hosts (their cleanup removed the drop-in without a reload, leaving a stale configuration for the next test), wait for sshd to accept connections again, and also retry on `Permission denied (publickey,password)`. The installer end-to-end test waits for the cron job's last output line instead of a non-empty file. The WordPress update test and the migration SSH test retry a dropped download or login. The integrity test no longer runs the slow whole-system package verification twice (it could take 23 minutes on a slow runner and hit the 30-minute limit); the real-host job's timeouts have more headroom.

## [1.7.0] — 2026-11-12

Customer panel themes get their own structure. Each theme (Classic, Workspace, Simple, Compact) now has its own
layout, navigation, home page and website page instead of one layout in different colours. The tool pages and all
logic stay shared; NimVor Modern is unchanged.

### Changed

- **Classic theme (launcher-style).** A home built around the top-bar search (press `/` to focus it), collapsible
  colour-coded tool groups that remember whether they are open, and a right sidebar with General information,
  Hosting package (its limits) and Statistics. A website's own page (`/sites/<id>`) has the same arrangement.
- **Workspace theme (website-centric).** A dark navigation rail listing the websites, summary tiles, website cards
  with a colour preview and quick actions, and a website header with a tool tab strip. A website's page shows its
  tools as cards in groups with Resources and Website side panels.
- **Simple theme (minimal).** A coloured hero for the website, status cards (SSL, backups, databases) with direct
  actions, big quick-access tiles, usage rings and a floating tab bar on phones. A website's page is a friendly
  summary of the same.
- **Compact theme (dense).** A dark category menu, a strip with the account's limits, a dense websites table and
  accent-coloured tool groups. A website's page is an information table followed by filterable tool boxes.
- **Each theme gives the shared pages its own skin.** Files, databases, DNS, PHP and every other tool keep the same
  pages and logic, but their boxes, headings, controls and tables follow the theme: accent-edged titled boxes
  (Classic), roomy panels with pill buttons (Workspace), airy flat cards with large controls (Simple), dense square
  boxes with dark title bars (Compact).
- **Per-theme page headings and home widgets.** A theme can replace a shared component with its own markup
  (`themes/<theme>/components/<name>.php`, same data and logic). Every theme has its own page heading. The home page
  shows what needs attention (no HTTPS, no backup, a failed change, a suspension) as a panel (Workspace), a to-do
  list (Simple) or a strip (Compact).
- **Compact: favourite tools.** A star on a menu entry pins the tool to a Favourites block at the top of the menu
  (kept in the browser).

## [1.6.0] — 2026-11-11

### Added

- **Customer panel themes.** Hosting customers choose how their panel looks under *Account menu → Appearance*: NimVor Modern (unchanged, the default), **Classic** (tools grouped in a launcher grid with search), **Workspace** (sidebar, website cards, tool tabs), **Simple** (large shortcuts, tab bar on phones) and **Compact** (dense lists, account limits always visible), each with light/dark mode and an accent colour, a preview before saving and *Restore default*. Every theme is rendered by the same controllers and shows every tool the customer's role and plan allow; switching changes no website data. Administrators control it under *Settings → Customer panel themes* (which themes are offered, the default, whether customers may choose, default appearance, accent colours). Preferences are stored per user (migration `0074`); only the chosen theme's stylesheet is loaded. How to add a theme: `docs/development/themes.md`.

## [1.5.9] — 2026-11-11

### Added

- **Sending mail on port 465.** *Email → Port 465* (administrators) turns on a second mail submission service, SMTP over TLS from the first byte, for networks that block port 587. New agent action `mail.smtps_set` (checked with `postfix check`, reloaded, tried with a TLS connection, previous `master.cf` restored on failure; opens the port in the firewall); `mail.status` reports `smtps`. The Email page and a domain's mail app settings show port 465 when it is on.

### Changed

- **Security pages no longer carry other products' names.** *Security → Brute Force Protection* was titled "cPHulk Brute Force Protection" (menu, page, settings, messages, the header NimVor writes into its nftables file), and the firewall protection and countries help texts named CSF settings. They now describe what NimVor does in its own words. No behaviour changes.

## [1.5.8] — 2026-11-11

### Fixed

- **Webmail could not be turned on where the websites listen on the server's own address.** The webmail site (and the mail names' sites) asked Nginx to listen on every address on port 443. NimVor's websites hold the server's own address there, and Linux does not let a reload start the every-address listener (`bind() to 0.0.0.0:443 failed (98: Address already in use)` in Nginx's error log), so nothing answered, the sign-in check was refused and the set-up was rolled back ("The webmail sign-in page did not load"). These sites now listen on the same addresses as the other sites, and the check connects to one of them.

## [1.5.7] — 2026-11-11

### Fixed

- **Webmail could not be set to `webmail.<domain>`.** With a domain's mail names on, turning webmail on at that name was refused ("The website mail.<domain> already answers for webmail.<domain>"): NimVor's own mail-names Nginx file was counted as a website. It no longer is, and when webmail is on at `webmail.<domain>` itself the names' file leaves that name to webmail's own site.
- A failed webmail set-up now writes the reason to the agent log (it was only in the answer to the panel), so "The webmail sign-in page did not load" can be traced.

## [1.5.6] — 2026-11-11

### Fixed

- **Webmail on a domain's own name (webmail.<domain>) opened another website.** Nginx had no HTTPS block for the name unless webmail was already on when the mail names were turned on, so the request fell through to whichever site answers first on port 443 (always the case for `.dev` domains, which browsers force to HTTPS). The names the certificate covers now always answer on 443 (a short "nothing is served here" page while webmail is off), and turning webmail on or off rebuilds the names' Nginx file, so webmail appears at `webmail.<domain>` without turning the names off and on again.
- **SSL/TLS page: mail certificates show where they are used.** A domain's mail names certificate (and the certificate of the server's mail host) was listed as "unused" with a **Delete** button, because only Nginx's files were searched. Dovecot's and Postfix's files are read too: the certificate now shows e.g. `99-nimvor-names.conf, postfix sni_maps`, cannot be deleted while in use, and the delete refusal names the files.

## [1.5.5] — 2026-11-11

### Changed

- The advantages, disadvantages and notes on *DNS → Nameserver selection* are reworded in NimVor's own words.

### Fixed

- Choosing PowerDNS failed with "Could not connect to the SQLite database" when the package had not created its state folder yet; NimVor now creates it (owned by the pdns account) before making the DNSSEC database. On Debian and Ubuntu it also installs `pdns-backend-bind` (PowerDNS' BIND backend is a separate package there; without it PowerDNS rejects the `bind-config` setting).
- The opt-in VM matrix (and so the release workflow's publish step) failed on every image: the test VMs refused password logins, which the migration and terminal real-host tests use against the local sshd. The VMs now allow them.

## [1.5.4] — 2026-11-11

### Added
- **Nameserver selection page and DNSSEC in the panel.** *DNS → Nameserver selection* (administrators) lists PowerDNS, NSD, Knot DNS and BIND the way cPanel's page does — advantages, disadvantages, notes, and whether each is installed, running or in use — and switches the server to the one you choose as a background job (the agent installs it, checks the new configuration, and puts the previous nameserver back if the new one does not work out). The zone page gets a **DNSSEC** card for administrators: turn signing on, copy the DS record for the domain's registrar, or turn it off (NSD says it cannot sign). Choosing a nameserver asks to confirm the configuration change and, for signed zones, that their keys cannot move.
- **Nameserver selection and DNSSEC (agent).** The agent can serve NimVor's zones with **PowerDNS, NSD, Knot DNS or BIND** (the default), all from the same zone files, and sign zones (DNSSEC) with PowerDNS, Knot or BIND. New actions `dns.backends` (what each offers, what is installed and running), `dns.backend_select` (a job: installs the packages, writes and checks the new configuration, stops the previous nameserver, starts the new one, verifies every zone is served and puts the previous one back if anything fails) and `dns.dnssec_status` / `dns.dnssec_enable` / `dns.dnssec_disable` (the DS records for the registrar). Existing actions use the nameserver in use and each daemon's own checker. BIND servers are unchanged until another nameserver is chosen. Tried with the real daemons on Ubuntu 24.04; the Red Hat family's paths are not yet tried.
- Email: a domain can have **its own mail names**. New agent actions `mail.names_status`, `mail.names_enable` (job) and `mail.names_disable` give a hosted mail domain `mail.<domain>` (IMAP and SMTP) and `webmail.<domain>` with a Let's Encrypt certificate of their own, served by SNI in Dovecot (`local_name`) and Postfix (`tls_server_sni_maps`) and, when webmail is on, by Roundcube behind its own Nginx server block. The server's host name and certificate stay the default and the MX; a failed change is rolled back; certbot's deploy hook refreshes Postfix's combined key/chain file after each renewal. On the domain's page an administrator turns on *Mail names*: NimVor adds the two `A` records to the domain's DNS zone when it has one, gets the certificate, and then shows `mail.<domain>` as the IMAP/SMTP server and `webmail.<domain>` as the webmail address (the server's host name keeps working).
- **Quick settings from the Websites list (PHP-FPM).** The three-dot menu of a PHP website now has a **PHP-FPM** entry for administrators that opens a window with the website's PHP version, process manager and limits (children, memory, upload size, timeouts, requests per worker, spare servers, slow log). It saves in the background through the same validated, rolled-back path as the PHP settings page and shows refused values next to the field. 
- **Quick settings from the Websites list (Nginx).** The three-dot menu also has an **Nginx** entry for administrators: per-website read, send, request-body and keep-alive timeouts, the PHP response buffer, gzip on/off and level, a per-connection speed limit, and a short list of allowlisted extra directives (buffers, timeouts, gzip details; nothing that changes what is served or from where — `root`, `include`, `location`, variables and braces are refused by the panel and again by the agent). Empty fields keep the server-wide values. The configuration is tested with `nginx -t` before it is kept; if Nginx refuses it the website keeps its previous settings.
- **Environment variables per website (administrators and customers).** A new **Environment** page on every website (and an **Environment** entry in the Websites list's three-dot menu, as a window) lets the administrator or the website's owner set `NAME=value` pairs. They are stored encrypted, written by the agent as `env[NAME]` lines of the website's PHP-FPM pool (a file only root can read) so PHP sees them through `getenv()` and `$_SERVER`, and passed to the website's background workers (a worker's own variables win). Names are capital letters, digits and `_`; names the system needs (`PATH`, `LD_*`, `PHP*`, `HTTP_*`, `NIMVOR_*`, …) are refused, as are values with a single quote or a line break. If the agent refuses a change the previous variables are put back. Values never reach logs or the audit trail (only the names that were added, removed or changed). The PHP-FPM, Nginx and Environment windows are complete.
- Website migration: **import a cPanel backup archive.** Choose *cPanel backup archive (cpmove)* in the wizard, pick (or type the path of) a `cpmove-*.tar.gz` / `backup-*.tar.gz` that is on this server, and NimVor unpacks it and reads its websites, databases, mailboxes, forwarders, cron jobs, FTP accounts and DNS zones; the rest of the wizard (choose and map, check, run, report, forwarders/DNS/FTP/cron on request) is the same as for a live copy, with a local copy instead of SSH and no login. Unpacking is confined to a private folder of the agent (no absolute or `..` paths, links only inside it, no devices or hard links, no set-id bits, stops before the disk is full); the archive file is only read and the unpacked copy can be deleted from the report page. New agent actions `migrate.archive_list`, `migrate.archive_extract`, `migrate.archive_forget`. Written from cPanel's documented backup layout and tested on synthetic archives only (experimental).

## [1.5.3] — 2026-11-07

Website migration grows from three to sixteen sources and gains creation of destination databases and users, forwarders, DNS records, FTP accounts and cron jobs on request. All new sources are experimental and were tested on synthetic data only. The agent changes (new source readers and actions), so upgrade the panel and the agent together (`installer/upgrade.sh` does both).

### Changed
- Migration wizard, step 1: the source cards are compact and four to a row. The *Experimental* label is an info icon with a tooltip, and hovering a card (or focusing it with the keyboard) shows what the source reads and the **Use this source** button in a box above it.

### Added
- Website migration source: **NimVor to NimVor** (experimental) — another NimVor server is read from its own panel database (read-only): websites, database-to-site links, mailboxes, aliases, DNS records and cron jobs, so forwarders, DNS and cron can be imported like from other panels. FTP accounts are not read.

### Added
- Website migration: **create the destination databases for you.** Each source database can be sent to a new NimVor database and user (linked to the website that receives the files) instead of an existing one. They are created when the migration starts; the new credentials are shown once and not stored.

### Added
- Website migration source: **CentOS Web Panel (CWP)** (experimental) — users, domains, subdomains, databases, mailboxes and forwarders are read from CWP's own databases with read-only queries; synthetic-data tested only.

### Added
- Website migration: **cron jobs** are read from each account's crontab (cPanel, DirectAdmin, Vesta/Hestia, CyberPanel, ISPConfig, Froxlor) and can be created as NimVor cron jobs of the matching website. They are created switched off, because commands still name the old server's paths; panel housekeeping lines are skipped and duplicates are not added.
- Website migration gaps closed: **forwarders and aliases** are now read from Vesta/Hestia, DirectAdmin, ISPConfig, Froxlor and CyberPanel as well as cPanel; **DNS zone files** are read from DirectAdmin, Vesta/Hestia and ISPConfig as well as cPanel; **FTP accounts** of a cPanel source can be recreated as NimVor FTP accounts inside the matching website with new passwords shown once; the **site each database belongs to** is read for FASTPANEL, aaPanel and CloudPanel where the panel can say, and the old server-wide list remains when it cannot.

### Added
- Website migration: CyberPanel mailboxes are read from `e_users` and listed when their Maildir exists under `/home/vmail`; the ones that cannot be found are left out and counted in the warnings.

### Added
- Website migration: **Enhance (limited, experimental).** Lists each website folder `/var/www/<website-id>/public_html` by its id and the server's databases so their files and data can be copied; domain names, mailboxes and everything else are not read.

### Added
- Website migration: **eight more sources (all experimental)**: VestaCP, HestiaCP, CyberPanel, ISPConfig, Froxlor, CloudPanel, aaPanel and InterWorx. VestaCP/HestiaCP are read from the panel's own files, CyberPanel/ISPConfig/Froxlor from the panel's database with read-only queries, CloudPanel/aaPanel from their Nginx/Apache vhosts, InterWorx from its documented home folders. Written from each project's documented layout and tested on synthetic data only; a failing query is reported in the discovery warnings. Virtualmin/Webmin and Enhance stay listed as not available.

### Added
- Website migration: **FASTPANEL as a source (experimental).** Sites are read from `mogwai sites list` (columns found by header name) and their document roots copied; databases are listed for the whole server and mapped by you. Mailboxes, forwarders, DNS, FTP and cron are not read. Written from FASTPANEL's documentation of its CLI and tested on synthetic tables only.

### Added
- Website migration: **DirectAdmin as a source (experimental).** Users, domains, subdomains, databases and mailboxes are read from DirectAdmin's files over SSH and migrated like any other source. Written from the documented layout and tested on synthetic data only.

## [1.5.2] — 2026-11-07

Website migration gains Plesk (Linux) as an experimental source, DNS record import for cPanel sources and a printable report. The agent changes (new action `migrate.dns_zone`, Plesk adapter), so upgrade the panel and the agent together (`installer/upgrade.sh` does both).

### Added
- Website migration: a **printable report** page (print or save as PDF from the browser) next to the JSON report, with the plan, results, compatibility check, validation, rollback and what was not moved. The report's recommendations no longer say email and DNS are never moved.
- Website migration: **Plesk (Linux) as a source (experimental).** Subscriptions, domains, subdomains, databases and mailboxes are read from Plesk's own database with read-only queries over SSH and migrated like any other source. Written from the documented schema and tested on synthetic data only.
- Website migration: DNS records of a cPanel source's zones can be added to the NimVor zones of the same names from the selection step (new read-only agent action `migrate.dns_zone`). MX, TXT, CNAME, SRV and CAA records are added; address records (A, AAAA) are left out because they point at the old server; existing records are not duplicated. NimVor never changes DNS at a registrar or nameservers.

## [1.5.1] — 2026-11-06

Website migration now also copies email messages and can create cPanel forwarders. The agent changes (new mail tasks in the migration engine), so upgrade the panel and the agent together (`installer/upgrade.sh` does both).

### Added
- Website migration: email messages. Mailboxes of a cPanel or Linux source are copied (Maildir, rsync, checksum-verified) into the existing NimVor mailbox with the same address, with disk-space assessment, synchronisation, rollback (messages read or delivered since are kept) and validation. Passwords and quotas are not copied.
- Website migration: cPanel email forwarders can be created as NimVor aliases from the selection step (existing aliases and mailboxes are never overwritten).

## [1.5.0] — 2026-11-06

Website migration from another server (experimental), with rollback, validation, a DNS check and file synchronisation. The agent gains new actions and the command allowlist gains `ssh` and `rsync`, so upgrade the panel and the agent together (`installer/upgrade.sh` does both), and install `ssh` and `rsync` on the server if they are missing.

### Added
- **Migrations (phase 1): copy websites and MySQL/MariaDB databases from another server into NimVor.** A step-by-step wizard (administrators only): choose a source, connect over SSH after confirming the server's SSH host key, discover its accounts, websites, databases, mailboxes and cron jobs, choose and map them to existing NimVor websites and databases, run a compatibility check (critical / warning / info: disk, temporary space, PHP versions, database engine, tools on the source), run the migration in the agent with per-task status, retries, pause, cancel and continue (also after an agent restart), and download a JSON report. Files are pulled with rsync (changed files only, checksum-verified, never deleting, files given to the website's account, symlinks outside the site ignored); databases are dumped and imported with schema, data, character set, views, triggers, procedures and events, and checked by table count. A website that has files, or a database that has tables, is refused unless overwriting is allowed explicitly. Nothing is ever changed or deleted on the source. The source login is sent over a pinned-host-key SSH connection (a password goes through a one-shot askpass helper, never on a command line), is kept encrypted in the panel only while a migration is unfinished, and is erased when it completes or is cancelled; it is never logged, audited or written to the agent's state. **Every source is Experimental**: the custom Linux server path is proven against a real `sshd` and MariaDB, the cPanel discovery only on synthetic data. Plesk, CyberPanel, DirectAdmin and the other panels are listed as not available yet. Email, DNS, SSL, FTP, cron jobs and application configuration are not moved; rollback is available (below). See `docs/migration/website-migration.md`. Rollback undoes the migration's changes in this server: it removes only the files the migration created and that are still exactly as the copy left them (a file you changed or added stays), removes created folders only when empty, and empties a database only when you confirm, only if it was empty before the import and nothing was written to it since; overwritten files cannot be restored and the report says so. *Synchronise before switching DNS* copies again only the website files that changed on the source, keeps files that are newer on NimVor (`rsync --update`), deletes nothing, and asks for the login again; databases are deliberately not synchronised because a second import would drop newer data. A read-only DNS cut-over check shows where each migrated name points now (this server's resolver, Cloudflare, Google, Quad9) and whether that is this server's public address, so a change that is still spreading is visible; NimVor never changes DNS or nameservers for a migration. A validation pass (*Validate*) checks the document root, the files the copy created (present, owned by the website's account), database reachability and table counts, and requests each site by name from this server's own web server; it lists what it does not check (PHP, SSL, DNS) and is included in the report. New agent actions `migrate.*` (including `migrate.rollback`, `migrate.validate`, `migrate.sync` and `migrate.cutover_check`), and `ssh` and `rsync` join the agent's command allowlist, so upgrade the panel and the agent together.

## [1.4.2] — 2026-11-04

The PostgreSQL browser now uses dialogs, like the MySQL and MongoDB browsers, and its SQL editor runs every statement you write.

### Changed
- **PostgreSQL browser: every create and change form is now a dialog instead of a block that expands in the page.** Adding, changing and dropping columns; creating, renaming and rebuilding indexes; constraints; partitions; renaming, moving, commenting and duplicating a table; new tables; and sequences and routines all open a dialog with their fields filled in. Every dialog has *Show SQL*, which shows the exact statements that would run without running or auditing anything. Dropping something asks for its name (or the database name for a routine) to be typed back before the button works. Changing a column is now one dialog (name, type, nullability, default, comment) that runs only what you actually changed, with the rename last.
- **PostgreSQL SQL editor: all statements run by default.** The *Run all statements* box is ticked, so a script of several statements runs as written; untick it to run only the statement under the cursor. Explain still explains a single statement.

### Added
- Two preview endpoints back *Show SQL* (`/postgres/alter/preview`, `/postgres/sequences/preview`); they use the agent's existing dry-run support and write nothing.

## [1.4.1] — 2026-11-04

A fix for the PostgreSQL Structure tab in 1.4.0.

### Fixed
- **PostgreSQL browser: the Structure tab of any table with an ordinary index failed with a 500 error.** The agent leaves out a partial index's condition when an index is not partial, and the page read it without allowing for it being absent. The tests supplied the field in every case, which is why they did not catch it; a test now uses the agent's real shape.

## [1.4.0] — 2026-11-04

The database browsers (PostgreSQL, MySQL/MariaDB, MongoDB) gain an overview, bulk actions and structure management. The agent gains new actions, so upgrade the panel and the agent together (`installer/upgrade.sh` does both).

### Added
- **Database browsers: overview, bulk actions and structure management for PostgreSQL, MySQL/MariaDB and MongoDB.** Each browser opens on an *Overview* (size, object counts, versions, deployment role, connection details without a password) and an *Objects* list with per-object statistics, filters, sorting and paging. Several tables, views or collections can be selected and dropped, emptied, vacuumed/analyzed/optimized/checked, reindexed or validated at once (each object is done and reported on its own; dropping and emptying need the database name typed back; REPAIR is offered only for MySQL/MariaDB engines that support it, and PostgreSQL gets VACUUM/ANALYZE/REINDEX instead because it has no repair statement). PostgreSQL: create, rename, duplicate, comment and move tables; add, change, rename and drop columns; create (btree, hash, gist, gin, brin, spgist; unique, descending, partial, included, concurrent), rebuild, rename and drop indexes; add, validate, rename and drop primary-key, unique, check and foreign-key constraints; enable, disable and drop triggers; routines list with definitions and drop; sequences (create, alter, set value, restart, follow the column, drop); partitions (create, attach, detach). MySQL/MariaDB: table comment, engine, character set, row format, AUTO_INCREMENT, duplicate, index rename, structured CHECK constraints; routines, triggers and events (definitions, drop, enable/disable events); MariaDB sequences; partition management. MongoDB: capped, time-series and view creation, collection copy, delete-many, duplicate, structured update-many (`$set`, `$unset`, `$inc`, `$rename`), index usage and hide/unhide, `$jsonSchema` validation rules. Every change is a named agent action with validated and quoted identifiers; conditions and bounds are structured data, never SQL or JavaScript text; changes are audited without row values. Writing the body of a routine, trigger or event is code and stays on the SQL tab. See `docs/development/db-browsers-audit.md`.

### Fixed
- **MongoDB: a write rejected by the server could be reported as done, and some results were lost.** With the script sent on `mongosh`'s standard input, an uncaught error (a document that fails the collection's validation rules, a duplicate key) was printed with exit status 0, so the panel showed success; and the terminal control sequences and echoed prompt around the output broke reading of the result, so fields such as the number of documents deleted could silently be empty. The runner now treats printed errors as failures and reads exactly the first JSON value. Found by running the MongoDB browser against a real `mongod` for the first time (new `mongo-live` CI job).
- **The PostgreSQL SQL editor showed without its layout** (a bare line number and the placeholder text, no editor box, no colours, no completion list) on a panel that sends its normal Content-Security-Policy. The page had a `style` attribute on the editor's box, and the editor library adds its own styles as a `<style>` element; the policy (`style-src 'self'`) blocks both. The editor now runs in a shadow root, where its styles are applied as constructed stylesheets that the policy allows, so the policy stays as strict as before. The few other `style` attributes on the PostgreSQL pages (the column menu, the health page's connection bar, the backup schedule's number box) were blocked the same way and now use the stylesheet or `data-width`. The editor's syntax colours now follow the panel's light and dark theme (the library's own palette is unreadable on a dark background). A guard test keeps `style` attributes out of the PostgreSQL pages.

## [1.3.2] — 2026-11-04

PostgreSQL on every supported system, and a PostgreSQL browser that looks like the MySQL one.

### Changed
- **The PostgreSQL database browser now has the same layout as the MySQL one.** The table list with a filter on the left, the tab strip **Browse / Structure / Insert / SQL** on top (the SQL editor is a tab now, not a separate page), the same toolbar (column filter, search, pager, rows per page, **Insert row**, **Refresh**, **Export CSV**, **Columns**), grid and styling, in the same full-height page. It uses the same agent actions as before; nothing new touches the server. Rows are still edited and deleted from the grid, and a row is added on the Insert tab.

### Fixed
- **The PostgreSQL SQL editor stayed blank for any database that had a table.** The table and column names for completion were sent to the page with every list turned into an object, which made the editor's script loop until the browser stopped it. Empty databases were not affected.
- **PostgreSQL did not work on the RHEL family (AlmaLinux, Rocky Linux 9 and 10) or on PostgreSQL 14 and older (Ubuntu 22.04).** On the RHEL family `pg_hba.conf` answers `127.0.0.1` with `ident`, so NimVor's management role and every database user were refused (`Ident authentication failed`). When that is what stops NimVor's own login, one marked block is now added at the top of `pg_hba.conf` (the original is kept as `pg_hba.conf.nimvor-backup`, PostgreSQL is reloaded, the login is tried again and the file is put back if it still fails). On PostgreSQL 14 and older, creating a database failed with `must be owner of schema public`; the local server's `postgres` account now locks that schema down, and a registered remote server older than 15 is refused for new databases with a clear message. Ubuntu 24.04 and 26.04 were not affected. These two faults also kept the release tests from passing on those systems, so no GitHub release was published for 1.2.0 to 1.3.1.
- **`curl -fsSL https://nimvor.com/install | sudo bash` had nothing to answer it.** The website advertised the one-line installer but had no `/install` address, so the command failed on a fresh server. `https://nimvor.com/install` now redirects (302) to `installer/bootstrap.sh` in the repository, which fetches the newest release and runs the installer; `--version`, `--commit` and the other options work as documented. Deploy the website (`website/`) for it to take effect.

## [1.3.1] — 2026-11-03

Hotfix for the page cache.

### Fixed
- **Turning on a website's page cache made it answer with an Internal Server Error.** The cache folder was created inside `/var/cache/nimvor`, which on a real server is `0700`, so Nginx's account could not reach it. The cache now lives in its own folder, `/var/cache/nimvor-fastcgi` (owned by the web server's account, mode `0700`). Turn the page cache off and on again (or press Save on *Headers & cache*) to move a website to the new folder; the empty old `/var/cache/nimvor/fastcgi` can be removed.

## [1.3.0] — 2026-11-03

Faster pages: a page cache for PHP websites and Brotli compression.

### Added
- **Brotli compression, on by default.** A *Brotli compression* switch on Server → Nginx → Tuning (on by default) and a per-website switch on *Headers & cache → Cache rules* (on by default; turn it off for a website that has a problem with it). Browsers that support Brotli get it, the others still get gzip. It takes effect while the Nginx Brotli module is installed (Packages → “Brotli compression for Nginx”); without the module nothing about Brotli is written, so Nginx stays valid, and the page says it is not active yet. Tested against a real Nginx with the real module, including one website opting out while another keeps Brotli. Also: a refused or rolled-back Nginx tuning change no longer leaves the panel's stored settings showing the new values.
- **Page cache for PHP websites.** On a website's *Headers & cache → Cache rules* tab, Nginx can keep finished pages and serve them without running PHP (`fastcgi_cache`), for 1 minute to 1 day, with an **Empty the page cache** button. Only plain public pages are cached: sign-in, administration, accounts, carts, checkouts and API paths, requests with an `Authorization` header or a session or sign-in cookie, non-GET requests, addresses with a query string or `%`-encoded characters, and responses that set a cookie or are marked private are never stored, and the server's security headers are kept on cached pages. Each website has its own cache folder and zone (256 MB, owned by the web server's account) and the host name is part of the key. New agent action `sites.page_cache_purge`; the policy is part of `sites.apply` (`cache.page_cache`). Tested against a real Nginx. Browser cache headers (static-file expiry, page Cache-Control) already existed on the same tab.

## [1.2.1] — 2026-11-03

Hotfix for PostgreSQL's set-up.

### Fixed
- **Installing or adopting PostgreSQL made every panel page fail with a 500.** Saving the provisioning credentials re-applied mode `0700` and owner `root` to `/etc/nimvor`, which also holds the panel's own configuration and is `0750 root:nimvor` so the panel's account can read it. The panel then could not read its configuration, so every page failed before it could write a log line, and its scheduler stopped. Customer websites, mail and DNS were not affected. The same pattern was in MongoDB's admin-password step. Existing folders are now left exactly as they are (new agent helper `EnsureDir`; a regression test covers it). **If you installed or adopted PostgreSQL on 1.2.0 and the panel shows 500 errors**, run `sudo chown root:nimvor /etc/nimvor && sudo chmod 0750 /etc/nimvor`; nothing else is needed.

## [1.2.0] — 2026-11-03

PostgreSQL: a full database manager, for the server NimVor installs and for servers it only connects to.

### Security
- **PostgreSQL table browser: a customer's own code could act as NimVor's management role.** The browser ran as the management role with `SET ROLE <owner>`; a session can `RESET ROLE` back to its login, so a trigger or function a customer created in their own database (and ran by editing a row in the browser) could alter other customers' database users. Customer SQL now runs only through dedicated accounts, one set per database (a member of the database owner, or a read-only group), whose login has no powers beyond the owner's. A regression test plants such a trigger and checks it cannot alter users, create roles or databases. Affects only servers that updated from `main` after the table browser was merged and used the browser; there is no tagged release with it.

### Added
- **PostgreSQL (first phases).** A PostgreSQL page in the Hosting menu: install or adopt the server, start/stop/restart it, and create, secure and delete databases and users. Customers manage their own (names prefixed with their user name, counted by the "SQL databases" plan limit); administrators also see databases NimVor did not create. Each database can only be entered by its owner and by users given access (read only, read and write, or full), also for tables created later; PUBLIC is stripped of access and users cannot create databases or users. NimVor manages the server with a non-superuser role whose credentials stay in a root-only file. New agent actions `pg.*` (documented under Administration → PostgreSQL), new permission `postgres.manage`, new tables `pg_servers`, `pg_roles`, `pg_databases`, `pg_grants`. Tested against a real PostgreSQL cluster, including that one customer cannot reach another's database.
- **PostgreSQL table browser.** Open a database's tables and rows from the PostgreSQL page: pages, sorting, search, a column filter, column visibility, the table structure, CSV export, and adding, editing and deleting rows where the table has a primary key (views and tables without a key are browse-only). It runs as the database owner in a read-only transaction for reads, never as the management role. New agent actions `pg.tables`, `pg.table_structure`, `pg.browse`, `pg.row_insert`, `pg.row_update`, `pg.row_delete`.
- **PostgreSQL SQL editor.** A SQL editor per database (CodeMirror 6 with completion from the database's tables, formatting, Ctrl+Enter, EXPLAIN / EXPLAIN ANALYZE, cancel, row and time limits, tabbed results with paging and CSV export, recent statements and a server-side history). Read only mode is enforced by PostgreSQL itself (a read-only account); read and write mode needs `databases.manage`, runs as the database owner, asks before destructive statements and is audited. History and audit store only the shape of a statement (literals and numbers replaced by `?`), never values. New agent actions `pg.schema_map`, `pg.query`, `pg.query_cancel`; new table `pg_query_history`; the editor bundle is built by `scripts/build-sql-editor.sh` (CodeMirror and sql-formatter, MIT).
- **PostgreSQL backups and health.** Per database: back up now, restore, delete, and automatic daily or weekly backups that keep the newest N. Archives are `pg_dump` custom-format files with a SHA-256 checksum; a restore verifies the checksum, takes a safety backup of the current state first, replaces the database's objects and keeps the access given to other users. Backups and restores run as the database's own account acting as its owner, never as the management role. Administrators get a **Health** page (version, uptime, connections, per-database size, commits, cache hit ratio, deadlocks, lock waits and statements running over 30 seconds; the statement text is never shown). New agent actions `pg.backup_create`, `pg.backup_list`, `pg.backup_delete`, `pg.backup_prune`, `pg.backup_restore`, `pg.monitor`; new table `pg_backup_schedules`; `pg_dump` and `pg_restore` join the agent's allowlisted programs.
- **Remote PostgreSQL servers.** Administrators (`postgres.manage`) can register a PostgreSQL server NimVor does not run: host, port, a management user (CREATEDB and CREATEROLE, not a superuser), TLS mode (`require`, `verify-ca` or `verify-full`; unencrypted modes are refused) and an optional CA certificate. The connection is tested before anything is saved; the password is stored encrypted and never shown again. Loopback, link-local (including cloud metadata) and reserved addresses are refused. Administrators can then create databases and users on that server, and browsing, the SQL editor, backups (also scheduled) and the Health page work on it exactly as on the local one. Customers always use the local server. Each registered server keeps its backups in its own folder so two servers with a database of the same name never share archives. Audit entries `postgres.server_register`, `postgres.server_test`, `postgres.server_remove`.
- The agent gains its first third-party dependency, the pgx PostgreSQL driver, committed under `agent/vendor/` so servers can still build it offline.

## [1.1.4] — 2026-11-02

The file editor and the email DNS check.

### Changed
- **File Manager: double-clicking a file (or Edit) opens the editor in a new browser tab**, so the folder you were in stays where it is.
- **Email authentication check explains a mismatch with your DNS zone.** The check asks the public DNS. When a record is missing or wrong there but this server's own name server has the right one, the result now says so (the domain's name servers at the registrar do not point here yet, or resolvers still cache the old answer) instead of leaving you to wonder why records that are in the zone "fail".

### Fixed
- **File editor: Tab with several lines selected replaced them with a tab character.** Tab now indents every selected line and Shift+Tab outdents them.
- **File editor: undo and redo (Ctrl+Z, Ctrl+Y, Ctrl+Shift+Z) did nothing after loading or indenting**, because changing the text from script empties the browser's own history. The editor keeps its own undo history now.
- **File editor: Ctrl+S could open the browser's "Save page" dialog.** The shortcut is caught before anything else sees it (and works with Cmd+S); the footer lists the keys.

## [1.1.3] — 2026-11-02

Fix for 1.1.2 on Ubuntu 24.04: email.

### Fixed
- **Hosting email, the spam filter, webmail and greylisting failed on Ubuntu 24.04 with "The mail server did not reload; the previous settings were restored. postsuper: fatal: setuid(114): Operation not permitted".** 1.1.1 fixed `postfix check` only; `postfix reload` (and `start` and `flush`) switch to the postfix user in the same way, so they now also run as root in a transient unit without `NoNewPrivileges`, the way `sudo postfix reload` would. Nothing else about Postfix commands changes.

## [1.1.2] — 2026-11-02

Fixes and defaults found testing 1.1.1 on Ubuntu 24.04.

### Fixed
- **A website's Databases page listed the database users of the customer's other websites.** Database users were only tied to the customer, so every website of the same customer showed all of them. A user created for a website (or for its database) now belongs to that website, and the website's page lists only the users that belong to it or are allowed on its databases; the customer's own overview still lists all of theirs, and other customers never saw any (covered by a test). Existing users that are allowed on the databases of exactly one website are assigned to it by an upgrade step.

### Fixed
- **Email set-up failed on Ubuntu 24.04 with `postsuper: fatal: setuid(114): Operation not permitted`.** `postfix check` switches to the postfix user, which a service with `NoNewPrivileges=yes` can never do there (not even in a unit of its own). That one command now runs as root in a transient systemd unit without `NoNewPrivileges`, the way `sudo postfix check` would, like a package transaction; nothing else changes.
- **Setup wizard: "extensions: ioncube is not an extension NimVor manages".** The ionCube Loader is set up per PHP version from its own page, so a selection that lists it (as the wizard's does from what is installed) is accepted and leaves it alone.
- **Changing the SSH port on Ubuntu 22.10 and later left SSH unreachable.** There sshd is started by `ssh.socket`, which decides the port, so the new port never answered. The socket now gets the port (a drop-in), is restarted and checked, and an unconfirmed change puts the old port back.
- **Services page: SSH can be reloaded and restarted** (its configuration is tested first). It still cannot be stopped from the panel.
- **Nginx tuning failed with "The tuning made the Nginx configuration invalid".** Nginx refuses a directive set twice in the http block, and Debian and Ubuntu's own `nginx.conf` already sets `gzip on;`. The tuning now comments out the lines of the http block it manages in the same change, and the real `nginx -t` output is shown when a tuning is refused.
- **A zone whose name servers are inside it (ns1.example.com for example.com) could not be created**: `named-checkzone` refused it with "NS has no address records", which also stopped the zone a new website gets. The zone now gets address records for those name servers (the "Default IPv4" setting, or else the server's public address).
- **The IP address pool is filled when the IP addresses page (or a website's Advanced page) is first opened**, so "Rebuild pool" no longer has to be pressed after an installation.
- **Setup wizard: "PHP versions and extensions - Failed - confirm the removals".** Removals the wizard's selection implies are accepted, so the step finishes (with a note of what was left alone).
- **Every new website gets its IP addresses and DNS records automatically**: bound to the pool's default IPv4/IPv6 addresses, with their A and AAAA records in its zone.
- **"Repair permissions" no longer flags a new website's log files** (`access.log`, `error.log`, `php-slow.log`), which the web server and PHP-FPM legitimately own.
- **A new website's firewall starts as "On (block attacks)"** (ModSecurity) wherever it XX

### Added
- **Settings: "Deleted websites and mailboxes: keep them (days)"** (default 30; 0 keeps them). Files kept in the server's trash when a website/account or mailbox is deleted are deleted for good after that many days (daily, by the scheduler; new agent action `files.deleted_trash_purge`, confined to the trash folders and judged by the time in each entry's name).
- **Settings: "Backups made by users: delete after (days)"** (default 0 = keep). Backups started by hand (not by a schedule) are deleted that many days after they were made.

### Changed
- The PHP Manager page now tells you where the ionCube Loader is switched on (it is set up per PHP version, so it is on each version's own Extensions tab) and links to every installed version.

## [1.1.1] — 2026-10-29

Fixes for 1.1.0.

### Fixed
- **ionCube Loader install failed with "The Loader must appear as the first entry in the php.ini file".** The check that PHP can load the loader now runs PHP without its other configuration files, so the loader is the first Zend extension (as ionCube requires), and after the loader is switched on PHP is asked again with the real configuration; if anything else loads before it, everything is undone with a clear message.
- `installer/update.sh` no longer fails with "no such ref was fetched" on a checkout that tracks a branch which has been removed upstream (for example after the default branch was renamed): it switches to the remote's current default branch and updates from there.

### Website
The website (`website/`) is deployed on its own and is not part of the release archive.
- **The NimVor palette is used throughout** (blue `#3B82F6` and `#60A5FA` for page bands and buttons, orange `#EA6113` for calls to action, sand `#FFE3B3` for soft sections and the tagline, green `#30B155` for ticks and status), and sections ease in as they are scrolled to, with a gentle entrance for page headings, card and button hover effects. Motion is switched off for visitors who ask for reduced motion.

## [1.1.0] — 2026-10-29

PHP management, and the project website.

### Added
- **Update PHP from the PHP page.** Each installed version's card shows pending updates of its own packages (marked as security updates where the OS says so) with an **Update PHP x.y** button, and a **Check for updates** button refreshes the package index. The agent upgrades only that version's packages, tests PHP-FPM and reloads it. New agent actions `php.updates` and `php.update`.
- **ionCube Loader** in the PHP Manager (per PHP version, Extensions tab): downloaded from ionCube's own host, only that version's loader is extracted, PHP must load it before it is kept, and PHP-FPM must accept it or everything is undone. Switch on/off and remove work like other extensions. New agent actions `php.ioncube_install` / `php.ioncube_remove`.
- **Anonymous install statistics.** The installer and upgrader send one small report (random id, version, system name and version, processor type) to nimvor.com, shown at `/resources/stats` and on the home page. No host name or address is sent. The report is part of installing; it is not sent with `--dry-run` or in CI, and it never makes an installation fail.

### Changed
- **New logo** (the NimVor badger mark, without the name, which is written as text next to it) in the panel sign-in page, sidebar and top bar and on the website, with a light and a dark version, favicon and touch icon. The website now uses the NimVor palette: blue `#3B82F6` / `#60A5FA`, orange `#EA6113`, sand `#FFE3B3` and green `#30B155`.

### Website
The website (`website/`) is deployed on its own and is not part of the release archive. Upgrading its database: import `website/database/sql/0002_docs_problems_stats.sql` (or run `bin/site migrate`).
- **Features page lists everything the panel does** (PHP Manager, WordPress and applications, monitoring and health, server management, ModSecurity, MongoDB, Cloudflare and more).
- **The install page is laid out in steps** (before you start, build your command with the command and its options side by side, after the install, reference tables) instead of one long column.
- **Tagline** "Your server. Your sites. Your rules." with a short animation above the footer; the footer now reads "A product of WhaSys" and links to whasys.com. The old project name is no longer mentioned on the site.
- **Website: documentation inside the site.** The repository's docs, contributing guide, code of conduct, security policy and changelog are fetched from GitHub and shown at `/docs` in the site's design: sidebar by topic, "On this page" list, search, previous/next, copy buttons, and links that stay on the site. The Community cards open these pages instead of GitHub.
- **Website: problems board** (`/resources/problems`): the project's issues sorted into reported, in progress and resolved, with the report button going to GitHub.
- **Website: sponsors from GitHub Sponsors** plus the ones added by an administrator (needs a GitHub token for the sync).
- **Website: an Install page** (`/get-started`) with its own title for search engines and a command builder: choose the profile, PHP versions, host name, administrator and options, and copy the exact installer command. Inputs are checked against the installer's own patterns before they reach the command.
- **Product tour video** in the home page section "Everything in its place.": a six-minute silent tour with captions, from the install command to a first website (setup wizard, hosting plan, customer and site, WordPress, backups, security), recorded on a demo server.

## [1.0.0] — 2026-10-28

General availability. Everything since 1.0.0-rc1:

### Added
- **`sudo nimvor …`**: a short command for the panel's command-line tool (`sudo nimvor user:password admin`, `reset-password`, `reset-2fa`, `doctor`, `help`), installed by the installer and `upgrade.sh`, removed by the uninstaller.

### Changed
- Removed the obsolete PHP-to-Go migration planning pages from `docs/migration/` (the panel stays PHP). The server migration guide and its inventory script remain.
- **Deleting a website removes everything that belongs to it**: its databases and the database users only they used, its email domain with all mailboxes and aliases, plus the cron jobs, workers and statistics it already removed. The system user stays unless the option is ticked. If one removal fails the website is left in place.

### Fixed
- The `website/` folder is no longer part of the release archives (`.gitattributes`): it has its own deployment.
- The release workflow now creates the release as a draft, uploads the archives and `SHA256SUMS`, checks they are attached and only then publishes, so it also works when the repository publishes immutable releases (whose files cannot be added afterwards).
- A customer's websites run as **one system account named after their own login** (nv100), not after each domain: it is created with the first website and reused by every later one, also after all were removed. Adding a website again no longer fails with “The system user … already exists”; if a name the panel derived already exists on the server (left from an earlier website), the next free number is used.
- Adding a website a customer had removed no longer fails with “Please correct the highlighted fields” and nothing highlighted: errors on fields the page does not show are now listed, and a derived account name that is reserved (a domain such as nimvor.com gives “nimvor”) or already used by another account gets a number.

### Added
- **App installer foundation**: every application has a validated manifest (runtime, database, source and integrity
  policy, service, health check, backup/upgrade/uninstall strategies, licence, compatibility) that selects one of a fixed
  set of trusted installation strategies and downloads only from trusted hosts; a catalog status
  (draft, testing, enabled, deprecated, disabled); a read-only dry run ("Review what it will do"); at most one running
  installation per website folder (no second database or job on a repeated request); the installed version and the
  outcome of every installation are recorded and audited.
- **Native applications** (Gitea, Django, FastAPI), installed as services under the website's account behind its reverse
  proxy, each proven by a real installation on a disposable server and offered to administrators first
  (status *testing*). Gitea is a checksum-verified binary (two published checksums must agree); Django and FastAPI get a
  virtual environment with pinned packages. WordPress plus a plugin is now labelled as an extension.

### Changed
- **App installer downloads fixed** (found by the new CI download check): PrestaShop, OpenCart, Joomla and Invoice
  Ninja are now fetched from the latest GitHub release asset (their file names carry the version, so a fixed
  address returned 404/500); the download limit is 512 MB (Nextcloud is larger than the old 200 MB); downloads send
  a browser-like User-Agent.
- **Redirects are managed one by one** on a new *Redirects* page (a tile on the website overview and a menu entry):
  a table of the website's redirects, an *Add redirect* window (type permanent 301 or temporary 302, the address,
  where it goes) and *Delete* for each. Loops, duplicates and unsafe values are refused, and a change the agent
  refuses is undone. The redirects text area is gone from Settings.
- **PHP settings has its own page** (*PHP settings* tile and menu entry): the PHP version, process limits and
  security profile, and the website's own php.ini directives. The *PHP settings* and *Additional PHP directives*
  sections and the PHP version are removed from the Settings page (a new website still chooses its PHP version when
  it is created).
- **Customers can no longer enable or disable a website, and cannot delete a disabled one.** The enable/disable
  controls are gone from the customer's website pages and list, and the endpoint (page and API) refuses them; only
  administrators and resellers switch websites. When an administrator disables a website, its owner sees a message at
  the top of the website's overview, the Delete option is hidden, and deleting is refused by the panel and the API
  (also for a suspended account). Enabled websites can still be deleted by their owner, with the typed confirmation.

### Added
- **Security headers and cache rules per website** (website → *Headers & cache*) — owners choose framing protection
  (X-Frame-Options and CSP `frame-ancestors`), a validated Content Security Policy with report-only mode,
  Referrer-Policy, Permissions-Policy (presets or validated directives) and HSTS (only for websites with working
  HTTPS), and browser-cache rules: static-asset lifetime, a policy for dynamic pages and extra never-cache paths.
  Sign-in/administration paths, accounts, carts, API endpoints, authenticated requests, session cookies, responses that
  set cookies and non-GET requests are never cached publicly, whatever is chosen. No Nginx directive is exposed; the
  agent renders the configuration, validates it with `nginx -t` and keeps the last good file on failure. Includes
  *Restore defaults*, a migration (`web_policy`), docs, panel and agent tests, and a real-nginx test.
- **WordPress-based apps and more** — Tutor LMS, LearnPress and LifterLMS (Education), bbPress (Forums), BuddyPress,
  Easy Digital Downloads (E-Commerce), WP Statistics and Koko Analytics (Analytics), Download Monitor (Files), plus
  Piwigo and Mautic. The plugin apps are WordPress plus an allowlisted wordpress.org plugin, like WooCommerce.
- **Frameworks and more apps** — Symfony, CodeIgniter 4, Yii 2, CakePHP and Slim starters (Composer, no database created),
  Kirby and Craft CMS, Invoice Ninja and FacturaScripts.
- **More apps in the app installer** — Backdrop CMS, ProcessWire and Bludit (Blogs & CMS), Dolibarr ERP & CRM (new
  *Business, CRM & ERP* category) and Akaunting (new *Finance & Invoicing* category), plus Flarum, TYPO3,
  Concrete CMS, Bagisto and Shopware Community Edition, which are installed with Composer (as the website's account,
  with the website's PHP version) and served from `<folder>/public`. WooCommerce is WordPress plus the WooCommerce
  plugin (downloaded from wordpress.org, from an allowlist of plugins in the agent) and is recorded as a WordPress
  install, so the WordPress tools apply to it. They install like the other
  staged apps and can be hidden or disabled under Administration → Application Manager.

### Changed
- **Email → Greylisting uses tabs** — Settings, Trusted hosts and Common mail providers — that switch in the page
  without reloading; saving returns to the tab you were on.
- **Resource limits is under Administration** (next to Bandwidth Limits) instead of Server.
- **Email → Server settings (`/mail/admin/server`) uses tabs** — Services, Postfix, Dovecot and Mail log — that switch
  in the page without reloading; "Check and apply" saves the Postfix and Dovecot settings together from either tab.
- **One name, everywhere.** The product, the licence holder (MIT, NimVor) and the repository
  (github.com/NimVor/nimvor; Go module `github.com/NimVor/nimvor/agent`) use the new name, and so does everything on
  the server: the `nimvor` system user and group, `/opt/nimvor`, `/etc/nimvor`, `/var/lib/nimvor`, `/var/log/nimvor`,
  `/var/backups/nimvor`, the `nimvor-agent`, `nimvor-panel` and `nimvor-scheduler` units (and every other unit,
  nftables table, group, Nginx/PHP-FPM file name and `.nimvor-*` folder the agent creates), `bin/nimvor`, the
  `NIMVOR_*` environment variables, the `X-NimVor-*` headers, the `nimvor.*` agent actions, the cookie and session
  names, and the markers in host configuration files ("Managed by NimVor"). The panel has a new "N" logo and default
  name. No compatibility with the old names was kept: a server that still runs an install under the old name must be migrated
  (docs/migration/), and the installer refuses to run on it until then. Backups made under the old
  name fail NimVor's integrity check (the key-derivation label changed); take new ones. Signed-in sessions and
  passkeys do not carry over.

### Added
- **One-line installer: `curl -fsSL https://nimvor.com/install | sudo bash`.** `installer/bootstrap.sh` (the script
  nimvor.com serves) fetches the source from github.com/NimVor/nimvor into `/usr/local/src/nimvor` and runs the
  installer; `--version`, `--branch`, `--commit`, `--source` (mirror), `--dir` and `--fetch-only` choose what is
  fetched, and it refuses to run on a checkout with local changes or the wrong commit.
- **Recommended security settings are on after the server setup, and switchable from the Security overview.** A new
  setup step turns on (once) weekly malware scans with quarantine, all five fail2ban jails (now including
  `nginx-limit-req`), compiler access for root only, SMTP restrictions, the cloud-metadata block, cPHulk with its
  recommended limits, shell fork bomb protection and traceroute disabled for users. Security → Overview has a new
  **Security settings** table with an Enable/Disable button for each of them, plus ModSecurity (with a link to install
  it when its Nginx connector is missing).
- **Runtimes: pick versions from a list.** Server → Runtimes now lists the stable Node.js versions (the newest of each
  recent LTS line, plus Current) and the stable Python versions as checkboxes; tick the ones to install instead of
  typing an exact version. Python can now be installed here too, from python-build-standalone prebuilt CPython
  releases. Every download is verified against its published SHA-256 before it is unpacked. New agent action
  `runtime.available`; `runtime.install` accepts `kind: python`.

### Fixed
- **The website dashboard's "Site access" tile did nothing useful** (it only jumped to the FTP page). It now opens a
  Site access page: password-protect the whole website or a folder of it with HTTP basic authentication (a user name and
  password that visitors enter in the browser's sign-in prompt). The agent writes the Nginx rule and keeps only a
  SHA-512 crypt hash; protected addresses can be changed or turned off from the same page. New feature switch "Site
  access" in the Feature Manager (on in the default "Hosting" lists).
- **File integrity checks of package-owned files silently found nothing on a normal server.** `dpkg --verify` /
  `rpm -Va` read every file of every installed package, which takes minutes; the agent's default 15 second command
  timeout cut it off, and the check "never fails the scan", so Security → File integrity reported no drift. The
  verification now has its own 15 minute limit. (Found by the real-host CI test.)
- **The default "Hosting" feature lists left newer features off.** The server setup's feature lists predate Addon
  domains, Cloudflare, the site firewall, Memcached, MongoDB, Node.js, Python, site health, site security and the
  "Create PHP / static sites" switches, so accounts on the default plans could not use them. They are now on in
  "Hosting" and "Hosting with SSH" (SSH stays off in "Hosting").
- **Security → Hulk: the search boxes did nothing and the country list had no select-all.** Table rows were not
  marked for the page's filter, so searching countries or failed logins never hid anything (and neither list was
  paged). Rows are now searchable and paged, and the country table has a header checkbox that ticks or unticks the
  visible countries.
- **The scheduler stopped at the WordPress vulnerability check** ("no such column: w.account_suspended"), so it never
  finished a run, never recorded that it had run, and the health page kept warning that it had never run. The query
  now computes the suspension from the owner.

### Fixed
- **"Scheduler has never run" after installing.** The scheduler timer fired only 2 minutes after boot and then every 5
  minutes after a previous run, so on a server that was already up it never started until the next reboot. It now also
  starts one minute after the timer is enabled.

### Fixed
- **The old host name kept showing in the header and the System tab after a change.** The agent runs in its own host-name
  namespace (`ProtectHostname=yes`), so it kept reporting the name from when it started. It now reads `/etc/hostname`.

### Fixed
- **Setup wizard: the FTP server step failed** with "pure-ftpd.service is running and uses the FTP port". Installing the
  pure-ftpd package starts its own default service, which the step took for another FTP server. The setup now lets
  the agent replace that default service when it has no virtual accounts; any other running FTP server still needs
  confirmation.

### Changed
- **Back to the PHP panel with the Go agent.** The repository is restored to the PHP 8.3 panel (`panel/`) plus the Go
  agent (`agent/`), as in the 1.0.0-rc1 backup. The experimental Go-only panel (`server/`) was removed from the tree;
  it remains in the git history (last commit with it: `884c341`).

### Fixed
- **MongoDB was unreachable from the customer panel.** A website's customer
  dashboard is a fixed tile grid, and it had no MongoDB tile (only MySQL), so
  a hosting customer had no way in even though the menu, routes and
  permissions existed. Added a MongoDB tile and quick-search entries, gated
  exactly like the others (shown only when the customer's plan includes the
  MongoDB feature and they hold the permission); when the plan excludes it the
  tile is hidden and the routes return 403, and another customer's database
  stays 404. Also fixed a latent fatal: the Mongo export helper had been added
  as `Controller::download()`, clashing with `FilesController::download()` and
  breaking the File Manager download whenever that controller loaded; the
  Mongo helper is now `downloadExport()`.

### Added
- **Remote MongoDB servers (Remote DB / Get DB from server).** The MongoDB
  manager gained a Remote servers tab to save connections to other MongoDB
  servers (name, host, port, optional user/password, auth database, TLS). The
  connection is tested before it is saved and the password is stored encrypted
  (libsodium) and never shown again. From a saved server, “Get DB” lists its
  databases and copies a chosen one onto this server (mongodump → mongorestore,
  as a background job, with an optional drop-first and a rename). New agent
  actions `mongo.remote_ping`, `mongo.remote_databases` and `mongo.remote_pull`
  keep credentials off the command line: mongosh receives the connection
  string on stdin, and mongodump reads the password from a short-lived
  root-only `--config` file that is removed immediately after use.
- **MongoDB Databases grid shows user, position and an editable note.** The
  server MongoDB manager's Databases table now lists, per database, its first
  database user, size, backup status (with a one-click back-up when none
  exists), position (Localhost), and a free-text administrator note, with
  per-row Browse / change-password / drop actions. The toolbar gained Root
  password and Security-authentication buttons. Notes are stored panel-side
  and are admin-only; per NimVor's secrets policy the panel still never stores
  or reveals a database user's password — the per-row key resets it instead.
- **MongoDB browser redesigned as a three-pane explorer.** The full-page
  browser now has a databases/collections sidebar, a centre pane with a
  breadcrumb, collection actions (Insert Document, Import, Export, rename /
  empty / drop), a query bar with a page-size selector, the view tabs
  (Documents, Aggregation, Indexes, Schema, Validation, Stats, Users) and a
  documents **table** view (with a JSON view toggle) and numbered paging; and
  a right rail showing the selected document (with Copy), the collection's
  indexes, its statistics and quick actions. A new read-only agent action
  `mongo.collection_stats` (document/data/storage/index sizes, counts and the
  collection's validation rules) backs the stats rail and the new Validation
  and Stats tabs, confined per-account on the customer browser.

### Changed
- **MongoDB browser toolbar no longer clips.** The collection name, the five
  view tabs, the JSON filter/sort/fields inputs and the action buttons were
  all crammed onto one non-wrapping row, which squeezed the filter box down
  to a few characters with the Run button on top of it. The view tabs now sit
  on their own row, and the query inputs and actions wrap cleanly with the
  filter given room to grow. Empty collections and empty filter results now
  show a centred icon state instead of a bare line of text.
- **Redis and Memcached pages follow the panel UI rules.** Both server pages
  no longer stack every section as a column of cards: they use tabs
  (Overview / Website users / Security / Danger zone for Redis;
  Overview / Danger zone for Memcached), move configuration behind modals
  (Redis memory &amp; eviction, the Redis website-user create/reset form, and
  Memcached settings), and give the Redis website-user list a filterable
  table. No behaviour or route changes.

### Security
- **GA security program (NimVor 1.0).** Closed the boundaries that could allow
  cross-customer compromise, privilege escalation, sandbox escape or unsafe
  privileged operations, each with permanent tests:
  - **Cross-site PHP isolation (item 50):** a real-host test runs as a real
    website account and proves it cannot reach another site's files, PHP-FPM
    socket, worker environment or the host's secrets.
  - **Filesystem TOCTOU / race (item 181):** a concurrent symlink-swap test;
    it also found and fixed a nil-pointer crash in the file-manager write
    path under concurrent modification.
  - **Sandbox escape (items 90–91):** a real-host probe confirms the kernel
    denies shared-`/tmp`, `/proc`, device, privilege-gain and SUID escapes.
  - **Agent RPC adversarial audit:** every validator is driven with
    traversal, null-byte, shell-metacharacter, Unicode and over-long inputs;
    `GitRef` tightened to git's own refname rule.
  - **File integrity monitoring (items 104–106):** `dpkg --verify` / `rpm -Va`
    plus a NimVor baseline, graded by severity (`security.integrity`).
  - **TLS configuration audit (items 70–71):** read-only probe of the
    server's own endpoints for weak protocols, weak ciphers and certificate
    problems (`tls.audit`).
  - **Loopback / shared-cache control (item 80):** opt-in nftables isolation
    stops one website reaching another's Redis/Memcached on loopback, with
    per-account exceptions; off by default.
  - **Secure PHP profiles (items 33–35):** Recommended / Balanced /
    Compatibility / Custom `disable_functions`; Recommended is the default
    for new websites; existing sites are unchanged.
  - **Automatic restore rollback (item 152):** a failed website-file restore
    puts the previous files back from the safety backup and verifies them.
  - **OS vulnerability advisories (item 164):** OS-native advisories only
    (`packages.advisories`), with no automatic upgrades.
  - **Negative tests:** a route sweep confirms bad object ids, traversal
    parameters, missing sessions and invalid API tokens deny cleanly (never a
    500 with a side effect).
  - Status: implemented and passing locally; the cross-OS real-host matrix
    (Ubuntu 22.04/24.04, AlmaLinux 9, Rocky 9) is the remaining GA gate.

### Fixed
- **Addon domains now count against the website plan limit.** The `websites`
  limit counted and enforced only top-level sites, so addon domains slipped
  past a plan's website cap (a 5-website plan could hold 4 primary sites plus
  extra addon domains and still read "4/5"). Addon domains and directly
  created sites now both count toward the `websites` limit; subdomains keep
  their own separate limit and do not count. Usage display uses the same
  count, so an over-limit account is correctly shown and blocked.
- **App-installer category switching and two other pages no longer break
  under the Content-Security-Policy.** The panel's CSP is `script-src 'self'`,
  which blocks inline `<script>`; the Website → Apps category switcher, the
  Website Settings PHP-profile toggle, and the MongoDB change-password modal
  fill were inline scripts and so silently stopped working (clicking an app
  category did nothing). They moved to delegated handlers in `nimvor.js`, and a
  `ViewTest` guard now fails the build on any inline `<script>` in a template.
- **Webmail's self-signed certificate follows a host-name change.** Webmail
  only generated its self-signed certificate when none existed, so after the
  server was renamed, re-applying webmail on the new name (when it has no
  Let's Encrypt certificate yet) reused the old certificate and kept
  presenting the previous host name. It now regenerates the self-signed
  certificate whenever the existing one does not cover the current webmail
  host name.
- **Update no longer reverts the panel's certificate.** `update.sh` runs
  `install.sh --reinstall`, which rewrote the panel's HTTPS Nginx site and so
  reset its `ssl_certificate` to the self-signed default — discarding a
  certificate chosen on SSL/TLS → Services SSL (e.g. a Let's Encrypt one),
  which then showed as "unused". The installer now reads the certificate the
  existing panel site already uses and keeps it; only a fresh install (no
  panel site yet) falls back to the self-signed default.
- **Host-name certificate after a rename.** The temporary Nginx site that
  answers Let's Encrypt's HTTP challenge for the server host name was created
  once and never rewritten, so after the host name changed it still carried
  the old `server_name`; Nginx no longer matched the new name and the
  challenge returned 404 (`unauthorized … Invalid response … 404`). It is now
  rewritten whenever the host name differs, so re-issuing the host-name
  certificate works after a rename.
- **Placeholder contact email no longer blocks all SSL.** If the admin
  address was left at a reserved/example domain (e.g. the install docs'
  `you@example.com`), Let's Encrypt rejected the account with "contact email
  has forbidden domain" and *every* certificate — website and host-name —
  failed to issue. NimVor now drops such an address and issues the
  certificate without a contact, noting in the job log that a real email
  should be set for renewal notices.
- **Clearer Let's Encrypt failures.** When certbot cannot reach Let's
  Encrypt to register the account (connection refused, DNS failure, timeout,
  or a wrong server clock), the error now says to check outbound HTTPS to
  `acme-v02.api.letsencrypt.org`, DNS and the clock — instead of the
  inbound "point your DNS here and open port 80" advice, which only fits an
  authorization failure. Rate-limit responses are called out too. Applies to
  both website and host-name certificates.
- **Host name change now propagates.** Changing the server's host name
  rewrites `/etc/hosts` so the machine resolves its own name to its real
  address instead of Debian's `127.0.1.1` placeholder (which failed the mail
  host-name check), and — when mail is set up — re-applies the mail server so
  Postfix and Dovecot pick up the new name, rather than leaving each service
  file to be edited by hand.
- **Tweak Settings, Security policies tab:** saving now needs the password
  confirmed in the last 15 minutes, like Security → Configure Security
  Policies. Without it, the tab bypassed that step-up check.
- **Kernel security settings:** the check and its fix now include
  reverse-path filtering (`net.ipv4.conf.all.rp_filter`; loose mode 2 is
  applied, strict mode 1 also passes).
- **PHP 8.5, OPcache:** OPcache is built into PHP from 8.5 and has no
  package of its own. NimVor looked for `php8.5-opcache`, so a profile with
  OPcache (the default) never matched; the setup wizard reported "PHP 8.5
  opcache (install)". OPcache now counts as built in on PHP 8.5 and later:
  shown as installed and on, with nothing to install, remove or switch.
- **Backups, local folder storage:**
  - `/backups` (also `/backup`, `/srv/backup(s)`) is accepted itself, not only
    a folder in it.
  - When missing, the folder is created (root only) when the storage is
    tested.
  - Folders under `/mnt` and `/media` are still never created: a missing one
    means the disk is not mounted, and the message now says so.
- **Setup wizard, Redis memory limit:** the step called an agent action
  that does not exist (`redis.status`); it now reads `redis.info`. A new
  test checks that every agent action the panel calls exists in the agent.
- **Setup wizard, PHP and packages:** a step whose job succeeded but left
  something undone no longer repeats the same job until it gives up.
  - The PHP step now names what is still to do, for example "PHP 8.4 intl
    (install)".
  - The packages step names the packages its job did not install.

### Changed
- **Page buttons moved out of the top bar:** each page's own buttons
  (e.g. "Create account", "New user", "Save" in the editor) now sit at the
  top right of the page. The "Back to …" buttons were removed: the sidebar
  and its sub-menus lead everywhere.
- **ModSecurity page in tabs:** Websites, Recent events, Vendors, Custom
  rules, Installation. The server-wide settings open in a window from the
  "Server-wide settings" button.
- **Sidebar:** "Users & roles" is now two pages, **Users** and **Roles**,
  and **Bandwidth Limits** has its own entry. **Logs** has a sub-menu for
  every kind of log: web server, PHP-FPM, mail, database, security, SSL,
  system, services and NimVor logs, and links to the audit log, AutoSSL
  log, ModSecurity events, mail delivery reports and failed logins.
- **Roles:**
  - Every permission in the role editor lists the pages it opens. The list
    is built from the panel's routes, so it stays complete when pages are
    added.
  - The descriptions were updated for the newer pages: ModSecurity, the
    process manager, IP addresses, mail and database servers, bandwidth,
    the root terminal, and more.
  - The editor has a search box and "All" / "None" for each group.
- **Built-in roles are editable** (Operator, Viewer, Reseller, Hosting
  customer):
  - A changed role keeps its permissions when NimVor is updated;
    **Reset to NimVor defaults** brings back the defaults.
  - Administrator stays full access.
  - Nobody can grant a permission they do not hold themselves.
  - Reseller and customer roles cannot be given server-wide permissions.
- **Packages:**
  - Stats at the top: updates pending, security updates, the package index
    date, and components installed, not installed, failed or not usable,
    and in the queue.
  - **Updates** and **Components** are in tabs.
- **Installation queue window:**
  - Two panes: on the left the queue, with each component's state
    (queued, in process, installed, failed); on the right the output of
    the selected component (by default the one installing).
  - Several components can be ticked and added at once while the window
    is open.
  - "Installation queue" sits at the top right of the Packages page.
- **Resource limits:** Limited accounts and Disk quotas are in tabs;
  "Apply the plans now" is at the top right.
- **IP addresses:** "Add an address" and "Add an IPv6 range" open windows
  from buttons at the top right.
- **Servers:** "Connect a server" opens a window from the top right.
- **Server:**
  - System, Disks, Network interfaces and Server settings are in tabs.
  - Each setting has its own window: Host name, Time zone, Root password,
    Graphical login screen, Restart the server.
  - After a save, the page returns to the Server settings tab.
- **Backups page in tabs:** Website backups, Server configuration, Remote
  storage, Account backups. Backing up the server configuration, the
  server backup schedule and adding or editing a storage open in windows.
- **Plans:** a new plan and edits to a plan are done in a window ("New
  plan" at the top right, the pencil on each row).
- **Custom rules one at a time:** the Custom rules tab lists the rules in a
  grid (ID, description, phase, action). "New rule" adds one in a window;
  each rule can be edited or deleted. Every change is checked by Nginx
  before it is used. Editing all rules as text is still possible.

### Added
- **MongoDB configuration and log (Server → MongoDB).** View and edit the
  common settings — port, bind IP and whether authentication is required —
  with the raw `mongod.conf` shown read-only; saving validates the values,
  writes the file through the agent's allowlisted writer, restarts MongoDB,
  and **restores the previous configuration automatically if it fails to
  start**. The page also shows the tail of MongoDB's log. Editing needs
  `server.manage`.
- **MongoDB aggregation: explain plan.** The Aggregation tab in the database
  browser gains an Explain button beside Run that shows the query planner's plan
  for the current pipeline without executing it, so an index miss (a `COLLSCAN`)
  is visible before running a heavy pipeline. The pipeline is EJSON-parsed
  inside `mongosh` as data; read-only (`server.view` / site owner), confined to
  the account's own databases on the customer page. New agent action
  `mongo.explain`.
- **MongoDB documents: sort and field projection.** The database browser's
  Documents view gains a Sort box and a Fields box next to the filter, so the
  result can be ordered (e.g. `{ "age": -1 }`) and narrowed to selected fields
  (e.g. `{ "name": 1 }`). Both are JSON objects parsed with EJSON inside
  `mongosh` as data, validated and bounded; they apply on the admin and the
  customer page alike, confined to the account's own databases on the latter.
- **Customer MongoDB page redesigned into tabs (Site → MongoDB).** Like the
  admin page, the stacked Databases / Users / Backups cards are now tabs with a
  filter box each, and only the active tab's data is loaded; all create/edit
  stays in modals.
- **MongoDB admin page redesigned into tabs (Server → MongoDB).** The stacked
  cards (Databases, Users, Backups, Configuration, Log) are now tabs, so the
  page stays clean as the number of databases grows and only the active tab's
  data is fetched (a large server's config and log are no longer read on every
  view). Every change is a modal — add database (optionally with its user), add
  user, change password, admin password, the structured settings and the raw
  config-file editor all open as dialogs. The Databases, Users and Backups
  tables gained an instant filter box, and the Databases table has select-all
  and a **Delete selected** bulk action (new `mongo.database_bulk_drop`).
- **MongoDB collection management in the browser.** The browser's collections
  sidebar now creates a collection (the "+" button), and each collection has an
  actions menu to empty it (remove all documents, keep indexes), rename it, or
  drop it — the missing create/drop/empty/rename a professional browser needs.
  New agent actions `mongo.collection_create` / `_drop` / `_empty` / `_rename`
  (a rename never overwrites an existing collection; a `system.` name is
  refused). Writes need `mongo.manage` on the admin page and are confined to the
  account's own databases on the customer page.
- **MongoDB raw configuration-file editor (Server → MongoDB).** The
  Configuration card can now edit the whole `mongod.conf` directly (admins with
  `mongo.manage`), not just the structured port/bindIp/authorization fields.
  MongoDB has no offline config check, so NimVor writes the file, restarts, and
  restores the previous file automatically if the service will not start —
  never leaving MongoDB down because of a bad edit. New agent action
  `mongo.config_write`.
- **MongoDB databases list shows backup status (Server → MongoDB).** Each
  database row now has a Backup column: how many archives it has, or a one-click
  "Back up" when it has none. (MongoDB users are independent of databases and
  their passwords are not stored by the panel, so there is no per-row stored
  password to reveal — unlike a MySQL-style model.)
- **MongoDB admin password and authentication toggle (Server → MongoDB).** Two
  top actions: set the NimVor MongoDB administrator's password (creates or resets
  the `nimvorAdmin` account in the `admin` database and stores only a root-only
  connection string), and turn authentication on or off (restarts the service).
  Enabling authentication is **refused unless an admin password is set first**,
  so the panel and the server owner can never be locked out; the config change
  rolls back on a failed restart, and the stored credentials are dropped only
  after MongoDB is confirmed running with authentication off. New agent actions
  `mongo.admin_password` and `mongo.auth_set`; passwords are parsed inside
  `mongosh` and percent-encoded into the stored URI, never placed on the command
  line. (Needs verification against a live mongod before being relied on.)
- **Dedicated MongoDB permissions.** Admin MongoDB access now has its own
  permission pair — **View MongoDB** (`mongo.view`) and **Manage MongoDB**
  (`mongo.manage`) — instead of riding on the broad `server.view` /
  `server.manage`. A role can now be granted MongoDB data and user management
  without full server control, or be allowed to view it only, and the Server →
  MongoDB page, its browser, exports, data/user/config changes and
  backups/restores are gated accordingly (installing the MongoDB package and
  controlling the service still need `packages.manage` / `services.manage`).
  The Administrator role is unchanged (it has everything); Operator gains both
  MongoDB permissions and Viewer gains view. Customers' per-site MongoDB stays
  gated by the `mongodb` plan feature and website ownership as before.
- **MongoDB backup and restore for customers (Site → MongoDB).** The Backups
  card is now on the per-customer page too: a hosting user backs up, restores
  and deletes archives of their own databases, as background jobs shown in the
  job log. Every operation is confined to the account's prefix — the archive's
  database is read from its file name and checked for ownership, so a customer
  can neither back up, restore nor delete another account's data, and only their
  own archives are listed.
- **MongoDB backup and restore (Server → MongoDB).** A Backups card on the
  admin page backs up a database to a gzip `mongodump` archive kept on the
  server, lists the archives with their size and date, restores a database from
  one, and deletes archives — backup and restore run as background jobs and are
  tracked like the install jobs. Archives live under the agent's backup
  directory; a strict file-name check means a restore or delete can never reach
  a path outside it, and a restore is confined to the chosen database
  (`--nsInclude`). Administrator only (`server.manage`); the agent actions are
  `mongo.backup`, `mongo.backups`, `mongo.restore` and `mongo.backup_delete`.
- **MongoDB user management in the browser.** A Users tab in the database
  browser lists the users defined on the selected database with their roles,
  and (for an administrator with `server.manage`, or the site owner) creates a
  user with a role on that database, changes a user's password, or drops a user
  — all through a small form, no shell. Passwords are passed to the agent as a
  JSON argument parsed inside `mongosh`, never on the command line. On the
  customer **Site → MongoDB** page the created user name is prefixed with the
  account's system user and every operation is confined to the account's own
  databases and users (refused before the agent otherwise). New agent action
  `mongo.database_users` lists one database's users.
- **MongoDB schema analysis in the browser.** A Schema tab in the database
  browser samples the current collection (up to 1000 documents) and shows each
  top-level field with the BSON types it holds and how often it is present, so
  the shape of a schemaless collection is visible at a glance. The analysis is a
  single server-side aggregation (`$sample` → `$objectToArray` → `$type`),
  bounded by a sample cap and `maxTimeMS`; no document data crosses into the
  pipeline beyond the validated database and collection names. Read-only
  (`server.view` / site owner), confined to the account's own databases on the
  customer **Site → MongoDB** page.
- **MongoDB collection import in the browser.** An Import button in the database
  browser loads documents into the current collection from a pasted JSON array
  or JSONL (one object per line), or from a chosen `.json` / `.jsonl` file read
  in the browser. The upload is parsed and bounded by the agent (at most 5000
  documents, 4 MB; every element must be a JSON object) and inserted one by one
  so a document whose `_id` already exists is counted and skipped rather than
  aborting the rest; the result reports how many were inserted and how many were
  skipped. Importing is a write (`server.manage` on the admin page, the site
  owner on the customer **Site → MongoDB** page) and the customer page is
  confined to the account's own databases.
- **MongoDB collection export in the browser.** An Export menu in the database
  browser downloads the current collection, respecting the active JSON filter,
  as either a JSON array (`.json`) or one document per line (`.jsonl`). The
  documents are serialised with EJSON inside `mongosh` so BSON types survive
  the round trip, and the export is bounded (default 2000, capped at 5000
  documents) so a large collection cannot exhaust memory. The download is a
  read (`server.view` / site owner); on the customer **Site → MongoDB** page it
  is confined to the account's own databases, and a filename built from the
  database and collection with unsafe characters stripped cannot inject into
  the response headers.
- **MongoDB aggregation (query lab) in the browser.** A new Aggregation tab
  runs a pipeline (a JSON array of stages) against the current collection and
  shows the results with the execution time. The pipeline is parsed with EJSON
  inside `mongosh` (data, not code), a trailing `$limit` bounds the output and
  `maxTimeMS` bounds the run. Read-only (`server.view` / site owner), confined
  to the account's own databases on the customer page.
- **MongoDB index management in the browser.** A new Indexes tab in the
  database browser lists a collection's indexes (keys and unique / sparse /
  TTL / text properties), creates single-field or compound indexes with those
  options through a form, and drops an index (the `_id` index is refused). On
  the admin page creating/dropping needs `server.manage`; on the customer page
  it is the site owner, confined to the account's own databases. Index
  definitions are validated and passed to `mongosh` as data (EJSON), no inline
  script. Also fixes the document editor's save, which called an undefined
  helper.
- **MongoDB document editing in the browser.** The database browser can now
  insert a new document, edit a document in place, and duplicate one, with a
  JSON/Extended-JSON editor; values round-trip through EJSON so BSON types
  (ObjectId, dates, numbers) are preserved, and `replaceOne` enforces
  MongoDB's immutable-`_id` rule. Editing needs `server.manage` (admin) or the
  site owner (customer page, confined to the account's own databases). Driven
  by `mongosh` with the document passed as data on stdin (never the command
  line); no inline script.
- **MongoDB database browser (Server → MongoDB).** A full-page browser (the
  same tool layout as the SQL web browser) reached from a **Browse** button on
  each database: a collections sidebar with document counts and a filter, and a
  documents pane with a JSON filter, paging, and per-document delete. The agent
  reads through `mongosh` with the filter and `_id` passed as data (parsed with
  EJSON, fed on stdin), never as command line or code; reading needs
  `server.view` and deleting a document needs `server.manage`. The browser's
  behaviour lives in `assets/js/mongobrowser.js` (no inline script, per the
  panel CSP). The same browser is on the customer **Site → MongoDB** page,
  confined to the account's own (prefixed) databases: it lists and browses
  only those, and collections/documents/delete refuse any database outside the
  account's prefix before the agent is called.
- **App installer can target the website or one of its subdomains.** The
  install modal now shows an "Install on" selector (whenever the website has
  subdomains) listing the website itself and each of its subdomains; the
  application installs into the chosen site's own document root and the page
  shows that target's progress and "Finish setup" link. Non-PHP targets are
  shown disabled and rejected server-side; addon domains keep their own Apps
  page.
- **Customer portal: plan-controlled features and new per-site pages.** The
  Feature Manager gained flags (grouped in the admin UI) for MongoDB,
  Memcached, Cloudflare, Node.js, Python, the Web firewall, Site security,
  Site health, and the five site-creation types, plus a default-off mechanism
  (a feature is off unless the plan opts in) used for showing scheduled
  backups to customers and for creating Node.js/Python/reverse-proxy sites.
  Building on it:
  - **Subdomains and Addon domains** are now separate pages with separate
    feature flags.
  - **Site-creation types** (PHP, static, Node.js, Python, reverse proxy) are
    gated per plan and enforced server-side; PHP and static are on by default.
  - **Automatic (scheduled) backups** are hidden from customers unless the
    plan enables `auto_backups` (off by default).
  - **Per-site Memcached** (connection help) and the **Web firewall**
    (ModSecurity) are feature-gated per site.
  - **Site security** and **Site health** pages give customers a plain-language
    check of HTTPS, certificate, malware, PHP version, uptime and backups,
    each with how to fix it and who can.
  - **Per-site Cloudflare** lets a customer connect their own Cloudflare API
    token (stored encrypted) and manage SSL mode, Always-HTTPS, the proxy and
    cache for just their zone.
  - **Per-account MongoDB** lets customers manage their own databases and
    users, name-prefixed and tenant-isolated like MySQL.
  - **Node.js and Python are first-class site types** with a managed runtime
    version, an auto-started app Worker, and a per-site Runtime page to change
    the version.
- **MongoDB installation (Server → MongoDB, Components, Packages).** MongoDB
  is not in the base operating-system repositories, so the MongoDB page now
  installs it in two guided steps: *Add repository* adds MongoDB Inc.'s own
  signed repository (on APT the signing key is fetched over TLS from MongoDB's
  official key server and trusted for that repository only; on the RHEL family
  a per-repo `gpgkey` is used), and *Install MongoDB* installs `mongodb-org`
  and enables and starts the `mongod` service. The page also starts, stops and
  restarts the service. MongoDB now appears on the Components page (install via
  its page, then start / start-at-boot) and `mongodb-org` is listed on the
  Packages page. New agent actions: `mongo.repository`,
  `mongo.repository.enable`, `mongo.install`. Tracks MongoDB 8.0 by default.
- **Host-name references audit (Server → "find the old name").** After a
  host-name change, names recorded earlier — DNS zone records, Nginx server
  names, Postfix's greeting — keep the old value. A read-only scan
  (`server.hostname_references`) finds every place a given previous host name
  still appears in `/etc/hosts`, NimVor's Nginx sites, the hosted DNS zones and
  the mail server, grouped with guidance and deep links, plus one-click
  "Re-apply mail server" (when Postfix still greets with the old name) and
  "Re-apply webmail" (when Roundcube still answers on it with a self-signed
  certificate — re-applying picks up the host name's Let's Encrypt
  certificate). It only reads configuration; customer DNS zones are listed,
  never rewritten automatically.
- **Choice of certificate authority: Let's Encrypt, ZeroSSL or Buypass.**
  NimVor can now issue from ZeroSSL and Buypass Go in addition to Let's
  Encrypt, still through certbot and the same webroot/renewal/deploy
  machinery. A certificate-authority setting selects the active provider for
  new and automatic SSL, the host name and services; Let's Encrypt stays the
  default and existing certificates and renewals are unchanged. ZeroSSL needs
  External Account Binding credentials (an EAB key id and HMAC key from your
  ZeroSSL account), entered once at registration and never stored. The
  provider's directory URL is a fixed, vetted constant (certbot's `--server`
  is never given a free-form URL).
- **ACME account card (SSL/TLS → Services SSL).** A card shows whether
  certbot holds an account for the chosen provider, its contact email and
  account URL, warns when none is registered, and lets administrators pick a
  provider and register (or update the contact) up front after accepting its
  Terms of Service — instead of relying on implicit registration at first
  issuance (where a bad contact or missing EAB silently fails every
  certificate). Reserved/example and invalid addresses are refused with a
  clear message.
- **Server → Health:** one page that shows whether anything is wrong.
  - It gathers the panel's checks: NimVor itself (the doctor checks),
    resources, components, the security audit, updates, certificates,
    failed backups and tasks.
  - The worst items come first, each with a link to its fix.
  - Parts the agent cannot answer are marked *Not checked*.
- **Basic WebHost Settings** (Administration), with four tabs: contact
  email for alerts, basic configuration (panel name and URL, default IPv4
  for new zones, hostmaster), name servers, and defaults for new accounts.
  The account and website forms start with these defaults:
  - plan and PHP version;
  - DKIM, SPF and DMARC records;
  - email routing;
  - spam filter and Spam folder.
- **Tweak Settings** (Administration): every panel setting in tabs, with
  its default, a *Changed* mark, **Reset to default** per setting or per
  tab, search across all tabs, and an "only changed" filter.
  - Security policies and brute force protection need an administrator,
    as on their own pages.
  - Saving brute force settings applies its rules.
  - Settings whose page prevents lock-outs (brute force on/off, verified
    IP addresses) stay on that page.
- **Settings with a fixed list of values** are now checked against it,
  for example the brute force protection type.
- **Setup wizard** (Server → Setup wizard): opens on an administrator's
  first dashboard visit, unless the installer already set the server up.
  - **What is done and what is left:** the server setup, components, two-factor
    sign-in, remote backups and the backup key, a first hosting account.
  - **Profile and options:** Full, Web only or Minimal (recommended by
    memory), with the host name, PHP versions and third-party repository
    choice.
  - **Steps run from the browser**, one request each. A step that installs
    packages follows its job log and is verified when the job ends.
  - **Results are kept**, and a dashboard card leads back to the wizard
    until it is closed.
- **Server profiles in the installer** (`--profile=full|web|minimal|none`;
  default by memory on a fresh server, `none` where web, mail, DNS or
  database services already run). After installing, `bin/nimvor
  setup:apply` sets the server up through the panel's own actions:
  - packages, then PHP 8.3 + 8.4 with the default extensions (`--php=`);
  - email (`--hostname=`), DNS (authoritative only) and FTP;
  - a Redis memory limit, then services started and enabled at boot;
  - the firewall with the components' ports and protections;
  - Fail2ban, kernel hardening, SMTP restrictions (full profile only) and
    automatic security updates;
  - hosting plans (Starter, Business, Pro, Email only) with feature lists;
  - weekly backups.

  Steps are idempotent: nothing is removed and existing settings are left
  alone. Guarded firewall changes are kept only when SSH, the panel and the
  agent stay reachable. The installer checks memory, disk, outgoing port 25
  and reverse DNS. It states the third-party PHP repository it would add
  (Ondřej Surý's PPA or Remi); `--no-third-party-repos` keeps to the
  system's repositories. `bin/nimvor setup:status` shows the last run.
- **Backups for every website**: a schedule can back up every website (each
  its own backup, two at a time, retention per website, websites added
  later included) as well as the server configuration.
- **PHP Manager** (EasyApache style): tick PHP versions and extensions,
  review what changes (install, update, switch on or off, remove, kept,
  unchanged), apply as one job; the PHP profile is kept and can be exported
  and imported. Versions used by websites or by the panel are never
  removed. Agent: `php.profile_plan`, `php.profile_apply`, `php.catalog`.
- **Server → Components**: every part of the server (web, PHP, database,
  email, DNS, FTP, Redis, Memcached, firewall, Fail2ban, ClamAV, Let's
  Encrypt) with its steps (packages, set up, running, starts at boot,
  ports open) and a fix per step; *What this server should have* (the
  server profile). The agent's `components.status` reports the steps;
  `firewall.allow_ports` opens a component's ports in one guarded change.
- **Firewall protections in the manner of CSF** (*Security → Firewall →
  Protection*), next to UFW or firewalld (no second firewall manager):
  invalid-packet filter, per-address SYN flood, connection and port flood
  limits per port, ping rate limit and exempt addresses, in the nftables
  table `inet nimvor_flood` (it only drops or rejects). Changes are undone
  after 2 minutes unless confirmed; the page shows what each protection
  dropped. Brute force protection can block blacklisted countries on every
  port (CC_DENY), not only the login services.
- **More PHP versions from the PHP page.** A button adds the repository
  with other PHP versions after a confirmation: on Ubuntu Ondřej Surý's
  PPA, with its signing key pinned in the agent (fingerprint
  `14AA40EC0831756756D7F66C4F4EA0AAE5267A6C`) and trusted for that
  repository only (`Signed-By`); on the RHEL family Remi's repository.
  If APT refuses the PPA it is removed again. It needs the
  *Install and update packages* permission (operators cannot add it).
  A PHP version installed only as the command line now offers
  *Install PHP-FPM*.
- **Account backups** (*Backups → Account backups*):
  - **What the file holds.** One `.nimvor-account` file per hosting
    account, with every website's files and databases (encrypted) and the
    account's description: profile, plan, websites, databases and their
    users, DNS zones and cron jobs.
  - **Where files come from.** Download it, or upload a file. Files copied
    to `/backup`, `/backups`, `/srv/backup(s)`, `/mnt` or `/media` are
    listed too.
  - **Restoring.** Restoring checks the file first: it must be made with
    this server's backup key, its description is authenticated, and the
    checksums must match. It then recreates the account with a new
    password shown once, its websites, databases, database users, DNS
    zones and cron jobs, and restores each website.
  - **When.** It works after the account was terminated, and on another
    server once that server's key is imported.
- **Backup key download and import:**
  - The key can be downloaded encrypted with a passphrase (PBKDF2-SHA256,
    AES-256-GCM, done by the agent).
  - Administrators only, after re-entering the panel password. Every
    download is audited.
  - A key file is imported on a new server when that server has no key
    yet.
  - See the trade-off documented under *Backups → The backup key*.
- **Several remote storages:**
  - Each storage can be tested again, turned on or off (on only after a
    passing test) and edited (settings tested before they are saved;
    secrets kept when left empty).
  - Only storages that are turned on are offered for new backups.
  - A schedule whose storage was turned off keeps its backups locally.
- **SSL/TLS → AutoSSL** (like cPanel's Manage AutoSSL):
  - The provider (Let's Encrypt), when the next check runs, and whether
    renewals are scheduled.
  - **Run AutoSSL for all websites:** checks every website at once.
  - The websites still waiting, an **AutoSSL log** of every attempt
    (issued, failed, skipped, queued), and **certbot's renewal log**.
- **New setting "Replace expired or invalid certificates"** (on by
  default): every 6 hours, a website gets a new Let's Encrypt certificate
  once its domain points here if its certificate:
  - has expired;
  - expires within 7 days without being renewed;
  - does not cover its domain;
  - or is self-signed.
- **SSL in the sidebar** has its own pages as sub-menus (SSL hosts, AutoSSL,
  Certificates, Keys and CSRs, TLS configuration, Services SSL). Each is
  also a card under *Tools & settings* on the dashboard.
- **Sidebar groups fold:** click a group's name. The choice is remembered
  in the browser, and the group of the current page always stays open.
- **Sidebar sub-menus open in place:** clicking Security, SSL, Email,
  Databases or Monitoring shows its pages without loading one first.
  Group headings are closer together. The logo, status and search stay at
  the top while only the menu scrolls.
- **The menu button hides and shows the sidebar on wide screens too** (the
  choice is remembered).

### Changed
- The profile block at the bottom of the sidebar was removed (the account
  menu in the top right has Profile and Sign out).

### Added
- **Top bar for server administrators:** the host name, the operating
  system, the NimVor version and the load averages (1, 5 and 15 minutes,
  refreshed every 5 seconds, and the same as the dashboard's Load card). Clicking the load opens live monitoring.
  The tool search moved to the sidebar, above Dashboard, and the
  "Write mode" label was removed from the sidebar. "Read-only mode" and
  "Agent offline" are still shown there.
- **Three buttons in the dashboard's Server card:**
  - **Restart all services:** every running service NimVor manages, in
    order: databases and caches, PHP, mail, DNS and FTP, then Nginx after a
    configuration test, then the agent and the panel. SSH is never
    restarted.
  - **Restart the server:** asks for the host name; it can still be
    cancelled on the Server page.
  - **Update NimVor:** shown only when a newer version exists. The scheduler
    looks for a newer commit on GitHub every six hours (the agent itself has
    no network access). The update page runs `installer/update.sh` in its
    own systemd unit and shows its output while it runs; the panel and the
    agent restart during it. It needs a recent password confirmation.
- **Process manager (Monitoring → Processes):**
  - Lists every process with its owner, priority, CPU and memory use,
    running time and command line.
  - **Trace** shows a process's program, folder, status, open files and
    connections, and five seconds of system calls (when strace is
    installed; it is now on the Packages page).
  - **Stop** (TERM) and **Kill** (KILL) a single process, or every process
    of one account. Root and NimVor's own account are refused.
  - **Suspicious processes** are flagged:
    - names of known miners or backdoors, and mining pool addresses;
    - programs deleted from disk after they started (not merely replaced
      by an update, which is shown as a note);
    - programs run from /tmp, /var/tmp, /dev/shm or hidden folders;
    - scripts started from temporary folders;
    - user programs that pretend to be kernel threads;
    - shells or interpreters of website accounts that listen on a port.
- **SSL/TLS → Services:**
  - Choose the certificate of the panel's HTTPS site and of the mail
    server (Postfix and Dovecot). Each can go back to its previous
    certificate.
  - Get a Let's Encrypt certificate for the server's host name.
  - Set the mail server's TLS protocols (TLS 1.2+ or TLS 1.3 only) and
    ciphers. These settings survive a mail reconfiguration.
  - The panel's HTTPS follows the server-wide TLS configuration once a
    certificate is chosen.
  - Certificate renewals reload Postfix and Dovecot too.
- **Graphical login screen (Server page):** turn GDM, LightDM or SDDM off
  (boot to the text console, saving GNOME Shell's 250–400 MB of memory), or
  on again. Nothing is uninstalled.
- **Notification bell dropdown:** clicking the bell shows the newest
  unread notifications (a notification marked read leaves the list, so it is
  empty once everything is read; the full page keeps them all). Each can be marked read without leaving the page, there is
  a "Mark all read" button, and "View all notifications" opens the full page.
- **Dashboard Services widget:** start or stop, and restart, each service
  from its row (for users who may manage services). A service listed under
  two names (mariadb/mysqld) appears once.
- **Tools & settings** list each Security page as its own card, like the
  other sections.
- **Security → Overview fixes findings with one click**, each with an undo:
  - **Kernel security settings:** the recommended values are applied and
    kept in `/etc/sysctl.d/90-nimvor-hardening.conf`; undo puts the earlier
    values back. On a server that routes traffic for others, redirects are
    left on.
  - **Process visibility:** `/proc` uses `hidepid=2`, so each account sees
    only its own processes. Root and the group `nimvor-proc` (polkit is
    added to it) still see all processes. The setting is kept in
    `/etc/fstab`.
  - **Automatic security updates:** unattended-upgrades on Debian/Ubuntu.
    On RHEL, dnf-automatic installs security updates only, uses NimVor's own
    configuration and never restarts the server. The package is installed
    when missing.
  - **Database network access:** the database server accepts local
    connections only (bind-address 127.0.0.1, also under Databases →
    Server). This is refused while database users connect from other hosts.
- **Administrator SSH keys in the panel** (Security → SSH). You can add or
  remove the public keys of root and administrators (members of sudo,
  admin or wheel), so password logins can then be turned off without
  locking anyone out. Only plain Ed25519, ECDSA and RSA keys of at least
  2048 bits are accepted. **Generate a new key** creates the key pair in the
  panel (RSA 4096, protected with an optional passphrase), allows it at once
  and offers the private key for download one time; NimVor does not keep it.
  Changes need an administrator who confirmed
  their password recently, and are audited. The last key cannot be
  removed while password logins are off.
- **Broken package state is repaired automatically.** After an update, the
  agent checks the installed packages. It reinstalls packages whose install
  script failed (for example under the older agent's sandbox) and installs
  missing dependencies, as a job on Server → Packages. Server → Packages
  lists any problem left. Removing duplicate package versions needs the
  administrator's confirmation (**Remove duplicates**), because it removes
  packages.

### Security
- **Websites' PHP runs in a sandbox.** PHP-FPM services get a systemd
  drop-in: PHP code cannot gain privileges through setuid programs
  (NoNewPrivileges), the service keeps only the capabilities it needs, and
  the system is read-only for it. Resource-limited accounts' own PHP-FPM
  services get the same settings.
- **Every cron job runs in a sandbox**, not only those of accounts with
  resource limits. Each job runs as the website account in a transient
  service, with no capabilities and the system read-only, like the other
  commands NimVor runs as that account. Updates rewrite existing schedules
  in the new form (`bin/nimvor cron:sync`).
- **Websites cannot reach the cloud metadata service** (169.254.169.254 and
  the other providers' addresses), which hands out the server's cloud
  credentials. Security → Outgoing Connections can also block private
  networks and allow only chosen remote ports for websites' code. Root and
  the system's services are not affected.

### Fixed
- **Brotli on Ubuntu/Debian:**
  - NimVor installed `libnginx-mod-brotli`, a name these systems don't
    have. Their package is `libnginx-mod-http-brotli-filter`, which NimVor
    now installs.
  - Components a repository does not list at all are now also shown as
    "Not available on this system".
- **Packages:** components the system's repositories do not offer (Brotli
  and the ModSecurity Nginx module on Ubuntu 22.04) are shown as "Not
  available on this system" instead of an Install button that always
  failed. ModSecurity links to its build from source.
- **Installation queue window:** the queue is narrower and scrolls, keeps
  the component being installed in view, and installed components leave
  the list (failed ones stay with Retry). The last output stays shown.
- **Installer on Ubuntu 22.04:**
  - **PHP:** the installer stopped with only a warning about PHP 8.1. It
    now installs PHP 8.3 for the panel from the `ondrej/php` PPA. The
    system's default `php` is left as it was, and the panel's services,
    Composer and `upgrade.sh` use the panel's own PHP.
  - **Go:** the agent did not build with the distribution's Go 1.18. When
    the system's Go is too old, the installer now downloads Go 1.24 from
    go.dev into `/usr/local/lib/nimvor-go` and checks its SHA-256 first.
- **Recovery from remote storage refused real website backups:**
  - The authentication of a website backup's manifest covered its panel
    metadata as sent. The manifest is stored indented, which changed those
    bytes, so every website backup made from the panel failed the check.
    *Find backups* on a new server listed them all as "not authenticated".
  - The check now covers the metadata in compact form.
  - Backups made before the fix verify too.
- **Building the ModSecurity connector failed on Rocky/Alma 9 and Ubuntu
  22.04** ("the HTTP rewrite module requires the PCRE library"). Nginx
  older than 1.21.5 (Rocky/Alma 9 ship 1.20, Ubuntu 22.04 ships 1.18) only
  works with the original PCRE library, and the build installed only
  PCRE2. For those versions the build now also installs `pcre-devel` /
  `libpcre3-dev`, and removes it again if the installation fails.
- **A failed ModSecurity installation filled the page with build output**,
  one word per line in a narrow column. The installation history now shows
  the build's error lines (or its last lines), with the full output behind
  "Show the full output" in a scrollable box.
- **"Get a certificate for the host name" ended without a message.** The
  agent stopped the action after its default 30 seconds while certbot was
  still working. It now runs as a job: the job window shows certbot's
  output, and the result stays in the job history. Other new actions that
  reload services got longer time limits too.
- The top bar's load refresh started an extra timer each time a page
  loaded in place.
- **NimVor's greylisting and mail-limit services were flagged as suspicious
  processes after an update.** They run the agent's program and were not
  restarted by the installer, so they kept running the replaced (deleted)
  version. Now:
  - the installer and `upgrade.sh` restart them where they run;
  - the process manager reports a program replaced by an update as a note
    ("updated after it started; restart it"), not as suspicious;
  - accounts without a name (systemd's dynamic users) show their service.
- **"Renewal of Let's Encrypt certificates: not scheduled" on Rocky/Alma.**
  EPEL's certbot installs `certbot-renew.timer` but does not turn it on,
  and NimVor looked only for Debian's `certbot.timer`. NimVor now turns the
  timer on in three cases:
  - after issuing a certificate;
  - when the agent starts and certificates exist;
  - from a new "Turn on renewal" button on SSL/TLS → SSL hosts.
- **Process visibility stayed "not hidden" in the security overview** after
  it was turned on. The agent read its own mount namespace's view of /proc;
  it now reads the host's (PID 1's) mount table. A post-install test checks
  it through the installed agent.
- **World-writable findings stayed listed after a fix** until the next weekly
  scan, including the sockets an older scan reported. The overview now checks
  each listed file again when it is shown.
- **clamav-freshclam showed as not installed after installing it** on
  Rocky/Alma. EPEL 9 and 10 call the package clamav-freshclam (clamav-update
  before), so NimVor looked for the old name.
- **ImageMagick could not be installed on Rocky/Alma** ("is not a valid
  package name"). RPM package names may have capital letters and
  underscores.
- **The security overview no longer lists sockets as world-writable files**
  (for example the database server's `mysql.sock`). A socket must be
  writable to be connected to; the service decides who may use it.
- **Webmail and PHP websites answered 502 on Rocky/Alma when a Remi PHP
  version had been installed without its SELinux setup.** This happened
  when its install scripts failed, for example under the older agent. Its
  PHP-FPM then ran outside the web server's SELinux domain, and SELinux
  refused nginx the socket (`connect() ... (13: Permission denied)`). Before
  loading PHP-FPM, NimVor now checks the version's SELinux labels. If they
  are missing, it records the same rules Remi's scripts would have,
  relabels the files and restarts PHP-FPM.
- **Webmail and PHP websites on Rocky/Alma with only Remi's PHP:** NimVor
  never created `/run/php-fpm`, where its PHP-FPM pools put their sockets.
  Without RHEL's own php-fpm package the folder did not exist, so the pool
  could not start and Nginx answered 502. NimVor now creates it (labelled for
  SELinux) and keeps it across reboots (tmpfiles.d).
- **Webmail failures now explain themselves:** a page that does not load
  shows Nginx's error lines for the webmail socket, the PHP-FPM service's
  state, journal and log, and the socket.

### Changed
- **Updates need one command and no manual steps:** `sudo
  ./installer/update.sh`. It gives root-owned files in the checkout back to
  their owner, pulls as that owner and reinstalls. Reinstalls keep the
  panel's port and public HTTPS port, so no options need repeating.
  Dependencies are installed by default (`--no-install-deps` to opt out).
  The installer gives `.git`, `dist/` and `panel/vendor` back to the
  checkout's owner instead of asking you to, and refreshes `panel/vendor`
  when `composer.lock` changed.

### Fixed
- **Rspamd on Rocky/Alma** failed: "rspamd is not available". EPEL does
  not carry it. NimVor now adds the Rspamd project's own signed repository
  when rspamd is installed.
- **`--public-https` on servers with a long host name** (cloud names over
  64 characters) failed: "the certificate could not be created". The
  certificate's CN now uses the short name when needed; the full name stays
  in subjectAltName, which is what browsers check.
- **Web terminal with a jailed shell** failed to start the jail ("bwrap:
  Can't mount proc"). Two of the session unit's /proc protections stopped
  the jail from mounting its own /proc. A jailed session now leaves those
  two to the jail. Inside the jail, `/proc/sys` is read-only and kernel
  logs are root-only. The CI test checks both. Every other setting
  (no_new_privs, no capabilities, ProtectSystem, the account's limits)
  stays on the session unit.
- **opendkim and other EPEL packages on Rocky/Alma** failed with "nothing
  provides libmilter…". NimVor now enables CRB, which EPEL's packages need,
  and tries again. If it still fails, it names the repository that
  provides the missing library.
- **Updating left the old agent running.** If Go was not found, the
  installer used to install the outdated `dist/nimvor-agent` after a
  `git pull`. It now stops and asks for `--install-deps`. The agent's
  version also names the commit it was built from.
- **Greylisting and mail limits on SELinux systems (Rocky, Alma, RHEL)
  had no effect.** SELinux stopped systemd from creating their sockets in
  Postfix's private folder, and stopped Postfix's smtpd from connecting to
  the services. The installer now loads a small policy module that allows
  exactly these two things. SELinux stays enforcing. Update with the
  installer, or run `installer/upgrade.sh`, to load it.
- **Package installation on Ubuntu 24.04 and Rocky Linux / RHEL with
  SELinux.** Package managers ran inside the agent's systemd sandbox. On
  Ubuntu 24.04 APT could not switch to its download user
  (`seteuid 42 failed`, `Method http has died`). On SELinux-enforcing RHEL
  systems RPM could not run package scripts (`Error in PREIN scriptlet in
  rpm package dovecot`, likewise redis and Remi's PHP), while `sudo dnf`
  worked. Package transactions now run in their own short-lived systemd unit
  with the environment of `sudo apt-get`/`dnf-automatic`. The agent keeps
  its sandbox. See docs/architecture/package-management.md.
- **One package transaction at a time** across all jobs, and across agent
  restarts. APT waits for the dpkg lock. A transaction is never stopped
  half-way.
- **Specific errors instead of "dnf install failed".** Failures are
  classified (package script with package, stage and exit status; not
  available; repository; lock; dependency; signature; RPM database;
  interrupted dpkg; disk full) and recovered where that is safe: waiting,
  index refresh, `dpkg --configure -a`, `rpm --rebuilddb`. At most three
  attempts; signature checks are never bypassed and dependencies never
  forced.
- **Repositories on Rocky/Alma/RHEL** are prepared when a package needs
  them: Remi for PHP versions, EPEL with CRB for the rest. A package still
  missing is reported as not available, naming the enabled repositories.
- **Installed means working.** After installing, Nginx, Redis, MariaDB and
  Memcached are started and checked (`nginx -t`, `redis-cli ping`,
  `mysqladmin ping`); Postfix, Dovecot and BIND configurations are
  validated; new PHP versions must run and pass `php-fpm -t`. A service
  that does not start is reported with its cause (port conflict, SELinux
  denial, permissions, …) and its log.
- **Installer:** finds Go and Composer outside sudo's PATH and reports
  their version and location; installs them with `--install-deps`; waits for
  the APT lock; enables CRB with EPEL; prints the detected environment;
  `--resume` continues an interrupted installation.
- The package queue window shows each component's step (preparing
  repositories, installing, recovering, health check) and, on failure,
  the diagnosis.
- CI: Ubuntu 24.04 joins the virtual-machine matrix, and the post-install
  test installs a component through the installed agent.

### Added
- **Security hardening (medium-severity audit findings).**
  - Website nginx and PHP-FPM configurations are no longer readable by
    other accounts (0640, tightened on existing servers at agent start).
  - Safer PHP session defaults: HttpOnly cookies, strict session IDs,
    cookie-only sessions, and Secure cookies on HTTPS-only websites. A
    website can still change them.
  - New setting: new websites start with shell functions disabled.
  - Outgoing mail limits per website account (Email → Sending limits).
    Recipients are counted per hour at the mail server, PHP's mail() goes
    through NimVor's sendmail, and administrators and the website's owner
    are notified when an account hits its limit.
  - New setting: hosting customers may be kept to local-only database
    users.
  - New security audit checks:
    - /proc process visibility (hidepid);
    - kernel security settings;
    - database exposure: listening address, remote administrators,
      accounts without a password, global privileges, GRANT OPTION and
      the test database;
    - a daily host scan: set-user-ID programs and file capabilities not
      installed by a package, world-writable system files, and cron jobs,
      services or preloaded libraries not from a package or NimVor.
    Checks only report; nothing is changed automatically.
- **Security hardening (low-severity audit findings).**
  - WordPress one-time sign-in links work only over HTTPS.
  - New servers use Mozilla's intermediate TLS ciphers.
  - The security audit warns when the package index is older than a week.
  - Websites can opt in to security headers: Referrer-Policy,
    X-Frame-Options, Permissions-Policy and upgrade-insecure-requests.
  - The security audit flags a BIND open resolver.
  - Changes to users, roles, API tokens and sign-in policies ask for the
    password again when it was last confirmed more than 15 minutes ago.
  - The profile has "Sign out other sessions".
  - Website accounts can no longer create personal crontabs or at jobs:
    scheduled tasks go through the panel.
- **Turning the firewall on keeps you connected.** The Firewall page lists
  the ports NimVor needs (SSH, the panel's HTTPS port, the agent's remote
  listener, and the ports of running services: websites, webmail, mail,
  FTP with its passive range, DNS) and whether a rule allows each. Turning
  the firewall on first opens SSH and the panel, optionally the services'
  ports and every port for your own address (also whitelisted in cPHulk),
  in one guarded change: without **Keep change** within 2 minutes the
  firewall goes off again and those rules are removed. The last rule
  opening SSH or the panel cannot be deleted while the firewall is on.
- **Security menu in the sidebar.** Overview, Firewall, SSH, Brute-force
  protection, Malware scan, Shell access, ModSecurity, Configure Security
  Policies, Compiler Access, SMTP Restrictions, cPHulk Brute Force
  Protection, Password Strength Configuration, Shell Fork Bomb Protection
  and Traceroute Enable/Disable are pages of their own. Email and Databases
  have sidebar menus too (mail server, mailboxes, queue, delivery reports,
  statistics, greylisting, tools; databases and users, database server,
  settings, connections, logs); the new DNS zone form is a modal.
- **cPHulk Brute Force Protection.** Failed logins from NimVor, webmail, SSH,
  IMAP/POP3, SMTP AUTH and FTP lock the account (NimVor sign-ins) or block
  the address, for the protection period or one day; blocks apply to NimVor
  and the login services, or at the firewall level (nftables, expiring on
  their own). Commands with the cPHulk variables (run as the panel's
  account, 15-second limit, shell-quoted values), root login and brute
  force notifications, an IP whitelist, whitelisted and blacklisted
  countries (DB-IP Lite, downloaded monthly or imported), a failed logins
  report, unblock and "Remove Blocks and clear report".
- **Configure Security Policies.** Limit logins to verified IP addresses
  (an emailed code for a new address), two-factor authentication per role,
  password strength and password age.
- **Password Strength Configuration.** Minimum strength and counts of
  special, numeric, alphabet, upper and lower case characters and length,
  for NimVor users, mailbox passwords and the root password.
- **Compiler Access, SMTP Restrictions, Shell Fork Bomb Protection and
  Traceroute Enable/Disable.** Compilers for root and chosen accounts only;
  only root, the mail server, Mailman and the panel may reach remote SMTP
  servers; process caps for accounts' sessions; traceroute for root only.
- **Security overview checks:** cPHulk, MySQL anonymous users (with a
  remove button), supported database version, strong password rules,
  "nobody" may not send email (Postfix authorized_submit_users), SSH
  version, fork bomb protection and traceroute.
- **Refreshed administrator and reseller interface.** Softer cards, a
  polished sidebar with an account card, a sticky top bar and **global
  search (Ctrl+K)** over every tool the viewer may open, with quick actions.
  The dashboard opens with a welcome strip and quick actions, colour-coded
  metrics and a **Tools & settings** grid of every area. **Resellers get
  their own dashboard** (customers, websites, plan use, notifications)
  instead of the server's, which showed server details they do not manage.
- **WordPress Toolkit, second part.** The installation page has a header
  with status and a tool strip (File Manager at the installation, Database
  browser, Logs, Clone, Sync, Security, Back up, Restore points) and tabs.
  New: debugging switches, password protection, wp-cron.php takeover (a
  cron job), hotlink protection, vulnerability protection (ModSecurity with
  the OWASP CRS plus daily checks against the WPVulnerability database),
  administrator and database password changes, the debug log, twelve
  security hardening measures each with rollback ("Secure" applies the
  recommended nine), automatic hardening of new installations, and staging
  (clone to another website with its own database, sync files and/or the
  database back, restore points saved before anything is replaced).
- **Dependencies are detected by capability.** Nginx modules (ModSecurity,
  Brotli) are missing, installed but not usable (with the reason) or
  working, whatever installed them (package, rpm, built from source, copied
  by hand, built into Nginx): module file, libraries resolved like the
  dynamic linker, `load_module` in the active configuration, test load.
  Programs (FFmpeg, Composer, Git, Certbot, ClamAV) count when present.
  The Packages page shows the real state and skips packages for what
  already works.
- **ModSecurity installer with backup and rollback.** *Security →
  ModSecurity → Install ModSecurity* installs the connector as one
  transaction: snapshot first; the distribution package when it would not
  touch Nginx, otherwise the official connector built for the exact
  installed Nginx from verified sources as a temporary unprivileged
  account; versioned files, test load, atomic `load_module` switch,
  `nginx -t`, reload; any failure rolls everything back (also after an
  interrupted run). Manual rollback on the page and with
  `nimvor modsec:rollback <id>`; records kept for a configurable time, the
  one in effect always. *Install Core Rule Set* separately (package or
  pinned release), starting in detection only; a new *Detection only*
  switch holds blocking until an administrator allows it.
- **File Manager trash.** Delete now moves files and folders to the
  website's trash; *Trash* in the toolbar restores them to where they were,
  deletes them permanently or empties the trash (with confirmation). Items
  are deleted automatically after a configurable number of days (default
  30). "Delete permanently instead" skips the trash. Backups leave the
  trash out; trashed files still count towards the disk quota.
- **Disk quotas are enforced.** Server → Resource limits → Disk quotas turns
  Linux user quotas on for the websites' file system (ext4: live remount,
  count, `/etc/fstab`; XFS: `/etc/fstab` and `rootflags`, then a reboot).
  Each account's plan disk space (with overrides; a reseller's covers its
  customers) is then set as its system users' hard limit, shared between
  them and re-divided every scheduler pass. Quota commands run in a
  short-lived systemd unit limited to `CAP_SYS_ADMIN`; the agent itself gets
  no new capability.
- **Monthly bandwidth is enforced.** An account over its plan's monthly
  bandwidth (a reseller's limit covers its customers) is blocked: its
  websites answer "509 Bandwidth limit exceeded" (certificate renewals still
  work) until the month ends, the plan or an override allows more, or an
  administrator resets the counter. Usage is now read every scheduler pass
  (5 minutes) instead of hourly. Blocks and unblocks are audited, the
  account is notified, the website dashboard and Users → Bandwidth over
  limit show the state. Administrators' websites are never blocked.

### Security
- **Accounts with administrator rights never run website code.** The agent
  refuses to use an existing Linux account as a website account, or to run
  any command (PHP-FPM pool, cron, workers, deploys, WP-CLI, terminal) as
  one, when it is in a privileged group (sudo, wheel, adm, docker, lxd,
  disk, shadow, …) or named in `/etc/sudoers` / `/etc/sudoers.d`. Before,
  a compromised panel could name such an account and gain root through its
  sudo rights.
- **ModSecurity build is not trusted blindly.** A pre-existing
  `nimvor-build` account that NimVor did not create is refused (the name is
  now reserved for websites), build outputs are read without following
  links and only from inside the build folder, and installed files are
  copied only from regular files.
- SSH/SFTP keys, passwords and shells are never given to an account with
  administrator rights.

### Fixed
- Installing the Core Rule Set no longer overwrites a website's ModSecurity
  mode changed at the same time.

### Changed
- **File Manager paths:** any path through a `.nimvor-*` folder (trash,
  quarantine, temporary files) is refused, not only one ending in it.
- **Web terminal sign-in uses the Linux account's password.** A website's
  terminal now signs in as its Linux account with that account's own
  password (the SSH/SFTP one in `/etc/shadow`), instead of re-confirming
  the panel password.
  - The browser sends the password to the agent only, inside the
    WebSocket; the agent checks it with PAM's `unix_chkpwd`. The panel
    never receives, stores or logs it.
  - Wrong passwords: three tries per connection, and five per 15 minutes
    per account or address block sign-in.
  - Changing the password, turning shell access or password login off,
    or suspending the account ends its open terminals.
  - Accounts in privileged groups get no terminal.
  - Root shells (when enabled) still confirm the panel password and
    authenticator code.

### Added
- **Convert an addon domain into an account** (*Subdomains & addons* →
  *Convert to account*).
  - Creates a new login and system account; nothing is copied.
  - Files are re-owned in place; databases (and database users only they
    use), the DNS zone and the email domain change owner.
  - Cron jobs, workers and FTP accounts (with their passwords) move to the
    new account; the domain's subdomains go with it.
  - Everything is put back if a step fails.
- **Forms without page reloads.** Create, change and delete forms submit
  in the background.
  - The page updates in place, keeps its scroll position and shows the
    result as a notification.
  - The server's checks (CSRF, permissions, validation) are unchanged.
  - The file manager and pages with their own scripts submit as before.
- **Create and edit forms in windows (Bootstrap modals).** Databases and
  users, FTP accounts, mailboxes and forwarders, subdomains and addon
  domains, backups, cron jobs, workers, firewall rules, IP addresses,
  ModSecurity per website, and the FTP and Fail2ban settings.
  - A refused save reopens the window with its errors.
  - Links such as `#new-database` open the window.
- **WordPress Toolkit** (*WordPress* in the sidebar, and a *WordPress*
  page per website).
  - Finds installations in websites by reading files only, as the
    website account.
  - Shows versions, updates, plugins, themes and the database, with
    security and health checks and fixes.
  - Management: core, plugin and theme updates (background jobs);
    plugins and themes on or off, with automatic updates; automatic core
    updates; maintenance mode; hardening; search-engine visibility; core
    file verification.
  - One-time administrator sign-in links (HTTPS only).
  - Runs a pinned, checksum-verified WP-CLI as the website account,
    without the site's plugins and themes. Controlled by the Feature
    Manager (*WordPress Toolkit*).
- New WordPress installations get the standard "That's all, stop
  editing!" line in `wp-config.php`, so tools can add settings to it.
- **ModSecurity manager** (Security → ModSecurity): the Nginx connector
  with the OWASP Core Rule Set (paranoia level, anomaly thresholds) and
  validated custom rules as rule vendors.
  - Per website: off, detection only or on, which vendors apply, and
    single rules turned off.
  - Recent blocked/detected events, with "turn this rule off here".
  - *Update rules* updates the package; if the new rules do not load,
    the Core Rule Set is turned off automatically.
  - Every change checked with `nginx -t` and rolled back on failure.
  - Website owners get a Web firewall page to switch their own website's
    mode; rules stay with administrators.
- **Web terminal**: a shell in the browser (xterm.js) on each website's
  Terminal page, for accounts with shell access (jailed or normal) whose
  plan includes SSH.
  - Opening one asks for the password (and authenticator code) again.
  - The agent hands out single-use tickets bound to the browser's
    address and serves the WebSocket on loopback behind the panel's
    Nginx site (`install.sh --public-https` sets it up).
  - Each session is a systemd unit as the account, with its sandbox and
    resource limits; idle and maximum times, three per account.
  - Signing out ends the sign-in's sessions.
  - *Server → Web terminal* lists open sessions and can close them.
  - Root shells stay off unless root sets `terminal_root` in
    `/etc/nimvor/agent.json`.
- **Resource limits per account (cgroups)**: plans set CPU %, memory,
  processes and disk read/write speed. Each limited account gets a systemd
  slice, and everything the account runs is counted in it:
  - its websites' PHP (a per-account PHP-FPM master),
  - its cron jobs (run through `systemd-run`),
  - its workers and the commands the panel runs for it.

  The same limits also apply to its SSH/SFTP logins. Accounts cannot leave
  their slice, and personal crontab and `at` jobs are refused for limited
  accounts. The limits persist across reboots and apply at once when plans
  change, websites are added or removed, or accounts are suspended; the
  scheduler reconciles them. *Server → Resource limits* shows current use.
  Network bandwidth is not limited (cgroup v2 has no network controller).
- **IP addresses** (administrators):
  - a pool of addresses websites may be bound to (shared, dedicated or
    reserved with a reason), with usage and whether the server has each
    one;
  - routed IPv6 ranges made local through a loopback route kept by
    `nimvor-ipv6-ranges.service`, refused when they overlap an on-link
    prefix or contain a gateway, with address allocation;
  - per-website IPv4/IPv6 listen addresses (Nginx checked before reload)
    with A/AAAA records following, rolled back if the DNS server refuses;
  - a migration wizard (review, confirm, per-website results);
  - a non-destructive pool rebuild.

  Network interfaces are not configured by NimVor; an address must exist
  on the server first.
- **SSL/TLS section** (administrators):
  - SSL hosts: every host name Nginx serves with its certificate state,
    names not covered, and renewal status;
  - certificate store: all certificates with where they are used;
    deletion of unused ones;
  - private keys and CSRs made on the server, where the key never leaves
    it; optional self-signed certificate; installing the CA's certificate
    against the stored key;
  - a server-wide TLS profile (TLS 1.2+1.3 or 1.3 only, Mozilla
    intermediate ciphers, session tickets) in one Nginx snippet included
    by NimVor websites and webmail, checked with `nginx -t` and rolled back
    on failure.

  Certificate installs now also check the chain order, the validity start
  and that the website's domain is covered.
- **Database server manager** (Databases → Database server, for
  administrators):
  - status and resources: connections, queries, InnoDB buffer pool,
    temporary tables, traffic, data size;
  - connection details;
  - a fixed set of settings in NimVor's own option file, checked by the
    server program and applied live where possible, rolled back on
    failure;
  - a restart that checks the option files first, waits for the server to
    answer, and restores the previous settings if it does not come back;
  - flush privileges, logs and hosts;
  - connection list with stop query / end connection.

  Networking (bind-address) is not changed.
- **Database browser**:
  - search across all columns;
  - table status (engine, sizes, row format, auto-increment, dates), the
    database's size, character set and collation, and foreign keys;
  - structure changes from forms, with an SQL preview: create tables;
    add, change and drop columns (types from a fixed list); indexes,
    primary keys and foreign keys; rename, optimize, analyze, check,
    repair, empty and drop tables;
  - CSV export of a table or the matching rows, and CSV import with
    column mapping and duplicate handling, all or nothing;
  - SQL console highlighting, per-database query history (kept in the
    browser) and result paging.

  All of it runs as the database's own browser account, so it cannot
  reach other databases.
- **DNS zone editor**: search, type filter and sorting; one add/edit form
  with the fields of each record type (SRV service, protocol, priority,
  weight, port and target; CAA flags, tag and value); shortcuts for common
  records; PTR records in reverse zones; conflict checks before anything
  reaches BIND (a CNAME next to other records or at @, duplicates) and
  warnings for common mistakes (fewer than two name servers, targets that
  are CNAMEs or do not exist, private addresses, very short TTLs, several
  SPF records, MX without SPF, `+all`); records can be turned off without
  deleting them; bulk turn on / turn off / delete; export of the served
  zone file and import of a BIND zone file (pasted or uploaded), with the
  lines that were left out listed and explained.
- **Email administration** (administrators; Email → Email administration):
  - Mail server: Postfix, Dovecot, OpenDKIM and Rspamd with state,
    start-at-boot, version, start / reload / restart; `postfix check`
    and `doveconf -n` results; the latest mail log lines; structured
    settings (largest message, recipients per message, queue and bounce
    lifetimes, per-client connection and message rates, HELO required,
    VRFY, outgoing TLS level, IP versions, smart host; Dovecot IMAP
    connections per user and address, failed-login delay, oldest TLS
    version, login greeting). Values are validated, checked by Postfix and
    Dovecot before reload, restored on failure, and kept when email is set
    up again. No free-form configuration editing.
  - Mail queue: every queued message with queue, sender, recipients,
    size, age and why delivery was deferred; message headers; deliver
    now, hold, release, delete (with confirmation) for selected messages;
    retry all deferred.
  - Delivery reports: each delivery attempt (sent, delivered here,
    deferred, bounced, rejected) with DSN, reason, relay and delay,
    filtered by address and status, for the last hour to 30 days.
  - Statistics: received, sent, delivered, deferred, bounced, rejected,
    logins and failed logins over time; relayers (mailboxes, server
    accounts such as a website's PHP, clients) and a sent summary by
    sender domain. Read from the journal or /var/log/mail.log / maillog.
- **Central settings page** (Settings): every panel setting sorted into
  categories (General, Server, Security, Websites and PHP, Email, DNS,
  SSL/TLS, Databases, Backups, Monitoring and alerts, Resource limits,
  Integrations, System), each saved on its own and returning to its tab
  (`/settings#dns`), with links to the pages that keep related settings of
  their own (server, PHP, mail server, greylisting, security, plans…). It
  uses the same settings store; nothing moved or was duplicated.
- **NimVor services** (Services → NimVor): state of the agent, panel,
  scheduler, greylisting, DKIM and FTP services with a restart button
  (server administrators). The agent and the panel restart two seconds
  after answering, so the request is not cut off; the panel can no longer
  be stopped, or restarted mid-request, from the services table.
- **Root password** (Server, administrators only): confirmed with the
  administrator's own panel password; at least 14 characters with three
  character classes. The agent hashes it (SHA-512 crypt) and gives
  `chpasswd -e` only the hash; the password is never logged, stored or
  returned, and the audit log records only that it changed.
- **Live statistics** (Monitoring → Live, server administrators): CPU
  (model, architecture, sockets/cores/threads, frequency, use per logical
  CPU), memory, swap, load, uptime, processes (running, threads, zombies),
  network interfaces with current in/out rates, totals, errors and drops,
  disks, and the busiest processes by CPU and by memory (program and user
  only; command lines are not shown, they can carry passwords). Updated
  every 3 seconds without reloading; paused while the tab is hidden or on
  request. History and alerts stay on the Monitoring page.
- **FFmpeg** (Server → FFmpeg): install, update and uninstall (refused
  when other packages need it), version and state; the Ubuntu/Debian
  package `ffmpeg`, on AlmaLinux/Rocky EPEL's `ffmpeg-free` (without
  patent-encumbered codecs; no third-party repository). Per hosting plan
  (Plans → FFmpeg, off by default): only accounts whose plan includes it
  (for a reseller's customers, the reseller's plan too) and
  administrators' websites can run it. The programs belong to root and the
  group `nimvor-ffmpeg` with mode 0750 (kept through package updates by
  dpkg-statoverride, applied again after package jobs on RHEL), and the
  group's members follow the plans (at once when a plan is saved, else
  within five minutes); suspended accounts lose access and PHP is reloaded
  for accounts that lose it. It does not stop users from running a
  program they upload themselves.
- **Disk usage by folder** (website → Disk usage): the size and number of
  files of each folder in the website folder, the files lying there and
  the domain's mailboxes, measured by a background job (the page stays
  usable; the job window shows progress); sort by size, name or files;
  open a folder to measure inside it. Links are not followed.
- **Directory listing** per website (Advanced → Files and folders): off by
  default (folders without an index page answer 403); when on, nginx lists
  their files (`autoindex on`). Not offered for proxy websites.
- **File permission repair** per website (Advanced → Files and folders):
  a check lists files and folders that are not owned by the website's
  account, belong to another account's group, are writable by anyone,
  carry set-user/group-ID bits or cannot be read by their owner; Repair
  fixes exactly those. Deliberate choices such as a private 0600
  configuration file or group-writable folders are kept. Symbolic links,
  special files, other filesystems and extra hard links to files the
  account does not own are never touched, and a website folder that is
  not already the account's is refused.
- **Email authentication checker** (Email → domain → Check DNS): looks up
  the published DNS and reports Pass, Warning, Fail or Missing with an
  explanation for the mail host name (points to this server), MX (delivers
  here, or elsewhere by design with remote routing), SPF (evaluated for
  this server's address per RFC 7208, several records detected), DKIM
  (published key compared with the signing key), DMARC (policy) and
  reverse DNS of the server's address (PTR and forward confirmation). The
  required and recommended records and "Add to DNS zone" stay as before.
- **Email administration tools** (Email administration → Tools): mail
  troubleshooter (how mail to an address is routed: mailbox with filters,
  autoresponder and spam filter, forwarders and loops, catch-all, remote or
  backup routing, external MX or smart host, or refused as unknown) and
  repair of mailbox ownership and permissions (vmail, no access for
  others; links and special files are skipped and never followed).
- **Greylisting** (Email administration → Greylisting): triplet
  greylisting (sender IP, from, to) by NimVor's own Postfix policy service,
  which runs as an unprivileged, socket-activated systemd unit
  (`nimvor-greylist`, DynamicUser, no capabilities; `systemd-analyze
  security` exposure 1.1). Settings: on/off, initial deferral, resend
  acceptance period and record expiration (minutes), bypass for senders
  whose SPF passes, automatic trust of newly listed providers. Trusted
  hosts (addresses and ranges with comments; add, edit, delete). Common
  mail providers (Google, Microsoft, Yahoo, Apple, Amazon SES and others)
  with Trust and Auto update: their ranges are read from their SPF records
  (on demand and daily). Report of all triplets with deferred and accepted
  counts, create, block expire, must retry and record expire times;
  search, status filter, sorting, pages, removal of expired, selected or
  all records. Postfix asks the service with `default_action=DUNNO`, so
  mail is accepted, not deferred, if the service is unavailable.
- **Email filters and autoresponders** per mailbox (Email → domain →
  mailbox → Filters): conditions on From, To, Cc, Reply-To, Subject,
  List-Id or body (contains / is / begins / ends, or their negation; all
  or any), actions move to folder, forward, send a copy, mark as read,
  delete, stop; enable, disable, edit and delete. The autoresponder has a
  subject, message, reply interval and optional date range. Rendered to
  the mailbox's personal Sieve script from validated fields (users never
  write Sieve), compiled with sievec, rolled back on failure.
- **Mail routing** per domain: local, backup (queued for the primary MX
  through Postfix relay_domains) or remote (mail from this server to the
  domain goes to its own mail server; local aliases for it are not
  applied).
- **Shell access for website accounts** (administrators; Security → Shell
  access): per account or for all accounts at once. Disabled (default,
  SFTP only), jailed (a bubblewrap sandbox: `/usr` and a short list of
  `/etc` read-only, only the account's website folder writable, private
  `/tmp`, processes and IPC, other accounts invisible, no_new_privs, SFTP
  inside the sandbox too) or normal (a shell on the host, with a
  warning). A shell exists only while the account's SSH/SFTP login is on,
  with its keys in root-owned files. Plans whose feature list leaves out
  "SSH shell & web terminal" get no shell; the scheduler removes shells a
  plan no longer includes. The installer installs bubblewrap and, where
  AppArmor restricts user namespaces (Ubuntu 23.10+), a profile that lets
  only the jail's group-restricted bubblewrap copy create them.
- **Feature Manager** (Plans → Manage feature lists): named feature lists
  (databases, email, DNS, file manager, SSL, subdomains, FTP, cron,
  backups, application installer, Git, workers, Redis, logs, statistics,
  malware scan, PHP & website settings) assigned to hosting plans. A
  feature that is off is refused by the server for pages, form posts and
  the API, and disappears from the menus; a reseller's customers get only
  what both plans include. Staff accounts are not limited.
- **Per-account limit overrides** (administrators; account page → Plan
  and limits): raise or lower any plan limit for one account (e.g. 25 GB
  on a 10 GB plan) without changing the plan; the page shows plan,
  override and the value in effect. Recorded in the audit log.
- **Plan upgrade/downgrade page** with a side-by-side comparison of every
  limit, current usage and limits the account is already over.
  Administrators and resellers (for their customers, with their plans).
- **Bandwidth over the limit** (Users → Bandwidth over limit): accounts
  over their monthly limit with use, limit and excess; suspend, unsuspend
  or reset this month's counter (earlier months are untouched).
- **Bulk account termination** (administrators): select accounts on the
  Users page; the next page lists every website, mailbox, database and
  DNS zone that will be removed and asks for TERMINATE. Accounts are
  removed one by one through the normal delete paths, with a result per
  account; a reseller with unselected customers is skipped.
- **Account suspension** (administrators; Users → account → Account
  status): a suspended customer or reseller (and a reseller's customers)
  cannot sign in or use API tokens; its websites go offline, cron jobs and
  workers stop, mailbox logins are refused (IMAP, POP3, webmail, SMTP AUTH;
  incoming mail is still delivered), database users are locked, and the
  website accounts expire, which refuses SSH/SFTP (keys included) and
  locks their FTP accounts. Nothing is deleted; each object keeps its own
  on/off setting, and unsuspending restores them. A failed part is
  reported and can be retried.
- **Malware scans (ClamAV):** install ClamAV under Packages; Security →
  Malware scan shows the engine and signatures, updates them, and sets a
  schedule (nightly to monthly, 1:00–6:00) and quarantine. Each website
  has a Malware scan page (scan now, last result, history). clamscan runs
  as the website's own account; quarantine moves infected files into the
  website's `.nimvor-quarantine` folder (mode 0000) without following
  links out of it. The owner is notified of infected files; a scan
  without signatures fails instead of reporting "clean".
- **Create a new account:** login, password (generate), plan, PHP
  version, spam filter and Spam Box, mail routing, reseller, and DNS
  options (DKIM, SPF `v=spf1 +a +mx +ip4:… ~all`, DMARC `p=none`,
  registrar name servers, overwrite) with the first website in one step.
- **New websites get their DNS zone** (SPF, DMARC, and DKIM when email is
  hosted here); subdomains go into the parent's zone.
- **Automatic SSL:** a Let's Encrypt certificate once the domain points
  to this server (checked for up to 3 days; a setting).
- **Plan resources:** monthly bandwidth, FTP and email accounts, quota
  per mailbox, subdomains, parked and addon domains; enforced, with a
  "Plan usage" panel for customers and bandwidth alerts.
- **Additional PHP directives per website** (61 allow-listed php.ini
  settings; paths must stay inside the website).
- **"Coming soon" start page** (Bootstrap) for new websites.

### Changed
- Hosting customers and resellers no longer see server-level PHP-FPM
  settings (process manager, max processes, disabled functions).
- **Administrator and reseller list pages in a table style** (Websites,
  Databases, FTP, Security): an info bar, a row of actions with the
  service and its version, and tables with inline operations ("Manage |
  Log | ⋮"), search, filters and pages of 10–100 rows.
  - Websites: a status switch per row, completed backups, quick links
    (files, databases, statistics, PHP version) and days left on the SSL
    certificate (resellers see only their own websites' certificates).
  - Databases: "Databases" and "Users" tabs; Permission, Import, Dump and
    Delete per database; Assign, Remote, Password and Delete per user.
  - FTP: the FTP address, "Add FTP" for a website, settings in a panel.
  - Security: tabs across the top; an overview with SSH logins (today,
    yesterday, 7 days; last success and failure, read from the SSH
    server's journal), the last panel sign-in, and a safety rating from
    the security checks; firewall rules as a table (protocol, port,
    whether something listens on it, strategy, direction, source,
    remarks) with inbound/outbound filters; SSH settings as rows.
- **Hosting customers get a simple layout:** no sidebar, and their
  websites as cards (search, sort, status filter). The site page follows
  the familiar hosting-panel pattern: a details header and "Site
  managing" tiles, with Delete and Disable at the top. Administrators
  can switch between cards and the list.
- **SQL import** into a website's database (upload `.sql`/`.sql.gz`, or a
  file in the website).
- **Cron:** a Logs page per job with its runs as a table (start,
  duration, exit code, trigger, output), and an optional per-job email of
  the output.
- **Remote access for database users** (an IP address, a network or any
  host), and "Assign to database".
- **Subdomains and addon domains:** websites under the same site
  account, with an optional A record in the parent's zone.
- **Website statistics (AWStats):** updated every 6 hours as the
  website's account; the panel draws the report from AWStats' data.
- **PHP → version → Settings:** manage extensions (install, remove, switch
  on or off; removals that would take other packages along are refused,
  and the panel's own extensions are protected), edit php.ini settings
  with a form or a text editor (in NimVor's own `99-nimvor.ini`, allowlisted
  and type-checked), and set server-wide PHP-FPM options. Each change is
  checked with `php-fpm -t`, reloaded, and undone on failure.
- **Website → PHP & settings → Advanced PHP-FPM:** process manager
  (ondemand, dynamic, static), process counts, idle timeout, requests per
  process, request timeout and slow log per website.
- **`install.sh --public-https[=8443]`:** the panel at
  `https://SERVER-IP:8443/` like other panels, instead of an SSH tunnel.
  Nginx serves it with a self-signed certificate for the server's
  addresses (replaceable with a real one); the panel keeps listening on
  127.0.0.1 only. The installer checks the Nginx site with `nginx -t`
  (removing it again if rejected), makes sign-in cookies HTTPS-only,
  opens the port in UFW or firewalld, handles SELinux, and checks the
  panel answers. Works on an installed server with `--reinstall`.
  The panel now treats a request as HTTPS when a trusted proxy says so
  (`X-Forwarded-Proto`), so HSTS and security-key origins are right
  behind it; from any other peer the header is ignored.
- **Recovery onto a new server:** *Find backups* on a remote storage adds
  the backups found there to the panel, so they can be restored on a new
  server after copying the old backup key. Only backups encrypted with
  that key are added, and their manifest must be authenticated by it
  (backups now carry a manifest MAC), so someone who can write to the
  storage cannot plant a backup or move one to another website.
- **Notifications:** a bell in the top bar, a notifications page and a
  dashboard card with the results of background jobs and monitoring
  alerts.
  - Failures of any job are reported, whoever started it and even if nobody
    watched it (the scheduler follows unfinished jobs); long jobs are also
    reported when they finish; refused deploy webhooks and jobs that could
    not start are reported.
  - Customers and resellers see their own websites' results and alerts
    (certificates, backups, quotas); server matters stay with
    administrators.
  - Per-user read state, filters, and an opt-in "email me about failures"
    through the panel's email settings.
  - `GET /api/v1/notifications` and `POST /api/v1/notifications/read`.
  - Kept 90 days; the count refreshes without keeping an idle session
    alive.

### Changed
- Automatic backups are set up by administrators only; customers see the
  schedules read-only.
- DNS zones and mail domains attached to a website are visible to its
  owner, including ones an administrator created.
- Let's Encrypt notices go to the account's email (shown, not asked).
- **Website dashboard:** *Websites → Manage* opens a hosting dashboard
  instead of server details. It has a summary (status, PHP, HTTPS, SSL,
  disk, last backup), "Search features…" with keyboard navigation, quick
  actions, and feature cards grouped as Files, Databases, Email, Domains,
  Applications, Performance, Backups, Automation and Security. Links
  follow the user's permissions.
- **Website menu:** it replaces the 15-tab bar. It is nested under
  Websites in the sidebar, the same on phones ("Website menu"), with a
  breadcrumb, so there is no sideways scrolling.
- **Advanced:** server details (system user, folders, PHP-FPM limits,
  the generated Nginx configuration, recent tasks) moved here. Disable,
  reload PHP and re-apply are in a Danger Zone, and delete is separate
  and still needs the domain typed. These actions return to Advanced.
- **Section pages:** Databases, DNS, Email, Backups, SSL, FTP / SFTP, cron
  and workers share one pattern:
  - a toolbar with a count, a filter and a "+ Add" button that opens
    the form in place (also from links such as `#new-database`, and
    after validation errors)
  - empty states
  - status columns (database present, mailbox usage and fullness, zone
    live)
  - destructive actions in danger cards
  - DNS records shown as Type | Name | Value | TTL, with shortcuts for
    common records
- **Email and DNS stay inside the website.** They offer to set up a mail
  domain or zone there. Validation errors return only to that page,
  whose address is checked against a strict pattern.
- On phones the top bar wraps, and the account button shows only its
  icon.
- **Packages page:** installed components show an "Installed" badge with
  their version. "Install" no longer reloads the page: it adds the
  component to a queue, a window lists the queued components with their
  state and the log of the one being installed, they are installed one
  after another, and each row turns into "Installed" when done. The
  window can be closed (installs continue) and reopened with "Queue".
- **Support levels:** Ubuntu 22.04 and 24.04, AlmaLinux 9, Rocky Linux 9
  and RHEL 9 are supported; Ubuntu 26.04 and AlmaLinux, Rocky Linux and
  RHEL 10 are previews: they install and are tested the same way, but are
  not yet recommended for production. The installer warns on a preview
  system, the agent logs it, and the dashboard and Server page show a
  "preview" badge (`system.info` reports `preview`).
- Website owners (and their resellers) can open the log of any job run on
  their website, not only the ones they started.
- Webhook deployments and scheduled backups are tracked like jobs started
  in the panel.

### Security
- **Website file symlinks:** `db.import` (a website path) and cron's
  "Run now" log append opened website files as root, following symlinks.
  A website's user could have leaked a root-only file into an import log,
  or appended their command's output to a file such as `/etc/crontab`.
  Both now open website files confined to the website (os.Root).
- **System accounts:** the website form let a hosting customer name an
  existing account (another customer's, or a server login), and the agent
  used it. Customers may now reuse only their own websites' accounts; a
  new name must not exist on the server (`new_user`). Deleting a website
  no longer removes an account that a static or disabled website still
  uses.
- Server backups are always encrypted, also when kept only on the server:
  they contain the agent token, the panel key and TLS private keys, and
  local backups can be downloaded and are copied by host backups. The
  agent refuses an unencrypted server backup; the panel shows "Always
  encrypted" instead of the switch. Website backups keep the choice.
- SQL imports (database restores and the agent's `db.import`) run the
  `mysql` client with its own commands turned off (`--sandbox` on MariaDB,
  `--commands=OFF` on MySQL). The client runs as root, and a line such as
  `\! command` in an imported file ran that command. A client that cannot
  turn them off is refused with a message to update it.

### Documentation
- CI runs the virtual-machine tests (six systems) only when started by
  hand or for a release; every push runs the quick jobs, and a newer push
  cancels the run it replaces.
- Installation guide: hardware, network ports, DNS and mail prerequisites,
  what uninstalling leaves behind (websites keep running; the backup key
  and backups are kept even with `--purge`), limits and known limitations.
- Step-by-step recovery onto a new server (the previous "restore drill"
  paragraph described steps that could not be carried out).

### Fixed
- **A customer's website said "DNS … is not hosted here"** when an
  administrator had created the zone (or email domain) by typing the
  domain on the DNS or Email page instead of choosing the website. A
  zone or email domain for exactly a website's domain now belongs to
  that website and its owner however it was created, also when the
  website is created afterwards; existing ones are linked on upgrade
  (only those no other account owns).
- **Websites page warned "skipped /etc/nginx/modules-enabled/…: outside
  permitted configuration roots"** on Ubuntu with Nginx dynamic modules
  installed: those files link to the package's `load_module` stubs in
  `/usr/share/nginx/modules-available` (on RHEL: `/usr/share/nginx/modules`),
  which the Nginx scan now reads. No other folders were added.
- The Packages page showed every component as not installed ("Install")
  on every system: the dpkg-query/rpm format held real line breaks, which
  the agent refuses in command arguments, so the query never ran. It now
  passes `\n` for the tools to expand; installed components show their
  version.
- `install.sh --reinstall` from a source checkout installed the agent
  built earlier (`dist/nimvor-agent`) even after `git pull` brought newer
  sources, so agent fixes did not arrive. It now rebuilds when the
  sources are newer than that build (without Go it warns and keeps it).
- Saving fail2ban settings failed with "Could not find server" when the
  fail2ban service was stopped (e.g. just installed and not running): a
  reload needs a running service. NimVor now starts it, waits until it
  answers, and when it does not start shows fail2ban's own log; saving
  unchanged settings also starts a stopped service. BIND checks that
  fail without printing anything now say why (exit status, not found).
- After a background task (installing a component, a backup, …) the page
  kept showing the old state when its window was closed without "Reload
  page": an installed component still offered "Install". Closing the
  window after the task ended now reloads the page; closed earlier, the
  task is followed and a notice says when it is done.
- **Webmail on Ubuntu 26.04.** Ubuntu's Roundcube 1.6.11 declares its own
  `array_first()`, which PHP 8.5 has built in, so it stopped with a fatal
  error and NimVor refused webmail there. On PHP 8.5 and later NimVor now
  turns the built-in off for Roundcube's pool and database step only
  (Roundcube's own function does the same). Websites' PHP is not changed.
- **Background workers never started on an installed server.** The
  worker's launcher was kept in `/var/lib/nimvor-agent` (0700 root), which
  the website account it runs as cannot enter. Launchers are now in
  `/var/lib/nimvor-workers` (0711 root), each readable only by its own
  website account (it contains the worker's environment variables).
  Workers created before this version: open each one and save it again.
- Workers could not unpack archives on Ubuntu 26.04: `RestrictSUIDSGID`
  makes `openat2()` fail and tar 1.35 does not fall back. Workers no
  longer set it, as the other commands run as a website account already
  do not. The setting only stopped the account creating setuid/setgid
  files, which it can do anyway through cron, PHP or SFTP, and which
  give nothing inside the worker (`NoNewPrivileges` stays).
- Changes to the web server configuration no longer run at the same time:
  two website changes (or a website change and a certificate renewal,
  webmail change, import or reload) could have one's `nginx -t` see the
  other's half-written files and roll back for no reason of its own.
- History no longer grows without limit: the scheduler removes job records
  90 days after they settled, deployments after 90 days (always keeping
  the latest 20 per website) and audit records after 365 days
  (`audit.retention_days` in `/etc/nimvor/panel.php`; `0` keeps them
  forever). Each audit removal is itself recorded.
- Backups and restores no longer fill the disk. Backup files and downloads
  stop before less than 512 MiB would be left (the partial files are
  removed); a restore first checks that the website's and MySQL's disks
  have room for the restored data and changes nothing otherwise. Backups
  now record their sizes before compression for this.
- Installer: the PHP extension check could report an installed extension
  as missing (`php -m | grep -q` under `pipefail`: when grep stops early,
  php is killed by SIGPIPE and the check fails). Seen on AlmaLinux 10 in
  CI; reproduced locally (1 in 300). The module list is now read once.
- Upgrade backups are verified: the panel database's checkpoint must
  complete (its result was ignored, so a copy could miss the latest
  changes), the copy must pass SQLite's integrity check, and checksums of
  the whole backup are recorded. Rollbacks check them first and refuse a
  damaged or changed backup. `--rollback` now warns that panel changes
  made since the upgrade are lost, with the audit-log count.
- Installer: running it again after an interrupted installation now says
  what is missing and prints the `--reinstall` command that completes it
  (keeping configuration, token, key and database), instead of only
  "already installed, use upgrade.sh". The agent token and panel key are
  written atomically, and the summary reports the actual write mode.
- RHEL 10, AlmaLinux 10 and Rocky Linux 10: Redis features work with
  Valkey, which replaces Redis there (`valkey` package and service,
  `/etc/valkey/valkey.conf`, `valkey-cli`).
- Redis 6.0 (Ubuntu 22.04): per-website ACL users are created without
  Pub/Sub channel rules, which that version does not support, with a note.
- Ubuntu 26.04: extracting backups and WordPress archives failed in the
  site-account sandbox (`RestrictSUIDSGID` blocks the `openat2` call tar
  1.35 uses). Setuid/setgid bits are now removed from extracted files
  instead.
- Deleting a mailbox reports mail it could not move to the trash instead
  of ignoring the error.
- Deleted websites' files and mailboxes' mail could not be moved to the
  trash when they were on another filesystem than `/var/lib/nimvor-agent`
  (a separate `/home` or `/var/vmail` disk; Ubuntu 26.04's `/tmp` in
  tests). The trash is now `.nimvor-trash` in the websites folder and in
  `/var/vmail` (root only, same disk: a rename that keeps owners and
  labels).
- Upgrades no longer interrupt background jobs: `upgrade.sh` waits until no
  restore, deployment or backup is running (`--wait`, default 30 minutes)
  and changes nothing if one still is; the agent, when stopped, lets
  running jobs finish (up to 5 minutes) instead of abandoning them, and
  its unit no longer sends SIGTERM to the commands a job is running.
- Changes to Postfix (enabling the spam filter, new mailboxes and domains)
  are reported only once Postfix applies them: a message received right
  after `postfix reload` could still be handled by an smtpd started before
  it, with the old settings (seen in tests as an unscanned GTUBE message).

## [1.0.0-rc1] — 2026-09-25

First release candidate. It contains the work developed as 0.5.0 (never
released on its own): phases 5–28 on top of the 0.4.0 foundation, hosting
services added afterwards, and the fixes from the 1.0.0-rc1 release audit
(`docs/release/1.0.0-rc1-audit.md`). Write actions stay off until the agent
runs with `allow_write_actions` (`install.sh --enable-writes`).

### Breaking changes
- None for data or configuration: installations of 0.4.0 or 0.5.0 upgrade
  with `installer/upgrade.sh` (tested with real 0.5.0 data, see Testing).
- Resellers and customers no longer see the server-wide inventory pages'
  data for other tenants (see Security). Pages that showed it now show only
  their own websites, and never system cron jobs.
- Release archives no longer contain the test suites and test fixtures.

### Security
- **Fixed — tenant isolation (release blocker):** customers and resellers
  could open the Domains, PHP, SSL and Cron pages. These showed the whole
  server inventory, including other tenants' domains, document roots,
  certificates, PHP pools and system cron commands (which may contain
  credentials). The inventory is now filtered to the user's own websites.
- New release-gate test suites:
  - an RBAC matrix: every route, for every default role that lacks the
    route's permission, gives 403 and never reaches the agent;
  - tenant isolation for every page and every `/sites/{id}`, database,
    mail and DNS route;
  - REST API isolation: read-only tokens cannot write, other tenants'
    resources return 404, deleted and malformed tokens are refused;
  - an adversarial file-manager sweep: every action with traversal,
    encoded, NUL, `/proc`, `/dev` and symlink paths.
- **Fixed — commands as a website account on Ubuntu 24.04 (release
  blocker):** under the installed agent service, backups, restores, cron
  "run now", deploy hooks and app installers failed with `operation not
  permitted`. On systemd 255 the agent's process lacks `CAP_SETUID`, and
  with `NoNewPrivileges=yes` it can never gain it. The agent no longer
  changes its own credentials: PID 1 starts these commands as the account
  in a transient unit with no capabilities, `NoNewPrivileges`, no
  setuid/setgid, a read-only system and an enforced timeout. The agent's
  own unit and sandbox are unchanged (`systemd-analyze security`: 5.8, as
  before). Standard input and output go through named pipes in
  `/run/nimvor-run` that only the account's own process opens; the agent
  never follows a replaced pipe.
- A command that reached its timeout is always reported as failed.
- Git deployment webhooks: a captured delivery can no longer be replayed to
  deploy again. Each signed body starts one deployment; a repeat is refused
  (409) and recorded in the audit log.
- Release archives are checked for test files, private keys and tokens
  before publishing. Releases are published only after the whole CI suite
  passes.

### Added
- **Write-path infrastructure:** file writer limited to an allowlist of
  NimVor-owned paths, change sets with backup/validate/rollback, background
  jobs with logs, allowlisted command runner extensions (commands for
  site accounts run unprivileged).
- **Websites (5):** PHP, static and reverse-proxy sites, aliases, redirects,
  enable/disable/delete, generated Nginx configuration validated with
  `nginx -t` and rolled back on failure; conflicts with existing vhosts are
  refused.
- **PHP (6):** install versions, per-site FPM pools and settings.
- **Databases (7):** MySQL/MariaDB databases, users, host patterns, grants;
  passwords stored only when asked (encrypted).
- **SSL (8):** Let's Encrypt issue/renew (webroot), custom certificates,
  HTTPS redirect and HSTS.
- **File manager (9)** confined to a website's folder; **log viewer (10)**
  with live tail.
- **Cron (11), workers (12)** as systemd units, **Git deployment (13)** with
  deploy keys and signed webhooks.
- **Redis (14):** settings, password, ACL users, flush.
- **Backups (15):** AES-256-GCM encrypted site/server backups, S3-compatible
  storage with multipart upload, schedules, retention, restore, download.
- **Security (16):** UFW rules, SSH hardening drop-in, Fail2ban jails and
  unbans; every change rolls back after two minutes unless confirmed;
  security audit.
- **Monitoring (17):** metric history, alert rules (disk, memory, load,
  certificates, agent down, quotas) and webhook notifications.
- **Packages (18) and server settings (19):** updates, installs, hostname,
  timezone, scheduled reboot.
- **Multi-server (20):** remote agents over TLS 1.3 with public-key pinning
  and client IP allowlist; `install.sh --agent-only --remote-access`.
- **Hosting users (21):** plans with limits, resellers and customers scoped
  to their own resources, disk quotas.
- **REST API (22):** personal API tokens (read or read/write, expiry),
  `/api/v1` with OpenAPI description.
- **Plugins (23):** admin-installed plugins with their own routes,
  permissions, navigation, events and settings; example plugin.
- **Application installer (24):** WordPress and Laravel.
- **Installer and upgrades (25–26):** `upgrade.sh` with pre-flight checks,
  backups and automatic rollback; scheduler timer; version file.
- **Import (27):** take over a website found by discovery — files are copied
  into a new NimVor website, the old vhost is disabled and the new one
  enabled in one validated reload (old configuration restored on any
  failure); the application's database is detected; imports can be undone.
- **Hardening (28):** two-factor sign-in (TOTP, replay-protected, recovery
  codes, admin and CLI reset); `bin/nimvor doctor` checks PHP, file modes of
  secrets, schema, database integrity, agent reachability/version and the
  scheduler; the agent's OpenAPI action list is generated from and verified
  against the registry in tests.

### Added after the phase work
- QR code for two-factor setup (built-in encoder), per-role two-factor
  requirement; server switcher and job visibility follow resource scope.
- Email: SMTP settings, alert emails, forgotten-password links.
- Restore of server configuration backups by component, with safety
  backup, validation and rollback; extract-only mode.
- CI job running every real-service test as root (nginx, PHP-FPM,
  MariaDB, Redis, UFW, SSH, Fail2ban, WordPress, Laravel); agent unit tests
  pass without root; reproducible release archives with provenance.

### Added: hosting services
- **File manager as a full page (cPanel-style):** tree, list, upload,
  editor and archive handling, confined to the website's folder and run as
  the website's account; works on phones.
- **Redis key browser and Memcached:** browse, search, view, edit and delete
  Redis keys (by database, with type-aware views and TTLs); Memcached
  status, statistics, settings (memory, connections, loopback listen
  addresses, only after confirmation) and flush.
- **Backup destinations:** besides S3-compatible storage, SFTP (host key
  pinned on first use and confirmed), FTP with explicit TLS (certificate
  pinned the same way), Google Drive (OAuth, drive.file scope) and a local
  folder. Destinations are tested before saving and credentials are stored
  encrypted.
- **Web database browser:** tables, structure, paged rows, edit/insert/
  delete by primary key and a SQL console with result limits, all through a
  per-database account that is locked between requests (its password is
  rotated each time); built-in MySQL client (native and caching_sha2
  authentication).
- **FTP and SFTP accounts:** FTPS accounts per website served by NimVor's own
  Pure-FTPd service (passive range, TLS, firewall), and SFTP-only accounts
  chrooted to the website with password or SSH keys; accounts are removed
  with their website.
- **DNS zones (BIND):** zones for websites with templates (web, mail, SPF,
  DMARC), all common record types, secondaries with notify and transfer;
  every change is validated with named-checkzone/named-checkconf, loaded
  and verified by querying the new SOA serial, and rolled back otherwise.
- **Email hosting:** Postfix, Dovecot and OpenDKIM for NimVor's mail
  domains.
  - Mailboxes with quotas, aliases and catch-all.
  - Submission on 587 with sign-in; a user may send only as their own
    addresses.
  - IMAP over TLS on 993; plain 143 is closed.
  - DKIM keys, with the MX, SPF, DKIM and DMARC records added to the DNS
    zone in one click.
  - Setup validates and restarts every service, checks ports 25, 587 and
    993, and restores the previous configuration if anything fails.
  - The domain page lists the settings for mail apps.
- **Dovecot 2.3 and 2.4:** the matching configuration syntax is written for
  the installed version (Ubuntu 22.04/24.04: 2.3; Ubuntu 26.04: 2.4);
  mailboxes are stored the same way.
- **Spam filtering (Rspamd):** Rspamd runs as a milter in front of Postfix.
  - Mail above the *Junk* score is marked and filed into Junk by a Sieve
    rule that runs before personal filters.
  - Mail above the *Refuse* score is rejected while the sender is still
    connected, so it bounces rather than disappearing.
  - Senders cannot set the spam header themselves.
  - NimVor writes only its own files in Rspamd's local.d; files it did not
    write are replaced only after confirmation. Changes are checked with
    `rspamadm configtest`.
- **Webmail (Roundcube):** installed from the distribution's packages and
  switched on for a host name.
  - NimVor keeps Roundcube's configuration and SQLite database in its own
    folders and never edits the package's files.
  - Roundcube runs in its own PHP-FPM pool and account, restricted with
    open_basedir, behind its own HTTPS Nginx site that runs only
    index.php.
  - It signs in to Dovecot and sends through submission as the user, so
    sender checks and DKIM signing apply.
  - A Let's Encrypt certificate for the host name is used when one exists,
    otherwise a self-signed one.
  - Each change creates or upgrades the database, loads the sign-in page to
    check it works, and rolls back if it doesn't.
- **Security keys (WebAuthn/passkeys)** as a second factor: ES256, RS256 and
  Ed25519 keys, several per account, sign-in counter checks, origin and
  relying-party verification; works together with TOTP and recovery codes.
- **AlmaLinux, Rocky Linux and RHEL 9 and 10**, supported alongside Ubuntu:
  - PHP versions come from Remi (for example `php83-php-fpm`).
  - Packages are installed with dnf, with NimVor's package names mapped to
    the distribution's (EPEL and Rspamd's repository included).
  - firewalld is supported as well as UFW: service ports are opened in
    whichever is active, and the firewall rule manager keeps its automatic
    rollback.
  - SELinux stays enforcing. NimVor labels what it creates (websites, mail
    storage, webmail data), turns on the booleans it needs (proxying,
    webmail connections, FTP) and labels a moved SSH port.
  - BIND is opened to the network for hosted zones (after confirmation),
    and Postfix listens on all interfaces.
  - Logs, fail2ban (journal), update checks (dnf, needs-restarting) and
    server configuration backups use the RHEL locations.
  - The installer supports these systems and sets up the panel's PHP 8.3.

### Changed
- `packages.install` accepts several components at once (`names`).
- String settings can be optional; new settings for DNS name servers,
  hostmaster address and default IPv4.
- Agent errors print their details with `%+v` (tests and logs).

### Testing
- `bin/nimvor doctor` prints PASS/WARN/FAIL and checks the server through
  the agent: disk space, Nginx, PHP-FPM, database server, Redis, certbot
  and backups.
- Installer end to end in CI on Ubuntu 24.04 and AlmaLinux 9. After
  `install.sh`, `tests/integration/postinstall.sh` drives the panel over
  HTTP: it signs in, creates a PHP website and checks it is served,
  creates a database, installs a certificate and checks HTTPS, makes an
  encrypted backup, damages the file and the database, restores and
  verifies them, then deletes the website.
- Upgrade from the previous release with real data
  (`UPGRADE_FROM=<ref> tests/integration/upgrade.sh`). Users, websites,
  databases, backups, an API token, encrypted secrets and audit history
  survive. The old password and token keep working. A failing migration
  rolls back, and `--rollback` restores the previous version.
- Real-service CI on Ubuntu now also covers Pure-FTPd, SFTP, BIND, Postfix,
  Dovecot, OpenDKIM, Rspamd and Roundcube; mail is actually delivered,
  filtered, signed and read over IMAP, and webmail signs in and sends.
- New CI job boots an AlmaLinux 9 virtual machine (KVM, SELinux enforcing),
  runs every real-service test and the installer inside it and prints any
  SELinux denials.
- Browser tests for the file manager, Redis browser, database browser,
  backup destinations and security keys (virtual authenticator).

### Fixed
- `upgrade.sh` now orders pre-releases before their release; plain
  version sort would have refused 1.0.0-rc1 → 1.0.0 as a downgrade.
- Restart PHP uses the distribution's FPM unit name (RHEL:
  `php83-php-fpm`).
- RHEL: the commands NimVor needs there (dnf, rpm, firewalld and SELinux
  tools) were missing from the agent's allowlist. Atomic writes now keep
  a replaced file's SELinux label, and restored configuration is
  relabelled. Redis 6.2 ACL users (`resetchannels`) are created
  correctly.
- The panel's test SMTP server wrote its transcript non-atomically (flaky
  test); the test authenticator now pads EC key coordinates to 32 bytes.
- Roundcube's pool sets `include_path` with `php_value`: Roundcube refuses
  to run when include_path is locked.
- `uninstall.sh` left the agent's write-mode drop-in behind.
- Configuration files NimVor rewrites without owning them (e.g. its include
  in `/etc/named.conf`) keep their owner and group; on RHEL BIND could no
  longer read `named.conf`.
- RHEL: the DKIM folder is `root:opendkim`, so OpenDKIM starts under
  SELinux; Postfix 3.5 accepts the TLS protocol setting (it had disabled
  TLS on submission) and email setup now checks STARTTLS on 587 and rolls
  back if it fails; Roundcube 1.5 finds NimVor's configuration folder, its
  default settings (`root:apache 0640` on RHEL, copied by the agent) and
  its IMAP and SMTP servers.
- Commands NimVor runs as a website account (deploy hooks, cron "run now",
  app installers) can send mail with `sendmail` again: inside their units
  it is NimVor's own sendmail, which submits the message over SMTP to this
  machine's mail server (Postfix's hangs there: its setgid `postdrop`
  cannot work with `NoNewPrivileges`). The system's `sendmail` is not
  changed.
- The WordPress installer no longer sends the "new site" e-mail, which hung
  under the sandbox (Postfix's setgid `postdrop` cannot work with
  `NoNewPrivileges`).
- Multi-server: the agent version is read correctly and failures are
  recorded as `version_mismatch`, `auth_failed`, `certificate_mismatch`,
  `refused` or `timeout` instead of plain `offline`.

### Known limitations
- Let's Encrypt issuance is tested only with a stand-in certbot (it needs a
  public domain).

## [0.4.0]

Phases 0–4: foundation, panel, agent, server dashboard and read-only discovery.

### Added
- **Foundation:** repository layout, MIT license, contribution and security
  policies, architecture and operations documentation, CI workflow, Makefile,
  development environment (`scripts/dev.sh`) with a fixture server.
- **Panel (PHP 8.3+):** dependency-free MVC core (container, router, views,
  middleware), SQLite with migrations, session authentication with Argon2id,
  login throttling, CSRF protection, strict Content-Security-Policy, RBAC with
  Administrator/Operator/Viewer roles, panel user management with
  last-administrator protection, settings, audit log, profile and password
  change (other sessions are invalidated), friendly error pages with
  reference IDs, CLI (`bin/nimvor`).
- **Agent (Go):** Unix-socket API with bearer token and SO_PEERCRED checks,
  named action registry with a write gate (`allow_write_actions`, off),
  uniform response envelope, OS abstraction (Debian family; RHEL scaffold),
  metrics collector with history, service status via systemd, allowlisted
  command runner (no shell), secret redaction, OpenAPI description.
- **Dashboard:** live CPU, memory, disk, load, network charts and service
  state; server information page; services page.
- **Read-only discovery:** Nginx configuration parser (includes, symlinks,
  disabled sites), websites correlated with PHP-FPM pools and certificates,
  PHP versions and pools, Let's Encrypt lineages, MySQL/MariaDB schemas from
  the data directory (no credentials), Redis, cron (secrets redacted), system
  accounts, firewall state; snapshots with checksum history; heuristics
  detecting sites managed by other panels.
- **Installer:** OS/requirement/conflict checks, `--dry-run`, hardened
  systemd units (agent filesystem is read-only), loopback-only panel,
  first-administrator creation, health checks, uninstaller.
