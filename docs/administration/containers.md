# Containers

**Containers** lists the containers created through NimVor and lets you create, start, stop,
restart, pause, rename and remove them, and read their log. It works with Docker or Podman
(see [the runtime page](containers-runtime.md)).

## Which servers can run applications

Single containers work with Docker and Podman. **Compose applications, including everything hosting accounts deploy, need Docker with a Compose plugin that has `config --no-env-resolution`.** As NimVor installs the runtime:

| System | Applications |
|---|---|
| Ubuntu 22.04, 24.04, 26.04 | yes |
| Debian 12 and 13 | yes, after installing Docker under *Containers → Runtime* (Docker's repository) |
| AlmaLinux and Rocky 9 and 10 | yes, after installing Docker under *Containers → Runtime* (Docker's repository) |

Where applications cannot run, *My Containers* says so and nothing is deployed. 

## Who can use it

Server administrators. Other people need the **View containers** and **Create, start, stop and
remove containers** permissions, which no role has by default and which only roles with access to
the whole server can be given. Customers and resellers cannot be given them: a container is
infrastructure, not part of a hosting plan (website-owner access comes with the website
integration, a later phase).

Every container has an owner. A person sees and changes only containers they own; people with
whole-server access see all of them.

## Creating a container

Containers → Create container is a wizard. **Basic** mode has three steps and a review; **Advanced** adds a resources step.

1. **Basics**: runtime, name, an image with a version tag, restart policy, and whether to start it.
2. **Network and ports**: ports are published on `127.0.0.1`, so only this computer can reach them; to publish on every address, tick both boxes (Docker may open published ports in the firewall by itself, so prefer `127.0.0.1` and put a website in front). The network can be the default or one NimVor created.
3. **Storage and environment**: storage is `volume:/path` (created for you, labelled as NimVor's, kept when the container is removed) or `data:folder:/path`; environment is `NAME=value` per line, handed to the container once through a root-only file that is deleted right after.
4. **Resources and advanced** (advanced mode): CPU and memory limits, user, working folder, entrypoint, command, health check, and whether programs inside may gain privileges (off by default).
5. **Review**: the server checks the request without changing anything (name free, ports free, storage and network allowed, image present or to be downloaded) and the page shows what will be created, with warnings (a public port, an image without a fixed version) and notes (no memory limit, no restart). **Create container** appears only when there are no errors.

Nothing is created until the last button. The values of environment variables travel from step to step as form fields over your connection and are never stored by NimVor, shown again, or written to the audit log (names only).

The image is downloaded if needed, which can take minutes, so creation runs as a job; the container's page shows when it is ready or why it failed. If a container is created but does not start, it is kept so its log can be read.

**Make a copy** on a container's page opens the wizard filled with its settings. The copy gets its own empty storage (it never shares the original's), you choose other host ports, and the environment values and command are not copied.

## Changing a container: recreate

**After a reboot.** Docker starts containers again according to their restart policy. Podman has no daemon to do that, so NimVor turns on its `podman-restart.service` for a container set to *Always* or *Unless stopped*, and saves *Unless stopped* as *Always*, the only policy that service starts. A container you had stopped therefore starts again after a reboot; choose *Never* if it must not. Containers made with *Unless stopped* before this change need **Change and recreate** once with *Always*.

**Change and recreate** on a container's page replaces it by a new one with the same storage and environment and the changes you ask for: a newer image (optionally downloading the tag again first), other ports, restart policy, limits or network. It runs as a job:

1. the new image is downloaded first (if it fails, nothing was changed);
2. the container is stopped and renamed to `<name>-old`;
3. the new one is created and started and must stay running for about ten seconds;
4. only then is the old one removed. If any step fails, the new container is removed, the old one gets its name back and is started again.

The environment is read back inside the agent (values never reach the panel); settings that the image sets by itself are not pinned, so a new image's own defaults apply. A container with storage that NimVor did not set up, or with an unnamed volume (which a new container would not get), is refused rather than recreated. Ports published on public addresses stay as approved at creation; making a port newly public is done by creating a container. If the agent stops during a replacement, a container named `<name>-old` may be left behind; it is refused on the next try until you look at it and remove it.

### If a recreate was interrupted

If the server or the agent stops in the middle of a recreate, the earlier container can stay behind as `<name>-old`. The container's page shows it and offers two choices: **Keep the current one** (the earlier one is removed) or **Go back to the earlier one** (the current one is removed and the earlier one gets its name back and is started, unless its restart policy is *no*). Storage is shared between the two and is not touched.

## What a container cannot do

NimVor refuses, whatever is typed: privileged mode, added capabilities, host devices, the host's
network, process or IPC namespace, other security options, storage from other containers, mounting
any host folder other than NimVor's own data folders, and mounting the runtime's socket. NimVor
only shows and changes containers it created (they carry the label `nimvor.managed=true`); other
containers on the server are left alone.

## Removing

Removing a container does **not** remove its volumes or data folders. A running container needs
the "stop it and remove it" box. A record whose creation failed is removed without touching the
runtime.

## Not provided

CPU and memory **graphs over time** (the figures are live, and nothing is stored), and Podman support for Compose, the catalog and volume backups.

## Images

**Select image** on the create form (and **Browse…** on the Images page) opens a window with the downloaded images and a Docker Hub search. A tag typed there is added to the chosen name, and **Download** shows the job's progress without leaving the form.

**Containers → Images** shows what the runtime has downloaded and which of your containers use each image.

- **Download** an image by name and tag, or search the registry (Docker Hub by default) and download from the results. Anyone can publish an image: prefer official ones. Downloading changes nothing that is running; a container keeps the image it was created from.
- **Remove** an image no NimVor container uses. If a container NimVor did not create still uses it, the runtime refuses and NimVor says so. Images are never removed by force.
- **Clean up unnamed images** removes only images that have no name and no container (what a re-downloaded tag leaves behind). Named images are never removed this way.

Images are shared by the whole server, so this page is for people with whole-server access. Not available yet: private registries that need a login, listing a repository's tags, importing and exporting images, and updating a container to a newer image with rollback (that needs recreating containers, which comes with the creation wizard).

## Volumes

**Containers → Volumes** lists the volumes NimVor created (including the ones it creates for a container's storage, which carry NimVor's label), the volumes of its Compose applications (named `<application>_<volume>`), and which containers use each. Once an application is removed, the volumes it left behind are no longer listed.

- **Create** an empty volume. Volumes that exist but were not created by NimVor are not shown and are never mounted into NimVor's containers.
- **Delete** a volume and its data: only when no container uses it, and only after you type its name. Backups of it are kept.
- **Back up** copies a volume's files into a compressed archive in `/var/lib/nimvor-containers/backups`, readable by root only (a job). Symbolic links are stored as links, not followed. Stop a database's container first for a consistent copy; NimVor warns but does not stop anything itself. Backups use disk space on this server: copy them elsewhere for a real safety net (the panel does not offer downloads yet).
- **Restore** unpacks a backup into a new volume, or into an existing one if you confirm. Files with the same name are overwritten and other files stay. A volume that a running container uses is refused. The archive is checked first (no paths outside the volume, no devices, no hard links) and the copy goes through a short-lived helper container so file owners are kept; a small image must be on the server (download `alpine:3.20` under Images). A failed restore removes the volume it created.

Backing up and restoring read the runtime's own volume folder, so they need a rootful runtime; rootless Podman is not supported for them yet.

## Networks

**Containers → Networks** shows the runtime's networks. The ones NimVor creates are bridge networks, optionally **internal** (no way out to the internet) and with a **private subnet** (10.x, 172.16–31.x or 192.168.x). A new container can join the default network or one NimVor created, nothing else. You can connect and disconnect NimVor's containers, and remove a network when nothing is attached. The runtime's own networks and networks other tools created are shown, never changed. The host network cannot be used.

## Applications (Docker Compose)

**Containers → Applications** deploys and manages Docker Compose applications: several containers described by one `compose.yaml`, such as a web application with its database. It needs **Docker with a current compose plugin** (Ubuntu's is current; Debian 13's 2.26 is too old, and NimVor says so rather than deploy a file it cannot check safely); Podman has no built-in compose command, so it is not supported here.

**Editing and checking.** Paste or edit the file and the environment (`.env`), then **Check the file**. Docker Compose itself reads the file (so YAML, `${VARIABLES}` and anchors behave exactly as in Compose), and NimVor checks what Compose resolved against a list of what it allows. Anything not on the list is refused, so options Compose adds later are refused until NimVor knows them. Refused: privileged mode, added capabilities, devices, the host's network, process, IPC and user namespaces, any `security_opt` other than `no-new-privileges`, `volumes_from`, `sysctls`, other runtimes, `group_add`, GPUs, `build` (images are never built from the server's files), host folders other than the application's own folder and `/var/lib/nimvor-containers/data/<name>/`, volume and network driver options (they can mount any folder), networks or volumes that other tools created, secrets read from the server's environment, `include`, `extends` and `provider`. Ports must be written with an address, `127.0.0.1:8080:80`; a port on every address needs both confirmation boxes. The project name is the application's name. Warnings are shown for services without a restart policy or without a fixed image version.

**Environment.** Put passwords in the `.env` area and refer to them as `${NAME}`; do not write them in the YAML. The `.env` file is stored on the server, readable by root only. After saving, NimVor shows only the names: a line `NAME=*****` keeps the stored value, a new value replaces it, and deleting the line removes the variable. Values are never shown, written to the audit log or kept by the panel.

**Deploying.** Deploying is a job: the file is checked again, the files are written (compose.yaml, .env and a generated `nimvor-override.yaml` that labels every service as NimVor's), and `docker compose up -d` starts the services, downloading images if needed. NimVor then watches the containers for about half a minute: every service has to be up and none may restart. If a **first deployment** does not come up, it is stopped and its files are kept so you can fix them. If an **update** does not stay up, the previous files are restored and started again, and the page says so.

**Managing.** Start, stop, restart, **Update images** (downloads newer images of the same tags and recreates only what changed), the services with their state and published ports, and the log. **Remove** deletes the containers, networks and files but keeps the volumes; deleting the volumes (the data) too needs a separate tick and the application's name typed.

Back up an application's data with Volumes → Back up (its volumes are named `<application>_<volume>`). Compose applications are separate from the containers made with the wizard: they are listed under Applications, not under Containers.

## Catalog (one-click applications)

**Containers → Catalog** has ready-made applications that run in containers: **WordPress, Nextcloud, Ghost, Gitea, BookStack, Joomla, Drupal, Matomo, Wiki.js, Paperless-ngx, Jellyfin, PostgreSQL, MariaDB, MySQL, Redis, MongoDB, Adminer, phpMyAdmin, n8n, Uptime Kuma, Grafana, Prometheus, Vaultwarden, RabbitMQ, Node-RED and Metabase.** Search by name or filter by category.

Each template shows what it is, the images and their pinned versions, what it needs, what it keeps in volumes, and a short form with only what that application needs. NimVor fills in the rest:

- **Passwords** are generated and shown in the form before you deploy; copy them then. NimVor does not store or show them again (only the variable names are kept, like any application's `.env`).
- **Local ports** are chosen for you from ports nothing is using (20000 and up) on `127.0.0.1`. Every template publishes its ports on `127.0.0.1` only, so nothing is reachable from other computers until you put a website in front of it.
- **Versions** are pinned, and were checked to exist on the registry when the template was written. Updating means updating the template's version in a NimVor update, or using Update images / Change and recreate on the application.

A template is deployed as a **Compose application** (see above): the same checks, the same job, the same rollback, and it appears under Applications. So templates need Docker with its compose plugin; **Podman is not supported for them yet**. Each template shows a logo only where NimVor has one, and an icon otherwise.

Notes: MinIO is not in the catalog because its publisher no longer distributes its images where NimVor can verify a pinned version. Adminer and phpMyAdmin manage a database you give them the address of; a database published only on `127.0.0.1` of this computer cannot be reached from another container. Ghost, Vaultwarden, Gitea and n8n ask for the address people will open them with: use the `https://` address you will publish them at.

## Publishing on a domain (websites)

A container or application that publishes a port is reachable only from this computer (`127.0.0.1`). To open it to the world, put a **website** in front of it: on the container's or application's page, **Websites → Publish on this domain**.

- **New website:** type the domain (for example `app.example.com`). NimVor creates a reverse-proxy website whose target is `http://127.0.0.1:<port>`, exactly like any other reverse-proxy website, so it shows up under Websites and has the usual SSL, redirects, headers and logs.
- **Existing reverse-proxy website:** pick one (not one bound to a Node.js or Python runtime, and not one that already serves another container) and its target is changed. The web server's configuration is checked before it is reloaded; if it refuses, the website is put back as it was and nothing is linked.
- **Port and protocol:** choose which published TCP port to reach, and whether the application speaks HTTP or HTTPS (an application that serves HTTPS itself with its own certificate is reached without verifying that certificate, because it is on this computer).
- **HTTPS for visitors:** tick "Get a Let's Encrypt certificate now" if the domain already points to this server. If issuing fails the website still works over HTTP and the reason is shown; ask again from the website's SSL page.
- **WebSockets** are passed through (Upgrade headers), which applications such as n8n, Uptime Kuma, Grafana and Jellyfin need.
- Several websites can serve different ports of the same application; **unlink** removes the association and keeps the website. Removing a container or application keeps the websites that pointed at it and names them, because they now answer with an error until you change their target or delete them. A website deleted under Websites is forgotten by its container.

The container itself stays on `127.0.0.1`: the website is the only way in, so the firewall and the website's own settings (access lists, ModSecurity, rate limits) apply to it.

## Monitoring

**Containers** opens with a dashboard for each installed runtime: how many containers there are (running, stopped, paused, **unhealthy**), the CPU, memory and network the running ones use together, the disk used by images, containers, volumes and build cache (and how much of it can be freed), and the five busiest containers. It refreshes every 30 seconds while the tab is open and stops while it is hidden. The list below it can be searched by name or image, filtered by state, and is split into pages of 25.

A running container's page has a **Resources** panel (CPU, memory against its limit, network in and out, disk read and write, processes) that refreshes every 5 seconds, next to the restart count, the time it started and its health. All of it is read-only; the figures come from the runtime and are not stored.

The dashboard shows what the NimVor-created containers use; containers that were not created through NimVor are not counted, listed or measured.

## Logs

The log of a container (or of an application, optionally one service) shows the last 100 lines with their timestamps. Choose how many lines to show (up to 2000), type in **Filter lines** to narrow them down in the browser, or switch **Live** on to follow it: new lines are asked for every 3 seconds and added at the end (the view only scrolls down on its own if you are already at the bottom). Following stops by itself after ten minutes and while the tab is hidden. **Download** saves the same lines as a plain text file. The runtime's own log limits still apply: a container that rotates its log keeps only what the runtime kept.

Logs are shown as written. NimVor does not hide secrets a program prints, so do not let applications log passwords.

## History

**Containers → History** lists the long tasks NimVor started (creating and recreating containers, downloading images, deploying and updating applications, backing up and restoring volumes) with who started them, the result and a link to the task's log, and below it the actions recorded in the audit log for containers, applications, images, volumes, networks and runtimes (filter by result). Only people who may see all containers see everyone's entries; the records hold names, never environment values.

## Accounts

**Containers → Accounts** (for people who see the whole server) lists the applications hosting accounts run, with each account's use against its plan.

- **Suspend** stops an application and keeps its owner from starting it. **Resume** starts it again if the plan still has room.
- **Transfer** gives the application and its data to another active hosting account whose plan offers it and has room. Unlink any website that publishes it first. Its passwords do not change, so the previous owner may still know them.
- **Suspending an account** stops its applications; resuming the account brings back the ones the suspension stopped.
- **Terminating an account** removes its applications and their data. An account with applications cannot be deleted any other way.

## Catalog settings and plan allocations

**Containers → Catalog settings** decides, for each application: whether hosting accounts may deploy it, how much CPU and memory each of its containers gets, the name and description shown, the versions you approve (image tags of the application itself; the first is used by default), whether accounts may update it, and whether it is deprecated. Database servers, Adminer, phpMyAdmin, Prometheus, Node-RED and RabbitMQ are never offered to accounts.

Several applications let the first visitor create the administrator. Their settings page says so: whoever publishes one should open it at once.

**Containers → Plan allocations** gives each hosting plan its containers, running containers, CPU, memory and, optionally, a list of applications. For containers, 0 means none.

## My Containers (hosting accounts)

To let a customer run applications:

1. **Plans → Feature Manager:** turn on *Containers (catalog applications)* in the plan's feature list (it is off unless turned on; a reseller's customers need it on the reseller's plan too).
2. **Containers → Plan allocations:** give the plan containers and memory. 0 means none.
3. **Containers → Catalog settings:** offer at least one application.

The customer then has **My Containers**: deploy (name and local ports are chosen by NimVor; CPU and memory per container can be raised within the plan; generated passwords are shown once; a review page shows what will be used), start, stop, restart, delete with its data, and read recent output with the application's passwords and keys removed. They cannot choose images, files, volumes, ports or networks, and never see another account's applications.

An application listens on 127.0.0.1 only. It is reachable from the internet once a website is put in front of it.

### Settings

A **domain** can be chosen while deploying. It is checked first, published when the application is up (with a certificate if asked), and reported to the owner if that fails.

**Resources** can be changed later on the application's page (and by an administrator under Containers → Accounts). The application restarts; if it does not stay up, the previous limits return.

**Nextcloud** answers only on the addresses entered when it is deployed. A domain chosen in the deploy form is added for you; a domain first thought of later cannot be added from the panel.

After deploying, an account can change what the application reads at every start: the site's address (Ghost, Gitea, n8n, Paperless-ngx, Jellyfin, Vaultwarden), Vaultwarden's sign-ups and Node-RED's time zone. Passwords and names are only used when the data is first created, so they are changed inside the application.

### Domains and HTTPS

On a running application's page the customer enters a domain or subdomain of their own and, if the plan includes SSL, asks for a certificate (the domain must already point at the server). NimVor creates a reverse-proxy website for it, so it counts towards the plan's website limit and the usual rules apply: a name another website has, or a name under another account's domain, is refused. Applications with an address setting (Ghost, Gitea, n8n, Paperless-ngx, Jellyfin, Vaultwarden) are deployed again with the new address; if they do not stay up, the previous settings come back. Nextcloud opens only on the names entered when it was deployed.

*Unpublish* ends the link and leaves the website, which keeps forwarding to the same local port until it is deleted. That port is not given to another account meanwhile. A customer without the reverse-proxy (or Node.js/Python) site types cannot change where a website forwards to.

### Usage and alerts

The application's page lists each container (state, health, up since, restarts, CPU, memory, network and disk), draws CPU and memory over the last 24 hours or 7 days, lists recent deployments, and filters its output. The scheduler samples every few minutes and keeps a week. The list page shows the account's use against its plan.

The owner (and whoever oversees the account) gets a notification, at most once a day, when an application that should be running is not on two samples in a row, when its containers restart three times or more between samples, or when a container stays at 90% of its memory limit. Volumes are measured once a day, and the owner is told when storage passes 70, 85, 95 and 100% of the plan. **Containers → Accounts** shows administrators what each application is using now.

### Backups and updates

A plan's *Backup space (MB)* turns application backups on for its accounts (0 means none, and for a reseller's customers the reseller's plan needs space too). On **Backups** the customer takes one now, sets a daily or weekly schedule keeping up to 10 copies, restores or deletes. A backup is one archive with the application's compose file, settings (including its passwords) and every volume, kept in `/var/lib/nimvor-containers/app-backups`, readable by root only. The application is stopped while it is copied, so databases are copied whole: expect a short interruption, also for scheduled backups.

*Restore* replaces all the application's data. A safety copy is taken first and put back if the restored application does not stay up.

*Update* is offered when the catalog's approved versions include a newer one than the application runs, and the plan lets accounts update. A safety copy is taken first; if the new version does not stay up, the files **and the data** are put back, so a database migration the new version already ran does not remain. Nothing updates by itself.

One safety copy of each kind (before an update, before a restore) is kept and does not count against the plan. Backups on this server are deleted when the application is deleted with its data, and when it is transferred. **Copy them off the server:** see [backup and recovery](../containers/backup-recovery.md).

Administrators reach every account's backups under **Containers → Account backups**, to take, restore, delete or schedule them when an account needs help. The same rules apply: the account's plan bounds the space, and a suspended application must be resumed first.

**Storage used** shows the size of each of the application's volumes. A plan's *Storage (MB)* is checked when something new is deployed: once it is used up, deployments are refused. The container runtime cannot cap a volume, so a running application can still grow past it; *Plan allocations* has a setting that also stops the applications of an account that is over (nothing is deleted). Writable container layers and images are not counted. *Domains* caps how many addresses an account's applications may have. 0 adds no cap for either.

Plan limits count every container: an application with a database reserves twice the catalog's CPU and memory.

If you changed the built-in *Customer* or *Reseller* role, add the permission **Run approved catalog applications** to it under Administration → Roles.
