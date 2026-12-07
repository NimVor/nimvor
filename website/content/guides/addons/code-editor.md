---
title: Code editor add-on for NimVor
summary: Edit site files in the browser with history and search. The code editor opens a website's files in a CodeMirror-based editor with syntax colouring, file history, project-wide search and replace and a PHP syntax check.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Command-line examples and file locations for this add-on are not documented here yet and need to be verified against a live server; Screenshots of this add-on's pages are still to be added
related: web-terminal
---
The code editor opens a website's files in a CodeMirror-based editor with syntax colouring, file history, project-wide search and replace and a PHP syntax check.

## Purpose and benefits

It saves a trip through FTP for a small fix and keeps a history of what changed.

## How it integrates with NimVor

Files are opened and saved as the site's own user, confined to the site's folder. Every save keeps the earlier version.

## What it adds

- Syntax colouring for common languages
- File history
- Search and replace across the project
- A PHP syntax check before you save

## Requirements and installation

Built into the panel. It is installed or switched on from the NimVor panel, as the steps below show; nothing is installed until an administrator asks for it.

## How to use it

:::steps
1. Open the website's files.
2. Open the editor on a file.
3. Save; restore an earlier version from the history if needed.
:::

## Who it is for

- Developers making small fixes
- Site owners without an FTP client

## Compatibility

- History for every save
- Cannot leave the site's folder

**Limits**

- Not a full IDE

## Frequently asked questions

:::faq
### Can it break my site?
A PHP syntax check runs before saving, and the earlier version is kept in the history.

:::
