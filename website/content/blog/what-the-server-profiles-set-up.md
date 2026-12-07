---
title: What the server profiles set up
slug: what-the-server-profiles-set-up
excerpt: Full, web and minimal: which components each installs, what it turns on, and why a desktop gets none of them by default.
date: 2026-12-07
---
On a fresh server the installer can set the machine up for hosting. It asks first, and you can answer no and install NimVor only.

## The three profiles

- **Full hosting server** (4 GB of memory or more): web, PHP, MariaDB, email, DNS, FTP, Redis, Memcached, ClamAV, the firewall and fail2ban.
- **Web hosting only** (2 GB or more): web, PHP, MariaDB, FTP, Redis, Memcached, the firewall and fail2ban.
- **Minimal** (less): web, PHP, MariaDB, the firewall and fail2ban.

## What else the setup turns on

The setup runs step by step and each step can be repeated: PHP versions and extensions, webmail, spam filtering, the firewall (SSH and the panel are opened first), firewall protections, server hardening, the recommended security settings, automatic security updates, phpMyAdmin, resource monitoring, hosting plans and weekly backups. Steps that are already done are skipped.

## A server that already works is left alone

If the installer finds Nginx, Apache, mail, DNS or a database already running, it applies no profile: your configuration is left as it is, and you choose one later with `--profile=…`.

## A desktop gets none

The hardening in a profile (a process cap for every account, outgoing mail restrictions, root-only compilers, a firewall that denies what is not listed) suits a server and can break a computer somebody signs in to. On a desktop or laptop no profile is applied unless you ask with `--as-server`; see [Install NimVor on a desktop or laptop](/resources/blog/install-nimvor-on-a-desktop-or-laptop).
