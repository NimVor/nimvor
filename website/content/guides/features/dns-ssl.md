---
title: DNS and SSL in NimVor
summary: Zones and certificates that are checked before they go live. Authoritative zones: A, AAAA, CNAME, MX, TXT, NS, SRV and CAA, with templates and secondaries.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Step-by-step screens and exact option names for this feature are not documented here yet and need to be verified against a live server; Screenshots of this feature's pages are still to be added
related: websites, email, security
---
Zones and certificates that are checked before they go live.

## Overview

This feature groups what NimVor does for **dns and ssl**. Everything below describes what NimVor does today.

## Capabilities

- Authoritative zones: A, AAAA, CNAME, MX, TXT, NS, SRV and CAA, with templates and secondaries
- Choose the name server software: BIND, NSD, Knot DNS or PowerDNS, all serving the same zone files, with the trade-offs shown and the previous server put back if the switch fails
- DNSSEC: sign zones served by BIND, Knot DNS or PowerDNS and hand the DS record to your registrar
- Every zone is validated with `named-checkzone` and the serial is verified after each reload
- AutoSSL: Let's Encrypt for every website with renewals and a log, plus custom certificates, keys and CSRs
- HTTPS redirect, HSTS, TLS protocol and cipher settings, and certificates for the panel, mail server and host name
- A Cloudflare page for CDN and DNS through your own Cloudflare account

## How it works

:::steps
1. Zones are generated from your records and checked with `named-checkzone` before the name server reloads; the serial is verified afterwards.
2. You choose the name server software; all of them serve the same zone files, and the previous server is put back if a switch fails.
3. AutoSSL requests and renews Let's Encrypt certificates for every website and logs each renewal.
:::

## Where to find it

In the panel: **DNS and Websites → (site) → SSL / HTTPS**.

![The DNS page (NimVor panel, version 2.16.1)](/assets/docs/panel-dns.jpg)

## Benefits

- A broken zone never goes live
- Switch name server software without rebuilding zones
- Certificates renew on their own

## Configuration options

- BIND, NSD, Knot DNS or PowerDNS
- DNSSEC with the DS record for your registrar
- Custom certificates, keys and CSRs
- HSTS, TLS protocols and ciphers

## Who it is for

- Every site with a domain
- Hosts running their own name servers

## Frequently asked questions

:::faq
### Which DNS servers?
BIND, NSD, Knot DNS and PowerDNS as authoritative servers.

### Are certificates renewed automatically?
Yes, with Let's Encrypt, and renewal follows whichever web server is active.

:::
