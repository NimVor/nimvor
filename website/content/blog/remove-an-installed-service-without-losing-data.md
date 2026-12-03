---
title: Remove an installed service without losing data
slug: remove-an-installed-service-without-losing-data
excerpt: Take MongoDB, PostgreSQL, MariaDB, Redis and other services off the server, see the plan first, and keep the data on disk.
date: 2026-12-03
---
Components you installed from the panel can now be removed from it as well. Removing a database server is serious, so NimVor shows the plan first, keeps the data, and asks for more than a click when the server holds databases.

## Step 1: Find Remove

![A component card with its Remove link (NimVor panel)](/assets/blog/remove-an-installed-service-without-losing-data/01.jpg)

Open Server, Components. Each installed service that can be removed has a *Remove…* link: MongoDB, PostgreSQL, MariaDB, Redis, Memcached, the FTP server, the DNS server (BIND), Tomcat, the malware scanner (ClamAV) and Fail2ban. The MongoDB, PostgreSQL and Web Server pages have the same link. The web server, PHP, email and the firewall are not removed from here; they have their own pages.

## Step 2: Read the plan

![The plan for removing MariaDB (NimVor panel)](/assets/blog/remove-an-installed-service-without-losing-data/02.jpg)

The page lists what will happen before anything does:

- the services that will be stopped and not started at boot;
- the packages that will be removed (for MongoDB and PostgreSQL, every package of the server, but not the client tools);
- the databases the server holds, read from the server itself;
- the data and configuration paths that stay on disk, such as `/var/lib/postgresql` or `/var/lib/mongodb`.

## Step 3: Confirm

![A server with no databases needs only the typed name (NimVor panel)](/assets/blog/remove-an-installed-service-without-losing-data/03.jpg)

Type the component's name to confirm. If the server holds databases, or NimVor could not ask it what it holds, you must also tick that you have a backup and accept that the data stays on disk but nothing can use it. Take a backup first. The agent checks both the typed name and the box itself, so the page cannot skip them.

## What removal does

- Stops and disables the service, then removes the packages. They are removed, never purged, so the data and the configuration stay.
- If other packages need the ones being removed, nothing is removed and they are named.
- If the removal fails, the services that were running are started again.
- NimVor forgets its saved connection to MongoDB or PostgreSQL. Installing again creates a new one.

## Installing again

Installing the service again finds the data that stayed. This was tried on a real server with PostgreSQL: after removal the cluster was still on disk, and after reinstalling and adopting it, NimVor managed it again. Delete the data directories yourself only when you are sure they are not needed.
