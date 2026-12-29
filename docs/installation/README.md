# Installation

> By default NimVor installs **read-only**: it inventories the server and
> never changes it, so it is safe next to an existing panel. Write mode
> (`--enable-writes`) lets it manage websites, databases, certificates,
> the firewall and more.

## Installation profiles

A profile is a named, explained set of choices for how this computer is used.
The installer looks at the computer (a desktop session, its addresses) and
**suggests** one; it never applies one, and never changes who can reach the
panel, without you choosing it. On a terminal it asks (Enter takes the
suggestion); in a script or with `--yes` and no `--install-profile`, the defaults
of earlier releases are kept and the installer says what it would have
suggested.

```
sudo ./installer/install.sh --list-install-profiles
sudo ./installer/install.sh --install-profile=lan-server
```

| Profile | Server setup | Who can reach the panel |
|---|---|---|
| `desktop-dev` — desktop / laptop developer | none: nothing on the system is changed | this computer only, `https://localhost:PORT/`; nothing opened in the firewall |
| `local-server` — local development server | web stack (`--profile=web`: Nginx, PHP, MariaDB; no mail or DNS), on a fresh server | this computer only, until you choose otherwise |
| `lan-server` — LAN server | as on any server | this computer and the machine's private network: Nginx refuses other addresses and the firewall rule is limited to that network |
| `public-server` — VPS / dedicated | as on any server | as before: `127.0.0.1` (SSH tunnel) unless you add `--public-https` |
| `custom` | nothing preset | only what your own options say |

- **Changing it later:** *Server → Network access* switches between this
  computer only, the local network and every address, with a preview, the
  firewall and a verification (see [network access](../administration/network-modes.md)).
  The installer writes the same Nginx site and guard that page writes, so the
  page recognises and can change it.
- **`--public-https`** serves every address; it cannot be combined with a
  profile that limits access (use `public-server` or `custom`).
- **A reinstall or upgrade keeps** who can reach the panel as it is; a profile
  given to `--reinstall` is ignored and says so.
- The chosen profile is recorded in `/etc/nimvor/install-profile` and shown on
  the dashboard's *Local environment* card.
- Without a profile, a desktop still gets the earlier default (the panel also
  on the local network, with the port opened for everyone); `--install-profile=desktop-dev`
  keeps it to this computer.

## Requirements

- A supported system, with systemd:

  | Level | Systems |
  |---|---|
  | **Supported** (tested, recommended for production) | Ubuntu 22.04 and 24.04 LTS, AlmaLinux 9, Rocky Linux 9, RHEL 9 |
  | **Preview** (installs and is tested, not yet recommended for production) | Ubuntu 26.04 LTS, Debian 13, AlmaLinux 10, Rocky Linux 10, RHEL 10 |
  | **Not supported** (refused unless `--force-unsupported`, best effort) | Debian 12 and older, and every other system |

  RHEL is tested through AlmaLinux and Rocky Linux, which are built from
  the same sources. On a preview system the installer warns and the panel
  shows a "preview" badge; on Debian 13 the dashboard also shows a warning
  to administrators. Debian derivatives are not covered by the Debian 13
  preview. Other systems are refused (`--force-unsupported` to try anyway).

  | System | Level | Docker (single containers and applications) | Podman (single containers, images, networks, volumes) |
  |---|---|---|---|
  | Ubuntu 22.04, 24.04 | Supported | From Ubuntu's repositories | From Ubuntu's repositories |
  | Ubuntu 26.04 | Preview | From Ubuntu's repositories | From Ubuntu's repositories |
  | Debian 13 | Preview | From Docker's repository (Debian's Compose is too old for applications) | From Debian's repositories |
  | AlmaLinux, Rocky Linux 9 | Supported | From Docker's repository | From the system's repositories |
  | AlmaLinux, Rocky Linux 10 | Preview | From Docker's repository | From the system's repositories |
  | RHEL 9, 10 | Supported / Preview | Built the same way as AlmaLinux; not tested | Not tested |
  | Debian 12 | Not supported | | |

  Podman cannot run Compose applications, the application catalog or
  hosting accounts' applications on any system.
- On AlmaLinux, Rocky Linux and RHEL, installing dependencies enables EPEL and Remi
  (PHP versions for websites, and PHP 8.3 for the panel on 9), and installs
  `policycoreutils-python-utils` for SELinux labels. SELinux stays enforcing:
  NimVor labels what it creates (websites, mail storage, webmail data), sets
  the booleans it needs (`httpd_can_network_connect` for proxies and
  webmail, `ftpd_full_access` for FTP) and labels a moved SSH port. firewalld
  is used for the firewall, and Rspamd comes from rspamd.com's repository.
- PHP ≥ 8.3 CLI with `pdo_sqlite`, `curl`, `mbstring`.
  - **Ubuntu 22.04** ships PHP 8.1. The installer adds the `ondrej/php`
    PPA (signed) and installs `php8.3-cli` for the panel only.
  - The system's default `php` stays as it was, so websites' cron jobs and
    scripts keep their version.
  - The panel's services run `/usr/bin/php8.3`.
- **Go** to build the agent from a git checkout (release archives include
  it):
  - The installer uses the system's Go when it is recent enough: 1.24, or
    1.21 or later, which downloads 1.24 itself.
  - Otherwise (Ubuntu 22.04 ships Go 1.18) it downloads Go 1.24 from go.dev
    into `/usr/local/lib/nimvor-go`, after checking the archive's SHA-256.
    The system's Go is not changed.
- Composer is installed when missing and run with the panel's PHP.
- To build from source: Go ≥ 1.24 and Composer (or ship `dist/nimvor-agent`
  and `panel/vendor`).

### Hardware

NimVor's own processes are small: the agent is capped at 256 MiB (1 GiB in
write mode) by its systemd unit, and the panel is a PHP process with a
SQLite database (tested with 100 websites, 500 domains and 10 000
notifications, every page under 15 ms). What a server needs is set by
what it hosts: Nginx, PHP-FPM pools, MariaDB, and for mail Postfix,
Dovecot and Rspamd. The CI test servers run all of these with 4 vCPUs,
6 GB RAM and a 30 GB disk; that is the smallest configuration tested with
every service at once. Keep disk space for backups: backups and restores
leave 512 MiB free and stop otherwise.

### Network ports

| Port | Service | Opened by |
|------|---------|-----------|
| 22/tcp (or your SSH port) | SSH, SFTP accounts | you (NimVor refuses firewall changes that would close it, and rolls back SSH/firewall changes you do not confirm) |
| 80/tcp, 443/tcp | websites, webmail, Let's Encrypt validation | you |
| 25/tcp | incoming mail | NimVor, when mail is set up |
| 587/tcp | mail submission (STARTTLS, sign-in required) | NimVor, with mail |
| 993/tcp | IMAP over TLS (143 is not offered) | NimVor, with mail |
| 53/tcp, 53/udp | DNS (authoritative zones) | NimVor, when DNS is turned on |
| 21/tcp and 40110–40210/tcp | FTP(S) and its passive range (configurable) | NimVor, when FTP is turned on |
| 8443/tcp (your choice) | agent for a remote panel (`--remote-access`) | you, for the panel's address only |
| 8443/tcp (with `--public-https`) | the panel over HTTPS, `https://SERVER-IP:8443/` | NimVor (UFW or firewalld, when active) |
| 127.0.0.1:8090 | the panel itself (reached through `--public-https` or an SSH tunnel) | never exposed |

The agent's Unix socket, Rspamd, OpenDKIM, MariaDB and Redis listen
locally only.

### DNS and mail prerequisites

- A host name for the server (`hostname -f`) that resolves to its address;
  mail uses it as its name, and webmail can use it.
- For mail: a reverse DNS (PTR) record for the server's IP matching that
  host name (set at your provider), outgoing port 25 not blocked by the
  provider, and for each domain the MX, SPF, DKIM and DMARC records NimVor
  shows (it can add them to a zone hosted on the same panel).
- For Let's Encrypt: each domain must point to the server and port 80 must
  be reachable from the internet.
- For DNS hosting: the domain's registrar must list this server (and any
  secondaries) as name servers, with glue records if the name servers are
  inside the domain.

## Release archives

Tagged releases publish `nimvor-<version>-linux-{amd64,arm64}.tar.gz` with a
prebuilt agent and the panel's dependencies, so neither Go nor Composer is
needed. Verify before installing:

```bash
sha256sum -c SHA256SUMS --ignore-missing
gh attestation verify nimvor-<version>-linux-amd64.tar.gz --repo NimVor/nimvor
tar -xzf nimvor-<version>-linux-amd64.tar.gz && cd nimvor-<version>
```

Archives are reproducible (`scripts/release.sh` on the tagged commit gives
identical files).

## Install

```bash
sudo ./installer/install.sh --dry-run
sudo ./installer/install.sh --admin-user=admin --admin-email=you@example.com
```

Use your **real** email for `--admin-email`: it becomes the Let's Encrypt
contact for expiry notices. An `example.com` (or other reserved-domain)
address is rejected by Let's Encrypt — NimVor will still issue certificates,
but without a renewal-notice contact until you set a real address in your
profile.

Options: `--no-install-deps` (only list missing packages; by default they are installed),
`--port=8090`, `--yes`, `--reinstall` (replace program files, keep config and
data), `--force-unsupported`, `--enable-writes` (see below),
`--public-https[=8443]` (see "Opening the panel"), `--profile=`,
`--hostname=`, `--php=`, `--no-third-party-repos`, `--no-phpmyadmin` (see "Server profile").

### Write mode

```bash
sudo ./installer/install.sh --enable-writes --admin-user=admin --admin-email=you@example.com
```

This sets `allow_write_actions: true` in `/etc/nimvor/agent.json` and adds
`/etc/systemd/system/nimvor-agent.service.d/10-write-mode.conf`, which lifts
the read-only filesystem sandbox (packages, users, services and the firewall
cannot be managed without it). It also creates `/home/nimvor` (websites),
`/var/lib/nimvor-agent` (state, 0700) and `/var/backups/nimvor` (0700).
To go back to read-only: remove the drop-in, set `allow_write_actions` to
`false`, `systemctl daemon-reload && systemctl restart nimvor-agent`.

Even in write mode NimVor only writes files it created, validates every
configuration before reloading (e.g. `nginx -t`), keeps the previous version
and rolls back on failure. Existing websites stay untouched until you
**import** them (Websites → a discovered site → *Import into NimVor*).

### Server profile

On a fresh server the installer then sets the server up for hosting, in
the manner of cPanel's installer. It shows the profile and asks first
(`--yes` answers yes; with no terminal and no `--yes`, no profile is
applied):

| Profile | Sets up |
|---|---|
| `full` (4 GB of memory or more) | Nginx, PHP 8.3 + 8.4 with the default extensions, MariaDB, email (Postfix, Dovecot, OpenDKIM, Rspamd) with webmail (Roundcube), the spam filter, sending on port 465 and greylisting, DNS (BIND, authoritative only), FTP (TLS required), Redis (256 MB limit), Memcached, ClamAV, Let's Encrypt, the helper tools (zip, unzip, acl, auditd, AWStats), firewall with the components' ports and protections, Fail2ban, kernel hardening, SMTP restrictions, Anti-intrusion, automatic security updates |
| `web` (2 GB or more) | the same without email (and so webmail, spam filter, port 465, greylisting), DNS, ClamAV and SMTP restrictions |
| `minimal` (less) | Nginx, PHP, MariaDB, Let's Encrypt, firewall, Fail2ban, kernel hardening, automatic security updates |
| `none` | nothing (the behaviour before profiles) |

Every profile also creates the hosting plans **Starter**, **Business**,
**Pro** and **Email only** with the feature lists **Hosting**, **Hosting
with SSH** and **Email only**, and weekly backups on this server (every
website on Sundays at 02:00 and the server configuration at 01:00, four of
each kept). Edit or remove them like any other plan or schedule.

```bash
sudo ./installer/install.sh --profile=full --hostname=server.example.com \
     --admin-user=admin --admin-email=you@example.com
```

Options: `--profile=full|web|minimal|none`, `--hostname=` (the server's
host name, which the setup applies when it differs from the current one,
and the name of the mail server and webmail; default the system's full
host name), `--php=8.2,8.3,8.4`
(default 8.3,8.4), `--no-third-party-repos`, `--no-phpmyadmin`.

- **phpMyAdmin.** The `full` and `web` profiles also install phpMyAdmin
  (Databases → Database tools), at `/dbtools/phpmyadmin/` on the panel's
  address, so every database has its one-click "phpMyAdmin" sign-in from
  the start. It needs the panel on NimVor's own HTTPS site
  (`--public-https`) and PHP with mysqli; without them the step is
  skipped with the reason, and a failed download or install never fails
  the setup. `--no-phpmyadmin` leaves it out; it can be installed or
  removed later from Database tools.

- **New websites.** With a profile that has them, a new website starts
  with its statistics (AWStats) on, its email domain with DKIM (where the
  server hosts email) and its account logged and protected by
  Anti-intrusion (while that is switched on).
- **Host name certificate.** When Let's Encrypt issues the certificate for
  the server's host name (SSL/TLS → Services SSL), the panel and the mail
  server start using it at once; a certificate you chose earlier for one of
  them is not replaced.
- **Default.** By memory as in the table, but only on a fresh server: when
  Nginx, Apache, Postfix, Exim, BIND or MariaDB/MySQL already runs, with
  `--reinstall`, `--agent-only`, or over an existing installation, the
  default is `none` (your configuration is left alone). Choose a profile
  explicitly to set up such a server.
- **Write mode.** A profile turns write mode on.
- **Third-party repositories.** PHP versions the system does not offer
  (PHP 8.4 on Ubuntu 22.04/24.04 and RHEL 9) come from Ondřej Surý's PPA
  on Ubuntu (its signing key pinned by fingerprint) or Remi's repository on
  the RHEL family. These are third-party repositories: their packages are
  trusted like the system's. `--no-third-party-repos` keeps to the
  system's repositories and installs only the versions they offer.
- **Checks.** Memory, free disk, and for `full`: whether outgoing port 25 is
  open and whether the server's reverse DNS (PTR) name matches its host
  name. They warn; they do not stop the installation.
- **Firewall.** Turning the firewall on, opening the components' ports and
  the protections are guarded changes (undone after 2 minutes unless
  kept). The setup keeps each one only after reading the firewall again and
  finding SSH, the panel and the agent's listener allowed; otherwise it
  undoes the change at once and reports the step as failed.
- **Consent.** Choosing a profile with email and DNS is the consent to
  NimVor editing Postfix's, Dovecot's and BIND's configuration (the same
  confirmation the Email and DNS pages ask for; backups are kept).
- **Idempotent.** Each step leaves alone what is already in place: an
  existing mail, DNS or FTP setup, fail2ban jails, firewall protections, a
  Redis memory limit, plans and schedules with these names. Installed PHP
  versions and extensions are never removed. A failed step is reported and
  the next ones still run.

Run it again, or later on a server installed with `none`:

```bash
sudo nimvor setup:apply --profile=web
sudo nimvor setup:status
```

(`php` is the PHP the panel runs on: on Ubuntu 22.04 the installer
prints its path.) `--only=step,step` runs some steps only (`packages`,
`php_repository`, `php`, `mail`, `dns`, `ftp`, `caches`, `services`,
`firewall`, `ports`, `protection`, `fail2ban`, `hardening`,
`security_defaults`, `auto_updates`, `plans`, `backups`, `profile`).

The `security_defaults` step turns on the recommended security settings
once, for every profile: weekly malware scans of every website with
quarantine, the five fail2ban jails (sshd, recidive, nginx-http-auth,
nginx-botsearch, nginx-limit-req: 60 minute ban, 5 attempts in 10 minutes),
compiler access for root only, SMTP restrictions, the cloud-metadata block
for website accounts, brute force protection with its recommended
limits (your own address is whitelisted), shell fork bomb protection and
traceroute disabled for users. ModSecurity is only reported (its Nginx
connector is built from the ModSecurity page). A later run leaves what you
changed alone; every setting can be switched on or off from **Security →
Overview → Security settings**.

### The one-line installer (nimvor.com/install)

`installer/bootstrap.sh` is the script served at `https://nimvor.com/install`.
It installs `git` and `curl` when missing, fetches the source from
`https://github.com/NimVor/nimvor` into `/usr/local/src/nimvor` (the newest
`vX.Y.Z` tag, or `main` while there are no tags), shows the commit and runs
`installer/install.sh` with the arguments it does not know itself. Running it
again fast-forwards that checkout and re-runs the installer, which is also how
`sudo nimvor update` works.

```bash
curl -fsSL https://nimvor.com/install | sudo bash -s -- --version 1.0.0 --commit <sha> --yes
```

`--version`, `--branch`, `--commit` (refuse to install unless the checkout is
exactly that commit), `--source URL` (a mirror, e.g. on your own server),
`--dir` and `--fetch-only` are the script's own options (`--help` lists them).

Hosting it: serve a copy of the script at `/install`, or make
`https://nimvor.com/install` redirect to
`https://raw.githubusercontent.com/NimVor/nimvor/main/installer/bootstrap.sh`
(`curl -fsSL` follows the redirect). The script downloads nothing else of its
own: the source comes from the git URL, so a mirror only needs the repository.

### Scheduler

`nimvor-scheduler.timer` runs `bin/nimvor schedule:run` every minute:
monitoring samples and alerts, scheduled backups and retention, remote
server heartbeats. `bin/nimvor doctor` warns when it has not run recently.

### Remote servers

On each additional server install only the agent, reachable by the panel's
IP over TLS:

```bash
sudo ./installer/install.sh --agent-only --enable-writes \
     --remote-access=0.0.0.0:8443 --allow-from=203.0.113.10
```

The installer prints the address, the certificate pin (`sha256//…`) and the
token; add them under *All servers* in the panel. The panel refuses to send
the token to a peer whose key does not match the pin. Open the port in the
firewall for the panel's address only.

### What the installer changes

| Path | Purpose |
|------|---------|
| `/usr/local/bin/nimvor-agent` | agent binary |
| `/opt/nimvor/panel` | panel files (root:nimvor, not writable by the panel) |
| `/etc/nimvor/{agent.json,panel.php,agent.token}` | configuration (0640 root:nimvor) |
| `/var/lib/nimvor`, `/var/log/nimvor` | panel database, sessions, log |
| `/etc/systemd/system/nimvor-{agent,panel,scheduler}.service`, `nimvor-scheduler.timer` | services |
| `/opt/nimvor/plugins` | plugins installed by an administrator (none enabled by default) |
| user/group `nimvor` | panel identity, agent socket group |

Without a server profile it does **not** touch Nginx, PHP-FPM,
MySQL/MariaDB, Redis, certificates, cron, firewall or SSH, and it does not
reload any existing service. A profile makes its changes through the
panel's own actions (see "Server profile"), never by editing files from the
installer.

### Telemetry (optional, off by default)

The installer sends **nothing**. Telemetry is opt-in: `--telemetry` says yes,
`--no-telemetry` says no, and without either the installer asks on a terminal
(default no); it never asks a script, `--yes` or `nimvor update`, and an earlier
answer is kept. A yes only writes `/etc/nimvor/telemetry-optin`, and from then on
`install`/`upgrade` events (kind, from and to version, success) are noted in
`/etc/nimvor/release-events.jsonl`; the panel reports them, with the rest, only
after its administrator turned telemetry on (Settings → Telemetry, or the yes
above at the scheduler's next pass). Nothing is sent before that, not even an
installation id.

What is reported, what never is (no address, host name, domain, user, e-mail,
file), how to turn it off, unregister or have everything deleted, and the
interface contract: [docs/telemetry/README.md](../telemetry/README.md). Earlier
versions sent one anonymous install report without asking; that report is gone.
`/etc/nimvor/install-id`, which it made, is no longer used and can be deleted.

## Accessing the panel

### Opening the panel

The panel itself listens on `127.0.0.1:8090` only. Reach it in one of two
ways.

**At the server's address over HTTPS** (like other panels): install with
`--public-https`, or add it to an installed server:

```bash
sudo nimvor reinstall --public-https        # port 8443
sudo nimvor reinstall --public-https=9443   # another port
```

Then browse to `https://SERVER-IP:8443/`. The installer:

- installs Nginx if needed (unless `--no-install-deps`);
- creates a self-signed certificate for the server's addresses and host name;
- adds NimVor's own Nginx site (`nimvor-panel.conf`) proxying to the panel,
  checks it with `nginx -t` (it is removed again if Nginx rejects it) and
  reloads Nginx;
- makes sign-in cookies HTTPS-only and trusts Nginx for the client address
  and `X-Forwarded-Proto` (`/etc/nimvor/panel.php`);
- opens the port in UFW or firewalld when one is active (SELinux: labels the
  port and allows Nginx to connect to the panel);
- checks the panel answers over HTTPS.

The browser warns about the self-signed certificate once. Turn on
two-factor authentication, and where you can, allow only your own address:
add `allow YOUR.IP; deny all;` inside `location /` in `nimvor-panel.conf`,
then `nginx -t && systemctl reload nginx`.

For a trusted certificate, point a name such as `panel.example.com` at the
server, obtain a certificate for it (for example with certbot) and change
the two `ssl_certificate` lines in `nimvor-panel.conf`. Security
keys (WebAuthn) need such a name: browsers do not allow them on an IP
address.

After `--public-https` the SSH tunnel below no longer signs in (the cookie
is HTTPS-only). `uninstall.sh` removes the Nginx site and the certificate;
remove the firewall rule yourself.

**Through an SSH tunnel** (the default; nothing is exposed):

```bash
ssh -L 8090:127.0.0.1:8090 you@server
# browse to http://127.0.0.1:8090
```

## Verify

```bash
systemctl status nimvor-agent nimvor-panel nimvor-scheduler.timer
sudo nimvor doctor
curl -s http://127.0.0.1:8090/healthz
```

`doctor` checks PHP, the file modes of the key, token, database and
sessions, the database schema and integrity, the agent (reachable, same
version) and the scheduler. It exits with 1 when something fails.

### If the installation was interrupted

Run the installer again. If an earlier run did not finish, it says what is
missing and gives the command to complete it: the same options plus
`--reinstall`. That keeps the existing configuration, agent token, panel
key and database and creates only what is missing. Nothing outside
NimVor's own files is changed by the installer, so there is nothing else to
undo.

## The `nimvor` command

The installer (and `upgrade.sh`) puts a short command in `/usr/local/bin/nimvor`.
It runs the panel's command-line tool as the panel's account with the panel's
configuration, using the PHP the panel runs with. It adds no commands of its
own; `sudo nimvor help` lists them.

```bash
sudo nimvor user:password admin     # reset a password (also: reset-password)
sudo nimvor user:2fa-reset admin    # turn two-factor off (also: reset-2fa)
sudo nimvor user:create NAME EMAIL --role=admin
sudo nimvor doctor                  # check the installation
sudo nimvor setup:status
```

Without `sudo` it asks `sudo` to run the same command. The uninstaller removes
it. The long form (`sudo -u nimvor NIMVOR_CONFIG=/etc/nimvor/panel.php php
/opt/nimvor/panel/bin/nimvor …`) still works.

## Update (`nimvor update`)

```bash
sudo nimvor update                    # the newest stable release
sudo nimvor update --check            # only say whether a newer release exists
sudo nimvor update --version 1.9.0    # a specific release (older ones need --allow-downgrade)
sudo nimvor update --branch main      # follow development instead of releases
sudo nimvor snapshots                 # the backups made before updates (the last three are kept)
sudo nimvor rollback                  # undo the last update: version, settings and panel database as they were before it
```

**Undoing an update.** Before an update pulls anything, NimVor backs up what is installed (panel files, agent, services, `/etc/nimvor` and the panel database; checksummed and kept for the last three). `sudo nimvor rollback` — or "Undo last update" in the update window (top bar) — puts it back after a verification and a warning: changes made in the *panel* since the backup are lost from the panel (what was already done on the server, such as a website created, stays there). The source folder stays at the newer version; run `sudo nimvor update` to move forward again. The very first update to a version that has this cannot be backed up (the old version does not know how); later ones are. Set `NIMVOR_NO_SNAPSHOT=1` to skip the backup.


It works from any older version (1.8.1 to the newest, for example): it finds
the source checkout (recorded in `/etc/nimvor/source` at install time, default
`/usr/local/src/nimvor`), fetches the release, and runs the installer's
reinstall from it, so dependencies, the agent, the panel files, **database
migrations** and services are all brought up to date and the configuration is
kept. A checkout pinned to a release, or without a local `main` branch, is fine.
It stops without changing anything when the checkout has local changes, when the
installation is already current, or when it is a development build newer than the
newest release. The `nimvor` command appears on a server after the first
installer run that contains it (a one-time `curl -fsSL https://nimvor.com/install | sudo bash`
or `sudo nimvor update`); from then on `sudo nimvor update` is enough.

## Update (`sudo nimvor update`)

```bash
sudo nimvor update
```

One command, with no options and no prompts:

1. Files that root left in the checkout (for example after `sudo git pull`)
   are given back to the checkout's owner.
2. The latest version is pulled as that owner (fast-forward only; local
   changes stop the update instead of being overwritten).
3. `install.sh --reinstall --yes` runs from the new version. It installs
   missing dependencies, rebuilds the agent and the panel's dependencies,
   migrates the database, loads the SELinux policy module and restarts
   NimVor's services. The configuration, agent token, database, write mode
   and the panel's ports (public HTTPS included) are kept.

## Upgrade (release archive)

From the new release archive:

```bash
sudo ./installer/upgrade.sh           # asks for confirmation; --yes to skip
sudo ./installer/upgrade.sh --list    # upgrade backups (the last three are kept)
sudo ./installer/upgrade.sh --rollback
```

The upgrade checks the new agent against the current configuration and waits
until no background job (a restore, a deployment, a backup) is running — up
to 30 minutes, `--wait=2h` for longer, `--wait=0` not to wait; if jobs are
still running it stops without changing anything. It then backs up
program files, units, `/etc/nimvor` and the panel database to
`/var/backups/nimvor/upgrades` (the database copy must pass SQLite's
integrity check, and checksums of the whole backup are recorded), swaps the
files, migrates and restarts, then verifies the agent, the panel and
`/healthz`. Any failure restores the previous version automatically.
Websites keep running; only NimVor's own services restart. Downgrades need
`--allow-downgrade`.

`--rollback` checks the backup against its checksums first and refuses a
damaged or changed one. It restores the panel database as it was before
the upgrade: everything changed in the panel since then is lost from the
panel (it says how many audit-log entries that is), while what was already
done on the server stays — a website created after the upgrade keeps
running but no longer appears in the panel. Roll back soon after an
upgrade, or not at all.

Whenever the agent stops (upgrade, `systemctl restart`, reboot) it first
lets running jobs finish, for at most 5 minutes; a job still running then
is marked "interrupted by an agent restart".

## Uninstall

```bash
sudo nimvor uninstall          # keep config and data
sudo nimvor uninstall --purge  # also remove configuration, panel data and logs
```

Uninstalling removes the panel, the agent and their services. It does
**not** remove what NimVor created for you: websites keep running (their
Nginx sites, PHP-FPM pools, accounts, files, databases, certificates, mail
and DNS stay configured and served), because removing them would take
sites offline. Without `--purge`, `/etc/nimvor`, `/var/lib/nimvor` and
`/var/log/nimvor` are kept. Even with `--purge`, `/var/lib/nimvor-agent`
(the **backup encryption key**, the history of configuration changes,
uploaded certificates, import records) and
`/var/backups/nimvor` (backups) are kept: remove them yourself once you
are sure you do not need them — without the key, encrypted backups cannot
be restored. `/var/lib/nimvor-workers` (the launchers of background
workers, which keep running) is kept as well.

## Containers (Docker and Podman)

Containers are optional: a normal install does not install a container runtime and no panel
or agent feature depends on one. When you want them, open **Containers → Runtime** in the
panel (or ask your administrator): NimVor shows whether Docker or Podman is installed and
answering, installs one from the system's own package repositories as a queued task, and
starts, stops and enables it. On Debian 12 and 13, AlmaLinux, Rocky Linux and RHEL 9 and 10
Docker comes from Docker's own repository (download.docker.com), which the panel adds only when
an administrator asks for Docker; elsewhere it comes from the distribution. Podman
supports containers, images, networks and volume backups; Compose and the application catalog need
Docker. Managing the server's containers needs the Containers permissions, which only roles that
see all accounts can be given; hosting accounts get applications under *My Containers* only when
their plan allocates them. See [Containers](../administration/containers.md) and [Runtime](../administration/containers-runtime.md).

## Limits and known limitations

Limits (per request or operation): agent request 4 MiB; command output
kept 1 MiB; archive extraction 50 000 entries and 8 GiB; file manager
listings 5000 entries, editor 2 MiB; log views 5000 lines; SQL results
1000 rows or 16 MiB; DNS 2000 records per zone; application downloads
200 MiB; messages sent through NimVor's sendmail 64 MiB; 1000 notifications
per website; 120 API requests per minute per token; backups and restores
leave 512 MiB free.

Known limitations in 1.0.0:

- Ubuntu 22.04 (Redis 6.0): a website's Redis user is limited to its key
  prefix but cannot be limited to its own Pub/Sub channels.
- RHEL 9 and 10 are tested only through AlmaLinux and Rocky Linux, which
  use the same packages.
- Ubuntu 26.04 and the version 10 systems are previews: tested like the
  others, but newer, with less use on real servers.
- Let's Encrypt issuance is tested against a local stand-in, not against
  Let's Encrypt itself.
- Recovering onto a new server finds only encrypted backups made by 1.0.0
  or later (see *Recovering on a new server* in the administration guide).
- Rolling back an upgrade restores NimVor's files and panel database; it
  does not undo changes made on the server since (see *Upgrade*).


## Desktops and laptops

NimVor is a hosting control panel, but it also installs on a desktop or laptop
(Ubuntu Desktop and the like) for testing or a home lab. The installer asks
the system whether somebody signs in on its screen: a display manager (GDM,
LightDM, SDDM) is installed and either runs or is the boot default. A server
that has a desktop installed but boots to the text console is a server.

On a desktop the installer:

- applies **no server profile** (`--profile=…` is refused unless you add
  `--as-server`): the profiles turn on the firewall, automatic upgrades, mail
  restrictions and the other server hardening below;
- **simulates every package installation** (`apt-get -s install`) first and
  stops, installing nothing, if it would remove a package or upgrade or
  replace one the graphical session stands on (the C library, systemd,
  D-Bus, PAM, GNOME and GTK, Wayland and Xorg, graphics drivers, the kernel
  and boot loader, NetworkManager). The same check guards later installs from
  Server → Components;
- leaves the firewall, the network configuration, the display manager, the
  boot target, the kernel and the graphics drivers alone;
- serves the panel on the computer's **local address**, for example
  `https://192.168.1.100:8443/` (the first free port from 8443; `--local-only`
  keeps it on `127.0.0.1`). The address is read each time: `sudo nimvor url`
  prints the current one after DHCP or a change of network, lists the other
  addresses when there are several (virtual interfaces such as Docker, bridges,
  VMs and VPNs are not offered) and falls back to `127.0.0.1` with no network.

These host-wide settings change how every account signs in or what the
computer's own programs may do, so on a desktop the agent refuses them
(`allow_desktop: true` overrides) and the setup wizard leaves them alone:
Shell Fork Bomb Protection (a process cap for every account from UID 1000,
which a graphical session exceeds), SMTP restrictions, root-only compilers,
the recommended-security bundle, kernel settings, automatic upgrades and the
firewall steps.

Installing NimVor 2.15.7 or earlier on a desktop with the *full* profile turned
on Shell Fork Bomb Protection, which can leave GNOME at "Oh no! Something has
gone wrong" after the next restart. Installing or updating this release sets
that file aside (`/etc/security/limits.d/90-nimvor-forkbomb.conf.disabled-by-nimvor`);
see [Troubleshooting](../troubleshooting/README.md#the-graphical-login-fails-after-installing-nimvor-on-a-desktop).
