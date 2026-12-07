---
title: Moving to NimVor in NimVor
summary: Bring websites, databases and mail from another server or panel. Copy websites, databases and mailboxes from another server over SSH: files with rsync, databases streamed, mail kept intact, with checkpoints so a stopped copy resumes.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Step-by-step screens and exact option names for this feature are not documented here yet and need to be verified against a live server; Screenshots of this feature's pages are still to be added
related: websites, email, backups
---
Bring websites, databases and mail from another server or panel.

## Overview

This feature groups what NimVor does for **moving to nimvor**. Everything below describes what NimVor does today.

## Capabilities

- Copy websites, databases and mailboxes from another server over SSH: files with rsync, databases streamed, mail kept intact, with checkpoints so a stopped copy resumes
- Sources: cPanel, DirectAdmin, Plesk, HestiaCP, VestaCP, CyberPanel, CloudPanel, aaPanel, ISPConfig, FASTPANEL, Froxlor, InterWorx, Enhance, CentOS Web Panel, another NimVor server and plain Linux servers (most are marked experimental)
- Or import a backup file: a cPanel cpmove archive, a DirectAdmin user backup or a HestiaCP / VestaCP backup, with no login to the old server
- Creates the destination databases, accounts, forwarders, cron jobs and DNS records for you, and reports what could not be moved
- A validation pass compares what arrived, a printable report is kept, and what was created can be rolled back

## How it works

:::steps
1. Point NimVor at the old server over SSH or hand it a backup file.
2. Files are copied with rsync, databases are streamed and mail is kept intact; checkpoints let a stopped copy resume.
3. A validation pass compares what arrived, a report is kept and what was created can be rolled back.
:::

## Where to find it

In the panel: **Moving to NimVor**.

## Benefits

- Move without hand-copying files and databases
- Resume after an interruption
- Know what could not be moved

## Configuration options

- Source panel or plain Linux server
- Live copy over SSH or backup-file import
- Which sites, databases and mailboxes to bring

## Who it is for

- Anyone leaving another control panel
- Hosts consolidating servers

## Frequently asked questions

:::faq
### Which panels can I move from?
Several, including cPanel, DirectAdmin, Plesk and HestiaCP/VestaCP backups; see the Moving page.

### Do I need login access to the old server?
Not for backup files; they can be imported directly.

:::
