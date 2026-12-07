---
title: Files and access in NimVor
summary: Safe ways to reach a site's files. A full-screen file manager: folder tree, drag-and-drop uploads, an editor, permissions, zip and tar.gz.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Step-by-step screens and exact option names for this feature are not documented here yet and need to be verified against a live server; Screenshots of this feature's pages are still to be added
related: websites, security, backups
---
Safe ways to reach a site's files.

## Overview

This feature groups what NimVor does for **files and access**. Everything below describes what NimVor does today.

## Capabilities

- A full-screen file manager: folder tree, drag-and-drop uploads, an editor, permissions, zip and tar.gz
- Chrooted FTPS accounts with quotas and TLS required, and SFTP for the site user with no shell
- A web terminal in the browser for administrators
- A log viewer with live tail for the web server, PHP, mail, database, security, SSL and system logs

## How it works

:::steps
1. Every file operation is confined to the website's own folder; a path outside it is refused.
2. FTPS accounts are chrooted with quotas and TLS required; SFTP uses the site user and gives no shell.
3. The log viewer reads the server's logs, optionally following them live.
:::

## Where to find it

In the panel: **Websites → (site) → File manager, FTP / SFTP and Terminal**.

![The File manager (NimVor panel, version 2.16.1)](/assets/docs/panel-files.jpg)

## Benefits

- Safe access that can not escape a site's folder
- Edit, upload and extract in the browser
- Find problems in logs without SSH

## Configuration options

- FTPS accounts and quotas
- Permissions and archives
- Web terminal for administrators
- Which log to follow

## Who it is for

- Site owners without technical tools
- Developers making small fixes

## Frequently asked questions

:::faq
### Is FTP encrypted?
Yes: FTPS accounts require TLS, and SFTP works for the site user without a shell.

:::
