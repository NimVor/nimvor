---
title: Email in NimVor
summary: A complete mail stack, set up for you and kept consistent with DNS. Postfix and Dovecot with sign-in on submission and anti-spoofing checks.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Step-by-step screens and exact option names for this feature are not documented here yet and need to be verified against a live server; Screenshots of this feature's pages are still to be added
related: dns-ssl, security, monitoring
---
A complete mail stack, set up for you and kept consistent with DNS.

## Overview

This feature groups what NimVor does for **email**. Everything below describes what NimVor does today.

## Capabilities

- Postfix and Dovecot with sign-in on submission and anti-spoofing checks
- Rspamd spam filtering (Junk folder or refusal), mailboxes with quotas, aliases and catch-all
- DKIM keys, with the MX, SPF, DKIM and DMARC records added to the DNS zone in one click
- Greylisting with a report, sending limits per account, and a mail queue you can inspect
- Delivery reports and statistics, mail tools for testing, and Roundcube webmail
- Webmail and mail host names on the domain itself (webmail.example.com), answering over HTTPS with the domain's certificate
- An administrator's switch for sending on port 465 as well as 587, for networks that block submission

## How it works

:::steps
1. NimVor sets up Postfix, Dovecot and Rspamd and keeps their domains, mailboxes and aliases in step with the panel.
2. DKIM keys are created for you and the MX, SPF, DKIM and DMARC records are added to the domain's DNS zone in one click.
3. Mail that claims to come from a domain on the server but was not sent by it can be refused.
:::

## Where to find it

In the panel: **Email**.

![The Email page (NimVor panel, version 2.16.1)](/assets/docs/panel-mail.jpg)

## Benefits

- A complete mail stack without assembling it
- Mail and DNS stay consistent
- Sending limits and a queue view help against abuse

## Configuration options

- Spam handling: Junk folder or refusal
- Quotas, aliases and catch-all
- Greylisting and sending limits
- Sending on port 465 as well as 587

## Who it is for

- Businesses with their own domain
- Hosting providers selling mailboxes

## Frequently asked questions

:::faq
### Which software runs the mail?
Postfix and Dovecot, with Rspamd for spam, DKIM signing and Roundcube for webmail.

### Is forged mail from my own domain refused?
Yes, NimVor checks and refuses it.

:::
