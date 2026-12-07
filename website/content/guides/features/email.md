---
title: Email in NimVor
summary: A complete mail stack, set up for you and kept consistent with DNS. Postfix and Dovecot with sign-in on submission and anti-spoofing checks.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Read from the panel views and agent code, not run against a live server; greylisting default values, the Mail server tab's individual Postfix and Dovecot settings and the reports page were not checked in detail; the screenshot shows the Email page before the mail server is installed
related: dns-ssl, security, monitoring
---
NimVor sets up Postfix (sending and receiving), Dovecot (mailboxes over IMAP) and OpenDKIM (signing), keeps their domains, mailboxes and aliases in step with the panel, and can add Rspamd for spam filtering and Roundcube for webmail. This guide follows the panel; for the services themselves see [Email service](/services/email).

## Overview

- **Per domain:** mailboxes with quotas, forwarders, a catch-all, filters and an autoresponder, and mail routing (this server, backup MX, or another server).
- **DNS in step:** a DKIM key is created for each domain; the MX, SPF, DKIM and DMARC records can be added to the domain's zone in one click, and **Check DNS** tests them.
- **Safe by default:** mail apps sign in on submission (port 587, optionally 465) and IMAP uses 993 with SSL/TLS. Forged mail from your own domains can be refused.
- **Admin tools:** queue, delivery reports, greylisting, sending limits and a troubleshooter.

## How NimVor integrates it

The panel keeps the domain, mailbox and alias list. The agent writes NimVor's own files into `/etc/nimvor-mail` (domain, mailbox, alias and sender maps, DKIM keys, `mail.json`) and points Postfix at them with `texthash:` maps. Postfix's own configuration is in `/etc/postfix` (`main.cf`, `master.cf`); NimVor keeps backups of the files it changes. Mail is stored under `/var/vmail`. OpenDKIM runs as `nimvor-opendkim.service`.

## Set up the mail server

:::steps
1. Open **Email** in the sidebar. If the packages are missing, click **Install the mail server** (Postfix, Dovecot and OpenDKIM).
2. Enter the **Mail server host name**, for example `mail.example.com`. It is the name MX records point to, it must resolve to this server, and its reverse DNS (PTR) should match.
3. Tick the confirmation that NimVor changes Postfix's `main.cf` and `master.cf` and turns off Dovecot's sign-in for system accounts (backups are kept).
4. Click **Set up and start**.
:::

![The Email page before the mail server is installed (NimVor panel, version 2.16.1)](/assets/docs/panel-mail.jpg)

If a Let's Encrypt certificate for the host name already exists it is used; otherwise a self-signed one is created until you issue a real one (see [DNS and SSL](/features/dns-ssl), **Services SSL**).

## Host email for a domain

Choose **Host email for a domain**, pick the website and click **Add domain**. A DKIM key is created and the domain's page opens. It has these parts:

- **Mailboxes → Create mailbox:** the address, a password (at least 10 characters) or **Generate a strong password (shown once)**, and a quota in MB (default 1024; 0 means none). A mailbox shows its usage and turns to **Almost full** at 90% and **Full** at 100%.
- **Aliases and forwarders → Add forwarder:** an address and one or more destinations separated by commas. An address of `*` is the catch-all for every other address of the domain.
- **Filters and autoresponder** (the funnel button on a mailbox): rules for incoming mail, and an automatic reply with a subject, message, a number of days between replies per sender, and optional start and end dates.
- **Mail routing:** the domain's mail can be received here, only queued here as a backup MX, or received by another server.
- **Mail app settings:** the user name is the full address; incoming is IMAP on port 993 with SSL/TLS; outgoing is SMTP on port 587 with STARTTLS and sign-in (or port 465 with SSL/TLS when it is on).
- **Danger zone → Stop hosting email:** only after the mailboxes and forwarders are deleted.

## Email authentication in DNS

On the domain's page, **Email authentication (DNS)** lists the MX, SPF, DKIM and DMARC records to publish. **Add to DNS zone** adds the missing ones to the domain's zone when it is hosted in NimVor's [DNS](/features/dns-ssl); otherwise copy them to your DNS provider. **Check DNS** looks up the published records and tests them against this server. Also ask your hosting provider to set the reverse DNS (PTR) of the server's IP to the mail host name.

**Mail names** give the domain its own `mail.<domain>` and `webmail.<domain>` with a Let's Encrypt certificate, so mail apps and browsers show your customer's name. Both names must point to this server; they turn on by themselves once they do, and an administrator can turn them on with **Turn on mail names**.

## Spam filter, port 465 and webmail

The buttons at the top of **Email** open three dialogs:

- **Spam filter** (Rspamd): **Filter incoming mail**, **Junk from score** (default 6, goes to the Junk folder), **Refuse from score** (default 15) and **Refuse forged mail from my own domains** (mail that claims one of your domains but is not signed by it scores 8 points; your own signed-in users and mail from this server are never affected). Refused mail bounces to its sender while connected, so nothing is lost silently.
- **Port 465:** **Sending on port 465** offers SSL/TLS from the first byte next to 587, for networks that block 587. NimVor checks Postfix's service list, reloads Postfix and tries a TLS connection.
- **Webmail** (Roundcube): **Webmail on** and a **Host name** such as `webmail.example.com`, pointed at this server. See [Roundcube](/addons/roundcube).

## Admin pages

Under **Email** in the sidebar an administrator also has:

| Page | What it is for |
|---|---|
| **Mail server** | Services (Postfix, Dovecot, OpenDKIM) with version, state and a configuration check; tabs for Postfix and Dovecot settings and the **Mail log** |
| **Mailboxes and aliases** | The domain list |
| **Mail queue** | Search, **Deliver now**, **Hold**, **Release** or **Delete** selected messages, and view headers |
| **Delivery reports** and **Statistics** | Deliveries by time, relayers and sender domain |
| **Greylisting** | **Enable greylisting** with the initial deferral, resend acceptance and record expiration periods (minutes), trusted hosts and common mail providers; **Greylisting report** shows the outcome |
| **Sending limits** | **Limit the mail websites send**: recipients per website account and hour (0 means no limit, use is still counted) |
| **Tools** | **Mail troubleshooter** traces where mail to an address ends up; **Repair mailbox permissions** gives mailbox folders back to the mail user |

> [!NOTE]
> Sending limits cover mail websites send with PHP's `mail()`, from cron jobs and over SMTP without signing in. Mailboxes that sign in with a password are not limited there.

## Security

- Mail apps must sign in to send; IMAP uses port 993 with SSL/TLS.
- Open only the ports you use (25, 587, 993 and, if enabled, 465) in the [firewall](/services/firewall).
- Good delivery also depends on a matching PTR record and a clean IP reputation.

## Troubleshooting

:::faq
### Mail to my domain does not arrive
Use **Tools → Mail troubleshooter** with the address, then **Check DNS** on the domain's page and look at **Mail queue** for deferred messages.

### My mail lands in spam at other providers
Check SPF, DKIM, DMARC and the PTR record of the server's IP.

### Mail apps show a certificate warning
They connect to the server's host name. Issue a certificate for it and assign it to the mail server in **SSL/TLS → Services SSL**, or turn on the domain's mail names.
:::

## Frequently asked questions

:::faq
### Does email work without DNS hosted in NimVor?
Yes. Copy the records shown under **Email authentication (DNS)** to your DNS provider.

### Can mail go to another server?
Yes, set the domain's **Mail routing** to receive it elsewhere, or to a backup that only queues it.

### Where is the mail stored?
Under `/var/vmail`, owned by the mail user.
:::
