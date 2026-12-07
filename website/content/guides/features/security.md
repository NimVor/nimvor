---
title: Security in NimVor
summary: Hardening that does not lock you out. A security overview with a safety rating and one-click fixes.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Step-by-step screens and exact option names for this feature are not documented here yet and need to be verified against a live server; Screenshots of this feature's pages are still to be added
related: protection, monitoring, hosting
---
Hardening that does not lock you out.

## Overview

This feature groups what NimVor does for **security**. Everything below describes what NimVor does today.

## Capabilities

- A security overview with a safety rating and one-click fixes
- UFW firewall, SSH hardening and Fail2ban brute-force protection; every change rolls back unless you confirm it
- ModSecurity web application firewall with an events view, and a malware scan of websites
- Two-factor sign-in with an authenticator app or security keys and passkeys, which can be required per role
- Sign-in and password policies, password strength rules, and blocking of panel and login attacks
- Shell access, compiler access, traceroute and fork-bomb limits for accounts
- SMTP restrictions so only the mail server sends mail, and limits on websites' outgoing connections
- A TLS audit, vulnerability advisories and file integrity monitoring
- An audit log of who changed what, CSRF protection and a strict Content-Security-Policy in the panel

## How it works

:::steps
1. The security overview rates the server and offers fixes; each fix is applied through a named agent action.
2. Changes that could lock you out, such as firewall and SSH rules, roll back unless you confirm them.
3. Every privileged action is written to the audit log.
:::

## Where to find it

In the panel: **Security**.

![The Security page (NimVor panel, version 2.16.1)](/assets/docs/panel-seconv.jpg)

## Benefits

- Hardening without locking yourself out
- A record of who changed what
- Two-factor sign-in that can be required per role

## Configuration options

- Firewall rules
- SSH hardening and Fail2ban
- ModSecurity and malware scans
- Password and sign-in policies

## Who it is for

- Servers on the public internet
- Teams with audit duties

## Frequently asked questions

:::faq
### Can I lock myself out with the firewall?
Every firewall change rolls back unless you confirm it.

### Is there live kernel patching?
NimVor shows and enables the live patching service you already have; see the Secure Kernel add-on.

:::
