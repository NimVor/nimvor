# Questions and answers: content report (NimVor 2.18.0)

Generated from `website/content/qa/`. 182 questions in 14 categories: 47 from the original page, 135 new. Every new answer was written from the panel, agent, installer, `bin/nimvor`, `docs/` and `CHANGELOG.md`; nothing was run on a live server. An answer with a *check* note below says what could not be verified and is shown on the page as "Not fully checked" and left out of the FAQ structured data.

## Original questions kept (47)

### General & Getting Started
- `what-is-nimvor`: What is NimVor?
- `is-it-free`: Is it really free?

### Installation & System Requirements
- `supported-operating-systems`: Which operating systems are supported?
- `how-to-install`: How do I install it?
- `memory-needed`: How much memory does it need?
- `panel-address-and-password`: Where do I get the panel's address and password?

### Desktop & Laptop Installation
- `install-on-desktop-or-laptop`: Can I install NimVor on Ubuntu Desktop or a laptop? (since 2.16.0)
- `desktop-gnome-oh-no`: Why did GNOME show "Oh no! Something has gone wrong" after an older install? (since 2.16.0)
- `desktop-not-applied`: Will NimVor change my firewall or my network on a desktop? (since 2.16.0)
- `desktop-address`: Which address do I open on a desktop? (since 2.16.0)
- `desktop-local-only`: Can I keep the panel to this computer only? (since 2.16.0)

### Server Management
- `sudo-nimvor-command-not-found`: `sudo nimvor` says command not found on AlmaLinux (since 2.15.2)

### Web Servers
- `which-web-server`: Which web server does NimVor use?
- `switch-to-apache`: How do I switch to Apache?
- `hand-made-sites-on-apache`: Will websites I created by hand keep working on Apache?
- `what-differs-on-apache`: What differs on Apache?
- `openlitespeed`: Is OpenLiteSpeed supported?

### Websites & PHP
- `different-php-versions`: Can two websites use different PHP versions?
- `adopt-existing-website`: Can I adopt a website that already exists on the server?
- `nodejs-python-support`: Does it support Node.js and Python?

### Applications
- `install-wordpress`: How do I install WordPress?
- `which-applications`: Which applications can I install?

### Databases
- `which-databases-are-supported`: Which databases are supported?
- `open-database-in-browser`: How do I open a database in the browser?
- `remove-database-server`: Can I remove a database server?

### Email & DNS
- `do-i-need-port-25`: Do I need port 25?
- `forged-mail-own-domain`: Is my own domain protected from forged mail? (since 2.13.0)
- `which-dns-servers`: Which DNS servers can NimVor manage?
- `where-is-webmail`: Where is webmail?

### Security
- `can-the-firewall-lock-me-out`: Can the firewall lock me out?
- `what-does-modsecurity-do`: What does ModSecurity do?
- `live-kernel-patching`: Does NimVor sell live kernel patching?
- `how-are-secrets-handled`: How are secrets handled?

### Backups & Updates
- `update-nimvor`: How do I update NimVor? (since 1.10.0)
- `backups-encrypted`: Are backups encrypted?
- `restore-single-website`: Can I restore a single website?

### Migration
- `move-from-another-panel`: Can I move from another panel?

### Troubleshooting
- `panel-could-not-be-reached-after-switch`: "The panel could not be reached" after a switch
- `installation-stopped-part-way`: An installation stopped part-way
- `where-are-the-logs`: Where are the logs?
- `nimvor-doctor-reports-a-problem`: `nimvor doctor` reports a problem
- `images-return-429`: Why do images return 429 Too Many Requests? (since 2.16.0)

### Community & Development
- `where-is-the-source-code`: Where is the source code?
- `report-a-problem`: How do I report a problem?
- `can-i-contribute`: Can I contribute?
- `nimvor-team-do-the-work`: Can the NimVor team do the work for me?
- `report-a-vulnerability`: How do I report a vulnerability?

## New questions (135)

### General & Getting Started
- `panel-and-agent`: What is the difference between the panel and the agent?
- `why-panel-never-runs-commands`: Why does the panel never run commands?
- `read-only-by-default`: What is read-only by default?
- `what-nimvor-manages`: What does NimVor manage, and what does it leave alone?
- `scope-of-nimvor`: What can NimVor do?
- `supported-architectures`: Which processor architectures are supported?
- `can-i-manage-several-servers`: Can one panel manage more than one server?

### Installation & System Requirements
- `installer-options`: Which options does the installer have?
- `pin-version-and-review`: How do I pin a version, or review the installer before it runs?
- `default-read-only-install`: What does the default read-only install do?
- `install-profiles`: What are the install profiles (full, web, minimal)?
- `ports-used`: Which ports does NimVor use?
- `installation-interrupted`: An installation stopped part-way. What do I do?
- `uninstall`: How do I uninstall NimVor?

### Desktop & Laptop Installation
- `how-desktop-is-detected`: How does NimVor decide a computer is a desktop?
- `desktop-repair-older-install`: How do I repair a desktop that an older NimVor install affected?
- `desktop-as-server`: How do I install NimVor on a computer with a desktop as a server?
- `desktop-reboot-display-manager`: Will installing NimVor restart my computer or the login screen?
- `desktop-uninstall`: How do I uninstall NimVor from a desktop?

### Server Management
- `nimvor-cli-commands`: Which commands does the `nimvor` command have?
- `setup-wizard`: What is the setup wizard?
- `components-vs-packages`: What is the difference between Components and Packages?
- `services-page-start-stop-restart`: How do I start, stop or restart a service?
- `server-health-disk-swap`: Where can I see server health, disk use and swap?
- `runtimes-nodejs-python`: How do I install Node.js or Python versions for my websites?
- `kernel-and-restart`: How do I know if the server needs a restart, and how do I restart it?
- `change-hostname`: How do I change the server's host name?
- `add-a-cron-job`: How do I add a cron job?
- `monitoring-and-alerts`: How does monitoring and alerting work?
- `alert-thresholds-and-webhook`: Where do I set alert thresholds and send alerts to Slack or another service?
- `manage-other-servers`: How do I manage another server from this panel?

### Web Servers
- `nginx-site-files`: Where are the Nginx files for my websites, and which ones belong to NimVor?
- `change-nginx-settings`: How do I change Nginx settings safely?
- `nginx-test-reload`: How do I test and reload Nginx?
- `nginx-413-upload-size`: Why do uploads fail with 413 Request Entity Too Large?
- `custom-nginx-directives`: Can I add my own Nginx directives to a website?
- `reverse-proxy-site`: How do I put a website in front of an application on another port?
- `apache-files-htaccess`: Where are the Apache files, and does .htaccess work?
- `tomcat-java`: How do I run a Java application with Tomcat?
- `traffic-limits-static-files`: Do traffic limits count images, style sheets and scripts?
- `security-headers-hsts`: How do I set security headers and HSTS for a website?
- `page-cache`: How do I turn on the page cache?

### Websites & PHP
- `create-a-website`: How do I create a website?
- `aliases-subdomains-redirects`: How do I add aliases, subdomains, addon domains and redirects?
- `lets-encrypt-website`: How do I get a Let's Encrypt certificate for a website?
- `php-fpm-pool-files`: Where are the PHP-FPM pool files and what do the worker settings mean?
- `php-limits-ini`: How do I change PHP limits such as memory_limit and upload size?
- `install-php-versions-extensions`: How do I install another PHP version or an extension?
- `website-cron-jobs`: How do I add a cron job to a website?
- `files-ftp-sftp`: How do I upload files: file manager, FTP or SFTP?
- `delete-a-website`: What happens when I delete a website, and can I undo it?

### Applications
- `how-the-installer-works`: How does the application installer work?
- `install-into-a-subfolder`: Can I install an application into a subfolder?
- `apps-database-or-runtime`: Which applications need a database or a special runtime?
- `update-an-installed-app`: How do I update an installed application?
- `wordpress-toolkit`: What is the WordPress Toolkit?
- `remove-an-app`: How do I remove an installed application?
- `laravel-install`: How does the Laravel install work?
- `django-fastapi`: How do I install Django or FastAPI?
- `install-refused`: Why is my application install refused?

### Databases
- `create-database-and-user`: How do I create a database and a user for my application?
- `database-remote-access`: How do I let a database user connect from another computer?
- `change-database-password`: How do I change a database password?
- `import-export-database`: How do I export or import a database?
- `postgresql-access-levels`: How do PostgreSQL databases and access levels work in NimVor?
- `postgresql-pg-hba`: Why did NimVor add a block to pg_hba.conf?
- `mongodb-authentication`: How do I install MongoDB and turn on authentication?
- `redis-memcached-connection`: How do my applications connect to Redis and Memcached?
- `database-backups`: Are my databases included in backups?
- `phpmyadmin-adminer-or-built-in`: Should I use phpMyAdmin, Adminer or the built-in browser?

### Email & DNS
- `set-up-email-for-a-domain`: How do I set up email for a domain?
- `spf-dkim-dmarc`: What are SPF, DKIM and DMARC, and which records does NimVor use?
- `mail-dns-hosted-elsewhere`: My DNS is hosted elsewhere. Which mail records do I add?
- `mailboxes-and-forwarders`: How do I create a mailbox or a forwarder?
- `spam-filter-and-greylisting`: How does the spam filter (Rspamd) and greylisting work?
- `mail-ports-and-tls`: Which mail ports and encryption does NimVor use?
- `mail-queue`: How do I look at the mail queue?
- `dns-zones-and-records`: How do I create a DNS zone and add records?
- `switch-nameserver-software`: Can I switch between BIND, NSD, Knot DNS and PowerDNS?
- `dnssec-ds-record`: How do I turn on DNSSEC and what is the DS record?
- `check-dns-propagation`: How do I check that a DNS change has spread?
- `email-deliverability-checklist`: My mail goes to spam or is not delivered. What can I check in NimVor?

### Security
- `firewall-lockout-recovery`: What if I am locked out anyway? How do I get back in?
- `open-a-port`: How do I open a port in the firewall?
- `ssh-settings`: How do I change SSH settings or the SSH port safely?
- `brute-force-protection`: How does brute-force protection (fail2ban) work?
- `malware-scanning`: How do I scan my websites for malware?
- `traffic-and-country-rules`: How do I limit traffic or block countries for a website?
- `two-factor-and-api-tokens`: How do I set up two-factor sign-in and API tokens?
- `hardening-switches-desktops`: What are the hardening switches, and why are some skipped on a desktop?
- `audit-log`: Where can I see who changed what?
- `anti-intrusion-and-file-integrity`: What are Anti-Intrusion and File integrity?

### Backups & Updates
- `update-safely`: How do I update NimVor safely?
- `roll-back-nimvor-update`: Can I roll back a NimVor update?
- `update-php-components`: How do I update PHP and the other server components?
- `automatic-updates-policy`: Does NimVor update itself or my server automatically?
- `backup-contents`: What does a website backup contain?
- `backup-schedules-retention`: How do I schedule backups and how many are kept?
- `backup-where-stored`: Where are backups stored?
- `backup-remote-storage`: Which remote storage can I use for backups?
- `backup-key-download`: Why should I download the backup key?
- `restore-website`: How do I restore a website from a backup?
- `restore-account-or-server`: How do I restore an account or the server configuration?
- `test-a-restore`: How do I test that my backups really restore?

### Migration
- `how-migration-works`: How does a migration work?
- `migration-sources`: Which panels can I migrate from, and how reliable is it?
- `migration-what-moves`: What is moved, and what is not?
- `migration-prepare`: What must I prepare before migrating?
- `run-a-migration`: How do I run a migration?
- `migration-backup-archive`: Can I migrate from a backup file instead of logging in?
- `migration-roll-back`: Can I undo a migration?
- `migration-dns-cutover`: How do I switch DNS after a migration?
- `move-one-site-by-hand`: How do I move a single website between two NimVor servers?

### Troubleshooting
- `fix-502-bad-gateway`: My site shows 502 Bad Gateway. What do I do?
- `fix-413-upload-too-large`: Uploads fail with 413 Request Entity Too Large
- `fix-403-404-new-site`: A new website shows 403 Forbidden, 404 or the wrong site
- `fix-ssl-challenge-failed`: Let's Encrypt says "Challenge failed" or "Timeout during connect"
- `fix-certificate-not-renewing`: My certificate is not renewing
- `fix-panel-unreachable`: I cannot open the panel in my browser
- `fix-locked-out-firewall`: I locked myself out with the firewall or Fail2ban
- `forgot-admin-password`: I forgot the administrator password
- `fix-agent-not-reachable`: "The NimVor agent is not reachable" or "could not authenticate with the agent"
- `fix-service-failed-php-mariadb`: A PHP-FPM or MariaDB service failed. Where do I look?
- `fix-disk-full`: The disk is full. How do I find what uses the space?
- `fix-mail-not-delivered`: Mail is not delivered, or lands in spam
- `fix-old-content`: My website still shows old content after I changed it
- `coming-soon-page`: Why does my new website show a "coming soon" page?

### Community & Development
- `build-and-test-locally`: How do I build and test NimVor locally?
- `repository-layout`: How is the repository laid out?
- `named-agent-actions`: What does "named agent actions only" mean?
- `write-a-plugin`: How do I write a plugin?
- `releases-and-versioning`: How do releases and versioning work?
- `code-of-conduct`: Is there a code of conduct?
- `rest-api-reference`: Where is the REST API reference?
- `ask-for-a-feature`: How do I ask for a feature?

## Answers that need verification on a live system

- **General & Getting Started / `scope-of-nimvor`**: The list is a summary of the README feature table and the services/features guides; not every item was re-verified against the code.
- **General & Getting Started / `supported-architectures`**: Release archive names (linux-amd64, linux-arm64) come from docs/installation; whether a given ARM board works was not verified.
- **Installation & System Requirements / `supported-operating-systems`**: Corrected an existing claim: the old answer listed Debian; the installer (installer/install.sh) accepts only Ubuntu 22.04/24.04/26.04 and AlmaLinux/Rocky/RHEL 9/10. Debian itself was not verified as unsupported beyond that.
- **Installation & System Requirements / `install-profiles`**: The installer help lists FTP and Memcached for web, while the documentation table omits them; the list above follows the installer text and the table for the rest.
- **Desktop & Laptop Installation / `desktop-repair-older-install`**: The tip that switching a setting off from the Security pages undoes what a profile did is general (Security, Overview, Security settings) and was not tested step by step for each hardening item on a desktop.
- **Desktop & Laptop Installation / `desktop-not-applied`**: The wording "turn them on from the panel" for firewall and automatic upgrades follows the installer text; which exact panel page asks for allow_desktop on the three refused settings was not verified.
- **Desktop & Laptop Installation / `desktop-uninstall`**: Whether a firewall rule exists on a desktop was not verified (the installer opens the port only when UFW or firewalld is active); the ufw command is the example from the uninstaller comments.
- **Server Management / `sudo-nimvor-command-not-found`**: Installing an older NimVor than 2.15.2 first needs the full path or an update that runs the newer installer; "from 2.15.2" comes from the CHANGELOG fixed entry.
- **Server Management / `manage-other-servers`**: The one-line example passes --agent-only options through the bootstrap script; the documented form uses ./installer/install.sh directly. The pass-through is by the bootstrap design but this exact combination was not run.
- **Web Servers / `nginx-413-upload-size`**: The default of 64 for the website Settings field and its 1 to 4096 range come from the Websites guide; not re-read in the panel form code line by line.
- **Websites & PHP / `delete-a-website`**: The absence of a one-click undo for website deletion is inferred from the Advanced page and docs, which offer only the files trash; a restore tool outside the panel was not searched for exhaustively.
- **Applications / `install-into-a-subfolder`**: Changing the document root of an existing website to an empty folder (instead of a subdomain) was not tested; only the subdomain route is described.
- **Applications / `apps-database-or-runtime`**: The no-database list comes from the catalog migrations (needs_db = 0); applications added or changed later than those migrations were not re-checked.
- **Applications / `remove-an-app`**: Verified that the panel routes and the Applications view have no remove action. The step of removing a native application's service from Workers is inferred from the installer adopting the service into the website's workers; not run on a live server.
- **Applications / `laravel-install`**: The extension list is from the Laravel guide; not re-read in the agent manifest.
- **Databases / `remove-database-server`**: Existing answer kept as is. The guides say MariaDB is removed from Components while PostgreSQL and MongoDB also have a Remove button on their own pages; not re-checked in the panel code.
- **Databases / `database-remote-access`**: Not verified on a live server that a remote login works end to end; the SSH tunnel remark comes from the MariaDB guide. The Settings label and Server page fields were read from panel code.
- **Databases / `postgresql-pg-hba`**: The block text and backup file name come from agent/internal/pgmgr/hba.go and the guide; no version given (the CHANGELOG entry sits between 1.3.1 and later releases).
- **Databases / `redis-memcached-connection`**: Redis loopback-only is the guide's advice and the agent connects over 127.0.0.1; NimVor was not shown to block a non-loopback Redis bind.
- **Email & DNS / `forged-mail-own-domain`**: Existing answer kept; the added detail comes from agent/internal/mailmgr/antispoof.go. The "since" version is the CHANGELOG section containing the first forged-mail entry.
- **Email & DNS / `which-dns-servers`**: NSD is described in the guide as unable to sign zones, so DNSSEC is not available with NSD.
- **Email & DNS / `spf-dkim-dmarc`**: The +ip4 SPF form comes from DnsService::spf in the panel; the zone template checkbox label is from the DNS guide.
- **Email & DNS / `mail-dns-hosted-elsewhere`**: The advice about entering long DKIM values as one string is general DNS practice, not from NimVor code.
- **Email & DNS / `spam-filter-and-greylisting`**: Greylisting default periods were not checked, so none are stated.
- **Email & DNS / `dnssec-ds-record`**: The advice to remove the DS record before turning DNSSEC off is standard practice; the guide text says the turn-off needs the DS removed but was cut off when read.
- **Email & DNS / `email-deliverability-checklist`**: The note on reputation at large providers is general knowledge, not from NimVor code.
- **Security / `firewall-lockout-recovery`**: ufw disable and systemctl stop firewalld are the operating systems' own commands, taken from the firewall guide; they were not run against a host here.
- **Security / `hardening-switches-desktops`**: The web UI path to force a hardening switch on a desktop was not found; only the agent parameter allow_desktop is confirmed (agent/internal/hardening/actions.go).
- **Security / `anti-intrusion-and-file-integrity`**: File integrity is described only from the security guide and the menu entry; its page was not read in detail.
- **Backups & Updates / `update-safely`**: The step-by-step order is a recommendation assembled from docs/installation/README.md and the changelog; the exact downtime of "about a minute" is the panel confirmation text, not measured.
- **Backups & Updates / `roll-back-nimvor-update`**: Whether `nimvor update` runs the same pre-upgrade backup as upgrade.sh was not verified; the answer only states the rollback for upgrade.sh. The downgrade advice (`--allow-downgrade` with `nimvor update --version`) is taken from docs/installation/README.md; its interaction with migrations was not tested.
- **Backups & Updates / `automatic-updates-policy`**: The panel page where automatic security updates are toggled was not located (agent action security.auto_updates exists), so the answer does not name it. The "never restarts the server" claim comes from the changelog entry on live kernel patching.
- **Backups & Updates / `backup-remote-storage`**: The guide itself notes the remote storages were read from code but not tried against live S3, SFTP, FTPS or Google Drive accounts.
- **Backups & Updates / `test-a-restore`**: The advice to restore into a spare website is practical guidance, not a described NimVor feature; NimVor has no automated restore test.
- **Migration / `move-one-site-by-hand`**: The by-hand route follows the "Recovering on a new server" procedure in docs/administration/README.md; it was not run end to end here.
- **Troubleshooting / `fix-502-bad-gateway`**: The socket path and service names come from the Nginx and PHP guides (Ubuntu naming); the RHEL-family service names were not verified.
- **Troubleshooting / `fix-413-upload-too-large`**: The 2 MB figure is the default shown in the Nginx guide example configuration; a per-site or profile value may differ.
- **Troubleshooting / `fix-service-failed-php-mariadb`**: RHEL-family PHP-FPM unit names were not verified; "Server → Services" is taken from the email guide.
- **Troubleshooting / `fix-old-content`**: Items 3 and 4 are general web advice, not NimVor behaviour.
- **Community & Development / `build-and-test-locally`**: Go 1.24 and PHP 8.3+ come from the repository agent instructions (AGENTS.md), not from docs/development.
- **Community & Development / `repository-layout`**: The website/ entry is not listed in the README layout table; it was confirmed from the directory itself.
- **Community & Development / `named-agent-actions`**: Pinned TLS for remote servers comes from the repository instructions and docs/installation (remote access); the Unix socket and token are in docs/troubleshooting.
- **Community & Development / `releases-and-versioning`**: The tag name format v<version> is taken from the CI note ("v* tag") and the release script; the manual steps maintainers take to publish a release were not verified.
- **Community & Development / `ask-for-a-feature`**: GitHub has no dedicated feature-request template in the repository (.github has no ISSUE_TEMPLATE); the advice to open a plain issue is a recommendation, not a documented process.

## Existing answers that were corrected

- **Which operating systems are supported?** Debian was listed. `installer/install.sh` accepts only Ubuntu 22.04 and 24.04 (preview 26.04) and AlmaLinux, Rocky Linux and RHEL 9 (preview 10); other systems need `--force-unsupported`.
- **Why did GNOME show "Oh no!"?** The fix is to move `/etc/security/limits.d/90-nimvor-forkbomb.conf` away and reboot (as in `docs/troubleshooting`), with the real limits (200 soft, 300 hard) and the version (2.16.0).
- **Can I install NimVor on Ubuntu Desktop or a laptop?** The package check that refuses removals and critical upgrades exists on the apt path only; the other protections apply on every desktop.
- **Will NimVor change my firewall or my network?** Refined: the agent refuses three hardening switches on a desktop and the setup wizard skips the others. The question now says "on a desktop".
- **Where are the logs?** The menu is **Operations -> Logs**, not Server.
- **How do I open a database in the browser?** phpMyAdmin and Adminer are under **More** on a database row; **Browse** is the built-in browser.
- **Is my own domain protected from forged mail?** Added how the check works (DKIM and an Rspamd score) and the version (2.13.0).
- **Can I move from another panel?** Added that every source is Experimental.
- **How do I report a vulnerability?** Moved to Community & Development with the private-reporting process and response times from `SECURITY.md`.

## Inconsistencies found outside the Q&A files

- `docs/installation/README.md` and some documentation still list Debian as supported, and say `nimvor-scheduler.timer` runs every minute; the unit runs every 5 minutes (`installer/systemd/nimvor-scheduler.timer`).
- The website guides for WordPress, Laravel, Django and FastAPI describe where files are installed in general terms: WordPress and the staged applications go into the chosen website's document root; Laravel and the native applications (Gitea, Cloudreve, Gopeed, ClickHouse, Django, FastAPI) take a Folder, with the document root at `<folder>/public` for Laravel. Worth a second look.
