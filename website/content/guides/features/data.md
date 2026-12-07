---
title: Databases and data stores in NimVor
summary: The databases your sites use, with sensible limits. MySQL and MariaDB databases, users and grants, with server settings, connections and logs.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Step-by-step screens and exact option names for this feature are not documented here yet and need to be verified against a live server; Screenshots of this feature's pages are still to be added
related: apps, backups, monitoring
---
The databases your sites use, with sensible limits.

## Overview

This feature groups what NimVor does for **databases and data stores**. Everything below describes what NimVor does today.

## Capabilities

- MySQL and MariaDB databases, users and grants, with server settings, connections and logs
- PostgreSQL: databases, roles and grants kept apart per customer, a table browser, an SQL editor with history, backups with schedules and retention, and remote PostgreSQL servers
- Web database browsers for MySQL, PostgreSQL and MongoDB: an overview with sizes, rows, structure, indexes, constraints and bulk actions, each confined to one customer's database
- MongoDB databases and users
- Redis with per-site users and a key browser, and Memcached with stats and settings

## How it works

:::steps
1. Databases and users are created per customer with grants limited to their own databases.
2. The web browsers (Adminer-style table browsers) are confined to one customer's database and offer structure, indexes, rows and bulk actions.
3. Redis and Memcached are managed with their own settings, statistics and, for Redis, per-site users.
:::

## Where to find it

In the panel: **Databases, PostgreSQL, MongoDB, Redis and Memcached**.

![The Databases page (NimVor panel, version 2.16.1)](/assets/docs/panel-databases.jpg)

## Benefits

- Customers can not see each other's data
- Browse and edit data without installing a tool
- Backups with schedules and retention for PostgreSQL

## Configuration options

- MySQL, MariaDB, PostgreSQL and MongoDB
- Remote PostgreSQL servers
- Redis users and key browser
- Memcached settings

## Who it is for

- Applications with databases
- Customers who manage their own data

## Frequently asked questions

:::faq
### Which databases?
MySQL or MariaDB, PostgreSQL, MongoDB, Redis and Memcached.

### Can customers see each other's data?
No. Databases, roles and keys are kept apart per customer.

:::
