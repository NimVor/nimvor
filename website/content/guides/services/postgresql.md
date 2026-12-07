---
title: PostgreSQL with NimVor
summary: Install or adopt PostgreSQL, create databases and users with access levels, browse tables, run SQL, schedule backups and register remote servers.
updated: 2.16.1
applies: PostgreSQL as provided by Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: verified
related: mysql, mariadb, redis, adminer
---
PostgreSQL is a relational database that many applications prefer for its standards support and rich SQL. NimVor installs it from your operating system's packages (or takes over a server you already have), creates databases and users for your customers, and gives you a table browser, a SQL editor, backups with schedules, and a health page.

## Overview

| Task | Where in the panel |
|---|---|
| Install or adopt the server, start, stop, restart, reload | **PostgreSQL** (administrators with the server permission) |
| Add databases and users, set who may do what | **PostgreSQL** |
| Browse tables, edit rows, change structure | The table icon of a database |
| Run SQL | The terminal icon, or the **SQL** tab |
| Backups and their schedule | The cloud icon of a database |
| Connections, sizes, long statements | **PostgreSQL → Health** |
| Servers that run elsewhere | **PostgreSQL → PostgreSQL servers → Register a server** |

![The Databases page (NimVor panel)](/assets/docs/panel-databases.jpg)

> [!NOTE]
> The screenshot shows the Databases page for MariaDB. The PostgreSQL page uses the same style, with its own lists of databases, users and servers.

## How NimVor integrates it

PostgreSQL has its own page, **PostgreSQL** in the **Hosting** section of the menu. It is separate from the MariaDB page: the two do not share databases or users.

The panel never connects to PostgreSQL itself. The agent does, over `127.0.0.1` on port 5432, as a management role called `nimvor_admin`. That role can create databases and users but is **not** a superuser. Its password is generated, kept in `/etc/nimvor/pg-admin.json` (readable by root only) and never shown in the panel or the logs.

Customers' statements never run as the management role. The table browser, SQL editor and backups connect as the database's own query account acting as its owner, so they can do no more than the owner could.

Every name NimVor creates must match `^[a-z_][a-z0-9_]{0,62}$`. For customers, names start with a prefix taken from their account name (for example `alice_shop`), because PostgreSQL's user names are shared by the whole server. Administrators see no prefix.

## Install or adopt

Open **PostgreSQL**. What you see depends on the state of the server:

:::steps
1. **Not installed:** click **Install PostgreSQL** and confirm. A background job installs the packages, starts and enables `postgresql.service`, and creates the management role. No existing database is touched.
2. **Installed, not yet managed:** the page says "NimVor does not manage this PostgreSQL server yet". Click **Adopt this server**. NimVor creates only the `nimvor_admin` role, through the operating-system account `postgres`.
3. Optionally tick the hardening box on the adopt form. It stops database users from connecting to the `postgres` and `template1` databases. Leave it off if other applications rely on that.
:::

PostgreSQL does not appear on the **Components** page; install and removal are done from its own page (the **Remove…** button leads to the planned, confirmed removal).

:::tabs
== Ubuntu and Debian
```bash
$ sudo apt install postgresql
$ systemctl status postgresql --no-pager
```
== AlmaLinux, Rocky, RHEL
```bash
$ sudo dnf install postgresql-server
$ sudo postgresql-setup --initdb
$ sudo systemctl enable --now postgresql
```
:::

NimVor runs these same steps when you click **Install PostgreSQL**. On the RHEL family it also initialises the cluster with `postgresql-setup --initdb`.

## Password logins over 127.0.0.1 (pg_hba.conf)

NimVor and the database users for your websites log in with a password over `127.0.0.1`. Debian and Ubuntu allow this out of the box. The RHEL family's default `pg_hba.conf` uses `ident` for `127.0.0.1`, which refuses every password.

When, and only when, that is what stops NimVor's own login, NimVor puts one marked block at the top of `pg_hba.conf`, keeps a copy of the file as it was (`pg_hba.conf.nimvor-backup` beside it), reloads PostgreSQL and tests the login. If the login still fails, the file is put back exactly as it was.

```ini
# file: pg_hba.conf
# BEGIN NIMVOR (added by NimVor so password logins work over 127.0.0.1; delete these lines to undo)
host    all    all    127.0.0.1/32    scram-sha-256
host    all    all    ::1/128         scram-sha-256
# END NIMVOR
```

On PostgreSQL 13 and older the method is `md5`. To undo the change, delete the marked lines and reload. To find where your server keeps its files, ask it:

```bash
$ sudo -u postgres psql -c 'SHOW hba_file;'
$ sudo -u postgres psql -c 'SHOW config_file;'
```

## Create a database and a user

![The PostgreSQL page with the server running: databases, database users and registered servers (NimVor panel, version 2.16.1)](/assets/docs/panel-postgres.jpg)

:::steps
1. Click **Add database**. Type the name; for customers the account prefix is shown in front of it.
2. Choose the **Owner**: "A new database user with the same name" (a generated password is shown once, so copy it) or an existing user.
3. Optionally pick a **Website** to link it to, then click **Create**.
4. To add a user separately, click **Add user**. The password is generated and shown once. The user can do nothing until you give it access to a database.
5. To give access, click the person icon on the database row, choose the **Database user** and what it **May** do, then **Save**.
:::

New databases use the UTF8 encoding by default. A new database can only be entered by its owner and by users you grant: PUBLIC loses `CONNECT` on it and the rights on its `public` schema.

Access levels apply to tables that exist and to the ones created later:

| Level (as shown) | Read | Write | Create tables |
|---|---|---|---|
| Read only | yes | no | no |
| Read and write | yes | yes | no |
| Full access (also creates tables) | yes | yes | yes |
| Nothing (remove access) | no | no | no |

The owner always has full access. A user that still owns a database cannot be deleted. Deleting a database ends the connections to it first and cannot be undone.

Connect your application to `127.0.0.1` on port 5432 with the user name, password and database name. PHP applications also need the PHP `pgsql` extension (listed as "PostgreSQL (pgsql, PDO)") for the PHP version the site uses.

## Browse tables and run SQL

The table icon opens the browser: a table list on the left with a filter, and tabs **Overview**, **Objects**, **Routines**, **Sequences**, **Browse**, **Structure**, **Insert** and **SQL**.

- **Browse** pages through rows (25, 50, 100 or 250 per page), searches all columns, filters and sorts. **Export CSV** exports the filtered table (up to 50,000 rows). Rows can be edited in place when the table has a primary key or a usable unique key; views and tables without one are browse-only.
- **SQL** has syntax highlighting, completion from your table names, **Format**, **Explain** and **Explain analyze** (which really runs the statement), **Cancel**, a row limit (100, 500 or 1,000) and a time limit (5, 15, 30 or 60 seconds). Results page and can be exported as CSV.
- **Read only** mode is the default and is enforced by PostgreSQL privileges. **Read and write** runs as the database owner and is available to people who may manage databases.
- The history keeps the shape of each statement, never its values.

If Adminer is installed and its PHP version has the `pgsql` extension, a button on the database row opens Adminer signed in to that one database. It is not offered for databases on registered remote servers.

## Backups

The cloud icon of a database opens its backups.

:::steps
1. Click **Back up now**. NimVor runs `pg_dump` in custom format.
2. To restore, click **Restore** on a backup. The checksum is verified and a safety backup of the current state is taken first, so a wrong restore can be undone.
3. For automatic backups, set **How often** (every day or every Sunday), **At (UTC)** and **Keep the newest**, then **Save**. **Turn off** removes the schedule.
:::

Archives are named `<timestamp>_<database>.dump`, each with a `.sha256` file, and live under `/var/backups/nimvor/postgres/` unless the agent's backup folder was changed. Backups of a registered remote server go to their own `remote-…` sub-folder. Scheduled backups run from the panel's scheduler pass.

> [!WARNING]
> Backups stay on the same server. Copy the backup folder off the machine so that losing the disk does not lose the backups.

## Remote PostgreSQL servers

Administrators can register a server that runs elsewhere: **PostgreSQL → PostgreSQL servers → Register a server**. Enter a name, host, port, the management user and password, the encryption mode and, if needed, the CA certificate.

- The management user needs `CREATEDB` and `CREATEROLE` and must not be a superuser.
- The connection must be encrypted. The modes are **Encrypted**, **Encrypted, certificate checked against the CA** and **Encrypted, certificate and host name checked** (the default).
- NimVor tests the connection first and saves nothing if it fails. The password is stored encrypted and never shown again.
- Allow this machine's address in the remote server's `pg_hba.conf` and firewall.

When adding a database or user, administrators then pick the server. Browser, SQL, backups and Health follow the database to its server.

## Where the files are

| What | Ubuntu and Debian | AlmaLinux, Rocky, RHEL |
|---|---|---|
| Service | `postgresql.service` | `postgresql.service` |
| Configuration | under `/etc/postgresql/` | in the data directory under `/var/lib/pgsql/` |
| Data | under `/var/lib/postgresql/` | under `/var/lib/pgsql/` |
| NimVor's credentials | `/etc/nimvor/pg-admin.json` | `/etc/nimvor/pg-admin.json` |
| Backups | `/var/backups/nimvor/postgres/` | `/var/backups/nimvor/postgres/` |

The exact files of a given server come from `SHOW config_file;` and `SHOW hba_file;`.

## Service management and logs

The **PostgreSQL** page has **Start**, **Restart**, **Reload** and **Stop** buttons for the service (restart and stop ask first because connections are dropped). The **Health** button shows the version, uptime, connections against the limit, each database's size, commits, rollbacks, cache hits, deadlocks, lock waits and statements running over 30 seconds (only the kind of statement is shown, never its text).

```bash
$ systemctl status postgresql --no-pager
$ journalctl -u postgresql -n 50 --no-pager
$ pg_isready -h 127.0.0.1 -p 5432
```

## Security

- Leave PostgreSQL on loopback unless you really need remote access, and then restrict it in `pg_hba.conf` and the [firewall](/services/firewall).
- Give each application its own user and the lowest access level it needs.
- Never use the `postgres` superuser for a website.
- Removing PostgreSQL keeps its data on disk; take a backup first. A server that holds databases needs an accepted backup warning and a typed confirmation.

## Troubleshooting

:::faq
### "Ident authentication failed" or a password refused on RHEL, AlmaLinux or Rocky
This is the default `pg_hba.conf` using `ident` for `127.0.0.1`. NimVor repairs it for its own login. If an application's login is refused after you edited `pg_hba.conf` by hand, check that your rules come in the right order and reload PostgreSQL.

### The page says PostgreSQL is installed but not running
Press **Start** on the page, or read `journalctl -u postgresql` for the reason.

### The page says PostgreSQL did not answer NimVor
The lists then show NimVor's records and sizes are missing. Check that the service runs and that `pg_isready -h 127.0.0.1` says it accepts connections.

### A user cannot be deleted
It still owns a database. Delete the database or choose another owner first.

### Adminer does not open PostgreSQL
Enable the "PostgreSQL (pgsql, PDO)" extension for Adminer's PHP version. The button only appears when it can work.

### A remote server is refused
Check the encryption mode, the CA certificate, that the management user has CREATEDB and CREATEROLE but is not a superuser, and that the remote server allows this machine.
:::

## Frequently asked questions

:::faq
### Can I use PostgreSQL and MariaDB together?
Yes. They have separate pages and separate databases and users.

### Can I browse PostgreSQL in the panel?
Yes, with the table browser, the SQL editor and, where available, Adminer.

### Are backups included?
Yes, per database, on demand or on a schedule with a retention count.

### Does adopting an existing server change my databases?
No. It creates one role, `nimvor_admin`, and changes no existing database or user. Other databases on the server are listed as "not managed by NimVor, left untouched".
:::
