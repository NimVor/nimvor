---
title: PHP Manager in NimVor
summary: Choose exactly which PHP versions and extensions a server has. Install PHP 8.0 to the newest release side by side, then review and apply the whole change at once.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Step-by-step screens and exact option names for this feature are not documented here yet and need to be verified against a live server; Screenshots of this feature's pages are still to be added
related: websites, apps, server
---
Choose exactly which PHP versions and extensions a server has.

## Overview

This feature groups what NimVor does for **php manager**. Everything below describes what NimVor does today.

## Capabilities

- Install PHP 8.0 to the newest release side by side, then review and apply the whole change at once
- Extensions per version, including the ionCube Loader (checked by PHP before it is kept)
- Update a PHP version from its own page when security fixes are pending, with a check that PHP-FPM still starts
- Edit php.ini settings for a version or for one website, with limits checked first

## How it works

:::steps
1. You choose the PHP versions and extensions the server should have; NimVor shows the whole change before it is applied.
2. Versions are installed side by side, and each website picks one through its own PHP-FPM pool.
3. After an update NimVor checks that PHP-FPM still starts before it keeps the change.
:::

## Where to find it

In the panel: **PHP**.

![The PHP Manager (NimVor panel, version 2.16.1)](/assets/docs/panel-phpmgr.jpg)

## Benefits

- Run old and new applications on one server
- Review a change before it touches the server
- Updates that are checked, not hoped for

## Configuration options

- Versions from PHP 8.0 to the newest release
- Extensions per version, including ionCube Loader
- php.ini values per version or per website

## Who it is for

- Hosts offering several PHP versions
- Agencies with old and new applications

## Frequently asked questions

:::faq
### How many versions can I install?
From PHP 8.0 to the newest release, side by side.

### Is ionCube available?
Yes, as an extension of each version.

:::
