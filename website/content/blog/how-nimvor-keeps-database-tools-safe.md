---
title: How NimVor keeps phpMyAdmin and Adminer safe
slug: how-nimvor-keeps-database-tools-safe
excerpt: One-click sign-in, a database tool confined to one database, and the raw Adminer file that is refused. What to expect on Nginx and on Apache.
date: 2026-12-07
---
Web database tools are convenient and, left alone, a favourite target. NimVor installs phpMyAdmin and Adminer so that the convenience stays and most of the risk goes.

## One-click sign-in

On the Databases page, the phpMyAdmin or Adminer button signs you in for that database. NimVor creates a short-lived sign-in, so the database password is neither typed nor stored in the browser. A customer reaches only their own database.

## Only through the panel's HTTPS address

The tools are served under the panel's own HTTPS address, never on a separate open port. phpMyAdmin is installed by the web and full setup profiles when the panel is served over HTTPS by NimVor.

## The raw Adminer file is refused

Adminer is a single file, and the file itself accepts any database server, while its guarded entry point is pinned to the local one. NimVor now answers `404` for the raw `adminer.php` on both Nginx and Apache. An older installation gets the rule when the agent starts. Only the entry point works, and it can only reach the database you were signed in to.

## Nginx and Apache

The same pages work whichever web server is active. After a switch NimVor writes the tools' configuration for the server that serves, so nothing needs to be redone.

## PostgreSQL

Adminer is also the browser for PostgreSQL. The panel adds a table browser, an SQL editor with history, and backups with schedules and retention.
