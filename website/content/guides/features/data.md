---
title: Databases and data stores in NimVor
summary: Where to create and manage MySQL or MariaDB, PostgreSQL, MongoDB, Redis and Memcached from the panel, how databases and users are tied to websites and customers, and which built-in browsers and tools to use.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Menu paths, page titles, form labels, the MariaDB or MySQL port and the Memcached and PostgreSQL install prompts were checked against the panel views; the PostgreSQL backup schedule options, remote PostgreSQL servers and the MongoDB tabs were only listed, not opened one by one; The per-service guides carry the file paths and service names
related: apps, backups, monitoring, mariadb, postgresql, mongodb, redis, memcached
---
This page is the map. It tells you which page of the panel handles which data store, how they connect to your websites, and where the details live. Each store has its own deeper guide: [MariaDB](/services/mariadb), [MySQL](/services/mysql), [PostgreSQL](/services/postgresql), [MongoDB](/services/mongodb), [Redis](/services/redis) and [Memcached](/services/memcached).

## Overview

| Store | Panel page | Typical use |
|---|---|---|
| MySQL or MariaDB | **Hosting → Databases** | Most PHP applications, including WordPress |
| PostgreSQL | **Hosting → PostgreSQL** | Applications that need PostgreSQL |
| MongoDB | **Server → MongoDB**, and **MongoDB** in a website's menu | Document databases |
| Redis | **Hosting → Redis** | Cache, sessions and queues |
| Memcached | **Hosting → Memcached** | Simple object cache |

Databases belong to a customer. A customer sees only their own databases and users, and an administrator sees all of them.

## MySQL and MariaDB

Open **Hosting → Databases** (subtitle *MySQL / MariaDB*). The page has two tabs, **Databases** and **Users**. It shows the host (`localhost` on this server), the port `3306` for remote connections, and a reminder to use the database name, user and password in your application's settings, for example in `wp-config.php` or `.env`.

:::steps
1. Press **Add database**. Enter the **Database name** (up to 48 characters) and optionally choose the **Website** it belongs to.
2. Leave **Create a user with full access** ticked to get a user for it at once. Tick **Keep the password (encrypted) so it can be shown again** if you want the panel to remember it.
3. Press **Create database**. The password is shown once.
4. For another user, use **Add user** (user name up to 24 characters, then **Create user**) and, for remote access, the **Connect from** choice: **This server only**, **A specific IP address or network**, or **Any host (%)**.
:::

![The Databases page (NimVor panel)](/assets/docs/panel-databases.jpg)

In the list, **Browse** opens NimVor's built-in browser (tables, rows, structure and a SQL console, signed in with an account that can reach that one database only). The **Status** column shows whether the database is OK or missing on the server. A section **Other databases on this server** lists databases that NimVor did not create; they are left untouched, and **Import** brings them under management.

Administrators also have **Database server**, **Database server settings**, **Database connections**, **Database logs** and **Database tools** (under the Databases menu). **Database tools** is where phpMyAdmin and Adminer can be installed (needs the panel served over HTTPS by NimVor's Nginx site, installer option `--public-https`); see [phpMyAdmin](/addons/phpmyadmin) and [Adminer](/addons/adminer).

A website's own page has **Databases**, which shows the same lists limited to that site.

## PostgreSQL

Open **Hosting → PostgreSQL**. If it is not installed, an administrator presses **Install PostgreSQL**. NimVor installs it from the operating system's packages, starts it, and creates one management role that can create databases and users but is not a superuser; no existing database is touched. The page then manages databases, users (roles) and grants, with a table browser, a SQL page, **Health** and **PostgreSQL backups**. Remote PostgreSQL servers can be added.

## MongoDB

**Server → MongoDB** has the tabs Databases, Users, Backups, Configuration and Log, for administrators. A website's menu has a **MongoDB** entry to create and drop databases for that site.

## Redis

**Hosting → Redis** (*In-memory cache and queue server*) has the tabs **Overview**, **Website users**, **Security** and **Danger zone**. If Redis is missing, the page says to install `redis-server` (Ubuntu), `redis` (RHEL 9) or `valkey` (RHEL 10) from **Packages**. A **website user** can only read and write keys that start with its prefix and cannot run administrative commands, which keeps websites apart on a shared Redis. **Browse keys** opens the key browser.

![The Redis page when Redis is not installed yet (NimVor panel)](/assets/docs/panel-redis.jpg)

## Memcached

**Hosting → Memcached** (*Distributed memory object cache*) shows status, memory used, items, hit ratio, evictions and connections. **Install Memcached** is offered if it is missing; the package listens on `127.0.0.1` only, and PHP websites also need the `memcached` PHP extension. **Settings** has **Memory (MB)**, **Max. connections** and **Listen addresses**. Memcached has no password, so it must never be reachable from the network. **Flush** removes every item after you type `flush`.

## Troubleshooting

:::faq
### The Databases page says the server could not be queried
The panel could not reach MariaDB or MySQL as root over its socket. Check that the service is running on **Server → Services** and read **Database logs**.

### My application cannot connect
Use the database name, user and password shown when you created them, host `localhost` for applications on this server, and for remote connections the server's address on port 3306 with a user whose **Connect from** allows your address.

### A database shows as "Missing"
NimVor has a record of the database, but it was not found on the database server. Check **Database logs** and ask your administrator before creating it again.
:::

## Frequently asked questions

:::faq
### Which databases are supported?
MySQL or MariaDB, PostgreSQL, MongoDB, Redis and Memcached.

### Can customers see each other's data?
No. Databases and users belong to a customer, and the Redis website users are limited to their own key prefix.

### Do I have to install phpMyAdmin?
No. **Browse** opens a built-in browser that needs nothing installed. phpMyAdmin and Adminer are optional.

### Are databases included in backups?
See [Backups](/features/backups).
:::
