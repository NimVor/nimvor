---
title: Moving to NimVor in NimVor
summary: Copy websites, databases and mailboxes from another server or control panel over SSH, or import an account backup file. Choose a source, map it to NimVor websites, check, migrate, validate, switch DNS yourself and roll back if needed.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: The wizard steps, buttons and source list were checked against the panel views and the migration documentation in the repository; every source panel is still marked Experimental in the product (tested on synthetic data and a test server, not on production panels), so each source's real-world behaviour is not verified; No screenshots of the Migrations pages exist yet
related: websites, email, backups
---
The **Migrations** page copies websites and MySQL or MariaDB databases from another server into websites and databases that already exist in NimVor, and can bring mailboxes along. It reads the source over SSH and **never changes or deletes anything on it**.

> [!WARNING]
> Every source panel is marked **Experimental** in the product today. A source is called *Fully supported* only after it has been proven against real servers, and none is yet. Try a small, non-critical account first, and keep the old server running until you have checked the new site.

## Overview

| Term | Meaning |
|---|---|
| Source | The old server or panel, or a backup file that you copied onto this server. |
| Migration | One run of the wizard, kept in the list at **Operations → Migrations**. |
| Mapping | Which NimVor website or database receives which source site or database. |
| Checkpoint | The agent keeps the state of a run, so a stopped copy can continue. |

## How NimVor integrates it

- The panel keeps your choices and shows progress. The agent does the work: SSH, `rsync`, `mysqldump` and the import, so you can close the browser while it runs.
- Files are copied with `rsync` over SSH (changed files only, checksum-verified). Databases are streamed as dumps and imported into empty databases; their table counts are compared.
- Nothing is deleted. A migration refuses a website that already has files, or a database that already has tables, unless you tick **Allow overwriting**.
- The source's SSH host key is pinned: the login is only sent to a server with exactly the key you confirmed.
- The login is encrypted in the panel, kept only while the migration is unfinished, and erased when it completes or is cancelled, or when you press **Erase the stored login**. It is never written to the audit log.

## Supported sources

![New migration, step 1: choose the source panel (NimVor panel, version 2.16.1)](/assets/docs/panel-migrations-new.jpg)

All of these are *Experimental*. On the first page of the wizard each card describes what it reads.

| Source | What is read |
|---|---|
| cPanel / WHM | Accounts, domains, document roots, databases, mailboxes and cron jobs from cPanel's files over SSH (log in as root) |
| Plesk (Linux) | Subscriptions, domains, databases and mailboxes from Plesk's own database, with read-only queries |
| DirectAdmin | Users, domains, subdomains, databases and mailboxes from DirectAdmin's files |
| HestiaCP, VestaCP | Users, web domains, MySQL databases and mailboxes from the panel's own files |
| CyberPanel, ISPConfig, Froxlor, CentOS Web Panel | Websites or customers, databases and mailboxes from the panel's database, with read-only queries |
| FASTPANEL, CloudPanel, aaPanel | Sites only. Databases are listed for the whole server and you pick each destination. Mailboxes are not read |
| InterWorx | SiteWorx accounts and domains. Mailboxes are not read |
| Enhance (limited) | Website folders under `/var/www`, listed by id rather than domain, and the server's databases |
| Another NimVor server | Websites, their databases, mailboxes, aliases, DNS records and cron jobs from the other panel's database (needs `sqlite3` there) |
| Plain Linux server | Sites from the Nginx or Apache configuration and databases from MySQL or MariaDB |
| Backup archive | A cPanel `cpmove-USER.tar.gz` or `backup-….tar.gz`, a DirectAdmin `user.reseller.USER.tar.gz`, or a HestiaCP / VestaCP `USER.DATE.tar` already copied onto this server |

Virtualmin / Webmin is listed as **Not available yet**: it cannot be chosen.

## Before you start

:::steps
1. In NimVor, **create the website** that will receive each site (**Websites**), and, if you want to reuse one, the **database** (**Databases**). Websites must exist first. A database can be created for you during the migration.
2. For mail, create each mailbox under **Email** first. The messages go into the mailbox with the same address.
3. On the source you need SSH access as `root`, or a user that can read every website folder and run `mysqldump` and `mysql` on every database. `rsync` must be installed there.
4. Check disk space on this server. NimVor always keeps 512 MiB free and each task refuses to start below that.
:::

## Run a migration

![The Migrations page, before the first migration (NimVor panel, version 2.16.1)](/assets/docs/panel-migrations.jpg)

Open **Operations → Migrations** and press **New migration**. The steps shown on the migration page are **Connect**, **Discover**, **Choose and map**, **Check**, **Migrate** and **Report**.

:::steps
1. **Choose where the website comes from**, then **Use this source**.
2. **Connect.** Enter the **Host name or IP address**, **SSH port** (default 22) and **SSH user**, then **Check the server**. NimVor asks the server for its SSH key without sending a login and shows it. Compare it with the source (on the source: `ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub`). Only when it matches, enter the **Password** or paste **Or a private key** (an unencrypted key made for this migration, removed afterwards) and press **Test connection**.
3. **Discover accounts, websites and databases.** This only reads. It shows the system, panel, database, PHP and tools (`rsync`, `mysqldump`) found on the source.
4. **Choose and map.** Tick the **Websites to copy** and pick the existing NimVor website for each. Tick the **Databases to copy** and pick an empty NimVor database, or **Create a new NimVor database and user**. Tick **Mailboxes to copy** if you made them. Set **Websites at the same time** (1 to 8), **Leave out (one pattern per line)** such as `cache/*`, whether to **Compress during the transfer**, and **Allow overwriting**. Press **Save and check compatibility**.
5. **Check.** A readiness report with three levels: Critical (the migration cannot start), Warning and Info. It covers disk space, PHP versions, the database engine, the tools on the source and what NimVor does not move. **Start the migration** is disabled while there are critical problems.
6. **Migrate.** Press the start button and confirm. Each website and database is a task with its own status. Files are copied first, several at a time, then databases one after another. A failed task is retried up to three times, and you can **Pause**, **Resume** or **Cancel**.
7. **Report.** **Report (JSON)** and **Printable report** list what was copied, what failed, what differs from the source and what is left to do.
:::

The statuses you will see in the list are *Running…*, *Paused*, *Failed*, *Interrupted*, *Completed*, *Cancelled* and *Rolled back*. After an agent restart a running migration becomes *Interrupted* and can be continued.

If NimVor created new databases, it shows the new database name, user and password **once**. Copy them, then update each application's own configuration (for example `wp-config.php`), which still holds the old values.

### Importing a backup file instead

On the first page choose **Backup archive**. The first step lists archives found on this server or takes a full path such as `/root/cpmove-username.tar.gz`. Press **Unpack and read the archive**. The file is unpacked into a private folder of the NimVor agent, never next to your sites, and needs about twice the archive's size in free space. The rest of the wizard is the same. A backup is a snapshot: there is nothing to synchronise later, and database users, passwords and SSL certificates are not restored. Delete the unpacked copy when you are done.

## After the copy

- **Validate** checks what is on this server: the document root exists, created files are present and owned by the website's account, each database answers with the expected table count, and the site is requested by name from this server's own web server, so it works before DNS is switched. Results are Pass, Look or Fail. It does not check PHP execution, extensions, application configuration, SSL or DNS.
- **Synchronise before switching DNS** copies again only the files that changed on the source, right before the switch. A file that is newer on NimVor is kept, and nothing is deleted. **Databases are not synchronised**: if a database changes between the copy and the switch, plan a short freeze, stop writes on the source and migrate the database again into a new empty database.
- **DNS check** shows where each migrated name points now, as seen by four resolvers, and whether that is this server. **NimVor never changes DNS records or nameservers for a migration.** You change them at your DNS provider and check again. Lower the TTL a day before you switch.
- Optional, on request and only for sources that provide them: **DNS records to add** (MX, TXT, CNAME, SRV and CAA into NimVor zones that already exist; address records are never copied), **FTP accounts to create** (new passwords shown once), forwarders (created as NimVor aliases) and cron jobs (created switched off until you review them).

## Roll back

**Roll back this migration** undoes what the migration did on this server, and nothing else. It needs no login and never touches the source. A file is removed only if it is still exactly what the copy created; a file you edited is kept and listed. Databases are left as they are unless you tick **Also empty the databases it filled**, and even then only if they had no table before and none was written to since. Overwritten files cannot be restored. A rolled-back migration cannot be continued, but its destinations are free again. A database that was created for you is not removed; delete it under **Databases**.

## Not moved

Mailbox passwords and quotas, SSL certificates, PHP settings per domain, rewrite rules (an Apache `.htaccess` is not translated to Nginx), application configuration, PostgreSQL databases, and database users and grants. Plan to set up SSL again with [DNS and SSL](/features/dns-ssl) after the switch.

## Troubleshooting

:::faq
### "The source server's SSH host key must be confirmed first"
Press **Check the server** and confirm the key before entering the login.

### Permission denied
The password or key is wrong, or the user may not log in over SSH (`PermitRootLogin` on the source).

### "already has files" or "already has N table(s)"
The destination is not empty. Use an empty website or database, or tick **Allow overwriting** if it may be overwritten.

### "create it in NimVor first"
The database does not exist on this server. Create it under **Databases**, or choose **Create a new NimVor database and user**.

### "rsync is not installed on the source"
Install `rsync` on the source and run **Discover** again.

### The database could not be dumped
The SSH user cannot run `mysqldump` without a password prompt. Use root over the socket, or a `~/.my.cnf`.

### A MySQL 8 database will not import into MariaDB
Databases using `utf8mb4_0900_*` collations or MySQL-8-only features fail to import; the check warns when it sees this.
:::

## Frequently asked questions

:::faq
### Does it change anything on the old server?
No. Everything on the source is read only.

### Can I resume after an interruption?
Yes. A stopped copy continues from its checkpoints; give the login again when asked.

### Does it move my email?
Messages in Maildir mailboxes are copied into mailboxes that you created in NimVor with the same address. Passwords and quotas are not copied. Do not move MX records until the mail has been moved and synchronised.

### Does it switch DNS for me?
No. NimVor only checks where the names point. You change DNS at your provider.

### Is this the same as importing a site that already runs on this server?
No. That is the import on **Websites** ([Websites and domains](/features/websites)).
:::
