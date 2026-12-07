---
title: phpMyAdmin add-on for NimVor
summary: Browse and edit MySQL and MariaDB databases in the browser. phpMyAdmin is the best-known web interface for MySQL and MariaDB: tables, rows, queries, import and export.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Command-line examples and file locations for this add-on are not documented here yet and need to be verified against a live server; Screenshots of this add-on's pages are still to be added
related: adminer, wordpress-toolkit
---
phpMyAdmin is the best-known web interface for MySQL and MariaDB: tables, rows, queries, import and export.

## Purpose and benefits

Some tasks are quicker in a table browser than on the command line, and many people already know it.

## How it integrates with NimVor

It is installed under the panel's own HTTPS address and signs you in with a one-time link for the chosen database, so the database password is never typed or stored in the browser. It works on Nginx and on Apache.

## What it adds

- One-click sign-in from the Databases page
- Served only over the panel's HTTPS address
- Installed by the web and full setup profiles
- Works with Nginx and Apache

![The Databases page (NimVor panel, version 2.16.1)](/assets/docs/panel-databases.jpg)

## Requirements and installation

The release NimVor's installer downloads and verifies. It is installed or switched on from the NimVor panel, as the steps below show; nothing is installed until an administrator asks for it.

## How to use it

:::steps
1. Open Databases and press the phpMyAdmin button of a database.
2. NimVor creates a short-lived sign-in.
3. You land in that database with nothing to type.
:::

## Who it is for

- Hosting customers who manage their own databases
- Administrators who prefer a table view

## Compatibility

- No password handling in the browser
- Same tool on both web servers

**Limits**

- Needs the panel to be served over HTTPS

## Frequently asked questions

:::faq
### Can a customer see another customer's database?
No. Each sign-in is confined to one database of that customer.

### Is there an alternative?
Adminer, which also handles PostgreSQL.

:::
