<?php

return [
    [
        'id' => 'supported-operating-systems',
        'q' => 'Which operating systems are supported?',
        'a' => <<<'MD'
Ubuntu and the Red Hat family (AlmaLinux, Rocky Linux, RHEL) with systemd, on x86_64 and aarch64:

- **Supported** (tested, recommended for production): Ubuntu 22.04 and 24.04 LTS, AlmaLinux 9, Rocky Linux 9 and RHEL 9.
- **Preview** (installs and is tested the same way, but newer and not yet recommended for production): Ubuntu 26.04 LTS, AlmaLinux 10, Rocky Linux 10 and RHEL 10.

RHEL is tested through AlmaLinux and Rocky Linux, which are built from the same sources. Other systems are refused; `--force-unsupported` tries anyway, with no promises.
MD,
        'related' => [['Get started', '/get-started'], ['Installation guide', '/docs/installation']],
        'os' => 'Ubuntu uses apt and ufw; AlmaLinux, Rocky and RHEL use dnf, firewalld and SELinux (kept enforcing).',
        'popular' => true,
        'keywords' => 'debian centos fedora distro requirements arm64 amd64 unsupported',
        'check' => 'Corrected an existing claim: the old answer listed Debian; the installer (installer/install.sh) accepts only Ubuntu 22.04/24.04/26.04 and AlmaLinux/Rocky/RHEL 9/10. Debian itself was not verified as unsupported beyond that.',
    ],
    [
        'id' => 'how-to-install',
        'q' => 'How do I install it?',
        'a' => <<<'MD'
Run the one-line installer from the Get started page as root. It checks the system, asks before it changes anything, and prints the address of the panel and the administrator password once.

```bash
$ curl -fsSL https://nimvor.com/install | sudo bash
```

The script installs `git` and `curl` if they are missing, fetches the source from GitHub into `/usr/local/src/nimvor` and runs `installer/install.sh` from it. Anything it does not know itself is passed on to the installer, so you can add the options described in the next answers.
MD,
        'related' => [['Get started', '/get-started'], ['Installation guide', '/docs/installation']],
        'popular' => true,
        'keywords' => 'curl bootstrap one-line install script nimvor.com/install',
        'check' => '',
    ],
    [
        'id' => 'memory-needed',
        'q' => 'How much memory does it need?',
        'a' => <<<'MD'
The panel and agent are light. A hosting server with mail and antivirus wants 4 GB or more (ClamAV alone uses about 1.5 GB); a small web server runs in 2 GB.

The installer chooses its default profile from memory: 4 GB or more gives the full profile, 2 GB the web profile, and less the minimal one. Keep free disk space too: it warns below 20 GB, and backups and restores stop when less than 512 MiB would be left.
MD,
        'related' => [['What the server profiles set up', '/resources/blog/what-the-server-profiles-set-up']],
        'check' => '',
    ],
    [
        'id' => 'panel-address-and-password',
        'q' => 'Where do I get the panel\'s address and password?',
        'a' => <<<'MD'
The installer prints them at the end. The password is shown once and is not saved anywhere else, so store it at once. The address is read again by `sudo nimvor url`, and a lost password is reset with `sudo nimvor user:password USERNAME`.

```bash
$ sudo nimvor url
$ sudo nimvor user:password admin
```

Without `--public-https` the panel listens on `127.0.0.1:8090` only; the installer then prints an SSH tunnel command to reach it.
MD,
        'related' => [['Install and update components', '/resources/blog/install-and-update-server-components']],
        'popular' => false,
        'keywords' => 'forgot password reset login first administrator url',
        'check' => '',
    ],
    [
        'id' => 'installer-options',
        'q' => 'Which options does the installer have?',
        'a' => <<<'MD'
Options go after `bash -s --` when you use the one-line installer. The ones you will use most:

| Option | What it does |
|---|---|
| `--yes` (`-y`) | answers yes to the installer's questions (never needed when you read and answer them) |
| `--enable-writes` | turns on write mode (see the next answers) |
| `--reinstall` | replaces NimVor's program files and keeps configuration, token, database and ports; also finishes an interrupted install |
| `--profile=full\|web\|minimal\|none` | the server profile to set up |
| `--hostname=NAME` | the server's full host name (for example `server.example.com`) |
| `--php=8.3,8.4` | the PHP versions to install with a profile |
| `--admin-user=NAME`, `--admin-email=EMAIL` | the first administrator |
| `--port=PORT` | the panel's own port, 1024 to 65535 (default 8090) |
| `--public-https[=PORT]` | serve the panel at `https://SERVER-IP:8443/` (or your port) |
| `--dry-run` | print what would happen and change nothing |
| `--no-install-deps` | only report missing packages |
| `--no-third-party-repos`, `--no-phpmyadmin` | keep to the system's repositories; leave phpMyAdmin out |
| `--agent-only` | install just the agent, for a server another panel manages |
| `--as-server`, `--local-only` | desktop options: see the Desktop section |
| `--telemetry`, `--no-telemetry` | answer the opt-in telemetry question (default is no) |

`install.sh --help` shows the full list.
MD,
        'related' => [['Installation guide', '/docs/installation']],
        'keywords' => 'flags command line arguments dry-run public-https port admin-user',
        'check' => '',
    ],
    [
        'id' => 'pin-version-and-review',
        'q' => 'How do I pin a version, or review the installer before it runs?',
        'a' => <<<'MD'
The one-line script has its own options. `--version X.Y.Z` installs that release (the default is the newest stable release tag), `--branch NAME` follows a branch instead (development), and `--commit SHA` makes the install stop, installing nothing, unless the fetched source is exactly that commit. `--source URL` fetches from a mirror and `--dir PATH` keeps the source somewhere else than `/usr/local/src/nimvor`.

To read the code before anything is installed, fetch only:

```bash
$ curl -fsSL https://nimvor.com/install | sudo bash -s -- --fetch-only
$ less /usr/local/src/nimvor/installer/install.sh
$ sudo /usr/local/src/nimvor/installer/install.sh --dry-run
$ sudo /usr/local/src/nimvor/installer/install.sh
```

`--fetch-only` stops after fetching and prints the command to run next. The `--dry-run` run shows each step without changing the server.

> [!NOTE]
> The one-line installer trusts the HTTPS connections to nimvor.com (the script) and to GitHub (the source). Pinning with `--commit` or reading the source first removes that trust in the script's own download.
MD,
        'related' => [['Installation guide', '/docs/installation'], ['Update NimVor from the command line', '/resources/blog/update-and-check-nimvor-from-the-command-line']],
        'keywords' => 'checksum commit sha review audit dry-run fetch-only version branch mirror',
        'check' => '',
    ],
    [
        'id' => 'default-read-only-install',
        'q' => 'What does the default read-only install do?',
        'a' => <<<'MD'
Without `--enable-writes` (and without a server profile, which turns write mode on) NimVor installs in read-only discovery mode: the agent inventories the server and changes nothing, so it is safe next to an existing panel. It creates the `nimvor` user, installs the agent and the panel files, the systemd services (`nimvor-agent`, `nimvor-panel`, `nimvor-scheduler.timer`) and `/etc/nimvor`, and creates the first administrator.

It does not touch Nginx, PHP-FPM, MySQL or MariaDB, Redis, certificates, cron, the firewall or SSH, and it does not reload any existing service. Existing websites stay untouched even in write mode until you import them (Websites, a discovered site, Import into NimVor).

To turn on write mode, run the installer again with `--reinstall --enable-writes`. That sets `allow_write_actions` to true in `/etc/nimvor/agent.json` and lifts the agent's read-only file system sandbox so it can manage websites, users, databases, certificates and the firewall. Every change is validated first and rolled back on failure.
MD,
        'related' => [['Installation guide', '/docs/installation']],
        'keywords' => 'write mode enable-writes allow_write_actions discovery observe safe existing panel',
        'check' => '',
    ],
    [
        'id' => 'install-profiles',
        'q' => 'What are the install profiles (full, web, minimal)?',
        'a' => <<<'MD'
On a fresh server the installer can set the machine up for hosting. It shows the profile and asks first; with no terminal and no `--yes` it applies none.

- **full** (4 GB or more): Nginx, PHP 8.3 and 8.4, MariaDB, email (Postfix, Dovecot, OpenDKIM, Rspamd, Roundcube webmail), DNS (BIND, authoritative only), FTP, Redis, Memcached, ClamAV, Let's Encrypt, firewall, Fail2ban, kernel hardening, automatic security updates.
- **web** (2 GB or more): the same without email, DNS and ClamAV.
- **minimal** (less): Nginx, PHP, MariaDB, Let's Encrypt, firewall, Fail2ban, kernel hardening and automatic security updates.
- **none**: nothing; NimVor only observes until you enable write mode.

Every profile also creates the hosting plans Starter, Business, Pro and Email only, and weekly backups on this server. A profile is not applied when Nginx, Apache, mail, DNS or a database is already running, with `--reinstall` or `--agent-only`, or on a desktop; choose one explicitly with `--profile=` in those cases. To apply one later: `sudo nimvor setup:apply --profile=web`.
MD,
        'related' => [['What the server profiles set up', '/resources/blog/what-the-server-profiles-set-up'], ['Installation guide', '/docs/installation']],
        'keywords' => 'profile hosting stack setup:apply setup wizard memory 4 GB',
        'check' => 'The installer help lists FTP and Memcached for web, while the documentation table omits them; the list above follows the installer text and the table for the rest.',
    ],
    [
        'id' => 'ports-used',
        'q' => 'Which ports does NimVor use?',
        'a' => <<<'MD'
The panel itself listens on `127.0.0.1:8090` only, so it is never exposed on its own. With `--public-https` Nginx serves it at `https://SERVER-IP:8443/` (or the port you give; 80 and 443 stay with your websites) and the installer opens that port in UFW or firewalld when one is active. Otherwise reach it through an SSH tunnel.

Other ports depend on what you turn on:

| Port | Used for |
|---|---|
| 22/tcp (or your SSH port) | SSH and SFTP accounts |
| 80/tcp, 443/tcp | websites, webmail, Let's Encrypt validation |
| 25, 587, 993/tcp | incoming mail, submission, IMAP over TLS (when mail is set up) |
| 53/tcp and udp | DNS (when DNS is turned on) |
| 21/tcp, 40110 to 40210/tcp | FTP and its passive range (when FTP is on) |
| your choice (for example 8443/tcp) | the agent of a remote server, for the panel's address only |

The agent's Unix socket, Rspamd, OpenDKIM, MariaDB and Redis listen locally only.
MD,
        'related' => [['Firewall', '/services/firewall'], ['Installation guide', '/docs/installation']],
        'keywords' => 'port 8090 8443 firewall open ssh tunnel public-https',
        'check' => '',
    ],
    [
        'id' => 'installation-interrupted',
        'q' => 'An installation stopped part-way. What do I do?',
        'a' => <<<'MD'
Run the installer again. If an earlier run did not finish, it says what is missing and prints the command to complete it: the same options plus `--reinstall`. That keeps the existing configuration, agent token, panel key and database and creates only what is missing. Nothing outside NimVor's own files is changed by the installer, so there is nothing else to undo.

```bash
$ curl -fsSL https://nimvor.com/install | sudo bash -s -- --reinstall
```
MD,
        'related' => [['Installation guide', '/docs/installation']],
        'keywords' => 'reinstall resume failed incomplete broken',
        'check' => '',
    ],
    [
        'id' => 'uninstall',
        'q' => 'How do I uninstall NimVor?',
        'a' => <<<'MD'
Run the uninstaller from the source checkout:

```bash
$ cd /usr/local/src/nimvor
$ sudo ./installer/uninstall.sh          # keep configuration and data
$ sudo ./installer/uninstall.sh --purge  # also remove /etc/nimvor, /var/lib/nimvor, /var/log/nimvor and the nimvor user
```

It removes the panel, the agent, their services, the `nimvor` command and the panel's HTTPS site. It does **not** remove what NimVor created for you: websites, databases, certificates, mail and DNS keep running, because removing them would take sites offline. `/var/lib/nimvor-agent` (which holds the backup encryption key) and `/var/backups/nimvor` are kept even with `--purge`; without the key encrypted backups cannot be restored, so keep it until you are sure.
MD,
        'related' => [['Remove an installed service without losing data', '/resources/blog/remove-an-installed-service-without-losing-data'], ['Installation guide', '/docs/installation']],
        'keywords' => 'remove purge delete uninstall.sh',
        'check' => '',
    ],
];
