---
title: MongoDB with NimVor
summary: Document databases and users. MongoDB databases and users can be created and browsed from the panel.
updated: 2.16.1
applies: Ubuntu 22.04/24.04, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Configuration file locations, command-line examples and log paths are not documented here yet and need to be verified against a live server before they are added; Screenshots of this component's pages are still to be added
related: postgresql, nodejs
---
MongoDB databases and users can be created and browsed from the panel.

## Overview

Some applications store documents rather than tables.

## How NimVor integrates it

The panel creates databases and users and has a web browser confined to one customer's database.

## What you can do

- Databases and users
- Web database browser

## How it works

:::steps
1. Install it from Components.
2. Create databases and users.
3. Browse collections in the panel.
:::

## Installation and enablement

Open **Server → Components** to see whether it is installed and running, and to install it. The web, full and minimal setup profiles install the components their profile needs; on a desktop or laptop no profile is applied. Installation runs as a background job whose log you can follow, and the installer checks that nothing the desktop or the server stands on is removed or replaced.

## Supported versions

MongoDB 8.0, installed from MongoDB's own package repository (the panel adds it).

## Management and monitoring

Start, stop, restart and enable at boot from **Server → Services**. The **Components** page shows the state of what is installed, and **Server → Logs** has the system logs with a live tail. Removing it is a planned, confirmed step that keeps its data on disk.

## Who it is for

- Node.js applications
- Document-oriented projects

## Advantages and things to know

**Advantages**

- Flexible document model

**Things to know**

- Not part of most distributions' own repositories

## Frequently asked questions

:::faq
### Can I remove it?
Yes. A server that holds databases needs an accepted backup warning and a typed confirmation, and the data stays on disk.

:::
