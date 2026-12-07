---
title: Web terminal add-on for NimVor
summary: A shell in the browser for administrators. The web terminal opens a command line to the server inside the panel.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Command-line examples and file locations for this add-on are not documented here yet and need to be verified against a live server; Screenshots of this add-on's pages are still to be added
related: code-editor, secure-kernel
---
The web terminal opens a command line to the server inside the panel.

## Purpose and benefits

Sometimes a quick command is faster than a page, and a browser is all you have.

## How it integrates with NimVor

It is for administrators only, runs behind the panel's HTTPS and sign-in, and closes by itself after the idle time you set under Settings.

## What it adds

- In the browser, no SSH client needed
- Administrators only
- Closes after an idle timeout you set
- Sits behind the panel's sign-in and two-factor authentication

![The Server page (NimVor panel, version 2.16.1)](/assets/docs/panel-overview.jpg)

## Requirements and installation

Built into the panel. It is installed or switched on from the NimVor panel, as the steps below show; nothing is installed until an administrator asks for it.

## How to use it

:::steps
1. Sign in as an administrator.
2. Open the terminal from the menu.
3. Close it when done.
:::

## Who it is for

- Administrators away from their own computer

## Compatibility

- Nothing to install on your side

**Limits**

- Treat it like root access

## Frequently asked questions

:::faq
### Can customers use it?
No, it is for administrators.

:::
