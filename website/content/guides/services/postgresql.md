---
title: PostgreSQL with NimVor
summary: Databases and roles kept apart per customer. PostgreSQL is managed for sites and applications that need it.
updated: 2.16.1
applies: Ubuntu 22.04/24.04, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Configuration file locations, command-line examples and log paths are not documented here yet and need to be verified against a live server before they are added; Screenshots of this component's pages are still to be added
related: mysql, redis
---
PostgreSQL is managed for sites and applications that need it.

## Overview

Several applications and many developers prefer it for its features and standards support.

## How NimVor integrates it

Databases, roles and grants are kept apart per customer; the panel has a table browser, an SQL editor with history, backups with schedules and retention, and support for remote PostgreSQL servers.

## What you can do

- Databases, roles and grants per customer
- Table browser and SQL editor with history
- Backups with schedules and retention
- Remote PostgreSQL servers

![The Databases page (NimVor panel, version 2.16.1)](/assets/docs/panel-databases.jpg)

## How it works

:::steps
1. Install it from Components.
2. Create databases and roles per customer.
3. Open them in Adminer, with a table browser and SQL editor.
:::

## Installation and enablement

Open **Server → Components** to see whether it is installed and running, and to install it. The web, full and minimal setup profiles install the components their profile needs; on a desktop or laptop no profile is applied. Installation runs as a background job whose log you can follow, and the installer checks that nothing the desktop or the server stands on is removed or replaced.

## Supported versions

The version your operating system's packages provide. The SQL editor and table tools adapt to the server's version and tell you when a feature needs a newer one (for example identity columns need PostgreSQL 10, REINDEX CONCURRENTLY 12).

## Management and monitoring

Start, stop, restart and enable at boot from **Server → Services**. The **Components** page shows the state of what is installed, and **Server → Logs** has the system logs with a live tail. Removing it is a planned, confirmed step that keeps its data on disk.

## Who it is for

- Applications that need PostgreSQL
- Analytics and data projects

## Advantages and things to know

**Advantages**

- Rich SQL features
- Backups built into the panel

**Things to know**

- Fewer shared-hosting applications support it than MySQL

## Frequently asked questions

:::faq
### Can I browse PostgreSQL in the panel?
Yes, with a table browser, an SQL editor with history and Adminer.

### Are backups included?
Yes, with schedules and retention.

:::
