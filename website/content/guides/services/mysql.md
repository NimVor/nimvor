---
title: MySQL with NimVor
summary: What changes when your server runs MySQL instead of MariaDB: package names, configuration drop-in, logs and the one set of pages that manages both.
updated: 2.16.1
applies: MySQL where your distribution ships it · Ubuntu, Debian · AlmaLinux, Rocky Linux and RHEL 9
status: verified
related: mariadb, postgresql, redis
---
NimVor manages the MySQL-compatible server your operating system provides. Where that is MySQL rather than MariaDB, the same panel pages work unchanged: **Databases**, the built-in table browser, phpMyAdmin and Adminer sign-in, per-website databases and backups. The full task-by-task guide is the [MariaDB and MySQL guide](/services/mariadb); this page lists only what differs for MySQL.

## What is the same

- Create databases and users, change passwords and browse data on **Databases**.
- Open phpMyAdmin or Adminer with one click ([phpMyAdmin](/addons/phpmyadmin), [Adminer](/addons/adminer)).
- Website backups include the databases, encrypted ([Backups](/features/backups)).
- The application installer creates a database for the applications that need one ([applications](/apps)).

## What differs

| | MySQL | MariaDB |
|---|---|---|
| Package (Ubuntu, Debian) | `mysql-server` | `mariadb-server` |
| NimVor's configuration drop-in | `/etc/mysql/mysql.conf.d/zz-nimvor.cnf` | `/etc/mysql/mariadb.conf.d/zz-nimvor.cnf` |
| Error log (Ubuntu, Debian) | `/var/log/mysql/error.log` | `/var/log/mysql/error.log` |
| Service name | `mysql.service` | `mariadb.service` |

```bash
$ sudo apt install mysql-server
$ systemctl status mysql --no-pager
$ sudo mysql -e "SELECT VERSION();"
```

> [!NOTE]
> NimVor shows the server's own name and version on **Databases → Server**, so you can always see which one runs.

## Authentication

Applications connect with a user and password over `localhost`. NimVor creates the users it manages with a password you set. If an old client library cannot use the server's default authentication plugin, create the user with the plugin the library supports from the SQL box of the table browser, rather than weakening the server's settings.

## Troubleshooting

:::faq
### An application says "The server requested authentication method unknown to the client"
The client library is older than the server's default authentication plugin. Update the library, or create that one user with a compatible plugin.

### I cannot find the configuration file
NimVor's changes live in its own `zz-nimvor.cnf` drop-in, read after the main configuration. The main files are under `/etc/mysql/`.

### Which guide has the browser, CSV and structure tools?
The [MariaDB and MySQL guide](/services/mariadb): the same pages manage both servers.
:::

## Frequently asked questions

:::faq
### Can I switch from MySQL to MariaDB or back with NimVor?
NimVor does not convert one server into the other. Dump the databases (see [Backups](/features/backups)), install the other server and restore. Test the application on the new server first.

### Does the application installer work with MySQL?
Yes. It creates the database and user on whichever server is installed.

### Where do I see the server's version?
**Databases → Server** shows the server's name and version.
:::
