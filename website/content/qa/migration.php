<?php

return [
    [
        'id' => 'move-from-another-panel',
        'q' => 'Can I move from another panel?',
        'a' => <<<'MD'
Yes, from cPanel, DirectAdmin, Plesk, HestiaCP/VestaCP and others, by login or by importing a backup file. Every source is currently marked **Experimental** in the product, so try a small account first and keep the old server running until you have checked the new site.
MD,
        'related' => [['Migration guide', '/features/migration'], ['Move accounts from another panel', '/resources/blog/move-accounts-to-nimvor-from-another-panel']],
        'popular' => true,
        'keywords' => 'migrate switch cpanel plesk directadmin hestia vesta cyberpanel',
        'check' => '',
    ],
    [
        'id' => 'how-migration-works',
        'q' => 'How does a migration work?',
        'a' => <<<'MD'
The migration wizard (**Operations → Migrations → New migration**) reads the old server over SSH, or reads a backup file you copied onto this server, and copies websites, MySQL or MariaDB databases and, if you want, mailboxes into websites and databases that already exist in NimVor.

- **Read-only on the source.** Nothing on the old server is changed or deleted.
- Files are copied with `rsync` over SSH (changed files only, checksum-verified). Databases are streamed as dumps and imported into empty databases; the table counts are compared.
- The panel keeps your choices and shows progress; the agent does the work, so you can close the browser. A stopped copy continues from its checkpoints.
- The source's SSH host key is pinned: the login is only sent to a server with exactly the key you confirmed.
- The stored login is encrypted and erased when the migration completes or is cancelled.

The steps are **Connect**, **Discover**, **Choose and map**, **Check**, **Migrate** and **Report**.
MD,
        'related' => [['Migration guide', '/features/migration']],
        'keywords' => 'rsync ssh mysqldump wizard',
        'check' => '',
    ],
    [
        'id' => 'migration-sources',
        'q' => 'Which panels can I migrate from, and how reliable is it?',
        'a' => <<<'MD'
The wizard can read cPanel / WHM, Plesk (Linux), DirectAdmin, HestiaCP, VestaCP, CyberPanel, ISPConfig, Froxlor, CentOS Web Panel, FASTPANEL, CloudPanel, aaPanel, InterWorx, Enhance (limited), another NimVor server and a plain Linux server (from the Nginx or Apache configuration and MySQL or MariaDB). It can also read a backup archive: a cPanel `cpmove-USER.tar.gz` or `backup-….tar.gz`, a DirectAdmin `user.reseller.USER.tar.gz`, or a HestiaCP / VestaCP `USER.DATE.tar`. Virtualmin / Webmin is listed as not available yet.

Every one of these is **Experimental**: a source is only called fully supported after it has been proven against real servers, and none is yet. Some read less than others, for example FASTPANEL, CloudPanel and aaPanel read sites only and not mailboxes.
MD,
        'related' => [['Migration guide', '/features/migration']],
        'limits' => 'All migration sources are Experimental.',
        'check' => '',
    ],
    [
        'id' => 'migration-what-moves',
        'q' => 'What is moved, and what is not?',
        'a' => <<<'MD'
**Moved:** website files, MySQL or MariaDB databases, and (from sources that provide them) Maildir mailbox messages into mailboxes you created in NimVor with the same address. On request, and only from sources that provide them: DNS records into existing NimVor zones, FTP accounts, forwarders (as aliases) and cron jobs (created switched off until you review them).

**Not moved:** mailbox passwords and quotas, SSL certificates, PHP settings per domain, rewrite rules (an Apache `.htaccess` is not translated to Nginx), application configuration, PostgreSQL databases, and database users and grants.

The compatibility check before you start lists what applies to your case. Set up SSL again after the switch.
MD,
        'related' => [['Migration guide', '/features/migration'], ['DNS and SSL', '/features/dns-ssl']],
        'check' => '',
    ],
    [
        'id' => 'migration-prepare',
        'q' => 'What must I prepare before migrating?',
        'a' => <<<'MD'
:::steps
1. In NimVor, **create the website** that will receive each site (**Websites**). Websites must exist first. A database can be created for you during the migration, or you can create an empty one under **Databases**.
2. For mail, create each mailbox under **Email** first; messages go into the mailbox with the same address.
3. On the source you need SSH access as `root`, or a user that can read every website folder and run `mysqldump` and `mysql`. `rsync` must be installed there.
4. Check disk space here. NimVor always keeps 512 MiB free and each task refuses to start below that.
5. Lower the DNS TTL a day before you plan to switch.
:::

A migration refuses a website that already has files, or a database that already has tables, unless you tick **Allow overwriting**.
MD,
        'related' => [['Migration guide', '/features/migration']],
        'check' => '',
    ],
    [
        'id' => 'run-a-migration',
        'q' => 'How do I run a migration?',
        'a' => <<<'MD'
:::steps
1. Open **Operations → Migrations** and press **New migration**; choose the source and **Use this source**.
2. **Connect:** enter the host, SSH port and SSH user, press **Check the server**, and compare the SSH key shown with the one on the source (`ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub`). Only when it matches, enter the password or a private key and press **Test connection**.
3. **Discover** reads accounts, websites and databases.
4. **Choose and map:** tick what to copy and pick the existing NimVor website or database for each. Press **Save and check compatibility**.
5. **Check:** read the report. **Start the migration** is disabled while there are critical problems.
6. **Migrate:** start it and confirm. You can **Pause**, **Resume** or **Cancel**.
7. **Report** lists what was copied, what failed and what is left to do.
:::

If NimVor created new databases it shows their name, user and password once. Copy them and update each application's own configuration (for example `wp-config.php`).
MD,
        'related' => [['Migration guide', '/features/migration']],
        'popular' => true,
        'keywords' => 'wizard steps ssh host key',
        'check' => '',
    ],
    [
        'id' => 'migration-backup-archive',
        'q' => 'Can I migrate from a backup file instead of logging in?',
        'a' => <<<'MD'
Yes. On the first page choose **Backup archive**. NimVor lists archives found on the server or takes a full path such as `/root/cpmove-username.tar.gz`; press **Unpack and read the archive**. It unpacks into a private folder of the NimVor agent, never next to your sites, and needs about twice the archive's size in free space. The rest of the wizard is the same.

A backup is a snapshot, so there is nothing to synchronise later. Database users, passwords and SSL certificates are not restored. Delete the unpacked copy when you are done.
MD,
        'related' => [['Migration guide', '/features/migration']],
        'keywords' => 'cpmove tar.gz archive upload',
        'check' => '',
    ],
    [
        'id' => 'migration-roll-back',
        'q' => 'Can I undo a migration?',
        'a' => <<<'MD'
Yes, on this server: **Roll back this migration** undoes what the migration did here and nothing else. It needs no login and never touches the source. A file is removed only if it is still exactly what the copy created; a file you edited is kept and listed. Databases are left as they are unless you tick **Also empty the databases it filled**, and then only if they had no table before and none was written to since.

Files that were overwritten cannot be restored. A rolled-back migration cannot be continued, but its destinations are free again. A database that NimVor created for you is not removed; delete it under **Databases**.
MD,
        'related' => [['Migration guide', '/features/migration']],
        'limits' => 'Overwritten files cannot be restored by a rollback.',
        'check' => '',
    ],
    [
        'id' => 'migration-dns-cutover',
        'q' => 'How do I switch DNS after a migration?',
        'a' => <<<'MD'
NimVor never changes DNS records or nameservers for a migration; you do that at your DNS provider. What it offers beforehand:

- **Validate** checks the copy on this server (document root, files and ownership, database table counts) and requests the site by name from this server's own web server, so it works before DNS is switched.
- **Synchronise before switching DNS** copies again only the files that changed on the source. **Databases are not synchronised:** if one changes between the copy and the switch, stop writes on the source and migrate the database again into a new empty database.
- **DNS check** shows where each migrated name points now, as seen by four resolvers, and whether that is this server. Run it again after you change the records.

Lower the TTL a day before you switch, and do not move MX records until mail has been moved and synchronised.
MD,
        'related' => [['Migration guide', '/features/migration'], ['DNS and SSL', '/features/dns-ssl']],
        'keywords' => 'cutover nameservers propagation ttl validate synchronise',
        'check' => '',
    ],
    [
        'id' => 'move-one-site-by-hand',
        'q' => 'How do I move a single website between two NimVor servers?',
        'a' => <<<'MD'
Use the backup and restore tools, or choose **Another NimVor server** in the migration wizard.

With backups:

:::steps
1. On the old server, back up the website to a **remote storage** both servers can reach (**Websites → (site) → Backups → Back up now**, then pick the storage under **Copy to**).
2. Download the backup key (**Backups → Server configuration → Download the key**) and import it on the new server with **Import a key**, before making any backup there.
3. On the new server, add the same remote storage and press **Find backups** on it.
4. Create the website again with the same domain, press **Find backups** once more, then restore it from its **Backups** tab.
:::

Mailboxes, certificates and FTP accounts are not in a website or account backup.
MD,
        'related' => [['Backups guide', '/features/backups'], ['Migration guide', '/features/migration']],
        'keywords' => 'transfer move site new server restore',
        'check' => 'The by-hand route follows the "Recovering on a new server" procedure in docs/administration/README.md; it was not run end to end here.',
    ],
];
