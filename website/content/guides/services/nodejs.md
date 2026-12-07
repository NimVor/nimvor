---
title: Node.js with NimVor
summary: A runtime for website workers and applications. Node.js can be installed as a runtime for websites' workers, cron jobs and applications.
updated: 2.16.1
applies: Ubuntu 22.04/24.04, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Configuration file locations, command-line examples and log paths are not documented here yet and need to be verified against a live server before they are added; Screenshots of this component's pages are still to be added
related: python, nginx
---
Node.js can be installed as a runtime for websites' workers, cron jobs and applications.

## Overview

Many modern applications and build tools need it.

## How NimVor integrates it

The administrator picks which versions are installed from those offered; websites run workers and cron jobs with them.

## What you can do

- Install several versions
- Use for workers and cron jobs

![The website overview (NimVor panel, version 2.16.1)](/assets/docs/panel-overview.jpg)

## How it works

:::steps
1. Create a Node.js website or worker.
2. NimVor runs it as a service for the site's user.
3. The web server proxies your domain to it.
:::

## Installation and enablement

Open **Server → Components** to see whether it is installed and running, and to install it. The web, full and minimal setup profiles install the components their profile needs; on a desktop or laptop no profile is applied. Installation runs as a background job whose log you can follow, and the installer checks that nothing the desktop or the server stands on is removed or replaced.

## Supported versions

The newest release of each of the four newest LTS lines, plus the newest Current release, as offered on the Runtimes page when you install.

## Management and monitoring

Start, stop, restart and enable at boot from **Server → Services**. The **Components** page shows the state of what is installed, and **Server → Logs** has the system logs with a live tail. Removing it is a planned, confirmed step that keeps its data on disk.

## Who it is for

- Node.js applications and workers
- Developers who deploy from Git

## Advantages and things to know

**Advantages**

- Several versions side by side

**Things to know**

- Applications must be built for the version you pick

## Frequently asked questions

:::faq
### Does it restart if it crashes?
Workers are run as managed services, so they are supervised.

:::
