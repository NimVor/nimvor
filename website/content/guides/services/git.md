---
title: Git with NimVor
summary: Used for deployment; installed on the host. Git is a tool on the server that NimVor uses for Git deployment.
updated: 2.16.1
applies: Ubuntu 22.04/24.04, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Configuration file locations, command-line examples and log paths are not documented here yet and need to be verified against a live server before they are added; Screenshots of this component's pages are still to be added
related: nginx, php
---
Git is a tool on the server that NimVor uses for Git deployment.

## Overview

Deploying from a repository is how many sites are updated.

## How NimVor integrates it

NimVor uses the git program on the host to deploy a repository to a website, with webhooks to trigger it. NimVor does not manage Git itself.

## What you can do

- Deploy a repository to a website
- Webhooks

![The Git deployment page of a website (NimVor panel, version 2.16.1)](/assets/docs/panel-git.jpg)

## How it works

:::steps
1. Connect a repository to a website.
2. Add the webhook to your Git host.
3. Every push deploys to the site.
:::

## Installation and enablement

Open **Server → Components** to see whether it is installed and running, and to install it. The web, full and minimal setup profiles install the components their profile needs; on a desktop or laptop no profile is applied. Installation runs as a background job whose log you can follow, and the installer checks that nothing the desktop or the server stands on is removed or replaced.

## Supported versions

Whatever your operating system provides.

## Management and monitoring

Start, stop, restart and enable at boot from **Server → Services**. The **Components** page shows the state of what is installed, and **Server → Logs** has the system logs with a live tail. Removing it is a planned, confirmed step that keeps its data on disk.

## Who it is for

- Developers deploying from Git
- Agencies with many client sites

## Advantages and things to know

**Advantages**

- Standard workflow

**Things to know**

- NimVor does not update or configure Git

## Frequently asked questions

:::faq
### What does a push do?
The webhook tells NimVor to deploy; you see each deployment in the panel.

:::
