---
title: Backups in NimVor
summary: Encrypted by default, restorable, and tested. AES-256-GCM encrypted site, account and server backups, with a backup key you download.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Remote storage was read from the panel and agent code but not tried against a live S3, SFTP, FTPS or Google Drive account; the screenshot shows the Backups page as captured and may not show every tab described here
related: data, migration, monitoring
---
NimVor makes three kinds of backup, all reachable from **Backups** in the sidebar: a website (its files and databases), a whole hosting account (all its websites, databases, DNS zones and cron jobs in one file), and the server's own configuration. Website and account backups are encrypted by default, and server configuration backups are always encrypted because they contain private keys.

## Overview

| Kind | What it holds | Where you start it |
|---|---|---|
| Website | The site's files (without logs and tmp) and the databases linked to it, as separate parts | **Websites → (site) → Backups → Back up now** |
| Server configuration | Nginx, PHP, MySQL/MariaDB settings, Redis, certificates, SSH and firewall settings, Fail2ban, cron and NimVor configuration, for disaster recovery | **Backups → Server configuration** |
| Account | Every website of one account, its databases and database users, DNS zones and cron jobs, in one `.nimvor-account` file | **Backups → Account backups** |

Backups run as background jobs. You can close the window; a running backup shows a **log** link in its row.

## How NimVor integrates it

The panel never touches your files. It asks the agent for a named action, and the agent writes the archive, encrypts it and, if you chose a remote storage, uploads it.

- Local copies are kept under `/var/backups/nimvor` (the agent's `backup_dir`): `sites/<domain>/<id>/` for a website, `server/<id>/` for the server configuration and `accounts/<username>/<id>.nimvor-account` for accounts.
- Encryption is AES-256-GCM. The 32-byte key lives in `/var/lib/nimvor-agent/backup.key` (the agent's `state_dir`) and is created with the first encrypted backup. Encrypted parts end in `.enc`, for example `files.tar.gz.enc` and `db-<name>.sql.gz.enc`.
- Each backup has a manifest. For encrypted backups it is authenticated with the key, so a changed file is refused at restore time.
- Schedules are started by a systemd timer that runs `nimvor schedule:run` every 5 minutes. The same run deletes the oldest completed backups beyond each schedule's retention.

## The Backups page

Administrators see four tabs: **Website backups**, **Server configuration**, **Remote storage** and **Account backups**. Customers see their own website backups, and create, restore and schedule them from each website's **Backups** tab.

![The Backups page (NimVor panel, version 2.16.1)](/assets/docs/panel-backups.jpg)

## Back up a website

:::steps
1. Open **Websites**, choose the site and open its **Backups** tab.
2. Click **Back up now**.
3. Choose what to back up: **Website files** and **Databases** (only databases linked to this website are offered). Add a label if you like.
4. Leave **Encrypt (AES-256)** on. Under **Copy to**, keep **This server only** or pick a remote storage; **Also keep a copy on this server** stays ticked unless you clear it.
5. Click **Start backup** and follow the row until its status shows completed.
:::

## Restore a website

In the backup's row click **Restore**, tick **Website files (overwrites changed files)** and/or the databases you want (each one replaces its tables), type the domain name to confirm and click **Restore now**. Nothing is restored unless you tick it.

## Schedules and retention

On a website, the **Automatic backups** box of its **Backups** tab adds a schedule. For the server use **Backups → Server configuration → Backup schedule** (or **Add** in the Schedules box).

- **Frequency:** Daily or Weekly; for weekly pick the **Day (weekly)**. **Hour** defaults to 03:00 and uses the server's time zone.
- **Keep the last:** 1 to 365 backups, default 7. When more exist, the oldest completed ones are deleted.
- Server schedules can cover **The server configuration** or **Every website** (each website gets its own backup, also websites added later). For every website, the number kept applies to each website.
- Site schedules let you choose **Files** and **Databases**.

When schedules are managed by your administrator, customers see them read-only.

## Remote storage

![The Backups page, Remote storage tab, before any storage is added (NimVor panel, version 2.16.1)](/assets/docs/panel-backups-storage.jpg)

Keep copies off the server. In **Backups → Remote storage → Add storage** pick a type, name it and fill in its fields. The panel tests the settings before it saves them.

| Type | Fields |
|---|---|
| S3-compatible bucket | Endpoint (an `https://` address), Bucket, Region (default `us-east-1`), Access key, Secret key, optional path-style URLs for MinIO and similar |
| SFTP server | Host, Port, User name, Password or an unencrypted private key |
| FTP server (FTPS) | Host, Port, User name, Password, and Encryption: Explicit TLS (port 21, recommended), Implicit TLS (port 990) or None |
| Google Drive | OAuth client ID and secret from your own Google Cloud project; you finish on Google's consent page |
| Local folder (mounted disk or NAS) | Folder, for example `/backups` |

Every type takes an optional **Sub-folder**. For SFTP and FTPS you confirm the server's key before the storage is saved. Credentials are stored encrypted in the panel. A storage must pass **Test** before you can **Turn on**, and only storages that are on are offered for new backups and schedules. The magnifier button finds backups already in a storage, for example after moving to a new server. Removing a storage leaves the backups already uploaded where they are.

> [!WARNING]
> Use credentials that can only write to the backup location, not your main cloud account.

## The backup key

Without the key an encrypted backup cannot be restored, for example on a new server after a disk failure. The **Encryption key** box in **Backups → Server configuration** shows the key ID and path.

:::steps
1. Click **Download the key** (administrators only).
2. Enter a passphrase of at least 12 characters, repeat it, and enter your panel password.
3. Store the downloaded file and the passphrase in separate safe places. Every download is recorded in the audit log.
:::

On a new server click **Import a key**, choose the key file and enter its passphrase. A server that already has a different key keeps it.

## Restore the server configuration

Click **Restore** on a server backup and tick the parts to bring back: Nginx (`/etc/nginx`), PHP (`/etc/php`), MySQL/MariaDB settings (`/etc/mysql`, restarts the database), Redis (`/etc/redis`, restarts Redis), certificates (`/etc/letsencrypt`), Fail2ban (`/etc/fail2ban`) and system cron jobs (`/etc/cron.d`). Type `restore` and click **Restore now**.

A safety backup is taken first, the configuration is validated, and if a service does not accept it the previous one is put back. **Extract for review only** unpacks the backup without changing anything. Firewall, SSH, systemd units and NimVor's own settings are never restored automatically.

## Account backups and restore

**Back up an account** writes one file with every website (files and databases, encrypted) plus the account's description. **Upload a backup file** accepts `.nimvor-account` files. Files copied into `/backup`, `/backups`, `/srv/backup(s)`, `/mnt` or `/media` are listed too.

**Restore…** shows what is in the file and what would be created or skipped, asks you to type the account name, and recreates the websites, databases, database users, DNS zones and cron jobs. New passwords are shown once, so copy them. Mailboxes and messages, SSL certificates (AutoSSL issues them again once the domains point to the server) and FTP accounts are not part of an account backup.

## Security

- Keep the key file and passphrase apart; with both, anyone can read your backups.
- Creating, restoring and deleting backups need the backup permissions of your role; restoring server configuration needs the server permission.
- Every restore asks you to type a confirmation.

## Troubleshooting

:::faq
### Restore says it was made with another backup key
Import the key of the server that made the backup (**Import a key**) before restoring.

### I cannot turn a storage on
It has not passed **Test**. Check the endpoint, bucket and credentials, then test again.

### The backup does not appear as completed
It may still be running. Click **log** in its row to follow it.
:::

## Frequently asked questions

:::faq
### Are backups encrypted?
Yes, with AES-256-GCM, and you download the backup key. The encrypt switch can be turned off for website backups; server configuration backups are always encrypted.

### Can I restore one website only?
Yes. Website backups restore a single website, and you choose files, databases or both.

### Do backups include email?
Website and account backups do not include mailboxes or messages.
:::
