---
title: Fail2ban with NimVor
summary: Brute-force protection. Fail2ban bans addresses that keep failing to sign in.
updated: 2.16.1
applies: Ubuntu 22.04/24.04, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Configuration file locations, command-line examples and log paths are not documented here yet and need to be verified against a live server before they are added; Screenshots of this component's pages are still to be added
related: firewall, email
---
Fail2ban bans addresses that keep failing to sign in.

## Overview

It stops password guessing against SSH, mail and the panel.

## How NimVor integrates it

The panel installs it and shows and manages its jails and bans.

## What you can do

- Jails and bans

![The Brute-force protection (fail2ban) page (NimVor panel, version 2.16.1)](/assets/docs/panel-fail2ban.jpg)

## How it works

:::steps
1. Install it from Components.
2. NimVor enables jails for SSH, scanners and Nginx limits.
3. Offenders are banned for a time, repeat offenders for a week.
:::

## Installation and enablement

Open **Server → Components** to see whether it is installed and running, and to install it. The web, full and minimal setup profiles install the components their profile needs; on a desktop or laptop no profile is applied. Installation runs as a background job whose log you can follow, and the installer checks that nothing the desktop or the server stands on is removed or replaced.

## Supported versions

The version your operating system's packages provide.

## Management and monitoring

Start, stop, restart and enable at boot from **Server → Services**. The **Components** page shows the state of what is installed, and **Server → Logs** has the system logs with a live tail. Removing it is a planned, confirmed step that keeps its data on disk.

## Who it is for

- Servers with SSH exposed
- Sites targeted by scanners

## Advantages and things to know

**Advantages**

- Low overhead

**Things to know**

- Needs sensible limits so you do not ban yourself

## Frequently asked questions

:::faq
### What triggers a ban?
Five failures in ten minutes, in the recommended setup; the ban lasts an hour.

:::
