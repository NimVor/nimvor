# Agent actions

Every named action the NimVor agent offers today, from `agent/api/openapi.yaml`. This page is generated from that file, and the test suite fails if it is out of date, so an action listed here exists and an action missing here does not.

There are **670 actions**: 263 read-only and 407 that change the server. A plugin calls one like this (see [the Agent API](agent-api.md) for the answer and the errors):

```php
$ctx->agent()->call('system.info');                    // no input
$ctx->agent()->call('jobs.get', ['id' => $jobId]);        // input is an array
```

| Type | Meaning |
|---|---|
| **read** | Only looks. Always allowed. |
| **write** | Changes the server. Refused with `write_disabled` when the agent is in read-only mode. Many of them start a background job: follow it with `jobs.get` and `jobs.log`. |

> **The input of an action is not listed here.** The agent's description file records each action's name, whether it changes the server, and what it does, but not its parameters. Each action's parameters are defined in its Go handler under `agent/internal/`, and the agent rejects unknown or invalid input with `invalid_params`. A running agent lists its actions with `$ctx->agent()->call('agent.actions')`.

> **A plugin has the panel's authority.** If the agent is in write mode, a plugin can call every **write** action below, including the destructive ones. Install only plugins you trust.

## account

| Action | Type | What it does |
|---|---|---|
| `account.suspend` | write | Suspend or resume a website's system account: SSH/SFTP logins are refused (the account expires) and its FTP accounts are locked. Files are kept. |

## adopt

| Action | Type | What it does |
|---|---|---|
| `adopt.preview` | read | Plan the import of an existing website into NimVor (read-only). |
| `adopt.run` | write | Import an existing website into NimVor (job). |
| `adopt.undo` | write | Undo an import: re-enable the old configuration and disable the NimVor website. |

## agent

| Action | Type | What it does |
|---|---|---|
| `agent.actions` | read | List the actions this agent supports. |
| `agent.status` | read | Agent version, write mode and managed layout. |

## apps

| Action | Type | What it does |
|---|---|---|
| `apps.install` | write | Install an application (WordPress, Laravel, or a staged app like Joomla, Drupal, phpBB, SMF, PrestaShop, OpenCart, AbanteCart) into a website (job). |
| `apps.manifests` | read | The application catalog as validated manifests (read-only). |
| `apps.plan` | read | Dry run: what installing an application into a website would require and change (read-only). |

## av

| Action | Type | What it does |
|---|---|---|
| `av.quarantine_list` | read | List a website's quarantined files (moved there by a malware scan): where each came from, its size and when it was quarantined. |
| `av.release` | write | Release a file from a website's quarantine back to where it came from, after re-scanning it. Refuses if the file is still infected or its original location is now occupied. |
| `av.scan` | write | Scan a website for malware with ClamAV, as the website's account (job); optionally quarantine infected files inside the website. With paths, scans only those files or folders (relative to the website), e.g. just-uploaded or just-extracted files. |
| `av.status` | read | ClamAV: installed, version and signature date, signature updates running. |
| `av.update` | write | Update the ClamAV signatures now (restarts the signature updater, which downloads them). |

## backup

| Action | Type | What it does |
|---|---|---|
| `backup.account` | write | Back up every website (files, databases) of a hosting account and write one account backup file with the panel's description of the account (job). Always encrypted. |
| `backup.account_delete` | write | Delete an account backup file made or uploaded on this server. |
| `backup.account_download` | read | Read a chunk of an account backup file (base64). |
| `backup.account_files` | read | Account backup files on this server (made here, uploaded, or in folders for mounted disks) with their descriptions. |
| `backup.account_import` | write | Check an account backup file (key, authenticated descriptions, checksums) and put its website backups in the local backup folders so they can be restored (job). |
| `backup.account_inspect` | read | The description of an account backup file, and whether it can be restored on this server. |
| `backup.account_upload` | write | Upload a chunk of an account backup file (base64) to the incoming folder. |
| `backup.create` | write | Back up website files and databases (job). |
| `backup.delete` | write | Delete a backup (and its remote copy when remote is given). |
| `backup.download` | read | Read a chunk of a stored backup file (base64). |
| `backup.drill` | write | Restore drill: prove a website backup can be restored by reading every part end to end (checksum, decryption, decompression, archive and dump structure) without writing to the website or its databases (job). |
| `backup.fetch_probe` | read | Ask an SFTP server for its SSH host key, or an FTPS server for its certificate key, so the user can confirm it before a file is fetched. Sends no credentials. |
| `backup.fetch_remote` | write | Download one file from a remote SFTP or FTPS server into the folder of fetched files (job). The credentials are used for this transfer only and are not stored; the server's key must be pinned. |
| `backup.fetched_delete` | write | Delete fetched files by name (several at once). A file already gone counts as deleted. |
| `backup.inspect` | read | The manifest of one backup. |
| `backup.key_export` | write | The backup key encrypted with a passphrase (a key file to keep safe; the key itself never leaves the agent unencrypted). |
| `backup.key_import` | write | Install a backup key from a key file and its passphrase, when this server has no backup key yet (to restore backups made on another server). |
| `backup.key_info` | read | Fingerprint of the backup encryption key (never the key). |
| `backup.list` | read | Backups stored on this server for a website (or kind=server). |
| `backup.remote_import` | write | Find the backups in a remote storage and make those encrypted with this server's backup key (with an authenticated manifest) restorable here; used to recover onto a new server. |
| `backup.remote_test` | write | Check that remote storage settings work. Returns an SFTP server's host key (to pin), creates the Google Drive folder when none is set, and creates a missing local folder under /backup(s) or /srv/backup(s) (never under /mnt or /media). |
| `backup.restore` | write | Restore website files and/or databases from a backup (job). |
| `backup.server` | write | Archive the server configuration (nginx, PHP, MySQL, Redis, certificates, NimVor) (job). |
| `backup.server_restore` | write | Restore components (nginx, php, mysql, redis, letsencrypt, fail2ban, cron) of a server backup after a safety backup, validating and rolling back on failure; or extract it for manual review (job). |

## components

| Action | Type | What it does |
|---|---|---|
| `components.remove` | write | Remove a service's packages (job). Stops and disables it first; keeps its data and configuration on disk; refuses while it holds databases unless accept_data is true; confirm must be the component's id; refused when other packages need these; starts it again when the removal fails. |
| `components.remove_plan` | read | What removing a service (mongodb, postgresql, database, redis, memcached, ftp, dns, clamav, fail2ban) would do: its packages and services, the databases it holds, what stays on disk, and anything that blocks it. Changes nothing. |
| `components.status` | read | Each part of the server (web, PHP, database, email, DNS, FTP, caches, security) with its steps: installed, set up, running, started at boot, ports open in the firewall (read-only). |

## compose

| Action | Type | What it does |
|---|---|---|
| `compose.backup` | write | Back up a tenant application: its file, settings and volumes (a job). |
| `compose.backup_download` | read | Read a chunk of an application backup (base64). |
| `compose.backup_push` | write | Copy one application backup to the backup storages and check each copy (a job). |
| `compose.backup_remove` | write | Delete one application backup. |
| `compose.backups` | read | The application backups of one application, or of all. |
| `compose.deploy` | write | Check, write and start a Compose application (a job); an update that fails goes back to the previous version. |
| `compose.list` | read | The Compose applications, with how many of their services run. |
| `compose.logs` | read | The last lines of a Compose application's output. |
| `compose.recover` | write | Create an application this server does not have from a copy in a backup storage (a job). Administrators only. |
| `compose.remote_backups` | read | The copies of application backups in one storage. |
| `compose.remove` | write | Remove a Compose application's containers, networks and files (a job). Its volumes are kept unless volumes is set. |
| `compose.restart` | write | Compose application: restart (a job). |
| `compose.restore` | write | Put a tenant application back as one of its backups has it, with a safety copy first (a job). |
| `compose.resume` | write | Tenant application: resume (a job). A suspended application is stopped and its owner cannot start it. |
| `compose.start` | write | Compose application: start (a job). |
| `compose.stats` | read | State, health, restarts and use of the containers of one application, or of every tenant application. |
| `compose.status` | read | One Compose application: its file, the names of its environment variables (never the values) and its services. |
| `compose.stop` | write | Compose application: stop (a job). |
| `compose.storage` | read | How much each volume of a Compose application holds. |
| `compose.suspend` | write | Tenant application: suspend (a job). A suspended application is stopped and its owner cannot start it. |
| `compose.transfer` | write | Give a tenant application to another account. |
| `compose.update` | write | Compose application: update (a job). |
| `compose.upgrade` | write | Deploy a new version of a tenant application with a safety copy; files and data are put back if it fails (a job). |
| `compose.validate` | read | Check a compose file and its environment without deploying anything: Docker Compose reads it, NimVor refuses options that give containers access to the host. |

## container

| Action | Type | What it does |
|---|---|---|
| `container.create` | write | Create a container (and start it) from an image: ports on 127.0.0.1 unless public access is approved, no host access, environment through a root-only file (a job). |
| `container.free_ports` | read | Free ports on 127.0.0.1 (from 20000), for applications that need a local port. |
| `container.inspect` | read | One NimVor container in detail (environment variable names, mounts, published ports, health). |
| `container.list` | read | The containers NimVor created on a runtime, with state, ports and limits. Environment values are never included. |
| `container.logs` | read | The last lines of a NimVor container's output. |
| `container.overview` | read | The Containers dashboard for a runtime: counts by state, health, what the running containers use, and disk use. |
| `container.pause` | write | Container pause (only containers NimVor created). |
| `container.plan` | read | Check what creating a container would do (name, ports, storage, network, image) without changing anything. |
| `container.recover` | write | After an interrupted replacement, keep the current container or the one set aside as <name>-old and remove the other. |
| `container.recreate` | write | Replace a NimVor container by a new one with the same data and environment and the changes asked for (newer image, ports, network, restart policy, limits); the old one is put back if the new one fails (a job). |
| `container.remove` | write | Remove a NimVor container. Its volumes and data folders are kept; a running container needs force. |
| `container.rename` | write | Rename a NimVor container. |
| `container.restart` | write | Container restart (only containers NimVor created). |
| `container.start` | write | Container start (only containers NimVor created). |
| `container.stats` | read | CPU, memory, network and disk use of the running NimVor containers (all, or the names given), sampled once. |
| `container.stop` | write | Container stop (only containers NimVor created). |
| `container.unpause` | write | Container unpause (only containers NimVor created). |

## container_runtime

| Action | Type | What it does |
|---|---|---|
| `container_runtime.detect` | read | Detect Docker and Podman: installed, version, service state, features. Read-only. |
| `container_runtime.disable` | write | Disable a container runtime's service. |
| `container_runtime.enable` | write | Enable a container runtime's service (it starts at boot). |
| `container_runtime.install` | write | Install Docker or Podman from the system's own package repositories (a job). |
| `container_runtime.restart` | write | Restart a container runtime's service. |
| `container_runtime.start` | write | Start a container runtime's service. |
| `container_runtime.status` | read | One container runtime's status, with counts of containers, images, volumes and networks. |
| `container_runtime.stop` | write | Stop a container runtime's service. |

## cron

| Action | Type | What it does |
|---|---|---|
| `cron.apply` | write | Write the complete cron schedule of a website. |
| `cron.log` | read | The end (up to 512 KiB) of a website cron job's log, read confined to the website. |
| `cron.run` | write | Run a cron command now as the website user (job). |

## db

| Action | Type | What it does |
|---|---|---|
| `db.browse_alter` | write | Database browser: change a table's structure from structured input (create, rename, truncate, drop, optimize/analyze/check/repair; add, change or drop columns, indexes and foreign keys). dry_run returns the SQL only. |
| `db.browse_bulk` | write | Database browser: drop, empty, optimize, analyze, check or repair up to 50 tables or views at once; each is checked in information_schema, run on its own and reported on its own. dry_run returns the statements only. |
| `db.browse_delete` | write | Database browser: delete rows by their keys (in one transaction). |
| `db.browse_export_csv` | write | Database browser: a table (optionally filtered or searched) as CSV; NULL is written as \N and binary values as 0x… hex. |
| `db.browse_import_csv` | write | Database browser: insert CSV rows into a table in one transaction (all or nothing). columns maps each CSV column to a table column ("" skips it); \N is NULL. |
| `db.browse_object_definition` | write | Database browser: the CREATE statement of a routine, trigger, event or view. |
| `db.browse_object_op` | write | Database browser: drop a routine, trigger or event, or enable / disable an event. |
| `db.browse_overview` | write | Database browser: overview of one database (size, object counts, server version and engine family, character set). |
| `db.browse_partitions` | write | Database browser: a table's partitioning method, expression and partitions. |
| `db.browse_routines` | write | Database browser: stored functions and procedures, triggers and events of the database. |
| `db.browse_row` | write | Database browser: one full row by its key (for editing). |
| `db.browse_rows` | write | Database browser: a page of rows (sort, filter) with the row key. |
| `db.browse_save` | write | Database browser: insert a row, or update one row by its key. |
| `db.browse_sequence_op` | write | Database browser (MariaDB): create, alter, set the value of, or drop a sequence. dry_run returns the SQL only. |
| `db.browse_sequences` | write | Database browser (MariaDB): the database's sequences with their settings. |
| `db.browse_structure` | write | Database browser: columns, indexes and CREATE statement of a table. |
| `db.browse_tables` | write | Database browser: tables and views of a database with sizes. |
| `db.create` | write | Create a database (utf8mb4). |
| `db.drop` | write | Drop a database (requires confirm = name). |
| `db.drop_anonymous_users` | write | Remove the anonymous accounts (empty user name) of the database server. |
| `db.dump` | write | Dump a database to a gzip file in the backup directory (job). |
| `db.grant` | write | Grant or revoke a privilege set on one database. |
| `db.import` | write | Import a .sql or .sql.gz file into a database (job). |
| `db.import_site` | write | Import a .sql or .sql.gz file of a website (path relative to its folder) into a database (job); the file is opened confined to the website. remove_after deletes the file afterwards (e.g. an upload). |
| `db.kill` | write | Database server: end a connection (or only its running statement with query_only). Server threads cannot be ended. |
| `db.overview` | read | Databases, sizes, users and grants (live from the server). |
| `db.processlist` | read | Database server: the current connections and what they run (statements cut to 2,000 characters). |
| `db.query` | write | Database browser: run SQL (one or more statements) as the database's browser account, which can reach this database only. |
| `db.server_flush` | write | Database server: FLUSH PRIVILEGES, LOGS (reopen log files) or HOSTS (unblock hosts blocked after connection errors). |
| `db.server_restart` | write | Database server: check the configuration, restart the service and wait until it answers again. Refused when the configuration is invalid. |
| `db.server_settings` | write | Database server: set NimVor's managed options ("" removes one, leaving the distribution's value). Values are validated, the option files are checked by the server program, dynamic options are applied at once; others (or all, with restart) take effect after a checked restart. Anything that fails is rolled back. |
| `db.server_status` | read | Database server: version, uptime, status counters, connection details, managed settings (effective and NimVor's) and whether the configuration is valid. |
| `db.user_create` | write | Create a database user. |
| `db.user_drop` | write | Drop a database user. |
| `db.user_lock` | write | Lock or unlock a database user (account suspension): a locked user cannot connect; its data and grants are kept. |
| `db.user_password` | write | Change a database user's password. |
| `db.user_stats` | read | Database server: what each database user did (statements, time the statements ran, CPU time, rows read) from MariaDB's per-user statistics, as cumulative counters. available is false on a server without them (MySQL) and enabled false while the userstat setting is off. Read-only. |

## dbtools

| Action | Type | What it does |
|---|---|---|
| `dbtools.install` | write | Install phpMyAdmin or Adminer (downloaded from the vendor and checked against its published checksum) into a read-only folder, run it in its own PHP-FPM pool and account, and serve it on the panel's HTTPS address under /dbtools/<tool>/. Validated with nginx -t and php-fpm -t, checked by loading the page, rolled back on failure. Runs as a job. |
| `dbtools.remove` | write | Remove a database tool. When the last one is removed, its PHP-FPM pool and Nginx snippet go too. |
| `dbtools.signon` | write | Prepare a one-click sign-in of an installed database tool to one database: a sign-in account with privileges on that database only (locked again after two hours), and a one-time link token that expires after a minute. engine is mysql (the default) or postgres; PostgreSQL databases of the local server open in Adminer only, which needs PHP's pgsql extension. |
| `dbtools.signon_sweep` | write | Lock the database tools' sign-in accounts whose time is up and remove unused sign-in tokens. Called every few minutes by the panel's scheduler. |
| `dbtools.status` | read | Which database tools (phpMyAdmin, Adminer) are installed, whether the panel is served over HTTPS so they can be reached, and for an installed Adminer whether it can open PostgreSQL databases (postgres.supported, with a hint when not). |

## deploy

| Action | Type | What it does |
|---|---|---|
| `deploy.key` | write | Create (if needed) and return the website's SSH deploy key. |
| `deploy.rollback` | write | Put a Git checkout back on an earlier deployed commit and run the post-deploy commands again (job). The next deployment returns to the branch's latest commit. |
| `deploy.run` | write | Clone or update a Git repository and run post-deploy commands (job). |

## discovery

| Action | Type | What it does |
|---|---|---|
| `discovery.certificates` | read | Let's Encrypt certificates managed by certbot. |
| `discovery.cron` | read | System and user cron jobs (secrets redacted). |
| `discovery.databases` | read | MySQL/MariaDB installation and schemas. |
| `discovery.firewall` | read | Detected firewall and whether it is enabled. |
| `discovery.inventory` | read | Complete read-only inventory of the server. |
| `discovery.nginx` | read | Raw Nginx virtual host discovery. |
| `discovery.php` | read | Installed PHP versions and PHP-FPM pools. |
| `discovery.redis` | read | Redis installation and configuration summary. |
| `discovery.users` | read | Local system accounts. |
| `discovery.websites` | read | Existing websites correlated from Nginx, PHP-FPM and certificates. |

## disk

| Action | Type | What it does |
|---|---|---|
| `disk.filesystems` | read | Mounted data filesystems with their space and inode use (read-only). |
| `disk.remove` | write | Delete the given large files, from a website's folder, NimVor's backups, logs or temporary files only; active logs are emptied instead. Each path is checked; a file that is not allowed is reported and left alone. |
| `disk.scan` | read | Start a background job measuring where the disk space goes: the big places, each website and the largest files (read-only). |

## dns

| Action | Type | What it does |
|---|---|---|
| `dns.backend_select` | write | Switch the nameserver NimVor runs the zones with (PowerDNS, NSD, Knot DNS or BIND), as a job: installs it when needed, writes its configuration for the same zone files, checks it, stops the previous nameserver, starts the new one and verifies every zone is served. Restores the previous nameserver when anything fails. Signed zones get new keys on the new nameserver (the DS record at the registrar must be updated) or become unsigned (NSD). |
| `dns.backends` | read | The nameservers NimVor can run the zones with (PowerDNS, NSD, Knot DNS, BIND): which is in use, which are installed or running, what each offers and whether it can sign zones (DNSSEC). Nothing is changed. |
| `dns.configure` | write | Set up the chosen nameserver for NimVor's zones: the zone list and one change to its configuration (BIND: an include line, requires confirm_edit_package_config), checked before it is kept; the daemon is started or reloaded and port 53 opened when the firewall is active. Restores the previous files when the daemon does not take them. |
| `dns.dnssec_disable` | write | Stop signing a zone. Remove the DS record at the registrar first, or validating resolvers stop resolving the domain. |
| `dns.dnssec_enable` | write | Start signing a zone (DNSSEC) with the nameserver in use and return the DS records to publish at the registrar. Restores the previous state when the nameserver does not take it. |
| `dns.dnssec_status` | read | Whether the nameserver in use can sign zones, which zones are signed and, for one zone, the DS records to publish at its registrar. |
| `dns.status` | read | Which nameserver NimVor runs the zones with, whether it is installed, set up for NimVor and running, and the zones NimVor serves (with serials). |
| `dns.zone_apply` | write | Write a complete zone (SOA, records, optional secondaries) with a new serial, check it with the nameserver's own checker, load it and verify the nameserver serves the new serial; rolls back on failure. |
| `dns.zone_delete` | write | Stop serving a zone and remove its file (confirm = zone name). |
| `dns.zone_parse` | read | Read a zone file (BIND format) for import: the supported records, relative to the zone, and the lines skipped with reasons. Nothing is changed. |
| `dns.zone_render` | read | Validate a zone and return its zone file (BIND format) without writing it, e.g. for export. |

## fail2ban

| Action | Type | What it does |
|---|---|---|
| `fail2ban.configure` | write | Write the NimVor jail file, test it and reload fail2ban. |
| `fail2ban.status` | read | fail2ban jails and banned addresses. |
| `fail2ban.unban` | write | Unban an IP address from a jail. |

## ffmpeg

| Action | Type | What it does |
|---|---|---|
| `ffmpeg.access` | write | Set the accounts that may run FFmpeg (the nimvor-ffmpeg group's members, exactly these) and limit FFmpeg's programs to that group. |
| `ffmpeg.status` | read | FFmpeg: installed, version, package, whether its programs are limited to the nimvor-ffmpeg group, and the group's members. |
| `ffmpeg.uninstall` | write | Remove the FFmpeg package (job); refused when other packages need it. The group and, on Debian/Ubuntu, the mode override stay, so a later install is limited at once. |

## files

| Action | Type | What it does |
|---|---|---|
| `files.chmod` | write | Change permissions of a file or folder. |
| `files.compress` | write | Create a .zip or .tar.gz of files and folders of a website (job). |
| `files.copy` | write | Copy a file or folder. With overwrite, an existing destination is replaced (the old one goes to the website's trash). |
| `files.delete` | write | Delete files or folders: moved to the website's trash (restorable), or removed for good with permanent. |
| `files.deleted_trash_purge` | write | Delete, for good, what was moved to the server's trash when a website or mailbox was removed more than older_than_days days ago (1 to 3650). |
| `files.download` | read | Read a chunk of a website file (base64). |
| `files.extract` | write | Extract a .zip, .tar or .tar.gz inside a website (job). |
| `files.grep` | read | Search the contents of the text files of a website (plain text or regular expression, case, whole words, file filters, excluded folders); bounded in files, matches and time. |
| `files.history_list` | read | List the saved earlier versions of a website file (kept before it was overwritten from the editor). |
| `files.history_read` | read | Read one saved earlier version of a website file. |
| `files.history_restore` | write | Restore a saved earlier version of a website file; the current content is kept as a version first. |
| `files.lint` | read | Check PHP syntax with php -l of the given version, as the website's own account (the code is sent on standard input and never executed). |
| `files.list` | read | List a folder of a website. |
| `files.mkdir` | write | Create a folder. |
| `files.read` | read | Open a text file of a website. |
| `files.rename` | write | Rename or move a file or folder. With overwrite, an existing destination is replaced (the old one goes to the website's trash). |
| `files.replace` | write | Replace text in the files of a website: a preview (apply false) lists the files and lines, apply writes them atomically after keeping each file's previous version. |
| `files.search` | read | Find files by name in a website. |
| `files.sitemap` | write | Generate sitemap.xml for a website: from its files (no web request, so no limit can block it), or with mode discover by visiting its pages from the server itself (a job). Respects robots.txt and noindex; never replaces a sitemap.xml NimVor did not write, nor hides one the website's application serves, unless asked. |
| `files.trash_delete` | write | Delete trash items permanently. |
| `files.trash_empty` | write | Empty a website's trash, or only what was deleted more than older_than_days days ago. |
| `files.trash_list` | read | List a website's trash: deleted files and folders, where they were and when. |
| `files.trash_restore` | write | Put trash items back where they were (under a "(restored)" name when that one is taken). |
| `files.upload` | write | Upload a file chunk (base64). |
| `files.write` | write | Save a text file. |

## firewall

| Action | Type | What it does |
|---|---|---|
| `firewall.allow_ports` | write | Allow several ports from anywhere in one change (a component's ports), auto-reverted unless confirmed; ports already allowed are skipped. |
| `firewall.protection` | read | Firewall protections (SYN flood, connection limits, port flood, invalid packets, ping rate): the applied configuration, whether its nftables table is loaded, and what each protection dropped. |
| `firewall.protection_set` | write | Apply the firewall protections (nftables table inet nimvor_flood, next to UFW or firewalld; it only drops or rejects). Undone automatically unless confirmed. |
| `firewall.rule_add` | write | Add a UFW rule (auto-reverted unless confirmed). |
| `firewall.rule_delete` | write | Delete a UFW rule (auto-reverted unless confirmed). |
| `firewall.set_enabled` | write | Enable or disable the firewall (auto-reverted unless confirmed). Enabling first opens SSH, the panel and the agent's remote listener, optionally the ports of listening services (allow_services) and every port for one address (allow_from); undoing removes them again. |
| `firewall.status` | read | UFW state, defaults and rules. |

## ftp

| Action | Type | What it does |
|---|---|---|
| `ftp.account_delete` | write | Delete an FTP account (files are kept). |
| `ftp.account_save` | write | Create or change an FTP account of a website: chrooted to the website folder (or a sub-folder), files owned by the website's user. The password is stored as a SHA-512 crypt hash. |
| `ftp.configure` | write | Set up or change NimVor's FTP server (its own pure-ftpd unit and configuration; TLS required by default). Stopping another running FTP server needs confirm_replace_service. Restarts, verifies and rolls back on failure. |
| `ftp.disable` | write | Stop and disable NimVor's FTP service (accounts are kept). |
| `ftp.move_site` | write | Give a website's FTP accounts (those inside its folder) to the website's current account, keeping their passwords (after the website moved to another account). |
| `ftp.status` | read | FTP server state, settings, certificate and accounts (optionally of one website user); SFTP-enabled website users. |

## git

| Action | Type | What it does |
|---|---|---|
| `git.checkout` | write | Switch a website's Git checkout to an existing branch. Refused while tracked files have uncommitted changes unless forced. The next deployment returns to the deployment branch. |
| `git.fetch` | write | Fetch the remote's branches into a website's Git checkout, as the website's account. The working files do not change. |
| `git.pull` | write | Fast-forward a website's current branch to its upstream (fetch, then a fast-forward only merge). Refused with uncommitted changes or when the branch has diverged; nothing is merged or rebased. |
| `git.status` | read | The state of a website's Git checkout without changing it: current branch, ahead and behind, changed files, remotes (credentials hidden), branches and recent commits. |

## hardening

| Action | Type | What it does |
|---|---|---|
| `hardening.compilers` | write | Restrict the C/C++ compilers and the assembler to root and the nimvor-compiler group (mode 0750), with these members; or open them again (earlier owner and mode restored). |
| `hardening.egress` | write | Website accounts' outgoing connections (nftables table loaded at boot): metadata_blocked (cloud metadata services, on by default), block_private (private and link-local networks), tcp_ports/udp_ports (when set, the only remote ports allowed), loopback_isolation (stop website accounts reaching the shared cache ports on loopback — Redis, Memcached — off by default), loopback_ports (the guarded ports), loopback_allow (account name → ports it may still reach). |
| `hardening.forkbomb` | write | Shell fork bomb protection: cap the processes of accounts (UID 1000 and up) in their sessions with pam_limits, or remove the cap. |
| `hardening.reapply` | write | Apply compiler and traceroute restrictions again (after package updates reset modes). |
| `hardening.smtp` | write | SMTP restrictions: only root, the mail server, Mailman and the panel may connect to remote SMTP servers (nftables table loaded at boot); or remove the restriction. |
| `hardening.status` | read | Server hardening: compiler access (programs, allowed users), traceroute, shell fork bomb protection, SMTP restrictions and website accounts' outgoing connections. |
| `hardening.traceroute` | write | Enable traceroute for everyone (earlier modes restored) or limit it to root (mode 0700). |

## hulk

| Action | Type | What it does |
|---|---|---|
| `hulk.failures` | read | Brute force protection: login attempts since a Unix time (at most a day back) from the SSH server, Dovecot, Postfix SMTP AUTH, pure-ftpd (journal) and webmail (Roundcube log). Failures, plus successful SSH logins (for root login notifications). |
| `hulk.status` | read | Brute force protection: whether nftables is available and the table is loaded. |
| `hulk.sync` | write | Brute force protection: enforce the blocked addresses (login services only, or every port), blacklisted countries' address ranges (login services) and the whitelist with the nftables table inet nimvor_hulk; or remove the table. |

## image

| Action | Type | What it does |
|---|---|---|
| `image.inspect` | read | One image: tags, digests, size, architecture and the containers that use it. |
| `image.list` | read | The images in a container runtime's store, with the NimVor containers that use each. |
| `image.prune` | write | Remove images that have no name and no container. Named images are never removed. |
| `image.pull` | write | Download an image (a job). Running containers keep the image they were created from. |
| `image.remove` | write | Remove one image that no container uses. |
| `image.search` | read | Search the runtime's default registry for images. |

## intrusion

| Action | Type | What it does |
|---|---|---|
| `intrusion.blacklist` | write | Replace the program blacklist (names or full paths of programs in the system's program directories). Protected accounts may not run the listed programs; nothing else is restricted. |
| `intrusion.configure` | write | Turn anti-intrusion on or off and set, per account, whether its program starts are logged (audit rules, key nimvor-exec) and whether it is protected (execution of the blacklisted programs denied with ACL entries). Accounts not listed have both off. |
| `intrusion.executions` | read | Programs started by logged accounts (from the audit log), newest first; optionally for one account. |
| `intrusion.status` | read | Anti-intrusion: the master switch, the accounts that can be logged or protected (with their switches and counts of programs started and refused), the program blacklist, suggested programs, the operation log and whether the audit system and ACL tools are installed. |

## jobs

| Action | Type | What it does |
|---|---|---|
| `jobs.get` | read | Status of a background job. |
| `jobs.list` | read | Recent background jobs, optionally for one target. |
| `jobs.log` | read | Log output of a background job from an offset. |

## limits

| Action | Type | What it does |
|---|---|---|
| `limits.set` | write | Set a hosting account's resource limits (CPU %, memory, processes, disk read/write MB/s; 0 = no limit) for its slice nimvor-acct<ID>.slice and its system users' logins; all zero removes them. Applied at once and at every boot. Websites, workers and cron jobs follow when they are applied again. |
| `limits.status` | read | Resource use of hosting accounts' slices (memory, CPU time and throttling, processes, memory pressure and out-of-memory kills) and their limits. |

## localca

| Action | Type | What it does |
|---|---|---|
| `localca.cert` | read | One issued certificate with its PEM and the chain (certificate and CA). Never the private key. |
| `localca.cert_delete` | write | Delete an issued certificate and its private key. Anything still configured to use it must be pointed at another certificate first. |
| `localca.certs` | read | Certificates issued by the local CA with their names, validity and status (valid, expiring, expired, revoked, stale). |
| `localca.create` | write | Create the NimVor local CA: a private root certificate authority for development names. The key is created and kept on the server (root-only) and is never returned. By default it may sign only local names (.test, .localhost, .local, .lan, .internal, home.arpa) and loopback and private addresses; unrestricted removes that limit. |
| `localca.crl` | read | The CA's certificate revocation list (PEM). |
| `localca.destroy` | write | Delete the local CA with every certificate it issued and its archive. It is first removed from the system trust store. confirm must be "delete". |
| `localca.export` | read | The CA's public certificate (PEM) for installing in a browser or on another device, and its fingerprint. Never the private key. |
| `localca.import` | write | Use an existing CA instead of generating one: its certificate and unencrypted private key (PEM). The pair is checked (a CA certificate, not expired, key matches). With replace, an existing local CA is archived and certificates are reissued under the imported one. |
| `localca.install` | write | Put a certificate the local CA issued into the website certificate store under a domain it covers, so that website can use it. The private key is copied on this server and never returned. |
| `localca.issue` | write | Issue a server certificate from the local CA for localhost, 127.0.0.1, ::1, private addresses and local names such as project.test (wildcards like *.project.test allowed). Returns the certificate details; the private key stays on the server. |
| `localca.renew` | write | Issue a fresh certificate (new key and validity) for the same names under the same id; whatever uses the certificate files keeps working after its next reload. |
| `localca.revoke` | write | Revoke a certificate: it is added to the CA's revocation list (localca.crl) and its private key is deleted so it can no longer be deployed. Browsers do not fetch a local CA's list, so to stop a copy of the key being used elsewhere, rotate the CA. |
| `localca.rotate` | write | Replace the local CA with a new one (regeneration). The old CA is archived on the server, every certificate is reissued under the new CA, and when the old CA was in the system trust store it is replaced by the new one. Browsers and devices must trust the new CA again. |
| `localca.status` | read | The local certificate authority: whether it exists, its fingerprint and validity, the names it may sign, whether the operating system trusts it (verified by reading the system certificate bundle), the distribution's trust store mechanism and the steps to trust it in browsers and on other devices. Never returns a private key. |
| `localca.trust_install` | write | Add the CA certificate to the operating system's trust store with the distribution's own tool (update-ca-certificates on Debian and Ubuntu, update-ca-trust on AlmaLinux, Rocky Linux and RHEL), then verify that the system bundle contains it. confirm must be true: this changes what the whole server trusts. If verification fails the change is undone. Browsers with their own lists still need the manual steps. |
| `localca.trust_remove` | write | Remove the CA from the operating system's trust store (the file NimVor added) and rebuild the bundle. |

## localdns

| Action | Type | What it does |
|---|---|---|
| `localdns.add` | write | Make a local domain name resolve on this computer to this computer or a private address: an exact name through a marked block of /etc/hosts, a wildcard through a dnsmasq drop-in when dnsmasq answers this computer's lookups. Backs up, validates, applies and checks the name resolves; restores the previous files on failure. Only names NimVor added are ever changed. |
| `localdns.certificate` | write | Make sure the local CA has a certificate covering a managed local domain (and everything below it for a wildcard), issuing one if needed. The private key stays on the server; the certificate is chosen for a website under SSL. |
| `localdns.plan` | read | What adding a local domain would do, without changing anything: the mechanism (hosts file or dnsmasq for a wildcard), conflicts with the hosts file, the host name or existing entries, and warnings. |
| `localdns.remove` | write | Stop making a local domain name resolve. Removes only a name NimVor added; other names, websites and hosts-file lines are not touched. |
| `localdns.status` | read | The local domain names NimVor manages (project.test and the like): whether each resolves on this computer and has a certificate from the local CA, and how this computer resolves names (systemd-resolved, dnsmasq, other) including whether wildcard names are possible. Changes nothing. |

## logs

| Action | Type | What it does |
|---|---|---|
| `logs.download` | read | Read a chunk of a log file (base64). |
| `logs.sources` | read | Available log sources (server-wide or for one website). |
| `logs.tail` | read | Last lines of a log, or new lines since an offset/cursor. |

## mail

| Action | Type | What it does |
|---|---|---|
| `mail.alias_delete` | write | Delete an alias. |
| `mail.alias_save` | write | Create or change an alias (forwarder): source address, or @domain for a catch-all, to up to 50 destinations. |
| `mail.auth_check` | read | Check a mail domain's public DNS: host name, MX, SPF (evaluated for this server), DKIM (compared with the signing key), DMARC and reverse DNS of the server's addresses. |
| `mail.configure` | write | Set up Postfix, Dovecot and OpenDKIM for NimVor's mail domains (changes Postfix's main.cf/master.cf with postconf and disables Dovecot's system-account login; requires confirm_edit_package_config). Validated, restarted, checked on ports 25, 587 and 993, rolled back on failure. |
| `mail.domain_add` | write | Host email for a domain and create its DKIM key; returns the DNS records to publish. |
| `mail.domain_remove` | write | Stop hosting email for a domain (confirm = domain; its mailboxes and aliases must be removed first). |
| `mail.filters_get` | read | Email filters and autoresponder of a mailbox. |
| `mail.filters_save` | write | Save a mailbox's email filters and autoresponder (rendered to its personal Sieve script, compiled with sievec; rolled back on failure). |
| `mail.greylist_cleanup` | write | Remove greylisting triplets: expired ones (purge), selected ones (delete) or all (delete_all). |
| `mail.greylist_get` | read | Greylisting configuration, trusted hosts, mail providers and service state. |
| `mail.greylist_report` | read | Greylisting triplets (sender IP, from, to) with counts and times; search, status filter, sort and pages. |
| `mail.greylist_set` | write | Change greylisting: on/off, deferral, resend acceptance and record expiration (minutes), SPF bypass, trusted hosts, trusted mail providers. |
| `mail.greylist_update_providers` | write | Refresh the address ranges of trusted mail providers from their SPF records (all trusted ones with all=true, else those updated automatically and older than 20 hours). |
| `mail.log_tail` | read | The latest mail log lines (Postfix, Dovecot, OpenDKIM), newest last. |
| `mail.mailbox_delete` | write | Delete a mailbox (confirm = address); its mail is moved to .nimvor-trash in the mail folder, or kept in place with keep_mail. |
| `mail.mailbox_save` | write | Create a mailbox or change its password or quota (the password is stored as a SHA-512 crypt hash). |
| `mail.names_disable` | write | Remove a mail domain's own mail names: the SNI entries and webmail's host for it go away and the domain uses the server's host name again. The certificate stays (certbot keeps renewing it until it is deleted). |
| `mail.names_enable` | write | Give a mail domain its own mail names, mail.<domain> for IMAP and SMTP and webmail.<domain>, with a Let's Encrypt certificate (job). The names must already point at this server. Dovecot and Postfix serve the certificate by SNI and Nginx serves webmail on it; the server's own host name is unchanged. Rolled back if the certificate or the configuration fails. |
| `mail.names_status` | read | A mail domain's own mail names (mail.<domain>, webmail.<domain>): whether they are on and whether their certificate is in place. |
| `mail.queue` | read | Postfix's mail queue: messages with queue, sender, recipients, size, age and the reason delivery was deferred (postqueue -j). |
| `mail.queue_action` | write | Act on queued messages: delete, retry (deliver now), hold, release; or flush (retry every deferred message). IDs go to postsuper on stdin. |
| `mail.queue_message` | read | Headers of one queued message (From, To, Subject, Date, Message-ID; not the body). |
| `mail.rate_get` | read | Outgoing mail limits for website accounts: settings, service state and this hour's recipients per account. |
| `mail.rate_reset` | write | Let a website account (or all with an empty name) send again this hour. |
| `mail.rate_set` | write | Change outgoing mail limits: on/off, recipients per website account and hour (0: no limit) and per-account limits by account name. |
| `mail.repair_permissions` | write | Give mailbox folders back to the vmail user and remove access for others (one domain, or all); symbolic links are never followed. |
| `mail.report` | read | Mail statistics and delivery records for a time range from Postfix's and Dovecot's logs: received, sent, delivered, deferred, bounced, rejected, logins; relayers (authenticated users, local accounts, clients) and sending domains; deliveries filtered by address and status. |
| `mail.routing_set` | write | Route a mail domain: local (mailboxes here), backup (queue its mail for the primary MX) or remote (another server receives it; mail for it from this server goes there). |
| `mail.server_status` | read | Mail services (Postfix, Dovecot, OpenDKIM, Rspamd): running, enabled, version; configuration checks; the managed Postfix and Dovecot settings. |
| `mail.settings_set` | write | Change managed Postfix settings (postconf, postfix check, reload) and Dovecot settings (drop-in, doveconf -n, reload); the previous values come back on failure. |
| `mail.smtps_set` | write | Turn sending mail on port 465 (SMTP over TLS from the first byte, next to 587 with STARTTLS) on or off. Written into Postfix's master.cf with postconf, checked with postfix check, reloaded and tried with a TLS connection; the previous master.cf is restored if anything fails. Opens the port in the firewall. |
| `mail.spam_configure` | write | Turn the spam filter (Rspamd) on or off and set the scores at which mail is filed into Junk or refused. Writes only NimVor's files in Rspamd's local.d (replacing other files there needs confirm_replace), validates with rspamadm configtest, restarts Rspamd and updates Postfix; rolled back on failure. own_domain_spoof turns on the rule that scores mail forged from a hosted domain (unsigned, unauthenticated, from outside); kept as it is when not sent. |
| `mail.status` | read | Email: installed components, whether set up and running, hosted domains (with DKIM records), mailboxes (with size) and aliases. |
| `mail.suspend` | write | Suspend or resume logins for a mail domain's mailboxes (account suspension); incoming mail is still delivered. |
| `mail.trace` | read | Mail troubleshooter: how mail to an address is routed (mailbox, forwarders, catch-all, routing, external MX or smart host). |
| `mail.webmail_configure` | write | Turn webmail (Roundcube) on for a host name, or off. NimVor writes Roundcube's configuration in its own folder, runs it in its own PHP-FPM pool and account, creates or upgrades its SQLite database and serves it with its own Nginx site over HTTPS (Let's Encrypt certificate for the host name when present, otherwise self-signed). Validated with nginx -t and php-fpm -t, checked by loading the sign-in page, rolled back on failure. |
| `mail.webmail_install` | write | Install Roundcube webmail from the distribution's packages (with PHP-FPM and SQLite support; the package's own database setup is skipped because NimVor keeps Roundcube's data itself). Runs as a job. |

## mailcatch

| Action | Type | What it does |
|---|---|---|
| `mailcatch.attachment` | read | One attachment of a caught message (base64, at most 10 MB), under a harmless file name. Changes nothing. |
| `mailcatch.clear` | write | Delete every message in the local development inbox. |
| `mailcatch.configure` | write | Turn the local development mail inbox on or off and choose its port (1024-65535, loopback only) and limits. The inbox keeps every message and delivers none; a port that is taken is refused and the previous setting kept. |
| `mailcatch.delete` | write | Delete one caught message from the local development inbox. |
| `mailcatch.get` | read | One caught message: envelope, every header, the plain-text and HTML bodies and the list of attachments. Changes nothing. |
| `mailcatch.list` | read | The messages in the local development inbox, newest first, optionally filtered by a search text (sender, recipients, subject, text). Changes nothing. |
| `mailcatch.raw` | read | A caught message exactly as received (base64, at most 25 MB). Changes nothing. |
| `mailcatch.status` | read | The local development mail inbox: whether it is on and listening (127.0.0.1 only), the port applications use, how many messages it holds and its limits. Changes nothing. |

## memcached

| Action | Type | What it does |
|---|---|---|
| `memcached.configure` | write | Set Memcached's memory, connection limit and (loopback) listen addresses in its package configuration file after explicit confirmation; restarts and verifies, rolls back on failure. |
| `memcached.flush` | write | Remove every item from Memcached (requires confirm). |
| `memcached.status` | read | Whether Memcached is installed and running, its settings and statistics. |

## migrate

| Action | Type | What it does |
|---|---|---|
| `migrate.archive_extract` | write | Unpack an account backup archive (cPanel, DirectAdmin, HestiaCP or VestaCP) into the agent's private folder and describe what it holds (job). The archive file is only read; every path is confined to the private folder. |
| `migrate.archive_forget` | write | Delete the unpacked copy of a backup archive (the archive file itself is never touched). |
| `migrate.archive_list` | read | List account backup archives of cPanel (cpmove-*, backup-*), DirectAdmin (user.*.*.tar.gz) and HestiaCP/VestaCP (USER.DATE.tar) found in /root, /home, /var/backups and /tmp. Only file names are read. |
| `migrate.assess` | read | Check a migration plan against this server (disk, temporary space, PHP, database engine) and the discovery. Reads only; contacts no server. |
| `migrate.cancel` | write | Cancel a migration. Copied files and imported databases stay; nothing is removed from the source or the destination. |
| `migrate.create` | write | Store a migration plan whose destinations are existing NimVor websites and databases. Starts nothing. |
| `migrate.cutover_check` | read | Read where each migrated website's name points now (this server's resolver and three public ones) and whether that is one of this server's addresses. Reads DNS only: it never changes a record or a nameserver. |
| `migrate.discover` | read | Discover the accounts, domains, databases, mailboxes and cron jobs of a source server (job; reads only). The result is the job's result. |
| `migrate.dns_zone` | read | Read a domain's DNS zone file from a cPanel source (reads only; changes nothing on the source and no DNS anywhere). |
| `migrate.get` | read | The state of one migration: its tasks, their status, and what remains to be done by hand. |
| `migrate.host_key` | read | Ask a source server for its SSH host key so the person can confirm it. No login is sent. |
| `migrate.list` | read | Every migration on this server, newest first. |
| `migrate.panels` | read | The source panels the migration wizard can read, and how far each is proven. |
| `migrate.pause` | write | Ask a running migration to pause at the next safe point; continue it later. |
| `migrate.resume` | write | Continue a paused, failed or interrupted migration (job): tasks that are done are not repeated. The login is given again and not stored. |
| `migrate.rollback` | write | Undo a migration's changes in this server: remove the files it created while they are unchanged, empty the databases it filled only when told to and only if nothing was written to them since. Newer data is never removed; nothing on the source is touched. |
| `migrate.start` | write | Run a stored migration (job). The login is used for this run only and is not stored. |
| `migrate.sync` | write | Copy again only the website files that changed on the source since the last copy (job), for use right before switching DNS. Databases are not synchronised. The login is given for this run and not stored. |
| `migrate.test` | read | Connect to a source server over SSH (host key pinned), identify its system, panel, PHP, database engine and disk. Reads only. |
| `migrate.validate` | read | Check what a migration left in this server: document roots, created files present and owned by the website's account, databases reachable with their table counts, and an HTTP request to the site by name. Reads only; contacts no source. |

## modsec

| Action | Type | What it does |
|---|---|---|
| `modsec.configure` | write | Turn ModSecurity on or off server-wide and set the rule vendors (OWASP CRS paranoia level and anomaly thresholds, custom rules). Checked with nginx -t, rolled back on failure. |
| `modsec.crs_install` | write | Install the OWASP Core Rule Set (background job, one transaction): the distribution's package when there is one, otherwise the pinned, checksum-verified CRS release unpacked by the agent (rule and data files only). It is turned on in detection only: websites set to block only log until blocking is allowed. Rolled back on failure. |
| `modsec.custom_get` | read | The administrator's custom ModSecurity rules. |
| `modsec.custom_set` | write | Save the custom ModSecurity rules (rule directives only, IDs 10000–99999, no programs, files or includes). Checked with nginx -t, rolled back on failure. |
| `modsec.events` | read | Recent requests ModSecurity blocked or detected (newest first), optionally only those for the given host names: time, host, client address, method, URI, status and the rules that matched. |
| `modsec.install` | write | Install (or upgrade) the ModSecurity connector as a background job and one transaction: the distribution's package when installing it does not touch Nginx itself, otherwise built from source for the exact installed Nginx (pinned, checksum-verified ModSecurity releases; Nginx's own verified source). Everything is backed up first and rolled back on any failure (build, dependencies, libraries, module load, nginx -t, reload). A working connector is left alone unless upgrade is set. The Nginx binary is never changed. |
| `modsec.installs` | read | ModSecurity connector installations and rollbacks (transactions, newest first): status, method, versions and sources, the module, the backup folder, and which one can be rolled back. |
| `modsec.rollback` | write | Roll back the ModSecurity connector installation in effect (id) as a background job: its files are put back, packages it added removed, then nginx -t and a reload; if that fails, nothing changes. |
| `modsec.site` | write | Set a website's ModSecurity: off, detect (log only) or on (block), which rule vendors apply and single rules turned off. Checked with nginx -t, rolled back on failure. |
| `modsec.status` | read | ModSecurity: the Nginx connector as a capability (missing, installed but not loaded or usable, functional; from a package or not), the OWASP Core Rule Set found, the server-wide configuration, rule vendors, websites' modes and the audit log size. |
| `modsec.trim` | write | Keep the ModSecurity audit log small: above 50 MiB its last 5 MiB are kept. |
| `modsec.update` | write | Update the rule packages (OWASP CRS and the connector) with the package manager as a background job, then check with nginx -t and reload. If the new rules break the configuration, the Core Rule Set is turned off and the rest restored. |

## mongo

| Action | Type | What it does |
|---|---|---|
| `mongo.admin_password` | write | Create or reset the NimVor MongoDB admin user and store its connection string. |
| `mongo.aggregate` | read | Run an aggregation pipeline (EJSON array), bounded and timed. |
| `mongo.auth_set` | write | Enable or disable MongoDB authentication, then restart (rolls back on failure). |
| `mongo.backup` | write | Back up one database to a gzip mongodump archive (async job). |
| `mongo.backup_delete` | write | Delete one MongoDB backup archive. |
| `mongo.backups` | read | List the MongoDB backup archives (optionally for one database). |
| `mongo.collection_copy` | write | Copy a collection into a new one in the same database: the documents with an aggregation $out, then the indexes. |
| `mongo.collection_create` | write | Create an empty collection. |
| `mongo.collection_create_ex` | write | Create a collection with options: capped (size, max documents) or time-series (time field, meta field, granularity). |
| `mongo.collection_drop` | write | Drop a collection and all its documents. |
| `mongo.collection_empty` | write | Remove every document from a collection (keeps the collection and its indexes). |
| `mongo.collection_rename` | write | Rename a collection within the same database. |
| `mongo.collection_stats` | read | Size, counts and validation rules for one collection. |
| `mongo.collections` | read | List a database's collections with document counts. |
| `mongo.collections_bulk` | write | Drop, empty or validate up to 50 collections or views at once; each is checked, run on its own and reported on its own. |
| `mongo.collections_detail` | read | A database's collections, views and time-series collections with document count, sizes, index count, capped and validation flags. |
| `mongo.config_get` | read | Read MongoDB's configuration (port, bindIp, paths, authorization) and the raw file. |
| `mongo.config_set` | write | Set MongoDB's port, bindIp and authorization, then restart (rolls back on failure). |
| `mongo.config_write` | write | Replace MongoDB's whole configuration file, then restart (rolls back on failure). |
| `mongo.database_create` | write | Create a MongoDB database (an empty collection makes it exist). |
| `mongo.database_drop` | write | Drop a MongoDB database (requires confirm = name). |
| `mongo.database_users` | read | List the users defined on one database. |
| `mongo.db_overview` | read | One database's overview: server version, size and counts, and the deployment role (standalone, replica set member or sharded router). |
| `mongo.document_delete` | write | Delete one document by its _id (EJSON value). |
| `mongo.document_duplicate` | write | Insert a copy of one document (found by _id) with a new _id. |
| `mongo.document_insert` | write | Insert one document (EJSON) into a collection. |
| `mongo.document_update` | write | Replace one document (found by _id) with a new document (EJSON). |
| `mongo.documents` | read | Find documents in a collection (optional EJSON filter, skip, limit). |
| `mongo.documents_delete_many` | write | Delete up to 500 documents addressed by their _id values (EJSON). |
| `mongo.documents_update_many` | write | Update the documents matching a filter with structured $set, $unset, $inc and $rename operations on named fields. |
| `mongo.explain` | read | Explain an aggregation pipeline (query planner) without running it. |
| `mongo.export` | read | Export documents as a JSON array or JSONL (bounded). |
| `mongo.import` | write | Import documents from a JSON array or JSONL into a collection (bounded). |
| `mongo.index_create` | write | Create an index from a keys object and options (EJSON). |
| `mongo.index_drop` | write | Drop an index by name (the _id index is refused). |
| `mongo.index_hide` | write | Hide or unhide an index from the query planner (MongoDB 4.4 or newer) without dropping it. |
| `mongo.index_stats` | read | How often each index of a collection was used since the server started ($indexStats). |
| `mongo.indexes` | read | List a collection's indexes. |
| `mongo.install` | write | Install MongoDB (mongodb-org) from its repository, then enable and start the mongod service. |
| `mongo.log` | read | The tail of MongoDB's log. |
| `mongo.overview` | read | MongoDB databases (with sizes) and users. |
| `mongo.remote_databases` | read | List the databases on a remote MongoDB server. |
| `mongo.remote_ping` | read | Test a connection to a remote MongoDB server. |
| `mongo.remote_pull` | write | Copy a database from a remote MongoDB server into this one (async job). |
| `mongo.repository` | read | MongoDB's third-party repository for this system, and whether it is enabled. |
| `mongo.repository.enable` | write | Add MongoDB Inc.'s signed repository (APT: key fetched over TLS, trusted for this repository only; DNF: per-repo gpgkey) and refresh the package index. |
| `mongo.restore` | write | Restore one database from a gzip mongodump archive (async job). |
| `mongo.schema` | read | Analyse a collection's top-level fields over a bounded sample. |
| `mongo.status` | read | MongoDB: installed, running, version. |
| `mongo.user_create` | write | Create a MongoDB user scoped to one database with a role. |
| `mongo.user_drop` | write | Drop a MongoDB user. |
| `mongo.user_password` | write | Change a MongoDB user's password. |
| `mongo.validation_set` | write | Set (or clear) a collection's validation rules: a $jsonSchema validator object, the level and the action. |
| `mongo.view_create` | write | Create a read-only view over a collection from an aggregation pipeline (EJSON array of stages). |

## net

| Action | Type | What it does |
|---|---|---|
| `net.addresses` | read | The server's IP addresses (per interface), default gateways and the routed IPv6 ranges NimVor makes local. |
| `net.ipv6_ranges` | write | Set the routed IPv6 ranges (exactly these) whose addresses websites may use: each becomes a local route on lo, kept at boot by nimvor-ipv6-ranges.service. Ranges overlapping an interface's on-link prefix or containing a gateway are refused. |

## netmode

| Action | Type | What it does |
|---|---|---|
| `netmode.apply` | write | Switch the panel to localhost mode (Nginx listens on loopback only), LAN mode (loopback and one private address of a chosen interface, with a firewall rule for that network only) or public mode (every address, as installed). Detect, back up, validate (nginx -t), apply, then verify from this server that the panel answers where it should and refuses everywhere else; if anything fails, the previous configuration, firewall rules and certificate choice are restored. LAN and public need acknowledge_exposure. The panel's own PHP server always stays on 127.0.0.1. |
| `netmode.plan` | read | What switching the panel to localhost, LAN or public mode would do, worked out without changing anything: the Nginx listen lines, firewall rule, certificate, the addresses to use afterwards, warnings and anything that blocks the change. |
| `netmode.reconcile` | write | In LAN mode, follow a changed address of the chosen interface (DHCP): bind the panel to the interface's current private address through the same checked change. Does nothing in other modes, when the address is unchanged, or while the interface has no private address. |
| `netmode.status` | read | How the panel is reached: the mode in force and what Nginx really listens on, the network interfaces and their private addresses, mDNS (Avahi) availability, the certificate's names, the firewall's rule for the panel's port, anything else using that port, the local CA's state and the addresses to open the panel at. Changes nothing. |

## network

| Action | Type | What it does |
|---|---|---|
| `network.connect` | write | Connect a NimVor container to a NimVor network. |
| `network.create` | write | Create a bridge network (optionally internal, with a private subnet) labelled as NimVor's. |
| `network.disconnect` | write | Disconnect a NimVor container from a NimVor network. |
| `network.inspect` | read | One network with the containers on it. |
| `network.list` | read | The runtime's networks; the ones NimVor created are marked. |
| `network.remove` | write | Remove a NimVor network when no container is attached. |

## nginx

| Action | Type | What it does |
|---|---|---|
| `nginx.reload` | write | Reload Nginx (after validating the configuration). |
| `nginx.status` | read | Nginx: installed, running and whether the current configuration is valid. |
| `nginx.test` | read | Validate the Nginx configuration (nginx -t). |
| `nginx.tuning_apply` | write | Apply NimVor's server-wide Nginx tuning (a managed conf.d drop-in), validated with nginx -t and rolled back if invalid. |

## nimvor

| Action | Type | What it does |
|---|---|---|
| `nimvor.restart` | write | Restart one of NimVor's services (key: agent, panel, scheduler, greylist, dkim, ftpd). The agent and the panel restart two seconds after answering. |
| `nimvor.rollback` | write | Undo the last update: runs installer/upgrade.sh --rollback --yes of the root-owned source checkout in the update unit (output in /var/log/nimvor-update.log). It restores the version, configuration and panel database from the backup made before the update; the agent and the panel restart during it. |
| `nimvor.services` | read | State of NimVor's own services (agent, panel, scheduler, greylisting, DKIM, FTP). |
| `nimvor.update` | write | Update NimVor: runs installer/update.sh of the root-owned source checkout in its own unit (output in /var/log/nimvor-update.log). The agent and the panel restart during it. |
| `nimvor.update_status` | read | NimVor's source checkout (commit, branch, remote), whether the panel may update it, and the last update's output. |

## packages

| Action | Type | What it does |
|---|---|---|
| `packages.advisories` | read | Pending updates with the vulnerability information the OS provides: advisory id, severity and CVEs on RHEL (dnf updateinfo), security vs normal from the security pocket on Debian/Ubuntu. No automatic upgrades. |
| `packages.health` | read | Broken package state: install scripts that failed, missing dependencies, duplicates. |
| `packages.install` | write | Install allowlisted components: name, or names for several at once (job). |
| `packages.list` | read | Installable components and their versions. |
| `packages.refresh` | write | Refresh the package index (apt-get update or dnf makecache) (job). |
| `packages.repair` | write | Repair broken package state: reinstall packages whose install script failed, install missing dependencies; remove_duplicates (confirmed) also removes older duplicate versions (job). |
| `packages.updates` | read | Pending package updates (from the last package index refresh). |
| `packages.upgrade` | write | Install all pending updates, keeping existing configuration files (job). |

## pg

| Action | Type | What it does |
|---|---|---|
| `pg.adopt` | write | Let NimVor manage an existing local PostgreSQL server: creates one role (nimvor_admin, no superuser rights) through the postgres account. No configuration file is changed. Needs confirm=true. |
| `pg.backup_create` | write | Back up one database with pg_dump (custom format, checksummed). Async job. |
| `pg.backup_delete` | write | Delete one backup of a database. |
| `pg.backup_list` | read | The backups of one database, newest first, with size and checksum. |
| `pg.backup_prune` | write | Keep only the newest N backups of a database. |
| `pg.backup_restore` | write | Restore a database from one of its backups. The checksum is verified and a safety backup of the current state is taken first. Async job. |
| `pg.browse` | read | One page of a table's rows (read-only transaction, as the database owner): sorting, text search, column filters; cells over 2048 characters are cut and marked. |
| `pg.database_create` | write | Create a database owned by an existing database user; PUBLIC is stripped of access, so only the owner and users granted later can connect. |
| `pg.database_delete` | write | Delete a database (connections to it are ended). Deleting one that is gone is not an error. |
| `pg.db_overview` | read | One database's overview: server version and capabilities, size, object counts, estimated rows, index size, owner and the connection details (never a password). |
| `pg.grant_list` | read | The database users that may connect to a database (besides its owner). |
| `pg.grant_set` | write | Set what a database user may do in a database: none, readonly, readwrite or all (existing objects and ones created later). |
| `pg.install` | write | Install PostgreSQL from the operating system's packages, start it and create NimVor's provisioning role. Refuses when a server is already installed. |
| `pg.monitor` | read | Server health: version, uptime, connections, per-database size and activity, cache hit ratio, lock waits and long-running statements. |
| `pg.objects` | read | A database's tables, views, materialized views and foreign tables with statistics (row estimate, data, index and total size, column, index, constraint, trigger and partition counts, last vacuum and analyze), filtered, sorted and paged. Catalog queries only. |
| `pg.objects_bulk` | write | Drop, empty, vacuum, analyze, reindex or refresh up to 100 tables, views or materialized views at once; each object is checked in the catalog, run on its own and reported on its own. |
| `pg.overview` | read | The server's databases (with sizes and connections) and database users. |
| `pg.partitions` | read | A partitioned table's strategy, key and partitions with bounds, estimated rows and size. |
| `pg.query` | write | Run SQL in a database as its dedicated query account: read mode (SELECT only, enforced by PostgreSQL privileges) or write mode (as the database owner). One statement unless script is set; rows and cell sizes are capped, statements time out, explain shows a plan (analyze runs the statement). |
| `pg.query_cancel` | write | Cancel a running statement by the id it was started with. |
| `pg.role_create` | write | Create a database user: login only, no superuser, database or role creation, replication or row-security bypass. |
| `pg.role_delete` | write | Delete a database user and its privileges. Refuses while the user owns a database. |
| `pg.role_password` | write | Change a database user's password. |
| `pg.routine_definition` | read | The CREATE statement of one routine, addressed by OID. |
| `pg.routine_drop` | write | Drop a function, procedure or aggregate addressed by OID (the statement is written by the server from that OID). |
| `pg.routines` | read | A database's functions, procedures and aggregates (extensions' own excluded) with language, arguments, result, volatility and owner. |
| `pg.row_delete` | write | Delete one row, addressed by every key column; refuses tables without a primary key and any change that does not touch exactly one row. |
| `pg.row_insert` | write | Add a row to a table (values are text, cast by the server; omitted columns use their defaults). |
| `pg.row_update` | write | Change one row, addressed by every key column; refuses tables without a primary key and any change that does not touch exactly one row. |
| `pg.schema_map` | read | Table and column names of a database (user schemas, up to 3,000 columns), for the SQL editor's completion. |
| `pg.sequence_alter` | write | Create, alter, restart, set the value of, sync to its column, or drop a sequence. dry_run returns the SQL only. |
| `pg.sequences` | read | A database's sequences with their settings, last value and the column that owns them. |
| `pg.service` | write | Start, stop, restart or reload the PostgreSQL service. |
| `pg.status` | read | PostgreSQL on this server: installed, running, version, and whether NimVor holds credentials for it. |
| `pg.table_alter` | write | Change a database's structure from structured input: create, rename, duplicate, comment or move a table; add, change, rename or drop a column. dry_run returns the SQL only. |
| `pg.table_details` | read | One table's indexes (method, columns, predicate, size, scans, validity), constraints and triggers. |
| `pg.table_structure` | read | A table's columns (type, null, default, key), its row identity and its indexes. |
| `pg.tables` | read | The tables, views and materialized views of a database (system schemas excluded) with estimated rows, size and whether their rows can be edited. |
| `pg.test` | read | Test a connection to the local server or, with a target, to a registered remote server (TLS settings included). |

## php

| Action | Type | What it does |
|---|---|---|
| `php.available` | read | PHP versions offered by the configured package repositories. |
| `php.catalog` | read | The PHP extensions NimVor manages (name, description) and those a new version gets by default. |
| `php.extension_install` | write | Install a PHP extension's package for a version (job); PHP-FPM is reloaded. |
| `php.extension_remove` | write | Remove a PHP extension's package for a version (job), only if nothing else would be removed with it; PHP-FPM is reloaded. |
| `php.extension_set` | write | Switch a PHP extension on or off for a version (Debian: phpenmod/phpdismod; RHEL: its php.d line); PHP-FPM is checked and reloaded, and the change undone on failure. |
| `php.extensions` | read | The PHP extensions NimVor manages for a version: installed, enabled, protected. |
| `php.fpm_get` | read | Server-wide PHP-FPM settings NimVor set for a PHP version (zero: PHP-FPM's default). |
| `php.fpm_health` | read | PHP-FPM health per PHP version: installed, running, and in the last 24 hours how often a pool reached pm.max_children, was busy or had a worker crash (counted from the end of the FPM log; absent when the log cannot be read). Read-only. |
| `php.fpm_set` | write | Write server-wide PHP-FPM settings for a PHP version (emergency restart, process control timeout, process.max, log level), checked with php-fpm -t and applied with a reload; rolled back on failure. |
| `php.ini_get` | read | NimVor's php.ini settings for a PHP version, the settings that may be changed and the values PHP-FPM uses now. |
| `php.ini_set` | write | Write NimVor's php.ini settings for a PHP version (allowed directives only; empty removes them), checked with php-fpm -t (warnings count as errors) and applied with a reload; rolled back on failure. |
| `php.install` | write | Install a PHP version (FPM, CLI and common extensions) with the package manager. |
| `php.ioncube_install` | write | Install the ionCube Loader for a PHP version from ionCube's website (job): only that version's loader is taken from the archive, PHP must load it, and PHP-FPM is reloaded; everything is undone on failure. |
| `php.ioncube_remove` | write | Remove the ionCube Loader from a PHP version (job); PHP-FPM is reloaded. |
| `php.modules` | read | Loaded modules of a PHP version. |
| `php.profile_apply` | write | Apply a PHP profile (job): the plan is computed again; removals need confirm_removals. Versions used by websites or by the panel are never removed. |
| `php.profile_plan` | read | Compare a PHP profile (versions and extensions) with the server: what would be installed, updated, switched on or off, removed, left unchanged or kept (read-only). |
| `php.repository` | read | The third-party repository with more PHP versions for this system, and whether it is enabled. |
| `php.repository.enable` | write | Add the repository with more PHP versions (Ubuntu: Ondřej Surý's PPA, pinned key; RHEL family: Remi) and refresh the package index. |
| `php.set_enabled` | write | Start and enable, or stop and disable, the FPM service of a PHP version. |
| `php.update` | write | Update an installed PHP version's own packages (PHP, PHP-FPM and its extensions) to the repositories' newest release (job); PHP-FPM is tested and reloaded. |
| `php.updates` | read | Pending updates of each installed PHP version's own packages (from the last package index refresh). |

## plugins

| Action | Type | What it does |
|---|---|---|
| `plugins.install` | write | Install a plugin from the plugin store: unpack the archive the panel left in the staging folder (checksum checked again, only files and folders, no hidden files, no links) as /opt/nimvor/plugins/<name>, owned by root. A plugin installed by hand is never replaced. |
| `plugins.remove` | write | Remove a plugin that the plugin store installed (one put there by hand is never touched). |

## processes

| Action | Type | What it does |
|---|---|---|
| `processes.kill_user` | write | Send a signal (TERM or KILL) to every process of one account (never root or NimVor's own account). |
| `processes.list` | read | Every process: owner, priority, CPU and memory use, command line, executable and listening ports, and why a process looks suspicious (miners, deleted or temporary programs, fake kernel threads, shells listening on a port). |
| `processes.signal` | write | Send a signal (TERM, KILL, HUP, STOP, CONT) to one process; start (from processes.list) makes sure it is still the same process. |
| `processes.trace` | read | One process in detail: executable, folders, open files, status, and (when strace is installed) its system calls for five seconds. |

## protect

| Action | Type | What it does |
|---|---|---|
| `protect.access` | write | Replace a website's allow and deny list of addresses, browsers (User-Agent) and URLs, and the status a refused request is answered with. An allow entry always wins. Checked with nginx -t, rolled back on failure. |
| `protect.access_global` | write | Replace the server-wide allow and deny list that applies to every NimVor website. Every website's configuration is checked with nginx -t and rolled back on failure. |
| `protect.access_global_status` | read | The server-wide allow and deny list that applies to every website. |
| `protect.countries` | write | Set a website's country restriction: refuse visitors from the chosen countries (deny) or serve only visitors from them (allow_only; private addresses are always served). The panel sends each country's address ranges. An empty mode removes the restriction. Checked with nginx -t, rolled back on failure. |
| `protect.hotlink` | write | Turn hotlink protection of a website on or off: its images and media are only served to its own pages, direct visits and the allowed sites. Checked with nginx -t, rolled back on failure. |
| `protect.limits` | write | Replace a website's traffic limits: rules of requests per second or minute from one address (optionally address plus browser) to a URL path or the whole website, above which Nginx answers with status 429, 503 or 444 (connection closed). Each rule has name, match (prefix or exact), path, rate, unit (s or m), burst, per_ua and enabled. Certificate renewal (/.well-known/acme-challenge/) is never limited. At most 20 rules. |
| `protect.password` | write | Turn password protection (HTTP basic authentication) of a website path on or off. The password is stored only as a SHA-512 crypt hash. Checked with nginx -t, rolled back on failure. |
| `protect.status` | read | A website's protection: password-protected paths (user names only), hotlink protection, WordPress web server rules and traffic limits. |

## pyenv

| Action | Type | What it does |
|---|---|---|
| `pyenv.create` | write | Create a website project's Python virtual environment (.venv) with the system's Python or a NimVor-managed runtime, as the website's account. An existing one is only replaced when asked. |
| `pyenv.install` | write | Install pip packages (plain names with optional versions) or a requirements file from inside the project into the project's virtual environment, as the website's account (job). |
| `pyenv.remove` | write | Delete a website project's Python virtual environment (.venv). The project's own files are not touched. |
| `pyenv.status` | read | A website project's Python environment (.venv): whether it exists, its Python and pip versions, the installed packages, the requirements files found, and the interpreters it can be made with. Changes nothing. |
| `pyenv.uninstall` | write | Remove pip packages from a website project's virtual environment. |

## quota

| Action | Type | What it does |
|---|---|---|
| `quota.enable` | write | Start a background job turning user quotas on for the websites' file system: ext4 is remounted with journaled quotas, usage is counted and /etc/fstab updated; XFS gets uquota in /etc/fstab (and rootflags=uquota for the root file system) and needs a reboot. Installs the quota tools when missing. |
| `quota.report` | read | Disk use and limit (KiB) of website system users on the websites' file system, from the quota records (read-only). |
| `quota.set` | write | Set website system users' disk space limits (KiB, hard limit; 0 removes the limit) on the websites' file system. Writing beyond the limit fails with "Disk quota exceeded". |
| `quota.status` | read | Whether disk quotas are on for the file system holding the websites (ext4 or XFS), with its mount point, device and type. |

## realip

| Action | Type | What it does |
|---|---|---|
| `realip.set` | write | Switch on or off the restoring of the visitor's address behind Cloudflare, optionally replacing the trusted networks (Cloudflare's published list). Checked with nginx -t, rolled back on failure. |
| `realip.status` | read | Whether Nginx restores the visitor's address behind Cloudflare (from the CF-Connecting-IP header, trusted only from Cloudflare's networks) and the networks it trusts. |

## recovery

| Action | Type | What it does |
|---|---|---|
| `recovery.configure` | write | Turn automatic recovery on or off. On, NimVor restarts only managed services in the failed state that are enabled at boot (web server, PHP-FPM, databases, caches), at most three times an hour each, and follows the panel's address after waking from sleep. Off by default. |
| `recovery.run` | write | Look at the managed services now and restart the failed ones that qualify (same rules as automatic recovery), even when automatic recovery is off. |
| `recovery.status` | read | Whether automatic recovery is on, how often the computer woke up from sleep (noticed by the clock), the managed services that are failed right now and whether recovery would restart them, and what recovery did. Changes nothing. |

## redis

| Action | Type | What it does |
|---|---|---|
| `redis.acl_del` | write | Remove a Redis ACL user. |
| `redis.acl_set` | write | Create or update a Redis user limited to a key prefix (per-website isolation). |
| `redis.configure` | write | Set maxmemory and eviction policy (persisted with CONFIG REWRITE). |
| `redis.flush` | write | Delete all keys of one database (requires confirm). |
| `redis.info` | read | Version, memory, clients, keyspace and ACL users of the local Redis. |
| `redis.key_delete` | write | Delete Redis keys. |
| `redis.key_edit` | write | Create or change a Redis key (set, hash/list/set/sorted-set elements, TTL, rename). |
| `redis.key_get` | read | Read one Redis key (strings up to 1 MiB, collections up to 500 elements). |
| `redis.keys` | read | List keys of a Redis database (SCAN, optionally limited to a key prefix). |
| `redis.password` | write | Set or clear the default user's password. |

## runtime

| Action | Type | What it does |
|---|---|---|
| `runtime.available` | read | List the stable Node.js and Python versions that can be installed (from nodejs.org and python-build-standalone). |
| `runtime.install` | write | Install a Node.js (nodejs.org) or Python (python-build-standalone) runtime, verified against published checksums, side by side under the runtimes directory (job). |
| `runtime.remove` | write | Remove a NimVor-managed runtime. |
| `runtime.status` | read | List the Node.js and Python runtimes available on the server (NimVor-managed and the system's own). |

## screenshot

| Action | Type | What it does |
|---|---|---|
| `screenshot.capture` | write | Take a picture of a website's home page with a headless browser run as the website's own account in the service sandbox, scaled down and kept for the panel. |
| `screenshot.get` | read | The kept picture of a website's home page (JPEG, base64) and when it was taken; exists is false when there is none (read-only). |
| `screenshot.install` | write | Install a browser for website pictures: add Google's signed Chrome repository (key fetched over TLS, trusted for it only) and install google-chrome-stable (job). |
| `screenshot.status` | read | Whether a browser is installed for website pictures (read-only). |

## security

| Action | Type | What it does |
|---|---|---|
| `security.audit` | read | Security checks with findings and remedies (read-only). |
| `security.auto_updates` | write | Turn automatic security updates on (unattended-upgrades, or dnf-automatic with security updates only and no reboot; installed when missing) or off (job). |
| `security.confirm` | write | Keep a firewall/SSH change (otherwise it is rolled back automatically). |
| `security.fix_kernel` | write | Apply the recommended kernel security settings (kept in /etc/sysctl.d/90-nimvor-hardening.conf; send_redirects is left alone on a router), or undo them (the earlier values are put back). |
| `security.hide_processes` | write | Mount /proc with hidepid=2 (each account sees only its own processes; members of nimvor-proc see all), kept in /etc/fstab; or turn it off. |
| `security.host_known` | write | Mark the scheduled tasks and services the latest host scan lists as known (pinned by content: a changed file is reported again), or forget the marks. |
| `security.integrity` | read | File integrity check: package-owned files verified with dpkg/rpm and NimVor-owned files compared against a baseline, classified and graded (read-only). |
| `security.integrity_baseline` | write | Record the current state of the NimVor-owned files (agent binary, agent configuration) as the integrity baseline. Run after an install or upgrade. |
| `security.pending` | read | The security change awaiting confirmation, if any. |
| `security.undo` | write | Roll back the pending firewall/SSH change now. |

## server

| Action | Type | What it does |
|---|---|---|
| `server.graphical` | read | Whether the graphical login screen (GDM, LightDM, SDDM) runs, and the default boot target. |
| `server.graphical_set` | write | Turn the graphical login screen off (boot to the text console, stop the display manager) or on again. |
| `server.hostname_references` | read | Find where a previous host name still appears in the server's managed configuration: /etc/hosts, NimVor's Nginx sites, the mail server (Postfix myhostname) and the hosted DNS zones. Read-only. |
| `server.livepatch` | read | Live kernel patching: which service (KernelCare, Canonical Livepatch, kpatch) is installed, its status in nine states, whether it covers the running kernel, what can be set up, and the kernel and restart picture (running and installed kernels, kernel updates waiting, restart required / optional / not needed and why). |
| `server.livepatch_enable` | write | Switch live kernel patching on (a job): hand the Ubuntu Pro token to the installed Canonical Livepatch client, or the licence key to the installed KernelCare client. NimVor never installs, downloads or removes a provider client; it refuses when the client is missing. The token or key is never logged. |
| `server.livepatch_update` | write | Ask the installed, registered KernelCare client to fetch its newest patches now (they are also applied by KernelCare's own timer). Reports what the client printed and, asked again afterwards, whether KernelCare confirms patches applied for the running kernel. Refuses when KernelCare is not installed or not registered. |
| `server.reboot` | write | Schedule a restart (requires the host name as confirmation). |
| `server.reboot_cancel` | write | Cancel a scheduled restart. |
| `server.root_password` | write | Set the root password. It is hashed (SHA-512 crypt) in the agent and handed to chpasswd -e as a hash on standard input; it is never logged or returned. |
| `server.set_hostname` | write | Change the host name and keep /etc/hosts in step so the machine resolves its own name to its real address. |
| `server.set_timezone` | write | Change the time zone. |
| `server.settings` | read | Host name, time zone, clock synchronisation and restart state. |
| `server.timezones` | read | Available time zones. |

## services

| Action | Type | What it does |
|---|---|---|
| `services.control` | write | Start, stop, restart, reload, enable or disable an allowlisted service. |
| `services.restart_all` | write | Restart every running service NimVor manages (databases and caches, PHP-FPM, mail, DNS, FTP, Nginx last; never SSH), then NimVor's agent and panel. Runs as a job. |
| `services.status` | read | Status of core services and PHP-FPM units. |

## sftp

| Action | Type | What it does |
|---|---|---|
| `sftp.configure` | write | Turn SFTP access on or off for a website's system user: confined to the websites root (starting in its folder), SFTP only, with keys and/or a password. Validated with sshd -t, verified with sshd -T, rolled back on failure. |

## shell

| Action | Type | What it does |
|---|---|---|
| `shell.set` | write | Set the shell access of website accounts: disabled (SFTP only), jailed (a bubblewrap sandbox with only the account's website folder writable) or normal (/bin/bash). Applies while an account's SSH/SFTP login is on. Validated with sshd -t, verified with sshd -T, rolled back on failure. |
| `shell.status` | read | Shell access of the website accounts (disabled, jailed or normal; in effect while their SSH/SFTP login is on) and whether jailed shells can work here. |

## sites

| Action | Type | What it does |
|---|---|---|
| `sites.apache_preview` | read | Preview the Apache HTTP Server virtual hosts the given websites would have (read-only: nothing is written), with the settings that cannot be translated. |
| `sites.apply` | write | Create or update a NimVor website (Nginx, PHP-FPM pool, directories, system user). |
| `sites.bandwidth` | read | Bytes sent by websites per month, read from their access logs from where the last read stopped (read-only). |
| `sites.clone_files` | write | Copy the files of one website into another (staging copy and the way back). Refused for a website that keeps database settings in its files; a restore point of the target is saved before its files are overwritten (job). |
| `sites.delete` | write | Remove a NimVor website's configuration; optionally move its files to the trash. |
| `sites.disk_usage` | read | Start a background job measuring the folders of a website folder (or a folder below it; the top level also counts the domain's mailboxes). Read-only. |
| `sites.fpm_status` | read | Whether PHP-FPM's status page (workers in use, queue, saturation) is switched on for the websites' pools, and for how many. Read-only. |
| `sites.fpm_status_set` | write | Switch PHP-FPM's status page on or off for every website pool NimVor wrote (one added line, pm.status_path). Checked with php-fpm -t before a reload; pools changed by hand are left alone; everything is put back if a step fails. No limit is changed. |
| `sites.inspect` | read | State of a NimVor website on disk. |
| `sites.list` | read | NimVor-managed websites present on this server. |
| `sites.metrics` | read | Resource use of the given websites since the previous call: PHP-FPM workers' CPU time, memory and disk bytes (attributed by pool), requests and status classes from the website's own access log, and the cgroup counters of the websites' limits accounts. Read-only; the first call after an agent start reports no rates. With live=true the answer comes from a separate collector for the live view (calls within two seconds share one sample). |
| `sites.page_cache_purge` | write | Empty a website's Nginx page cache (cached PHP pages). |
| `sites.permissions` | write | Check (dry_run) or repair the ownership and permissions of a website's files: the account's owner, its or the web server's group, no world-writable files, no set-ID files, readable by the owner and, in the document root, by the web server (private files such as wp-config.php, .env and keys are left alone). Links are never followed. |
| `sites.phpconfig` | read | A website's php.ini and .user.ini files, what each directive does and the effective PHP settings (read-only). |
| `sites.phpconfig_scan` | write | Look at a website's php.ini now and apply a change to its PHP-FPM pool when there is one. |
| `sites.probe` | read | Ask each website for its home page on this server (its own address or loopback, with its name in the Host header) and report the status code and time to first byte, or why nothing answered. Redirects are not followed. Read-only. |
| `sites.timing` | read | Whether the response-time logs (a second, small access log per website with the request time, read by the resource monitor) are switched on, and for how many websites. Read-only. |
| `sites.timing_set` | write | Switch the response-time logs on or off: one log format file, one logrotate rule and one added access_log line per website's Nginx file. Checked with nginx -t before the reload; files changed by hand are left alone; everything is put back if a step fails. The access logs and their format are not changed. |
| `sites.upstream_health` | read | Ask the local backends of a proxy website's pool whether they answer: a connection to each port and, with a path, a page of it (an answer below 500 is up). Local addresses only; read-only. |
| `sites.usage` | read | Disk use of website directories (read-only). |

## ssh

| Action | Type | What it does |
|---|---|---|
| `ssh.configure` | write | Harden the SSH server (validated with sshd -t, auto-reverted unless confirmed). |
| `ssh.key_add` | write | Add a public key (one line, no options; Ed25519, ECDSA, RSA ≥ 2048 bits) to an administrator's ~/.ssh/authorized_keys. |
| `ssh.key_remove` | write | Remove a key (by SHA256 fingerprint) from an administrator's authorized_keys; the last one is kept while password logins are off. |
| `ssh.keys` | read | Administrators (root and members of sudo/admin/wheel) and the public keys in their authorized_keys. |
| `ssh.logins` | read | SSH logins of the last seven days: accepted and failed counts, the last of each (read from the journal). |
| `ssh.status` | read | Effective SSH server settings and key-based access. |

## ssl

| Action | Type | What it does |
|---|---|---|
| `ssl.account` | read | The ACME account certbot holds for a certificate authority (Let's Encrypt, ZeroSSL or Buypass): whether one is registered, its contact email and account URL, whether the provider needs External Account Binding, and the Terms of Service link. The provider parameter selects which (default: letsencrypt). |
| `ssl.account_register` | write | Register the ACME account for a provider (Let's Encrypt, ZeroSSL or Buypass), or update its contact email, after accepting the Terms of Service (agree_tos). ZeroSSL needs External Account Binding credentials (eab_kid and eab_hmac_key from your ZeroSSL account). A reserved/example address is refused. |
| `ssl.csr_create` | write | Generate a private key (kept on the server, never returned) and a certificate signing request for it; optionally a self-signed certificate from the same key. |
| `ssl.custom` | write | Install an uploaded certificate and private key after validating them. |
| `ssl.custom_delete` | write | Delete an uploaded (or installed from a server-made key) certificate and its key copy that no Nginx configuration uses. |
| `ssl.delete` | write | Delete a certbot certificate that no NimVor site uses any more. |
| `ssl.dns_challenge` | write | Add or remove the TXT record for a DNS certificate challenge (the hook certbot runs for a wildcard certificate). Only for a domain whose wildcard certificate was set up here; the record goes where the domain's DNS lives (NimVor's own DNS server or Cloudflare), and nothing else is changed. |
| `ssl.dns_credentials` | write | Store (or remove) the Cloudflare API token of a domain on the server for DNS certificate challenges, so its wildcard certificate renews without the panel. Verified against Cloudflare: the token must see the domain's zone. The token file is readable by root only and is never returned. |
| `ssl.hostname_issue` | write | Obtain a Let's Encrypt certificate for the server's host name as a job (certbot's output in the job log). An Nginx site answers the challenge on port 80 when no website uses the name. Use it for the panel or the mail server afterwards. |
| `ssl.inspect` | read | Details of a certificate file used by a site. |
| `ssl.issue` | write | Issue or expand a Let's Encrypt certificate (webroot). |
| `ssl.key` | read | One key made on the server: its CSR and self-signed certificate (PEM) and details; never the private key. |
| `ssl.key_delete` | write | Delete a stored key with its CSR and self-signed certificate. Certificates already installed keep their own copy of the key. |
| `ssl.keys` | read | Private keys made on the server, with whether each has a CSR and a self-signed certificate; the keys themselves are never returned. |
| `ssl.mail_tls` | write | The mail server's TLS: protocol versions (tls12: TLS 1.2 and 1.3; tls13: TLS 1.3 only) for IMAP and submission, and ciphers (default or Mozilla intermediate). Checked, reloaded, rolled back on failure. |
| `ssl.renew` | write | Force renewal of a certbot certificate and reload Nginx. |
| `ssl.renewal_enable` | write | Turn on certbot's renewal timer. |
| `ssl.renewal_log` | read | What certbot did in its recent runs (renewals, certificates not yet due, failures), from /var/log/letsencrypt. |
| `ssl.renewal_status` | read | Whether automatic certificate renewal is active. |
| `ssl.service_cert` | write | Use a Let's Encrypt certificate for the panel's HTTPS site or the mail server (Postfix and Dovecot), or go back to the previous one (cert_name empty). Checked (nginx -t, postfix check, doveconf), reloaded, rolled back on failure. |
| `ssl.services` | read | Certificates and TLS of NimVor's own services: the panel's HTTPS site and the mail server (Postfix and Dovecot), the server's host name and the Let's Encrypt certificates that could be used. |
| `ssl.store` | read | Every certificate on the server (Let's Encrypt, uploaded or made here, and others Nginx uses) with where it is used, and every host name Nginx serves with the certificate that answers for it. No private keys. |
| `ssl.tls_get` | read | The server-wide TLS configuration NimVor websites and webmail use, the snippet, and how many NimVor virtual hosts still carry their own TLS lines. |
| `ssl.tls_set` | write | Set the server-wide TLS configuration: writes the snippet every NimVor virtual host includes (moving vhosts that carry their own TLS lines to the include), checks with nginx -t and reloads; restores everything if the check or reload fails. |
| `ssl.wildcard_issue` | write | Issue a wildcard certificate (example.com and *.example.com) with the DNS challenge, stored under the domain's name so it replaces its certificate and renews on its own. dns is local (NimVor's DNS server serves the zone) or cloudflare (token stored with ssl.dns_credentials). |

## stats

| Action | Type | What it does |
|---|---|---|
| `stats.data` | read | One month (YYYYMM) of a website's AWStats data (text), read confined to the website. |
| `stats.enable` | write | Turn website statistics on (AWStats configuration, data folder, update every 6 hours as the website's account) or off (the data is kept). |
| `stats.status` | read | Website statistics: AWStats installed, turned on for the website, months with data and the last update. |
| `stats.update` | write | Update a website's statistics now, as its account (job). |

## streams

| Action | Type | What it does |
|---|---|---|
| `streams.control` | write | Start, stop or restart a stream (stop also keeps it from starting at boot). |
| `streams.create` | write | Create a streaming server (Icecast or SHOUTcast) for a website account: its own port, passwords, listener limit, configuration file and systemd service running as the account, started at once. |
| `streams.install_shoutcast` | write | Download SHOUTcast DNAS from shoutcast.com (https only, size-limited, only the server program is unpacked) into /opt/nimvor-shoutcast. SHOUTcast is proprietary software under its own licence: confirm_licence must be true. |
| `streams.logs` | read | The last lines of a stream's own log (Icecast's error log, SHOUTcast's server log). Read-only; listener addresses (the access log) are never returned. |
| `streams.remove` | write | Stop and delete a stream: its service, configuration and logs. The listeners' port is not touched in the firewall. |
| `streams.secrets` | read | The passwords of one stream (for the broadcasting software and the server's administration page). Read-only; the panel shows them to the people allowed to manage the stream and records that it did. |
| `streams.stats` | read | What each running streaming server reports: whether a broadcaster is connected, current and peak listeners, bitrate, uptime and the total sent since it started. Asked on the loopback address; a figure the server does not report is left out of 'known'. |
| `streams.status` | read | Streaming servers: whether Icecast and SHOUTcast are installed, and every stream with its account, port and whether it runs (read-only; no passwords). |
| `streams.update` | write | Change a stream's name, listener limit, mount (Icecast), audio format, declared bitrate and/or give it new passwords (rotate_passwords); the stream restarts with the new file. |

## swap

| Action | Type | What it does |
|---|---|---|
| `swap.remove` | write | Turn off and delete the swap file NimVor manages (/swapfile or /swap.img) and remove its /etc/fstab line. Refused when memory is too tight to turn it off. Swap partitions are never touched. |
| `swap.set` | write | Create NimVor's swap file (/swapfile) or change the size of the swap file in use (/swapfile or /swap.img). The new file is built beside the old one, the swap is switched over, /etc/fstab is updated and the result is verified; on failure the previous swap is put back. Refused when the file system cannot hold swap, the disk is too full, or memory is too tight to turn the old swap off. |
| `swap.status` | read | Swap memory: the active swap areas, memory and swap use, the file system, and the size a change may ask for (read-only). |

## system

| Action | Type | What it does |
|---|---|---|
| `system.info` | read | Operating system, kernel, CPU, network interfaces and uptime. |
| `system.live` | read | Live statistics over half a second: CPU per core and details, memory, load, processes (busiest by CPU and memory, program and user only), network interfaces with rates, disks. |
| `system.metrics` | read | Latest CPU, memory, disk, load and network sample. |
| `system.metrics_history` | read | Recent metrics history for charts. |

## telemetry

| Action | Type | What it does |
|---|---|---|
| `telemetry.collect` | read | The facts of an opt-in telemetry report: operating system and hardware size, installed components with their major.minor version, service and update health. Read-only; nothing is sent by the agent and nothing identifies the server. |

## terminal

| Action | Type | What it does |
|---|---|---|
| `terminal.configure` | write | Turn the web terminal on or off, and root shells in it on or off. Kept in the agent's state folder; turning the terminal off, or root shells off, ends the sessions that depend on it. The listener itself (terminal_listen) is still set in /etc/nimvor/agent.json. |
| `terminal.kill` | write | End a web terminal session (id), or every session of a panel sign-in (owner). |
| `terminal.open` | write | Prepare a web terminal session for a website account (its shell access must be jailed or normal) or, when terminal_root is on, a root shell. Returns a single-use ticket valid for a minute, which the browser sends over the WebSocket together with the account's Linux password (checked by the agent with PAM's unix_chkpwd; the panel never sees it). Accounts in privileged groups are refused. |
| `terminal.status` | read | Web terminal: whether it is enabled, whether root shells are allowed (terminal_root), and the open sessions. |

## tls

| Action | Type | What it does |
|---|---|---|
| `tls.audit` | read | Probe this server's own TLS endpoints and report weak protocols (TLS 1.0/1.1 accepted), weak cipher suites, and certificate problems (SHA-1, expired, untrusted chain, host-name mismatch). Read-only; it never changes any configuration. The panel passes the website and mail endpoints to check; each is dialed on this server (loopback), with the given name used for SNI and host-name verification. |

## tomcat

| Action | Type | What it does |
|---|---|---|
| `tomcat.deploy` | write | Deploy a web archive (.war) from a website's own folder into Tomcat under a context name; Tomcat unpacks and starts it. Replaces an application deployed under the same name. |
| `tomcat.install` | write | Install Apache Tomcat from the distribution's packages as a job, keep its connectors on 127.0.0.1 only and start it. Websites reach it as a reverse-proxy target. |
| `tomcat.restrict_to_loopback` | write | Make Tomcat's connectors listen on 127.0.0.1 only: server.xml is changed in one validated step and Tomcat restarted; the previous file is put back if it does not come up. |
| `tomcat.status` | read | Apache Tomcat (the Java runtime behind a reverse proxy): installed, running, its connector ports and whether any is reachable from outside the host. |
| `tomcat.undeploy` | write | Remove an application that was deployed from a web archive: its .war and the folder Tomcat unpacked from it. |

## volume

| Action | Type | What it does |
|---|---|---|
| `volume.backup` | write | Archive a volume's files into a root-only backup (a job). |
| `volume.backup_remove` | write | Delete one volume backup file. |
| `volume.backups` | read | The volume backups on this server. |
| `volume.create` | write | Create an empty volume labelled as NimVor's. |
| `volume.inspect` | read | One volume with its size. |
| `volume.list` | read | The volumes NimVor created, with the containers that use each and how many backups exist. |
| `volume.remove` | write | Delete a volume NimVor created and its data, when no container uses it. |
| `volume.restore` | write | Unpack a backup into a new volume, or an existing one when overwriting is confirmed (a job). |

## webreport

| Action | Type | What it does |
|---|---|---|
| `webreport.site` | read | Summary of a website's access log for a window of up to 7 days: requests over time, status classes, refused requests (403, 429, 444), the busiest and most refused addresses and URLs (without query strings) and the browsers most refused. Reads the website's own access log only. |

## webserver

| Action | Type | What it does |
|---|---|---|
| `webserver.apache_install` | write | Install the Apache program and modules without starting any Apache service (a job). Apache never takes port 80 or 443 from this. |
| `webserver.http3` | read | HTTP/3 (QUIC): whether this Nginx can serve it (version and module), whether it is on, how many HTTPS websites carry it, whether Nginx listens on UDP 443 and whether the firewall lets UDP 443 in. |
| `webserver.http3_set` | write | Turn HTTP/3 on or off for every HTTPS website of Nginx: writes the snippet the websites include and the QUIC default server, checks with nginx -t and reloads; restores everything if the check or reload fails. It does not change the firewall: UDP 443 must be open for browsers to use it. |
| `webserver.stage_apply` | write | Write the translated virtual hosts of the given websites into the Apache staging instance (loopback only), validated with the Apache config test and rolled back if refused. |
| `webserver.stage_control` | write | Start, stop or restart the Apache staging instance (loopback only; ports 80 and 443 are never used). |
| `webserver.stage_probe` | write | Request each staged website from the Apache staging instance and from Nginx (both on the loopback address) and compare the answers. It changes no website or server setting; it only saves the result for the switch checklist. |
| `webserver.stage_remove` | write | Stop the Apache staging instance and remove its configuration and service file. |
| `webserver.stage_status` | read | The Apache staging instance: whether Apache is installed, whether the websites are staged and the instance runs (loopback only). |
| `webserver.status` | read | The web servers on this host (Nginx, Apache, OpenLiteSpeed): installed, version, state, resource use, and which one owns ports 80 and 443. |
| `webserver.switch` | write | Switch the web server (Nginx to Apache, or back) as a job: write and test the new configuration while the old server serves, archive Nginx's configuration, compare every website and the panel before and after, and put Nginx back on any failure. Only runs when every condition of the switch checklist is met. |

## wordpress

| Action | Type | What it does |
|---|---|---|
| `wordpress.copy` | write | Staging and cloning (job): clone an installation to another folder with its own database, sync files and/or the database from one installation to another, or put back a restore point. Files are copied by tar as the source and target accounts; a restore point of the target is saved before anything is replaced. |
| `wordpress.info` | write | Overview of a WordPress installation: versions, updates, plugins, themes, settings (WP-CLI as the website account). |
| `wordpress.login` | write | One-time sign-in link for a WordPress administrator (a file that deletes itself on first use and expires after a minute). |
| `wordpress.manage` | write | Change a WordPress installation: updates (job), plugins, themes, maintenance mode, hardening, core file verification. |
| `wordpress.restore_points` | read | Restore points of a website's WordPress installations (saved before a sync or clone replaced them), newest first. |
| `wordpress.scan` | write | Find WordPress installations in websites (read-only; WordPress is not loaded). |
| `wordpress.security` | write | Security hardening of a WordPress installation: the state of each measure (status), or apply / roll back measures. Web server rules are checked with nginx -t; WordPress settings are changed with WP-CLI as the website account and what they replaced is recorded for the rollback. |

## workers

| Action | Type | What it does |
|---|---|---|
| `workers.apply` | write | Create or update a worker service (optionally several copies) and start/stop it. |
| `workers.remove` | write | Stop and remove a worker service and all its copies. |
| `workers.restart` | write | Restart a running worker service (all its copies). |
| `workers.status` | read | State of worker services (one aggregated entry per worker, over all its copies). |
