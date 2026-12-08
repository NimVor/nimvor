---
title: DNS and SSL in NimVor
summary: Zones and certificates that are checked before they go live. Authoritative zones: A, AAAA, CNAME, MX, TXT, NS, SRV and CAA, with templates and secondaries.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Read from the panel views and agent code, not run against a live server; the exact zone file layout per name server and the Cloudflare page were not exercised; screenshots cover the DNS page (in its install state) and the SSL hosts tab only
related: websites, email, security
---
This guide covers two pages that belong together: **DNS**, where the server answers for your domains, and **SSL/TLS**, where certificates and HTTPS settings live. For the certificate walkthrough itself see [Let's Encrypt](/services/letsencrypt); for the name servers see [DNS server](/services/dns).

## Overview

- **DNS** hosts authoritative zones on this server, with BIND, NSD, Knot DNS or PowerDNS behind it (you choose; BIND is the default).
- **SSL/TLS** shows every host name Nginx serves, issues and renews Let's Encrypt certificates (AutoSSL), stores custom certificates and keys, sets TLS protocols and ciphers, and chooses the certificates used by the panel and the mail server.
- **Cloudflare** is a separate page for people who keep their DNS and CDN at Cloudflare.

## DNS

### Set up the DNS server

Open **DNS** in the sidebar. If the name server is not installed the page says so and offers **Install BIND**. If it is installed but not set up, tick the confirmation (NimVor adds one `include` line for its zones to the server's main config and keeps a backup) and click **Set up and start**.

![The DNS page before the DNS server is installed (NimVor panel, version 2.16.1)](/assets/docs/panel-dns.jpg)

Before creating zones an administrator sets **DNS name servers** (and the default IPv4 for new zones) under **Settings**, for example `ns1.example.com, ns2.example.com`. New zones get NS records for them.

### Create a zone

:::steps
1. On **DNS** click **New zone**.
2. Pick the **Website**, or for administrators leave it empty and type the domain.
3. Keep **Add the usual records** ticked: it adds `@` and `www` pointing to this server, an SPF record and a CAA record for Let's Encrypt.
4. Click **Create zone**, then set the listed name servers for the domain at its registrar.
:::

A website's own **DNS** tab offers **Create DNS zone** when its domain is not hosted here yet. In the zones table the **Status** column shows **served**, **out of date** or **not served**, comparing the serial in the panel with the one the name server answers.

### Records

Open a zone to see **DNS records**. Types: A, AAAA, CNAME, MX, TXT, NS, SRV, CAA and PTR. **Add record** has shortcuts for the common ones (A domain to IP, CNAME www, MX, TXT SPF, CAA Let's Encrypt). Names are relative to the zone (`@`, `www`, `mail`); TTL `0` means the zone's default. SRV records take service, protocol, priority, weight and port; CAA takes flags, a tag (`issue`, `issuewild`, `iodef`) and a value such as `letsencrypt.org`.

Select rows to **Turn on**, **Turn off** or **Delete** several records at once. **Export** downloads the zone as a BIND zone file; **Import** reads a BIND zone file or pasted text, adds the records that are missing and lists the lines it left out (SOA and the zone's own name servers are never imported).

> [!NOTE]
> Every change is checked and loaded straight away; if the DNS server refuses it, nothing changes.

Administrators also get **Zone settings** (default TTL, **Secondary servers (IP addresses)** that may transfer the zone and are notified of changes, otherwise transfers are refused), **Load the zone again**, and **Delete zone** in the Danger zone.

### Where the files are

Zone files are written as `db.<zone>` in NimVor's zone folder, next to the include list for the active name server.

| | Ubuntu | AlmaLinux, Rocky, RHEL |
|---|---|---|
| Zone folder | `/etc/bind/nimvor` | `/var/named/nimvor` |
| Include list | `zones.conf` (BIND), `zones-nsd.conf`, `zones-knot.conf`, `zones-pdns.conf` | the same names |

The file `.backend` in that folder records which name server is active. BIND zones are checked with `named-checkzone` before reload.

### Choose the name server

**DNS → Nameserver selection** (administrators) compares PowerDNS, NSD, Knot DNS and BIND with their advantages, disadvantages and notes, and shows what is installed and running. Selecting one installs it if needed, writes its configuration for the existing zone files, checks it with its own checker, then stops the old one and starts the new one. If anything fails the old one is started again and the new configuration is removed. Tick the confirmation and click **Select nameserver**; choosing the one already in use changes nothing.

### DNSSEC

On a zone page an administrator sees a **DNSSEC** box. **Turn on DNSSEC** is available when the active name server can sign (BIND 9.16 or newer, Knot DNS, PowerDNS; NSD cannot). After it is on, copy one of the **DS records** shown (SHA-256 is the usual choice) to your registrar. Before turning DNSSEC off, remove the DS record at the registrar, or resolvers that check DNSSEC will stop resolving the domain. Signing keys cannot move between name servers, so switching signs the zones again with new keys and the DS record must be replaced.

## SSL/TLS

Open **SSL/TLS**. It has six tabs.

| Tab | What it does |
|---|---|
| **SSL hosts** | Every host name in Nginx, whether it has HTTPS, certificate expiry, the file serving it; **Enable HTTPS** or **Manage** opens the website's SSL page |
| **AutoSSL** | Runs AutoSSL, shows what is waiting, an AutoSSL log and certbot's renewal log |
| **Certificates** | Certificates on the server, who uses them, delete |
| **Keys and CSRs** | Make a private key and certificate signing request (optionally also self-signed), install the signed certificate |
| **TLS configuration** | Protocols, ciphers and session tickets for all NimVor websites |
| **Services SSL** | Certificate authority account, host name certificate, and the certificates used by the panel and the mail server |

![The SSL/TLS page, SSL hosts tab (NimVor panel, version 2.16.1)](/assets/docs/panel-ssl_all.jpg)

### A website's certificate

Open **Websites → (site) → SSL / HTTPS**. There you can **Install free certificate** (Let's Encrypt, optionally including aliases, or the staging environment for tests), upload your own (**Certificate (PEM)**, **Private key (PEM)**, **Intermediate chain**, then **Validate and install**), and set **HTTPS options**: **Redirect HTTP to HTTPS**, **HSTS** (browsers refuse plain HTTP for one year, so turn it on only when HTTPS works) and recommended security headers. **Disable HTTPS** is in the Danger zone.

### Wildcard certificates

One certificate for the domain and every subdomain (`*.example.com`), including subdomains you add later. Open the website's **SSL** page and use **Wildcard certificate**. Let's Encrypt issues a wildcard only after a **DNS record** proves you control the domain, so NimVor adds that record (`_acme-challenge`) and removes it afterwards. Choose where the domain's DNS is:

- **This server's DNS**: the domain's zone is served by NimVor's DNS server here and the domain's name servers point to this server.
- **Cloudflare**: the domain is in the Cloudflare account whose API token you connected on the website's **Cloudflare** page. The token needs permission to edit DNS for the zone.

When it is done, the website uses the certificate and so do its subdomain websites (a subdomain with an uploaded certificate of its own keeps it). It renews on its own with the same DNS, with nobody present. For a Cloudflare domain the token is kept on the server, readable by root only, so renewals do not need the panel.

If the website already has a wildcard certificate, the normal *Issue certificate* button refuses, because it would drop the wildcard names; use **Renew now** or issue the wildcard again.

### AutoSSL

AutoSSL issues a Let's Encrypt certificate for a new website once its domain points to this server, and replaces expired or invalid ones. Two switches live in **Settings**: **Automatic SSL for new websites** and **Replace expired or invalid certificates**. The AutoSSL tab shows the next check (every 5 minutes for new websites, certificates to replace are looked for every 6 hours), a queue with the reason and number of attempts, and the log with results issued, failed, skipped or queued. **Run AutoSSL for all websites** checks everything now. Renewal itself is done by certbot, 30 days before expiry, and the tab shows its log from `/var/log/letsencrypt`; if the timer is missing, **Turn on renewal** appears.

### TLS configuration

Under **TLS configuration** choose **TLS 1.2 and 1.3** or **TLS 1.3 only**, the TLS 1.2 ciphers (**Nginx default** or the Mozilla intermediate list) and **Session tickets**. NimVor writes one snippet, `/etc/nginx/nimvor-tls.conf`, included by every NimVor website and webmail; Nginx is checked and reloaded, and if the check fails nothing changes. Certificates and HSTS stay per website. The panel's own HTTPS is not changed here.

### Services SSL

On **Services SSL**: register the certificate authority account (Let's Encrypt, or another provider that needs External Account Binding details; use a real email address), click **Get a certificate for the host name**, and assign a certificate to the **NimVor panel (web services)** and the **Mail server (SMTP, submission, IMAP)** with **Use**, or go back with **Use the previous certificate again**. **Mail server TLS** sets protocols and ciphers for IMAP and submission; port 25 keeps accepting what the sending server offers.

## Cloudflare

**Cloudflare** in the sidebar connects an API token (permissions Zone.Zone, Zone.DNS, Zone.Zone Settings and Zone.Cache Purge, stored encrypted), lists your zones, and lets you set the SSL mode, **Always Use HTTPS** and **Purge cache**. A separate section restores real visitor addresses behind Cloudflare's proxy.

## Security

- Private keys stay on the server and are never shown in the panel.
- Only open DNS port 53 if you really run authoritative name servers; see [Firewall](/services/firewall).
- Turn on HSTS only after HTTPS works on every name of the site.

## Troubleshooting

:::faq
### A zone shows "out of date" or "not served"
The name server is stopped or not set up. Check the DNS page, then **Load the zone again** in the zone settings.

### I cannot create zones
An administrator has to set **DNS name servers** in Settings first, and the DNS server must be installed and running.

### AutoSSL keeps failing for one site
Open the AutoSSL log. A domain whose DNS does not point to this server cannot be validated; see [Let's Encrypt](/services/letsencrypt) for the usual challenge errors.
:::

## Frequently asked questions

:::faq
### Which DNS servers?
BIND, NSD, Knot DNS and PowerDNS as authoritative servers; NSD cannot sign zones.

### Are certificates renewed automatically?
Yes, by certbot's timer, and renewal reloads whichever web server is active after its configuration test passes.

### Can I keep DNS elsewhere?
Yes. You do not need to create a zone; point the domain's A record at this server at your DNS host.
:::
