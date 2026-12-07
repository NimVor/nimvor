---
title: WordPress Toolkit add-on for NimVor
summary: Install, update, check and stage WordPress sites. The WordPress Toolkit gathers the routine work of a WordPress site in one page: installation, updates, security checks and staging copies.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Command-line examples and file locations for this add-on are not documented here yet and need to be verified against a live server; Screenshots of this add-on's pages are still to be added
related: page-cache, ioncube
---
The WordPress Toolkit gathers the routine work of a WordPress site in one page: installation, updates, security checks and staging copies.

## Purpose and benefits

WordPress sites need frequent updates. Doing them by hand across many sites is slow and easy to get wrong.

## How it integrates with NimVor

Installs run from the command line with a generated administrator password that is shown once, so the web installer is never left open. Updates and checks use WP-CLI as the site's own user.

## What it adds

- Install WordPress with a new database and a generated password
- Update core, plugins and themes
- Security checks
- Staging copies to test changes first
- WooCommerce and many other plugins as ready installs

![The Applications page of a website (NimVor panel, version 2.16.1)](/assets/docs/panel-apps.jpg)

## Requirements and installation

The current WordPress release. It is installed or switched on from the NimVor panel, as the steps below show; nothing is installed until an administrator asks for it.

## How to use it

:::steps
1. Pick WordPress (or WooCommerce) for a website.
2. Review the plan: checks, database, download, files.
3. Install; later update and stage from the same page.
:::

## Who it is for

- Agencies looking after many WordPress sites
- Shops on WooCommerce
- Anyone tired of updating by hand

## Compatibility

- No open web installer
- Dry run before every install

**Limits**

- Staging copies use extra disk space

## Frequently asked questions

:::faq
### Where is the administrator password?
It is shown once after the install and is not stored.

### Can I try an update first?
Yes: make a staging copy, update it, and check it before touching the live site.

:::
