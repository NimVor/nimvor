---
title: Memcached with NimVor
summary: A simple object cache. Memcached is a small in-memory cache that many PHP applications can use.
updated: 2.16.1
applies: Ubuntu 22.04/24.04, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Configuration file locations, command-line examples and log paths are not documented here yet and need to be verified against a live server before they are added; Screenshots of this component's pages are still to be added
related: redis, php
---
Memcached is a small in-memory cache that many PHP applications can use.

## Overview

It speeds up pages with almost no setup.

## How NimVor integrates it

The panel installs it and shows its statistics and settings.

## What you can do

- Statistics
- Settings

## How it works

:::steps
1. Install it from Components.
2. Point the application at it.
3. Watch its statistics in the panel.
:::

## Installation and enablement

Open **Server → Components** to see whether it is installed and running, and to install it. The web, full and minimal setup profiles install the components their profile needs; on a desktop or laptop no profile is applied. Installation runs as a background job whose log you can follow, and the installer checks that nothing the desktop or the server stands on is removed or replaced.

## Supported versions

The version your operating system's packages provide.

## Management and monitoring

Start, stop, restart and enable at boot from **Server → Services**. The **Components** page shows the state of what is installed, and **Server → Logs** has the system logs with a live tail. Removing it is a planned, confirmed step that keeps its data on disk.

## Who it is for

- Applications with a Memcached cache driver

## Advantages and things to know

**Advantages**

- Simple
- Fast

**Things to know**

- Keys only, no persistence

## Frequently asked questions

:::faq
### Is it exposed to the network?
No more than you allow; check the Firewall page.

:::
