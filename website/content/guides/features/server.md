---
title: Server management in NimVor
summary: Look after the machine itself. A setup wizard that shows what is done and what is left, by server profile.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Step-by-step screens and exact option names for this feature are not documented here yet and need to be verified against a live server; Screenshots of this feature's pages are still to be added
related: dashboard, security, hosting
---
Look after the machine itself.

## Overview

This feature groups what NimVor does for **server management**. Everything below describes what NimVor does today.

## Capabilities

- A setup wizard that shows what is done and what is left, by server profile
- Components: what each part (web, PHP, email, DNS, FTP, caches, security) needs, and what is installed
- Remove an installed service (MongoDB, PostgreSQL, MariaDB, Redis, Memcached, FTP, BIND, Tomcat, ClamAV, Fail2ban) after a plan: its data stays on disk, a server that holds databases needs an accepted backup warning and a typed confirmation, and nothing else is removed with it
- Start, stop and restart services; install and update server software; host name, time, updates and reboot
- Nginx state, config test and tuning; the FTP server and its settings; Linux system accounts
- Node.js and Python runtimes for website workers, cron jobs and background workers, and FFmpeg for media
- Several servers managed from one panel, with remote agents over pinned TLS

## How it works

:::steps
1. The setup wizard shows what is done and what is left for your server profile.
2. Components are installed, started and updated through named actions; the panel never runs shell commands itself.
3. Remote servers are managed through an agent over pinned TLS 1.3.
4. A service can be removed again: the page lists what goes and what the server holds, the packages are removed but never purged, and the services that were running are started again if the removal fails.
:::

## Where to find it

In the panel: **Server**.

![The Server page (NimVor panel, version 2.16.1)](/assets/docs/panel-overview.jpg)

## Benefits

- See exactly what a server needs
- Manage several servers from one panel
- Services and updates in one place

## Configuration options

- Server profile
- Components to install and remove
- Node.js and Python runtimes
- Remote servers

## Who it is for

- Administrators running one or many servers

## Frequently asked questions

:::faq
### Can I remove an installed service?
Yes, after a plan; its data stays on disk and nothing else is removed with it.

### Is there a command line?
Yes: `sudo nimvor update`, `doctor`, `url` and more.

:::
