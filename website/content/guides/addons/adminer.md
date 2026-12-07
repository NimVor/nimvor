---
title: Adminer add-on for NimVor
summary: One light database browser for MySQL, MariaDB and PostgreSQL. Adminer is a single-file database tool: tables, rows, SQL queries, import and export, for several database systems.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Command-line examples and file locations for this add-on are not documented here yet and need to be verified against a live server; Screenshots of this add-on's pages are still to be added
related: phpmyadmin
---
Adminer is a single-file database tool: tables, rows, SQL queries, import and export, for several database systems.

## Purpose and benefits

It is small, quick to open and the way NimVor offers a browser for PostgreSQL.

## How it integrates with NimVor

NimVor installs it beside the panel and signs you in with a one-time link, like phpMyAdmin. The raw adminer.php file, which would accept any database server, is refused on both web servers; only the guarded entry point works.

## What it adds

- MySQL, MariaDB and PostgreSQL in one tool
- One-click sign-in for the chosen database
- The unguarded adminer.php is refused
- Works with Nginx and Apache

![The Databases page (NimVor panel, version 2.16.1)](/assets/docs/panel-databases.jpg)

## Requirements and installation

The release NimVor's installer downloads and verifies. It is installed or switched on from the NimVor panel, as the steps below show; nothing is installed until an administrator asks for it.

## How to use it

:::steps
1. Open Databases and choose Adminer for a database.
2. NimVor signs you in for that database only.
3. Browse tables, run SQL, import or export.
:::

## Who it is for

- PostgreSQL users
- Anyone who wants a small, quick tool

## Compatibility

- Handles PostgreSQL
- Very small

**Limits**

- Fewer features than phpMyAdmin for MySQL

## Frequently asked questions

:::faq
### Can it connect to any server?
No. The sign-in is limited to the local database of that customer, and the raw file that could connect elsewhere is blocked.

:::
