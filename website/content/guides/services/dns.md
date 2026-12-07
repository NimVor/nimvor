---
title: DNS (BIND, NSD, Knot DNS, PowerDNS) with NimVor
summary: Host authoritative DNS zones on your server, edit records in the panel, choose between PowerDNS, NSD, Knot DNS and BIND, and turn on DNSSEC where the name server supports it.
updated: 2.16.1
applies: Ubuntu 22.04/24.04, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Panel pages, agent actions, file paths and unit names were checked against the code; installing and running each of the four name servers on every operating system was not repeated for this guide; the screenshot shows the page before BIND is installed
related: email, letsencrypt, firewall
---
A DNS server answers the question "which address belongs to this domain name?". If you want your own server to be the authoritative DNS for your domains, NimVor can run it for you. You edit zones and records in the panel; NimVor writes the zone files, checks them and loads them.

You do not need this if your domains use the DNS of your registrar or another provider. In that case you add the records there instead.

## Overview

- **Four name servers to choose from:** PowerDNS, NSD, Knot DNS and BIND. They all serve the same zones. BIND is the default.
- **The panel keeps the records.** For every change the agent writes the whole zone file with a higher serial number, checks it, loads it and confirms that the server now answers with the new serial. If anything fails, the previous files are restored.
- **Record types:** A, AAAA, CNAME, MX, TXT, NS, SRV, CAA and PTR.
- **Import and export** of zone files in BIND format, bulk turn on, turn off and delete of records, and secondary servers.
- **DNSSEC** on name servers that can sign zones.

## How NimVor integrates it

The panel calls named agent actions and never runs a shell. The agent writes zone files into its own folder, adds one include line to the name server's configuration (only after you confirm), and uses the name server's own checker before each change: `named-checkzone` and `named-checkconf` for BIND, `nsd-checkzone` and `nsd-checkconf` for NSD, `knotc` for Knot DNS, `pdnsutil check-zone` for PowerDNS. When it sets DNS up, it opens ports `53/tcp` and `53/udp` in the [firewall](/services/firewall).

## Install and set up

Open **Hosting → DNS**. If the name server is missing you see "The DNS server (BIND) is not installed on this server." with an **Install BIND** button (needs the right to install packages). It installs the `bind9` package (`bind` on AlmaLinux, Rocky and RHEL) as a background job. The same server appears as **DNS server** on **Server → Components**.

![The DNS page before BIND is installed (NimVor panel, version 2.16.1)](/assets/docs/panel-dns.jpg)

When it is installed but not yet set up, the page offers **Set up and start**. Tick the confirmation that NimVor may add one `include` line for its zones to the name server's configuration file, then press the button. NimVor checks the configuration, starts and enables the service, and opens the DNS ports in the firewall. If the name server does not load the configuration, the previous files are restored and the page shows what the service logged.

On AlmaLinux, Rocky and RHEL, BIND's default configuration listens on localhost only. NimVor changes `listen-on port 53 { 127.0.0.1; };` to `{ any; };` when it wires its zones in.

### Name servers and your registrar

Before you create zones, an administrator sets the name servers in the panel's **Settings**:

- **DNS name servers**: host names separated by commas, for example `ns1.example.com, ns2.example.com`. New zones get NS records for them.
- **DNS hostmaster email**: the contact address in the SOA record (empty uses `hostmaster@<zone>`).
- **Default IPv4 for new zones**: the public address that `@` and `www` point to.

Then, at each domain's registrar, set those name servers for the domain. If a name server is a name inside the zone it serves (such as `ns1.example.com` for `example.com`), the registrar also needs glue records, and NimVor adds the matching A record to the zone using the default IPv4 or the server's own first public address.

## Create a zone

:::steps
1. Open **Hosting → DNS** and press **New zone**.
2. Choose the **Website**. Administrators can choose "none" and type a **Domain** instead; empty uses the website's own domain.
3. Leave **Add the usual records** ticked to get the name server records, `@` and `www` pointing to the default IPv4 (when one is set), an SPF TXT record and a CAA record for `letsencrypt.org`.
4. Press **Create zone**.
:::

A website's own **DNS** tab in the site menu shows the same zone for that site.

## Edit records

Open a zone from the list. Its status says **Live**, **Update pending (serving serial N)** or **Not served by this server**. Under **DNS records** you can filter by type, search, **Export**, **Import** and **Add record**.

In the record form, the buttons **A (domain → IP)**, **CNAME www**, **MX (mail)**, **TXT (SPF)** and **CAA (Let's Encrypt)** fill in common records. Fields are **Type**, **Name** (`@` for the zone itself, otherwise relative, such as `www`), **TTL (seconds)** (0 means the zone default) and a value; MX and SRV also have **Priority**, SRV has **Weight** and **Port**, and CAA has **Flags**, **Tag** and **Value**. Press **Save record**.

Every change is checked and loaded at once. If the DNS server refuses it, nothing changes.

Select records with the checkboxes to **Turn on**, **Turn off** or **Delete** them together. A turned-off record stays in the panel but is not published.

**Import** accepts a zone file in BIND format, uploaded or pasted. Records not yet in the zone are added; the SOA, the name servers at `@` and unsupported lines are left out and listed.

### Zone settings (administrators)

- **Default TTL (seconds)**
- **Secondary servers (IP addresses)**: they may transfer the zone and are notified of changes. With none set, zone transfers are refused.
- **Load the zone again** repeats the load, for example after reinstalling the DNS server.
- **Delete zone** removes all records and the server stops answering for it; you type the zone name to confirm.

## Choose the name server

Open **DNS → Nameserver selection** (needs the right to manage the server). The table compares the four choices:

| Name server | Notes from the panel |
|---|---|
| PowerDNS | Quick answers with many zones, little memory, signs zones itself with keys in a small database. Not a caching resolver, so the server needs another resolver in `resolv.conf`. On Debian and Ubuntu NimVor also installs `pdns-backend-bind`. |
| NSD | Fast and small, built with public name servers in mind. Cannot sign zones. Adding or removing a zone restarts it. |
| Knot DNS | Fast with many zones, signs zones and rolls keys over by itself, loads changes without restarting. NimVor replaces its configuration file and keeps the original next to it as `.pre-nimvor`. |
| BIND | The longest-established, hand-editable, highly configurable, signs zones itself (BIND 9.16 or newer), can also resolve. Uses more memory. |

Choose one, tick the confirmation and press **Select nameserver**. NimVor installs it if needed, writes its configuration for the existing zone files, checks it, stops the current server and starts the new one, and asks it for every zone. If anything fails the old server is started again and the new configuration removed. DNS answers pause for a moment during the switch.

> [!WARNING]
> DNSSEC keys cannot move between name servers. If zones are signed, switching signs them again with new keys (you must replace the DS record at each registrar) or serves them unsigned with NSD (remove the DS record first).

## DNSSEC

On a zone's page, the **DNSSEC** card is shown to administrators. **Turn on DNSSEC** makes the name server create keys and sign the zone. Then publish one of the **DS records** shown (key tag, algorithm, digest type and digest; SHA-256 is the usual choice) at the domain's registrar. Until it is there, the signatures are not trusted. **Turn off DNSSEC** needs the DS record removed at the registrar first, otherwise validating resolvers stop resolving the domain.

## Where the files are

| What | Debian and Ubuntu | AlmaLinux, Rocky, RHEL |
|---|---|---|
| NimVor's zone folder (`db.<zone>` files) | `/etc/bind/nimvor` | `/var/named/nimvor` |
| BIND configuration NimVor adds an include to | `/etc/bind/named.conf.local` | `/etc/named.conf` |
| BIND list of NimVor's zones | `/etc/bind/nimvor/zones.conf` | `/var/named/nimvor/zones.conf` |
| BIND service | `named.service` | `named.service` |
| NSD configuration | `/etc/nsd/nsd.conf.d/nimvor.conf` | `/etc/nsd/nsd.conf` |
| NSD service | `nsd.service` | `nsd.service` |
| Knot DNS configuration (replaced) | `/etc/knot/knot.conf` | `/etc/knot/knot.conf` |
| Knot DNS service | `knot.service` | `knot.service` |
| PowerDNS configuration | `/etc/powerdns/pdns.d/nimvor.conf` | `/etc/pdns/pdns.conf` |
| PowerDNS service | `pdns.service` | `pdns.service` |

The zone folder also holds `.backend` (which name server is in use) and `dnssec-zones` (the signed zones). The zone files begin with a comment that they are managed by NimVor, so do not edit them by hand; changes are overwritten. Here is the start of a generated file:

```bash
# file: /etc/bind/nimvor/db.example.com
; Managed by NimVor (DNS). Do not edit: changes are overwritten.
; serial 2026120701
$ORIGIN example.com.
$TTL 3600
@	IN	SOA	ns1.example.com. hostmaster.example.com. (
		2026120701 ; serial
		...
	)
```

Serials follow the `YYYYMMDDnn` pattern and always increase.

## Service management and checks

Start, stop and restart from **Server → Services**. Useful commands:

```bash
$ systemctl status named --no-pager
$ journalctl -u named -n 50 --no-pager
$ dig @127.0.0.1 example.com SOA +short
$ sudo named-checkconf
$ sudo named-checkzone example.com /etc/bind/nimvor/db.example.com
```

Replace `named` with `nsd`, `knot` or `pdns` for the other name servers.

## Security

- A public authoritative server answers everyone for the zones it hosts. Keep zone transfers limited: with no secondary servers set, transfers are refused.
- Keep the DNS ports in the firewall; only `53/tcp` and `53/udp` are needed.
- Run at least two name servers on different machines for domains that matter; a second server can be a secondary of this one.
- Changes to zones are written to the audit log.

## Troubleshooting

:::faq
### The page says "not set up for NimVor yet" or "set up but not running"
Press **Set up and start**. If it fails, the message includes what the service logged. Check `journalctl -u named`.

### "Set the DNS name servers ... before creating zones"
An administrator must fill in **DNS name servers** in the panel's **Settings**.

### A zone shows "out of date" or "not served"
The name server is not answering with the zone's current serial. Press **Load the zone again** on the zone's page and check that the service is running.

### "The zone cannot be created yet: its name servers are inside it"
The zone needs an address for its own name servers. Set **Default IPv4 for new zones** in **Settings**, then create the zone again.

### The domain still does not resolve
The name servers must also be set at the registrar, and it can take time to propagate. Check with `dig NS example.com`.

### Port 53 is already in use
A resolver such as systemd-resolved may hold `127.0.0.53:53`. NimVor binds NSD to the machine's own addresses in that case; for other conflicts stop the other service.
:::

## Frequently asked questions

:::faq
### Can I switch name servers later?
Yes, on **DNS → Nameserver selection**. The zones move with you; DNSSEC keys do not.

### Does it work with Let's Encrypt?
The default CAA record allows `letsencrypt.org`. For certificates see [Let's Encrypt](/services/letsencrypt).

### Can email records be published here?
Yes. On a mail domain's page, the DNS section can add the MX, SPF, DKIM and DMARC records to a zone hosted here; see [Email](/services/email).

### Does it add the website's DNS record automatically?
New zones get `@` and `www` pointing to the default IPv4 when one is set. Other records you add yourself.
:::
