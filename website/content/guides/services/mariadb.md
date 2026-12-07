---
title: MariaDB and MySQL with NimVor
summary: Create databases and users, browse and edit data in the browser, tune the server with NimVor's own drop-in, and find the files and logs.
updated: 2.16.1
applies: MariaDB or MySQL as provided by Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: verified
related: mysql, postgresql, redis, phpmyadmin, adminer
---
NimVor manages the MySQL-compatible server your operating system provides: MariaDB on most systems, MySQL where that is what the distribution ships. The panel creates databases and users for you, browses and edits their data, and shows the server's health. This guide covers the everyday tasks and where things are.

## Overview

| Task | Where in the panel |
|---|---|
| See databases, sizes, users and grants | **Databases** |
| Create a database or user, change a password | **Databases**, or **Websites → (site) → Databases** |
| Browse tables, edit rows, run SQL | **Databases → Browse** (the built-in browser) |
| Open phpMyAdmin or Adminer | The tool buttons on **Databases** |
| Server status, connections, settings, logs | **Databases → Server** |

![The Databases page (NimVor panel)](/assets/docs/panel-databases.jpg)

## Install and enable

The web, full and minimal setup profiles install MariaDB. You can also install it from **Server → Components**. On a desktop or laptop, no profile is applied; use Components.

:::tabs
== Ubuntu and Debian
```bash
$ sudo apt install mariadb-server
$ systemctl is-active mariadb
active
```
== AlmaLinux, Rocky, RHEL
```bash
$ sudo dnf install mariadb-server
$ systemctl is-active mariadb
active
```
:::

## Create a database and a user

:::steps
1. Open **Websites → (site) → Databases** (or **Databases**).
2. Create the database. NimVor creates it with the `utf8mb4` character set.
3. Create a user and give it that database. Copy the password now; you can change it later.
4. Put the database name, user and password into the application's configuration, with the host `localhost`.
:::

Applications installed with the application installer get their database created for you; the credentials appear under **Databases**.

```sql
SHOW DATABASES;
SELECT user, host FROM mysql.user;
```

```bash
$ sudo mysql -e "SHOW DATABASES;"
```

> [!NOTE]
> Dropping a database requires you to confirm it by typing its name, so a stray click cannot remove data.

## Browse and edit data

The built-in browser works without phpMyAdmin. It runs as a browser account that can reach **only** the database you opened, so one customer's browser cannot reach another's data.

- **Tables and views** with sizes, and each table's columns, indexes and `CREATE` statement.
- **Rows** with sorting and filtering; open one row to edit it, insert a row, or delete rows by key (in one transaction).
- **Run SQL** (one or more statements) as that browser account.
- **Change structure** from structured input: create, rename, truncate, drop, optimize, analyze, check and repair tables; add, change or drop columns, indexes and foreign keys. A **dry run** shows the SQL first.
- **CSV export** of a table (filtered or searched) and **CSV import** in one transaction: all rows or none.
- **Bulk actions** on up to 50 tables or views at once.

For phpMyAdmin and Adminer, see [phpMyAdmin](/addons/phpmyadmin) and [Adminer](/addons/adminer). They sign you in with one click for the chosen database.

## Server settings and tuning

Open **Databases → Server**. It shows the server's connections, the InnoDB buffer pool use, open tables, traffic counters, the data directory, the socket and port, and whether it listens on the network.

NimVor changes a fixed list of settings through its **own drop-in file**, read after the main configuration so it wins, and tests the result:

| System | NimVor's drop-in |
|---|---|
| Ubuntu and Debian (MariaDB) | `/etc/mysql/mariadb.conf.d/zz-nimvor.cnf` |
| Ubuntu and Debian (MySQL) | `/etc/mysql/mysql.conf.d/zz-nimvor.cnf` |

On the RHEL family the main files are `/etc/my.cnf` and `/etc/my.cnf.d/mariadb-server.cnf`. Do not edit NimVor's drop-in by hand.

> [!WARNING]
> Websites on the server connect to `localhost`. Do not make the server listen on a public address unless you also restrict it in the [firewall](/services/firewall); NimVor's server page shows whether it listens on the network.

## Files, service and logs

| What | Path or command |
|---|---|
| Data directory | `/var/lib/mysql` |
| Error log (Ubuntu, Debian) | `/var/log/mysql/error.log` |
| Error log (RHEL family) | `/var/log/mariadb/mariadb.log` |
| Service | `mariadb.service` (or `mysql.service`) |

```bash
$ systemctl status mariadb --no-pager
$ sudo journalctl -u mariadb --since "10 minutes ago"
$ sudo tail -f /var/log/mysql/error.log
```

**Databases → Server → Logs** shows the error log in the panel, with a reopen-logs action.

## Backups

Website backups include the site's databases, encrypted. Restore from **Websites → (site) → Backups**. See [Backups](/features/backups). For a quick manual dump:

```bash
$ sudo mysqldump --single-transaction example_db | gzip > example_db.sql.gz
```

## Security and optimisation

- Give each application its **own database and user**, never the administrator account.
- Use long generated passwords and change them from **Databases** when someone leaves.
- Keep the server on `localhost`; use the SSH tunnel or phpMyAdmin through the panel for remote work.
- Watch the buffer pool use on the **Server** tab; raise `innodb_buffer_pool_size` only as far as memory allows.
- Back up before a major version upgrade of the server.

## Troubleshooting

:::faq
### "Access denied for user"
The user or password in the application's configuration is wrong, or the user has no grant on that database. Check **Databases** for the user's grants; change the password there and update the application.

### "Can't connect to local MySQL server through socket"
The server is not running. `systemctl status mariadb` and the error log say why; a full disk is a common cause (check **Server → Disk**).

### "Too many connections"
An application opens more connections than the server allows. **Databases → Server** shows the current connections; raise the limit in NimVor's settings or fix the application.

### A table is marked as crashed
Use the **Check** and **Repair** actions in the browser's table menu, or restore from a backup.

### The server will not start after a change
NimVor tests its drop-in before keeping it. If you added a file of your own to the server's include directory, remove it and start again.
:::

## Frequently asked questions

:::faq
### MariaDB or MySQL?
Whichever your distribution provides; NimVor manages both the same way.

### Can customers see each other's databases?
No. Databases and users are kept apart per customer, and the built-in browser reaches only the database it was opened for.

### Where do I find an application's database credentials?
Under **Websites → (site) → Databases**, or in the application's own configuration file.

### Can I remove the server?
Yes, from **Server → Components**, after a plan and a typed confirmation. A server that holds databases needs an accepted backup warning, and the data stays on disk.
:::
