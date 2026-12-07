---
title: Anti-Intrusion add-on for NimVor
summary: See every program a website account starts, and forbid the ones it must not. Anti-Intrusion logs the programs that service and website accounts execute and lets you blacklist programs they may not run.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Command-line examples and file locations for this add-on are not documented here yet and need to be verified against a live server; Screenshots of this add-on's pages are still to be added
related: modsecurity, malware-scans
---
Anti-Intrusion logs the programs that service and website accounts execute and lets you blacklist programs they may not run.

## Purpose and benefits

Hacked sites often download a scanner or open a reverse shell. Refusing those programs stops the second step of many attacks.

## How it integrates with NimVor

It uses the system's audit facility and file access control lists. NimVor suggests programs such as nmap, netcat and tcpdump that sites rarely need, and applies the blacklist to the accounts you choose.

## What it adds

- A log of every program started by website accounts
- A blacklist, with suggestions
- Per-account switches
- Needs auditd and acl, which the helper-tools step installs

![The Security page (NimVor panel, version 2.16.1)](/assets/docs/panel-seconv.jpg)

## Requirements and installation

Uses the operating system's auditd and acl. It is installed or switched on from the NimVor panel, as the steps below show; nothing is installed until an administrator asks for it.

## How to use it

:::steps
1. Install the helper tools (auditd and acl).
2. Choose the accounts to log and protect.
3. Review the log and extend the blacklist.
:::

## Who it is for

- Shared hosting servers
- Anyone worried about hacked PHP sites

## Compatibility

- Stops common post-exploitation tools
- A clear log

**Limits**

- An overly broad blacklist can break a site's own scripts

## Frequently asked questions

:::faq
### Does it affect root?
No, only the accounts you choose.

:::
