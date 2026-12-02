---
title: Open a PostgreSQL database in Adminer
slug: open-a-postgresql-database-in-adminer
excerpt: Sign in to one PostgreSQL database from the panel, with a temporary role that can reach only that database.
date: 2026-12-02
---
The PostgreSQL page already has a table browser, an SQL editor and backups. For people who prefer Adminer, a database's row now also has an **Open Adminer** button.

## Step 1: Make sure Adminer can talk to PostgreSQL

![The PostgreSQL page of the NimVor panel (PostgreSQL is not installed on this demonstration server, so its Install button shows) (NimVor panel)](/assets/blog/open-a-postgresql-database-in-adminer/01.jpg)

Adminer runs in PHP, so the PHP version it uses needs the PostgreSQL extension: *PHP → version → Extensions → PostgreSQL (pgsql, PDO)*. The *Database tools* page says whether it is there and what to do, and the button only appears when it is.

## Step 2: Open it

Click **Open Adminer** next to *Browse*, *SQL* and *Backups*. Adminer opens in a new tab, already signed in to that database.

## Step 3: What the sign-in is allowed to do

Each sign-in uses a role created for that database, with a fresh random password that expires after two hours. The role can connect to that one database only and acts as the database's owner inside it. It cannot become another role, create roles, run server programs or read server files. It is refused for maintenance databases and for owners with administrative or server-access rights. These roles are hidden from the role lists, and the scheduler locks expired ones and ends their sessions.

## Step 4: MySQL and MariaDB

phpMyAdmin still opens MySQL and MariaDB databases, and that sign-in is unchanged.
