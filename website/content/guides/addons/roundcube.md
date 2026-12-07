---
title: Roundcube webmail add-on for NimVor
summary: Read and send mail in the browser, on your own domain. Roundcube is a webmail client with folders, search, contacts and a modern interface.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Command-line examples and file locations for this add-on are not documented here yet and need to be verified against a live server; Screenshots of this add-on's pages are still to be added
related: phpmyadmin
---
Roundcube is a webmail client with folders, search, contacts and a modern interface.

## Purpose and benefits

Mailbox owners can use their mail without a mail program, at an address on their own domain.

## How it integrates with NimVor

The Webmail step of the email setup turns it on; it is then served at webmail.example.com over HTTPS with the domain's certificate, using the mailboxes NimVor manages.

## What it adds

- Webmail and mail host names on the domain itself
- HTTPS with the domain's certificate
- Uses the mailboxes NimVor manages
- Switched on by the email setup

## Requirements and installation

The release your package source or NimVor's installer provides. It is installed or switched on from the NimVor panel, as the steps below show; nothing is installed until an administrator asks for it.

## How to use it

:::steps
1. Set up email for the domain.
2. NimVor adds the webmail host name and certificate.
3. Mailbox owners sign in at webmail.example.com.
:::

## Who it is for

- Small businesses with their own domain
- Hosting providers selling mailboxes

## Compatibility

- Own-domain address
- No separate login system

**Limits**

- Needs the mail components installed

## Frequently asked questions

:::faq
### Do I need a separate database?
NimVor sets up what Roundcube needs when it installs it.

:::
