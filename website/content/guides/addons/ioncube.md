---
title: ionCube Loader add-on for NimVor
summary: Run PHP applications that ship encoded files. The ionCube Loader is a PHP extension that lets PHP run files encoded with ionCube, which commercial PHP products often use.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Command-line examples and file locations for this add-on are not documented here yet and need to be verified against a live server; Screenshots of this add-on's pages are still to be added
related: wordpress-toolkit, page-cache
---
The ionCube Loader is a PHP extension that lets PHP run files encoded with ionCube, which commercial PHP products often use.

## Purpose and benefits

Without it, an encoded application stops with a loader error. Installing it by hand means choosing the right file for each PHP version and editing php.ini.

## How it integrates with NimVor

It appears next to the other extensions of each PHP version in the PHP Manager. NimVor places it first in the load order, as the loader requires, and PHP checks it before the change is kept.

## What it adds

- Offered for each installed PHP version where ionCube publishes a loader
- Loaded in the right order automatically
- Checked by PHP before it is kept
- Removed again from the same page

## Requirements and installation

The versions ionCube publishes a loader for. It is installed or switched on from the NimVor panel, as the steps below show; nothing is installed until an administrator asks for it.

## How to use it

:::steps
1. Open PHP Manager and choose the PHP version.
2. Tick ionCube Loader and review the change.
3. Apply: PHP-FPM restarts and NimVor confirms it starts.
:::

## Who it is for

- Sites running encoded commercial applications
- Hosts that sell licensed PHP software

## Compatibility

- One tick instead of editing php.ini
- A broken loader is not kept

**Limits**

- A new PHP version may have no loader yet

## Frequently asked questions

:::faq
### Does it slow PHP down?
The loader only does work when an encoded file is run.

### Do I need it for WordPress?
No. Only for applications that ship ionCube-encoded files.

:::
