---
title: WordPress and applications in NimVor
summary: Install and look after popular applications. WordPress Toolkit: install, updates, security checks and staging copies.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Step-by-step screens and exact option names for this feature are not documented here yet and need to be verified against a live server; Screenshots of this feature's pages are still to be added
related: websites, data, php
---
Install and look after popular applications.

## Overview

This feature groups what NimVor does for **wordpress and applications**. Everything below describes what NimVor does today.

## Capabilities

- WordPress Toolkit: install, updates, security checks and staging copies
- An application installer for popular PHP applications, plus Laravel and native apps such as Gitea, Django and FastAPI
- Every install can be reviewed first (a dry run lists the checks, database, download and files), downloads are verified and files belong to the site user
- An Application Manager to choose which applications and categories customers can install

## How it works

:::steps
1. Pick an application and a website; a dry run lists the checks, the database, the download and the files before anything is written.
2. Downloads are verified, the database is created and the files are owned by the site's user.
3. WordPress sites get a toolkit for updates, security checks and staging copies.
:::

## Where to find it

In the panel: **Websites → (site) → Applications and WordPress**.

![The Applications page of a website (NimVor panel, version 2.16.1)](/assets/docs/panel-apps.jpg)

## Benefits

- Install without a manual download and configuration
- See what will happen before it happens
- Administrators decide what customers can install

## Configuration options

- Which applications and categories are on offer
- Dry run before every install
- Staging copies of WordPress sites

## Who it is for

- Anyone installing WordPress and popular applications
- Hosts who let customers install apps

## Frequently asked questions

:::faq
### How many applications are offered?
More than fifty; see the Applications page.

### Can customers install them?
Yes, when the Application Manager allows it.

:::
