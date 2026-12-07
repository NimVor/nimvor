---
title: Email (Postfix, Dovecot, Rspamd, Roundcube) with NimVor
summary: Host mail for your domains. Postfix sends and receives, Dovecot stores mailboxes, OpenDKIM signs, Rspamd filters spam and Roundcube is the optional webmail, with DNS records that match.
updated: 2.16.1
applies: Ubuntu 22.04/24.04, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Pages, labels, file paths, ports, service names and defaults were checked against the code; a complete live run (install, set up, send and receive with a real domain) was not repeated for this guide; the screenshot shows the page before the mail server is installed; Greylisting, Sending limits and Delivery reports are only summarised here
related: dns, fail2ban, firewall, letsencrypt
---
NimVor can run a complete mail server for the domains it hosts. Postfix sends and receives mail, Dovecot keeps the mailboxes and handles IMAP logins, OpenDKIM signs outgoing mail, Rspamd (optional) filters spam, and Roundcube (optional) is the webmail. You manage domains, mailboxes and forwarders in the panel.

Mail is the part of hosting that is judged by other servers. Plan a little time for DNS records and the reverse DNS of the server's address.

## Overview

- **Domains, mailboxes and forwarders** are managed in the panel. NimVor writes the files Postfix and Dovecot read.
- **Virtual mailboxes.** Mail is stored under `/var/vmail`, owned by a `vmail` account, not in system accounts.
- **DKIM** keys (RSA 2048) are created per domain.
- **Spam filter** with Rspamd: junk goes to each mailbox's Junk folder or is refused.
- **Webmail** with Roundcube, on a host name you choose.
- **Mail queue, statistics, greylisting and sending limits** for administrators.

## How NimVor integrates it

The panel calls named agent actions, such as `mail.configure`, `mail.domain_add` and `mail.mailbox_save`. The agent runs only fixed commands (`postconf`, `postfix`, `doveconf`, `sievec`, `systemctl`). NimVor writes its own files and changes only a limited set of Postfix settings with `postconf -e`; it never edits free-form. Every configuration change is checked, then services are restarted and probed on ports 25, 587 and 993; if anything fails, the previous configuration is restored.

## Install and set up

:::steps
1. Open **Hosting → Email**. If the mail server is missing you see "The mail server (Postfix, Dovecot and OpenDKIM) is not installed." with **Install the mail server**. It installs `postfix`, `dovecot-imapd`, `dovecot-lmtpd`, `dovecot-sieve` and `opendkim` as a background job (package names are mapped for the RHEL family). The component is also listed as **Email** on **Server → Components**.
2. When the packages are in, the page says the mail server is installed but not set up. Type the **Mail server host name**, a full name such as `mail.example.com` whose DNS points at this server (it is also the name MX records and the mail certificate use).
3. Tick the confirmation that NimVor may change Postfix's configuration (`main.cf`, `master.cf`) and turn off Dovecot's sign-in with system accounts.
4. Press **Set up and start**. NimVor starts and enables `dovecot.service`, `postfix.service` and `nimvor-opendkim.service`, and opens ports `25/tcp`, `587/tcp` and `993/tcp` in the [firewall](/services/firewall).
:::

![The Email page before the mail server is installed (NimVor panel, version 2.16.1)](/assets/docs/panel-mail.jpg)

> [!WARNING]
> Many hosting providers block outgoing port 25, or ask you to request it. If mail never leaves the server, ask your provider.

## Host a domain

:::steps
1. On **Hosting → Email** press **Host email for a domain**.
2. Choose the **Website**. Administrators can instead pick "none" and type the **Domain**. Press **Add domain**.
3. NimVor creates a DKIM key and opens the domain's page, which lists the DNS records to publish.
:::

A website's own **Email** tab in the site menu shows the same page for that site.

### DNS records

On the domain's page, **Email authentication (DNS)** lists the records, with a short note for each: **MX**, **SPF**, **DKIM** (a TXT at `<selector>._domainkey`; the selector looks like `nimvor202612`) and **DMARC**. Two buttons help:

- **Add to DNS zone** adds the missing records to the domain's zone when it is hosted in NimVor's [DNS](/services/dns).
- **Check DNS** looks up the published records and tests them against this server.

If the domain's DNS is elsewhere, create the same records at that provider. Also ask your hosting provider to set the reverse DNS (PTR) of the server's address to the mail server host name; other mail servers check it.

### Mail names

**Mail names** gives the domain its own `mail.<domain>` (IMAP and SMTP) and `webmail.<domain>` with a Let's Encrypt certificate, so mail apps show the customer's own name. Both names must point to this server. NimVor adds the A records to the zone when it has one. It turns on by itself when both names resolve to this server, or an administrator can press **Turn on mail names**.

## Mailboxes and forwarders

On a domain's page:

- **Create mailbox**: the **Address**, a **Password** (at least 10 characters) or **Generate a strong password**, and a **Quota (MB)** (0 means none). Passwords are stored as SHA-512 crypt hashes and are never shown again.
- The pencil icon changes the quota or password. The filter icon opens **Filters and autoresponder** for that mailbox (rules and an automatic reply, saved as the mailbox's Sieve script and compiled before use).
- **Add forwarder** sets an address (`*` means all other addresses, a catch-all) and **Deliver to** up to 50 destinations.
- **Mail routing** is **local** (mailboxes here), **backup** (this server only queues the domain's mail for the primary mail server) or **remote** (another server receives it). With backup or remote, mail is no longer delivered to mailboxes here.
- **Stop hosting email** (administrators) works only after the mailboxes and forwarders are deleted.

Deleting a mailbox moves its mail to `.nimvor-trash` in the mail folder, or leaves it in place if you choose to keep it.

## Mail app settings

The domain page's **Mail app settings** card shows what customers enter in their mail app:

| Setting | Value |
|---|---|
| User name | the full address |
| Incoming | IMAP on the mail host, port 993, SSL/TLS |
| Outgoing | SMTP on the mail host, port 587, STARTTLS, with sign-in |
| Port 465 | also offered when **Port 465** is on (SSL/TLS from the first byte) |

The mail host is the server's mail host name, or `mail.<domain>` once mail names are on.

## Spam filter, port 465 and webmail

On **Hosting → Email**, administrators have three buttons:

- **Spam filter**: **Install Rspamd** first. Then switch on **Filter incoming mail**, and set **Junk from score** (default 6) and **Refuse from score** (default 15). Lower scores catch more spam but risk false positives. An option marks mail that claims to be from a domain hosted here but did not come from it. Refused mail bounces to the sender while connected, so nothing is lost silently.
- **Port 465**: turn on **Sending on port 465** for networks that block 587. The sign-in rules are the same, and `465/tcp` is opened in the firewall.
- **Webmail**: **Install Roundcube**, then switch **Webmail on** and give a **Host name** such as `webmail.example.com`, pointed at this server. A Let's Encrypt certificate is used when one exists, otherwise a self-signed one until you issue it and save again. Users sign in with their mailbox address and password. Roundcube runs as its own account with its own configuration folder; NimVor never edits the package's files.

## Server tools for administrators

Under **Hosting → Email** in the sidebar:

| Page | What it does |
|---|---|
| **Mail server** | Service state and versions with Reload and Restart; a configuration check; tabs **Postfix** and **Dovecot** with a short list of safe settings (largest message, recipients per message, queue lifetimes, rate limits, TLS for outgoing mail, smart host, oldest TLS version, login greeting and a few more); **Mail log**. Press **Check and apply**; settings are checked first. |
| **Mail queue** | Messages waiting, with **Message headers**, **Deliver now**, **Hold**, **Release** and **Delete**. |
| **Delivery reports** and **Statistics** | Received, sent, delivered, deferred, bounced and rejected mail and logins, from the logs. |
| **Greylisting** and **Greylisting report** | Temporarily deferring mail from unknown senders, with trusted hosts and providers. |
| **Sending limits** | A limit on recipients per hour for website accounts that send mail through the server. |
| **Tools** | A troubleshooter that shows how mail to an address is routed, and a permissions repair for mailbox folders. |

## Where the files are

| What | Path |
|---|---|
| NimVor's mail data and generated tables | `/etc/nimvor-mail` (domains, mailboxes, aliases, users, DKIM `KeyTable` and `SigningTable`, `opendkim.conf`) |
| DKIM private keys | `/etc/nimvor-mail/dkim/<domain>.private` |
| Mailboxes | `/var/vmail/<domain>/<user>/` (Maildir inside) |
| Postfix configuration | `/etc/postfix` (`main.cf`, `master.cf`) |
| Dovecot settings from NimVor | `/etc/dovecot/conf.d/99-nimvor.conf` and `99-nimvor-tuning.conf` |
| Roundcube configuration folder | `/etc/nimvor-webmail` |
| Roundcube data | `/var/lib/nimvor-webmail` |
| Services | `postfix.service`, `dovecot.service`, `nimvor-opendkim.service`, `rspamd.service` |

Generated files begin with a comment that they are managed by NimVor. Do not edit them; changes are overwritten.

```bash
$ systemctl status postfix dovecot nimvor-opendkim --no-pager
$ postqueue -p
$ sudo postfix check
$ sudo doveconf -n | head
$ journalctl -u postfix -n 50 --no-pager
```

## Security

- Only IMAP over TLS (993) and authenticated submission (587, and 465 if on) are offered to users. Dovecot's sign-in with system accounts is turned off, so mailbox passwords are separate from server passwords.
- Dovecot requires TLS 1.2 or later by default; you can raise it to TLS 1.3 on the **Mail server** page (**Oldest TLS version**).
- Protect mail logins from guessing with [Fail2ban](/services/fail2ban) and keep the firewall limited to the ports you use.
- Set SPF, DKIM and DMARC and a reverse DNS name; without them, large providers may put your mail in spam.

## Troubleshooting

:::faq
### "Email is set up but Postfix is not running"
Press **Set up and start** again or start it from **Server → Services**. Look at **Mail server → Mail log** for the reason.

### Mail is not arriving
Check the MX record with **Check DNS**, that port 25 is open (also at your provider), and the mail log. The **Tools** page shows how mail to an address is routed.

### Mail is not leaving the server, or goes to spam
Check outgoing port 25 with your provider, the SPF, DKIM and DMARC records, and the reverse DNS of the server's address. The **Mail queue** shows why delivery was deferred.

### A mail app shows a certificate warning
Use the server's mail host name, or turn on **Mail names** for the domain so the app can use `mail.<domain>` with its own certificate.

### Roundcube says it cannot connect
Check that the webmail host name points at this server and that Dovecot is running on the **Mail server** page.

### I forgot a mailbox password
Open the domain, press the pencil icon of the mailbox and set a new password.
:::

## Frequently asked questions

:::faq
### Do I need to run my own mail server?
No. You can host websites here and use another provider for mail. In that case set that provider's MX records instead.

### Can I use another server for a domain's mail?
Yes, set **Mail routing** to remote or backup on the domain's page.

### Can customers manage their own mailboxes?
Yes, within the permissions their role has: customers see only mail domains of their own websites.

### Where is the spam?
Marked messages go to the mailbox's Junk folder, unless the domain turned the Spam Box off.

### Does NimVor work with DNS elsewhere?
Yes. Publish the listed records at your DNS provider. See [DNS](/services/dns) for hosting the zone here.
:::
