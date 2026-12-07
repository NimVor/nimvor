---
title: Dashboard in NimVor
summary: One screen for the whole server, arranged the way you work. Widgets you can show, hide, drag into a new order and widen or narrow, each with its own refresh interval, saved per user.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Step-by-step screens and exact option names for this feature are not documented here yet and need to be verified against a live server; Screenshots of this feature's pages are still to be added
related: monitoring, security, server
---
One screen for the whole server, arranged the way you work.

## Overview

This feature groups what NimVor does for **dashboard**. Everything below describes what NimVor does today.

## Capabilities

- Widgets you can show, hide, drag into a new order and widen or narrow, each with its own refresh interval, saved per user
- Website health from real HTTP checks (online, errors, slowest sites, uptime over 24 hours), with a switch to leave a site out of the checks
- Security overview and SSL certificates in one place: firewall, brute-force protection, ModSecurity, malware scans and certificates about to expire
- Database, cache and web-stack overviews for MySQL or MariaDB, PostgreSQL, Redis, Memcached, Nginx and PHP-FPM
- Backup health, pending updates, DNS and mail status, deployments and WordPress sites at a glance
- Capacity forecast: when the disk is expected to fill, only when there is enough history to say so
- History charts for CPU, memory, load, network, disk, services and databases drawn from what the monitor really recorded, with gaps shown as gaps
- A top-processes view, and every figure that could not be measured shown as N/A instead of a made-up zero

## How it works

:::steps
1. Widgets read what the monitor and the checks really recorded.
2. A figure that could not be measured is shown as N/A, never as a made-up zero.
3. Your layout (order, width and refresh interval) is saved per user.
:::

## Where to find it

In the panel: **Dashboard**.

## Benefits

- One screen for the whole server
- Honest gaps instead of invented numbers
- A forecast only when there is enough history

## Configuration options

- Show, hide and reorder widgets
- Refresh interval per widget
- Leave a site out of the health checks

## Who it is for

- Administrators checking a server at a glance

## Frequently asked questions

:::faq
### Can I arrange it?
Yes. Cards can be moved and tabs shown or hidden.

:::
