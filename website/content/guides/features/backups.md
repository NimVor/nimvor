---
title: Backups in NimVor
summary: Encrypted by default, restorable, and tested. AES-256-GCM encrypted site, account and server backups, with a backup key you download.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Step-by-step screens and exact option names for this feature are not documented here yet and need to be verified against a live server; Screenshots of this feature's pages are still to be added
related: data, migration, monitoring
---
Encrypted by default, restorable, and tested.

## Overview

This feature groups what NimVor does for **backups**. Everything below describes what NimVor does today.

## Capabilities

- AES-256-GCM encrypted site, account and server backups, with a backup key you download
- S3-compatible storage, SFTP, FTPS, Google Drive or local disk
- Schedules and retention; server configuration is restored by component, with rollback
- Backups run as background tasks you can follow, and keep going if you close the window

## How it works

:::steps
1. A backup job archives a site, an account or the server's configuration and encrypts it with AES-256-GCM.
2. The archive is sent to the destination you chose: S3-compatible storage, SFTP, FTPS, Google Drive or local disk.
3. Restores of server configuration go by component and roll back if they fail.
:::

## Where to find it

In the panel: **Backups and Websites → (site) → Backups**.

![The Backups page of a website (NimVor panel, version 2.16.1)](/assets/docs/panel-backups.jpg)

## Benefits

- Encrypted copies off the server
- Backups keep running if you close the window
- Restore what you need, not everything

## Configuration options

- Destination and credentials
- Schedule and retention
- What to include: site, account or server

## Who it is for

- Anyone with data to lose

## Frequently asked questions

:::faq
### Are backups encrypted?
Yes, with AES-256-GCM, and you download the backup key.

### Can I restore one website only?
Yes, site backups restore a single website.

:::
