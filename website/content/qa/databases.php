<?php

return [
    [
        'id' => 'which-databases-are-supported',
        'q' => 'Which databases are supported?',
        'a' => <<<'MD'
MySQL or MariaDB, PostgreSQL and MongoDB, plus Redis and Memcached for caching.
MD,
        'related' => [['Databases and data', '/features/data'], ['MariaDB and MySQL', '/services/mariadb'], ['PostgreSQL', '/services/postgresql'], ['MongoDB', '/services/mongodb']],
        'popular' => true,
    ],
    [
        'id' => 'open-database-in-browser',
        'q' => 'How do I open a database in the browser?',
        'a' => <<<'MD'
Use the phpMyAdmin or Adminer entry on the Databases page. NimVor signs you in for that database only, and the raw Adminer file that could connect to any server is blocked.

:::steps
1. Open **Databases** and find the database in the list.
2. Press **Browse** for NimVor's own browser (tables, rows, structure and a SQL box; nothing needs installing).
3. Or open **More** at the end of the row and choose **phpMyAdmin** or **Adminer**. They open in a new tab, already signed in to that database. An administrator installs them first from **Databases → Database tools**.
:::
MD,
        'related' => [['Adminer', '/addons/adminer'], ['phpMyAdmin', '/addons/phpmyadmin'], ['MariaDB and MySQL', '/services/mariadb']],
        'limits' => 'phpMyAdmin works with MySQL and MariaDB only; Adminer can also open PostgreSQL databases.',
        'keywords' => 'phpmyadmin adminer browse sql sign in',
    ],
    [
        'id' => 'remove-database-server',
        'q' => 'Can I remove a database server?',
        'a' => <<<'MD'
Yes, from Components, after a plan. A server that holds databases needs an accepted backup warning and a typed confirmation, and the data stays on disk.
MD,
        'related' => [['Databases and data', '/features/data']],
        'check' => 'Existing answer kept as is. The guides say MariaDB is removed from Components while PostgreSQL and MongoDB also have a Remove button on their own pages; not re-checked in the panel code.',
    ],
    [
        'id' => 'create-database-and-user',
        'q' => 'How do I create a database and a user for my application?',
        'a' => <<<'MD'
Open **Databases** (or **Websites → (site) → Databases**) and press **Add database**. Type a name; hosting customers see their account prefix in front of it. Leave **Create a user with full access** switched on and NimVor creates a user as well, and shows the generated password once, so copy it.

To add a user separately, press **Add user**, then give it a database with **Assign to database** (on the Users tab) or **More → Permission** on a database row. The privilege sets are **All privileges**, **Read & write (no GRANT)** and **Read only**.

Put the database name, user and password into the application's settings (for example `wp-config.php` or `.env`), with host `localhost` and port `3306`.

> [!TIP]
> Give each application its own database and user. Switch on "Keep the password (encrypted) so it can be shown again" only if you want to be able to reveal it later; otherwise set a new one when needed.

Applications installed with the application installer get their database created for you.
MD,
        'related' => [['MariaDB and MySQL', '/services/mariadb'], ['Applications', '/apps']],
        'popular' => true,
        'keywords' => 'new database add user mysql mariadb grant privileges wp-config',
    ],
    [
        'id' => 'database-remote-access',
        'q' => 'How do I let a database user connect from another computer?',
        'a' => <<<'MD'
Database users connect from **This server only** by default. When you add a user, **Connect from** offers three choices: this server only, **A specific IP address or network** (for example `203.0.113.5` or `203.0.113.%`), or **Any host (%)**. For an existing user, use **Remote** on the Users tab: it creates a separate login with a new password (shown once) and the same database access.

Then connect to the server's address on port `3306`. The panel shows that address at the top of the Databases page.

Two things are outside the user setting:

- **The server must listen on the network.** **Databases → Server** shows the port and what it **Listens on**. NimVor does not change where the server listens; that is set in the distribution's option files.
- **The firewall must allow the port.** Open 3306 only for the addresses that need it (see the firewall questions).

> [!WARNING]
> Avoid **Any host (%)**. A specific address is much safer, and a tunnel over SSH needs no open port at all.

Administrators can switch off remote logins for hosting customers in Settings ("Hosting customers may allow remote database connections").
MD,
        'related' => [['MariaDB and MySQL', '/services/mariadb'], ['Firewall', '/services/firewall']],
        'keywords' => 'remote mysql connect from host % 3306 bind-address grant',
        'check' => 'Not verified on a live server that a remote login works end to end; the SSH tunnel remark comes from the MariaDB guide. The Settings label and Server page fields were read from panel code.',
    ],
    [
        'id' => 'change-database-password',
        'q' => 'How do I change a database password?',
        'a' => <<<'MD'
:::steps
1. Open **Databases** and switch to the **Users** tab.
2. Press **Password** on the user's row and confirm. NimVor generates a new password and shows it once.
3. Update the application's settings (for example `wp-config.php`) with the new password.
:::

Applications that still use the old password stop working until you update them. The Users tab also shows whether a password is kept (encrypted) and can be revealed; otherwise it says "Not stored".
MD,
        'related' => [['MariaDB and MySQL', '/services/mariadb']],
        'keywords' => 'reset password mysql user access denied',
    ],
    [
        'id' => 'import-export-database',
        'q' => 'How do I export or import a database?',
        'a' => <<<'MD'
**Export (dump).** On the database's row choose **More → Dump**. NimVor writes a compressed file to the backup directory as a background job, by default `/var/backups/nimvor/databases/<name>-<time>.sql.gz`. The built-in browser can also export a single table as CSV.

**Import.** For a database linked to a website, choose **More → Import**. Upload a `.sql` or `.sql.gz` file, or name one that is already in the website's folder (for example `backups/dump.sql`). The SQL is added to the database and may replace its tables, so take a dump first.

From the command line you can use the usual tools:

```bash
$ sudo mysqldump --single-transaction example_db | gzip > example_db.sql.gz
$ gunzip -c example_db.sql.gz | sudo mysql example_db
```

PostgreSQL has its own backups on the PostgreSQL page (cloud icon, **Back up now**).
MD,
        'related' => [['MariaDB and MySQL', '/services/mariadb'], ['Backups', '/features/backups']],
        'limits' => 'The Import entry appears only for databases linked to a website.',
        'keywords' => 'dump sql restore mysqldump upload .sql.gz csv',
    ],
    [
        'id' => 'postgresql-access-levels',
        'q' => 'How do PostgreSQL databases and access levels work in NimVor?',
        'a' => <<<'MD'
PostgreSQL has its own page, **PostgreSQL** in the Hosting section, separate from MariaDB: the two do not share databases or users. Press **Install PostgreSQL**, or **Adopt this server** if one already runs.

Add a database with **Add database**, choose its owner (a new user with the same name, or an existing one), then use the person icon on the row to give users access:

| Level | Read | Write | Create tables |
|---|---|---|---|
| Read only | yes | no | no |
| Read and write | yes | yes | no |
| Full access (also creates tables) | yes | yes | yes |
| Nothing (remove access) | no | no | no |

A new database can only be entered by its owner and by users you grant. Applications connect to `127.0.0.1` on port 5432 with the user name, password and database name; PHP needs its `pgsql` extension.
MD,
        'related' => [['PostgreSQL', '/services/postgresql'], ['Adminer', '/addons/adminer']],
        'keywords' => 'postgres psql role 5432 owner grant',
    ],
    [
        'id' => 'postgresql-pg-hba',
        'q' => 'Why did NimVor add a block to pg_hba.conf?',
        'a' => <<<'MD'
NimVor and the database users of your websites log in to PostgreSQL with a password over `127.0.0.1`. Ubuntu allows that by default; the default `pg_hba.conf` on AlmaLinux, Rocky and RHEL answers `127.0.0.1` with `ident`, which refuses every password.

Only when that is what stops NimVor's own login, it adds one marked block at the top of the file, keeps a copy as `pg_hba.conf.nimvor-backup`, reloads PostgreSQL and tests the login. If the login still fails, the file is put back.

```ini
# BEGIN NIMVOR (added by NimVor so password logins work over 127.0.0.1; delete these lines to undo)
host    all    all    127.0.0.1/32    scram-sha-256
host    all    all    ::1/128         scram-sha-256
# END NIMVOR
```

To undo it, delete the marked lines and reload PostgreSQL. Find the file with:

```bash
$ sudo -u postgres psql -c 'SHOW hba_file;'
```
MD,
        'related' => [['PostgreSQL', '/services/postgresql']],
        'os' => 'Mainly AlmaLinux, Rocky and RHEL; Ubuntu already allows password logins on 127.0.0.1. PostgreSQL 13 and older use md5 instead of scram-sha-256.',
        'check' => 'The block text and backup file name come from agent/internal/pgmgr/hba.go and the guide; no version given (the CHANGELOG entry sits between 1.3.1 and later releases).',
        'keywords' => 'ident authentication failed pg_hba scram md5',
    ],
    [
        'id' => 'mongodb-authentication',
        'q' => 'How do I install MongoDB and turn on authentication?',
        'a' => <<<'MD'
MongoDB is not in the base operating-system repositories, so installing is two steps on the **MongoDB** page: **Add repository** (MongoDB's signed 8.0 repository), then **Install MongoDB**. Both run as background jobs.

By default MongoDB listens on `127.0.0.1`, port 27017, and a fresh installation accepts local connections without a password. Once you have users, switch authentication on:

:::steps
1. Click **Root password** (or **Configuration → Admin password**) and set the password of the `nimvorAdmin` account. NimVor keeps only the connection string, so store the password safely.
2. Open **Configuration** and click **Enable auth**. MongoDB restarts.
3. From then on every client, your applications included, must authenticate.
:::

NimVor refuses to enable authentication until the admin password is set, and puts the old configuration file back if MongoDB does not restart. Database users have one of the roles **Read & write**, **Read only**, **DB admin** or **Owner**.
MD,
        'related' => [['MongoDB', '/services/mongodb']],
        'keywords' => 'mongod nimvorAdmin mongosh 27017 bindIp authorization',
    ],
    [
        'id' => 'redis-memcached-connection',
        'q' => 'How do my applications connect to Redis and Memcached?',
        'a' => <<<'MD'
Both are meant for the server itself, so applications connect over the loopback address.

- **Redis:** `127.0.0.1`, port 6379 by default. The Databases page shows the address, port and whether a password is set. On a shared server give each website its own Redis user limited to a key prefix, and set `maxmemory` with an eviction policy.
- **Memcached:** `127.0.0.1`, port 11211. Memcached has no password, so NimVor accepts only loopback listen addresses (`127.0.0.1`, `::1`, `localhost`). One Memcached serves all websites, so give each application its own key prefix.

PHP sites also need the matching PHP extension for the PHP version they use. Do not open either port in the firewall.

```bash
$ redis-cli ping
PONG
$ systemctl is-active memcached
active
```
MD,
        'related' => [['Redis', '/services/redis'], ['Memcached', '/services/memcached']],
        'limits' => 'NimVor enforces loopback-only for Memcached; for Redis, loopback is the default and recommendation, and the Redis page shows its bind address.',
        'keywords' => 'cache sessions 6379 11211 object cache NOAUTH',
        'check' => 'Redis loopback-only is the guide\'s advice and the agent connects over 127.0.0.1; NimVor was not shown to block a non-loopback Redis bind.',
    ],
    [
        'id' => 'database-backups',
        'q' => 'Are my databases included in backups?',
        'a' => <<<'MD'
Yes, for MySQL and MariaDB: a website backup includes the databases linked to that website (tick **Databases** when you back up, or in a schedule), encrypted like the rest. A whole-account backup includes the account's databases and database users. To restore, open **Websites → (site) → Backups → Restore**, tick the databases you want (each one replaces its tables) and confirm by typing the domain name.

For a single database use **More → Dump** on the Databases page. PostgreSQL databases have their own backups and schedule on the PostgreSQL page, kept under `/var/backups/nimvor/postgres/`; MongoDB has a **Backups** tab.

> [!WARNING]
> Local backups stay on the same server. Copy them off the machine so a lost disk does not lose them too.
MD,
        'related' => [['Backups', '/features/backups'], ['PostgreSQL', '/services/postgresql']],
        'keywords' => 'dump restore schedule pg_dump mongodump',
    ],
    [
        'id' => 'phpmyadmin-adminer-or-built-in',
        'q' => 'Should I use phpMyAdmin, Adminer or the built-in browser?',
        'a' => <<<'MD'
The **built-in browser** (**Browse** on each database) needs nothing installed. It signs in as an account that can reach only that database, shows tables, rows and structure, runs SQL, and can export and import CSV.

**phpMyAdmin** and **Adminer** are optional third-party tools that an administrator installs from **Databases → Database tools**. NimVor downloads them, checks their checksum, keeps the files read-only and runs them in a PHP-FPM pool and account of their own, on the panel's address. They need the panel to be served over HTTPS by NimVor's own Nginx site (`--public-https`).

- phpMyAdmin: MySQL and MariaDB only, the familiar screens.
- Adminer: one small tool that also opens PostgreSQL databases (it needs the PHP `pgsql` extension).

Pick whichever you like; all three sign in for one database only.
MD,
        'related' => [['phpMyAdmin', '/addons/phpmyadmin'], ['Adminer', '/addons/adminer']],
        'keywords' => 'database tools install dbtools',
    ],
];
