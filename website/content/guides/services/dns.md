---
title: DNS (BIND, NSD, Knot DNS, PowerDNS) with NimVor
summary: Authoritative zones, with a choice of name server. NimVor serves your domains' zones with the name server you choose.
updated: 2.16.1
applies: Ubuntu 22.04/24.04, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Configuration file locations, command-line examples and log paths are not documented here yet and need to be verified against a live server before they are added; Screenshots of this component's pages are still to be added
related: email, letsencrypt
---
NimVor serves your domains' zones with the name server you choose.

## Overview

Keeping DNS next to the websites and mail it describes avoids mismatches.

## How NimVor integrates it

Zones are validated with `named-checkzone` and the serial verified after each reload; all four servers serve the same zone files and the previous server is put back if a switch fails. BIND, Knot DNS and PowerDNS can sign zones with DNSSEC.

## What you can do

- A, AAAA, CNAME, MX, TXT, NS, SRV and CAA records
- Templates and secondaries
- DNSSEC

![The DNS page (NimVor panel, version 2.16.1)](/assets/docs/panel-dns.jpg)

## How it works

:::steps
1. Create a zone for a domain.
2. Edit records; NimVor checks the zone before loading it.
3. Sign it with DNSSEC if you want.
:::

## Installation and enablement

Open **Server → Components** to see whether it is installed and running, and to install it. The web, full and minimal setup profiles install the components their profile needs; on a desktop or laptop no profile is applied. Installation runs as a background job whose log you can follow, and the installer checks that nothing the desktop or the server stands on is removed or replaced.

## Supported versions

The versions your operating system's packages provide.

## Management and monitoring

Start, stop, restart and enable at boot from **Server → Services**. The **Components** page shows the state of what is installed, and **Server → Logs** has the system logs with a live tail. Removing it is a planned, confirmed step that keeps its data on disk.

## Who it is for

- Hosts running their own name servers
- Domains that need one-click mail records

## Advantages and things to know

**Advantages**

- Validated before it goes live

**Things to know**

- Your registrar must point the domain at your name servers

## Frequently asked questions

:::faq
### Which servers can it manage?
BIND, NSD, Knot DNS and PowerDNS, as authoritative servers.

### Is it a resolver?
No. It serves your zones only.

:::
