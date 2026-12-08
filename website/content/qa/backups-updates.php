<?php

return [
    [
        'id' => 'update-nimvor',
        'q' => 'How do I update NimVor?',
        'a' => <<<'MD'
Run `sudo nimvor update`. It fetches the newest release, runs the installer's own reinstall and the database migrations, and keeps your configuration. `sudo nimvor update --check` only says whether a newer release exists.

```bash
$ sudo nimvor update --check
$ sudo nimvor update
```

You can also choose a release with `--version X.Y.Z` or follow development with `--branch NAME`. From the panel, an administrator can use the update button in the top bar, which opens **NimVor updates** (**Check now**, **Update now**).
MD,
        'related' => [['Update from the command line', '/resources/blog/update-and-check-nimvor-from-the-command-line'], ['Installation guide', '/docs/installation']],
        'since' => '1.10.0',
        'popular' => true,
        'keywords' => 'upgrade nimvor update command update available',
        'check' => '',
    ],
    [
        'id' => 'update-safely',
        'q' => 'How do I update NimVor safely?',
        'a' => <<<'MD'
Before you update, make sure you have a recent backup and a copy of the [backup key](#backup-key-download). Then:

:::steps
1. Run `sudo nimvor update --check` to see whether a newer release exists.
2. Read the release's notes on the [Releases page](/resources/releases) or in the [changelog](/docs/changelog). Notes say when the agent, a database migration or the browser cache is involved.
3. Run `sudo nimvor update`.
4. Run `sudo nimvor doctor` and open the panel. If you changed the dashboard layout, a hard refresh of the browser helps after some releases.
:::

What happens: the panel and the agent restart (about a minute); websites, mail and databases keep running, because they are served by their own services. The update stops without changing anything when the source checkout has local changes, when you are already on the newest release, or when you run a development build newer than the newest release.

Your configuration, agent token, database and write mode are kept. The update can only go forward by default: older releases need `--allow-downgrade`.
MD,
        'related' => [['Releases', '/resources/releases'], ['Installation guide', '/docs/installation']],
        'keywords' => 'upgrade safe before update downtime',
        'check' => 'The step-by-step order is a recommendation assembled from docs/installation/README.md and the changelog; the exact downtime of "about a minute" is the panel confirmation text, not measured.',
    ],
    [
        'id' => 'roll-back-nimvor-update',
        'q' => 'Can I roll back a NimVor update?',
        'a' => <<<'MD'
Only for an upgrade made with the installer's release-archive method, `installer/upgrade.sh`. It takes a backup of the program files, units, `/etc/nimvor` and the panel database first, and restores it automatically if anything fails. Afterwards you can go back by hand:

```bash
$ sudo ./installer/upgrade.sh --list
$ sudo ./installer/upgrade.sh --rollback
```

A rollback restores the panel database as it was before the upgrade, so anything changed in the panel since then is lost from the panel, while what was already done on the server stays. Roll back soon after an upgrade, or not at all.

`sudo nimvor update` has no rollback option of its own. If you need to return to an earlier release, install it with `--version X.Y.Z` and `--allow-downgrade`, and check the release notes for database migrations first, because a migration is not undone by installing older files.
MD,
        'related' => [['Installation guide', '/docs/installation']],
        'limits' => 'A rollback restores NimVor itself, not changes made to the server since the upgrade.',
        'check' => 'Whether `nimvor update` runs the same pre-upgrade backup as upgrade.sh was not verified; the answer only states the rollback for upgrade.sh. The downgrade advice (`--allow-downgrade` with `nimvor update --version`) is taken from docs/installation/README.md; its interaction with migrations was not tested.',
    ],
    [
        'id' => 'update-php-components',
        'q' => 'How do I update PHP and the other server components?',
        'a' => <<<'MD'
Updating NimVor does not upgrade the software it manages. Do that from the panel:

- **PHP:** open **PHP**, choose a version and update it when fixes are pending. NimVor keeps a PHP update only if PHP-FPM still starts afterwards; otherwise the change is undone and the job log says why.
- **Everything else:** the **Updates** tab of Components lists the packages that can be upgraded and marks the security ones. **Check for updates** refreshes the list from your distribution as a background task with a live log; then choose what to upgrade.
- A failed install or update restores the previous state, and the log names the reason (a held package, no disk space, a repository that is down).
MD,
        'related' => [['PHP service', '/services/php'], ['Install and update server components', '/resources/blog/install-and-update-server-components']],
        'keywords' => 'package upgrade apt dnf php update components updates tab',
        'check' => '',
    ],
    [
        'id' => 'automatic-updates-policy',
        'q' => 'Does NimVor update itself or my server automatically?',
        'a' => <<<'MD'
**NimVor itself:** no. The panel checks for a newer release in the background and shows an update button in the top bar, but an administrator has to press **Update now** or run `sudo nimvor update`.

**Your server's security updates:** on a server, the setup profiles turn on automatic security updates (unattended-upgrades on Ubuntu; dnf-automatic with security updates only and no restart on AlmaLinux, Rocky and RHEL). NimVor can switch them on or off for you. NimVor never restarts the server by itself, so a kernel update may still wait for you to restart.

On a desktop or laptop (NimVor 2.16.0 and later) the server profiles are not applied, so automatic upgrades are not switched on unless you do it yourself.
MD,
        'related' => [['Server profiles', '/resources/blog/what-the-server-profiles-set-up'], ['Installation guide', '/docs/installation']],
        'os' => 'Ubuntu uses unattended-upgrades; AlmaLinux, Rocky and RHEL use dnf-automatic (security updates only, no automatic restart).',
        'min' => '2.16.0',
        'keywords' => 'unattended-upgrades dnf-automatic auto update security patches reboot',
        'check' => 'The panel page where automatic security updates are toggled was not located (agent action security.auto_updates exists), so the answer does not name it. The "never restarts the server" claim comes from the changelog entry on live kernel patching.',
    ],
    [
        'id' => 'backup-contents',
        'q' => 'What does a website backup contain?',
        'a' => <<<'MD'
The website's files (without logs and temporary files) and the databases linked to that website, stored as separate parts, so you can restore only the files, only a database, or both. Mailboxes and messages are not part of a website or account backup.

With encryption on (the default), the parts end in `.enc`, for example `files.tar.gz.enc` and `db-<name>.sql.gz.enc`. Each backup has a manifest that is authenticated with the key, so a changed file is refused at restore time.

There are two other kinds: an **account backup** (every website of one account, its databases and database users, DNS zones and cron jobs, in one `.nimvor-account` file) and a **server configuration backup** (Nginx, PHP, database, Redis, certificates, Fail2ban and cron settings).
MD,
        'related' => [['Backups guide', '/features/backups'], ['Set up backups and restore a website', '/resources/blog/set-up-backups-and-restore-a-website']],
        'keywords' => 'what is included in a backup account backup server configuration',
        'check' => '',
    ],
    [
        'id' => 'backup-schedules-retention',
        'q' => 'How do I schedule backups and how many are kept?',
        'a' => <<<'MD'
Open the website, then **Backups**, and use the **Automatic backups** box. For the server use **Backups → Server configuration → Backup schedule**.

- **Frequency:** Daily or Weekly (for weekly, pick the day). The hour defaults to 03:00 and uses the server's time zone.
- **Keep the last:** 1 to 365 backups, default 7. When more exist, the oldest completed ones are deleted.
- A server schedule can cover the server configuration or every website (each website gets its own backup, including websites added later); the number kept then applies to each website.

New servers set up with a profile also get weekly backups on this server: every website on Sundays at 02:00 and the server configuration at 01:00, four of each kept. You can edit or remove these like any other schedule.

Schedules are started by a systemd timer that runs `nimvor schedule:run` every 5 minutes.
MD,
        'related' => [['Backups guide', '/features/backups']],
        'keywords' => 'cron automatic backup frequency daily weekly keep last',
        'check' => '',
    ],
    [
        'id' => 'backup-where-stored',
        'q' => 'Where are backups stored?',
        'a' => <<<'MD'
On the server itself, under `/var/backups/nimvor`: `sites/<domain>/<id>/` for a website, `server/<id>/` for the server configuration and `accounts/<username>/<id>.nimvor-account` for an account. A copy on the same disk does not protect you from a disk failure, so also add a remote storage and choose it under **Copy to** when you start a backup or create a schedule.
MD,
        'related' => [['Backups guide', '/features/backups']],
        'check' => '',
    ],
    [
        'id' => 'backup-remote-storage',
        'q' => 'Which remote storage can I use for backups?',
        'a' => <<<'MD'
In **Backups → Remote storage → Add storage** you can choose:

- an S3-compatible bucket (endpoint, bucket, region, access key and secret key; path-style URLs for MinIO and similar);
- an SFTP server (password or an unencrypted private key);
- an FTP server with TLS (explicit TLS on port 21 is recommended, implicit TLS on port 990, or none);
- Google Drive (an OAuth client from your own Google Cloud project);
- a local folder, such as a mounted disk or NAS.

NimVor tests the settings before saving them, and a storage must pass **Test** before you can **Turn on**. For SFTP and FTPS you confirm the server's key first. Use credentials that can only write to the backup location. Removing a storage leaves the backups already uploaded where they are.
MD,
        'related' => [['Backups guide', '/features/backups']],
        'keywords' => 's3 sftp ftps google drive nas minio off-site offsite',
        'check' => 'The guide itself notes the remote storages were read from code but not tried against live S3, SFTP, FTPS or Google Drive accounts.',
    ],
    [
        'id' => 'backup-key-download',
        'q' => 'Why should I download the backup key?',
        'a' => <<<'MD'
Without the key an encrypted backup cannot be restored, for example on a new server after a disk failure. The key is created with your first encrypted backup and lives on the server in `/var/lib/nimvor-agent/backup.key`, so it dies with the server unless you keep a copy elsewhere.

:::steps
1. Open **Backups → Server configuration** and find the **Encryption key** box.
2. Click **Download the key** (administrators only).
3. Enter a passphrase of at least 12 characters, repeat it, and enter your panel password.
4. Store the file and the passphrase in separate safe places. Every download is recorded in the audit log.
:::

On a new server use **Import a key** and give the file and passphrase. Do this before making any backup there; a server that already has a different key keeps it.
MD,
        'related' => [['Backups guide', '/features/backups']],
        'popular' => true,
        'keywords' => 'encryption key lost backup.key import key',
        'check' => '',
    ],
    [
        'id' => 'restore-website',
        'q' => 'How do I restore a website from a backup?',
        'a' => <<<'MD'
:::steps
1. Open **Websites**, choose the site and open its **Backups** tab.
2. In the backup's row click **Restore**.
3. Tick **Website files (overwrites changed files)** and/or the databases you want. Each database replaces its tables. Nothing is restored unless you tick it.
4. Type the domain name to confirm and click **Restore now**.
:::

If the backup was made with another key, import that server's key first. A backup is restored over the live site, so test the result afterwards.
MD,
        'related' => [['Backups guide', '/features/backups'], ['Restore a website step by step', '/resources/blog/set-up-backups-and-restore-a-website']],
        'keywords' => 'restore recover website files database',
        'check' => '',
    ],
    [
        'id' => 'restore-account-or-server',
        'q' => 'How do I restore an account or the server configuration?',
        'a' => <<<'MD'
**Account:** open **Backups → Account backups**. Click **Restore…** on the backup (or **Upload a backup file** for a `.nimvor-account` file). NimVor shows what is in the file and what would be created or skipped, asks you to type the account name, then recreates the websites, databases, database users, DNS zones and cron jobs. New passwords are shown once, so copy them. Mailboxes and messages, SSL certificates and FTP accounts are not in an account backup; certificates are issued again once the domains point to the server.

**Server configuration:** open **Backups → Server configuration**, click **Restore** on a backup, tick the parts (Nginx, PHP, MySQL/MariaDB settings, Redis, certificates, Fail2ban, system cron jobs), type `restore` and click **Restore now**. A safety backup is taken first, the configuration is validated, and if a service does not accept it the previous one is put back. **Extract for review only** unpacks the backup without changing anything. Firewall, SSH, systemd units and NimVor's own settings are never restored automatically.

On a new server, import the backup key first, add the same remote storage and use **Find backups**.
MD,
        'related' => [['Backups guide', '/features/backups']],
        'keywords' => 'disaster recovery new server find backups nimvor-account',
        'check' => '',
    ],
    [
        'id' => 'test-a-restore',
        'q' => 'How do I test that my backups really restore?',
        'a' => <<<'MD'
Restore into something you can afford to overwrite. Create a spare website (or use a staging one), back up the real site, and restore that backup into the spare. Also try **Extract for review only** on a server configuration backup, which unpacks it without changing anything.

On a regular basis check that the schedules run (the backup rows show their status and a **log** link), that a copy exists on your remote storage, and that you still have the backup key stored away from the server. NimVor itself does not restore backups automatically for testing.
MD,
        'related' => [['Set up backups and restore a website', '/resources/blog/set-up-backups-and-restore-a-website']],
        'check' => 'The advice to restore into a spare website is practical guidance, not a described NimVor feature; NimVor has no automated restore test.',
    ],
    [
        'id' => 'backups-encrypted',
        'q' => 'Are backups encrypted?',
        'a' => <<<'MD'
Yes, with AES-256-GCM, and you download the backup key. Backups run as background tasks you can follow. Encryption is on by default for website and account backups (the switch can be turned off for a website backup), and server configuration backups are always encrypted because they contain private keys.
MD,
        'related' => [['Backups guide', '/features/backups']],
        'keywords' => 'aes-256 gcm encrypt',
        'check' => '',
    ],
    [
        'id' => 'restore-single-website',
        'q' => 'Can I restore a single website?',
        'a' => <<<'MD'
Yes, site backups restore one website without touching the others. You choose files, databases or both. See [How do I restore a website from a backup?](#restore-website) for the steps.
MD,
        'related' => [['Set up backups and restore a website', '/resources/blog/set-up-backups-and-restore-a-website']],
        'check' => '',
    ],
];
