---
title: Automation and extension in NimVor
summary: Script it or extend it. A REST API with personal access tokens, described by an OpenAPI file.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Step-by-step screens and exact option names for this feature are not documented here yet and need to be verified against a live server; Screenshots of this feature's pages are still to be added
related: hosting, server, security
---
Script it or extend it.

## Overview

This feature groups what NimVor does for **automation and extension**. Everything below describes what NimVor does today.

## Capabilities

- A REST API with personal access tokens, described by an OpenAPI file
- Plugins for the panel
- A command-line tool for administrators (`sudo nimvor`): `nimvor update` brings the panel to the newest release with its database migrations, `doctor` checks the installation and `user:password` resets a password

## How it works

:::steps
1. Create a personal access token and call the REST API; the OpenAPI file describes every operation.
2. Plugins extend the panel; the command-line tool covers administrator tasks on the server.
:::

## Where to find it

In the panel: **API**.

## Benefits

- Script anything the panel does
- Update with one command
- Extend without forking

## Configuration options

- Token scopes
- Plugins
- `nimvor` commands such as update and doctor

## Who it is for

- Teams automating the panel
- Developers extending it

## Frequently asked questions

:::faq
### Is there an API reference?
Yes, at API reference, generated from the panel's own definition.

:::
