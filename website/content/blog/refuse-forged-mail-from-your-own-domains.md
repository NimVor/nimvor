---
title: Refuse forged mail from your own domains
slug: refuse-forged-mail-from-your-own-domains
excerpt: Stop mail that pretends to come from a domain you host but was not sent by you.
date: 2026-12-02
---
Spammers often send mail that claims to come from your own domain. NimVor can score that mail so it never reaches an inbox.

## Step 1: Turn the switch on

![The Email page of the NimVor panel (the mail server is not installed on this demonstration server; once it is, the spam filter settings are under Email) (NimVor panel)](/assets/blog/refuse-forged-mail-from-your-own-domains/01.jpg)

Open **Email → Spam filter** and turn on the switch for forged mail from your own domains.

## Step 2: What it does

Mail that claims to come from a domain hosted on this server, but arrives from elsewhere without a matching DKIM signature, gets 8 points in Rspamd. It then goes to Junk, or is refused, according to your spam settings.

## Step 3: What it never touches

Signed-in users, mail from the server itself and properly signed mail are never affected. Make sure DKIM is set up for each domain first; NimVor adds the DKIM, SPF, DMARC and MX records to the zone in one click.

## Step 4: How it is applied

NimVor writes its own rule and domain list to Rspamd's `local.d`, checks the configuration before restarting Rspamd, and asks before it replaces a `rspamd.lua` that you wrote yourself.
