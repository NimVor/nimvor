---
title: Email (Postfix, Dovecot, Rspamd, Roundcube) with NimVor
summary: A complete mail stack, kept consistent with DNS. Postfix sends and receives mail, Dovecot stores it, Rspamd filters spam and Roundcube is the webmail.
updated: 2.16.1
applies: Ubuntu 22.04/24.04, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Configuration file locations, command-line examples and log paths are not documented here yet and need to be verified against a live server before they are added; Screenshots of this component's pages are still to be added
related: dns, fail2ban
---
Postfix sends and receives mail, Dovecot stores it, Rspamd filters spam and Roundcube is the webmail.

## Overview

Hosting a domain usually includes its mail.

## How NimVor integrates it

Domains, mailboxes, aliases and DKIM keys are managed in the panel, and the MX, SPF, DKIM and DMARC records are added to the zone in one click.

## What you can do

- Mailboxes with quotas, aliases and catch-all
- DKIM and DNS records in one click
- Greylisting, sending limits and queue view
- Refusal of forged mail from your own domains

## How it works

:::steps
1. Set up email for a domain; MX, SPF, DKIM and DMARC records are added.
2. Create mailboxes and aliases.
3. Mailbox owners use Roundcube or any mail program.
:::

## Installation and enablement

Open **Server → Components** to see whether it is installed and running, and to install it. The web, full and minimal setup profiles install the components their profile needs; on a desktop or laptop no profile is applied. Installation runs as a background job whose log you can follow, and the installer checks that nothing the desktop or the server stands on is removed or replaced.

## Supported versions

The versions your operating system's packages provide.

## Management and monitoring

Start, stop, restart and enable at boot from **Server → Services**. The **Components** page shows the state of what is installed, and **Server → Logs** has the system logs with a live tail. Removing it is a planned, confirmed step that keeps its data on disk.

## Who it is for

- Small businesses with their own domain
- Hosting providers

## Advantages and things to know

**Advantages**

- Mail and DNS stay in step

**Things to know**

- Good delivery also depends on your server's IP reputation

## Frequently asked questions

:::faq
### Does it need port 25?
Yes. Many providers block outgoing port 25; ask them to open it or relay through a smarthost.

### Is spoofing of my own domain blocked?
Yes, NimVor refuses forged mail claiming to come from your own domains.

:::
