---
title: Website protection in NimVor
summary: Decide who may reach a site, how fast, and what its accounts may run. Traffic limits per website: requests per second or minute from one address to a folder, a URL or the whole site, answered with 429, 503 or a closed connection.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Read from the panel views, services and agent code, not run against a live server; the Apache translation of the rules and the traffic report's time range were not checked; the screenshot shows the Traffic protection page of a website
related: security, websites, monitoring
---
Website protection is the set of per-website tools that decide who may reach a site and how fast: password protection, traffic limits, IP, browser and URL lists, country restrictions, a traffic report and the web application firewall. Server-wide protections such as the firewall and fail2ban are in [Security](/features/security).

## Overview

On a website, the left menu has these protection pages:

| Menu entry | What it is for |
|---|---|
| **Site access** | Password-protect the whole site or one folder (HTTP basic authentication) |
| **Traffic protection** | Rate limits per visitor address |
| **IP, browser & URL lists** | Allow or deny by address, browser or URL |
| **Country restrictions** | Refuse, or only serve, chosen countries |
| **Traffic report** | Requests per hour, refused requests, busiest addresses, with a **Deny** button |
| **Web firewall** | ModSecurity for this website |
| **Headers & cache** | Security headers and cache rules |
| **Malware scan** | Scan this website's files |

## How NimVor integrates it

Rules are saved by the agent and rendered into one configuration file per website, in the `nimvor-protect` folder next to NimVor's Nginx site files (`/etc/nginx/nimvor-protect/<domain>.conf`), included by the website's server blocks. Every change is checked with `nginx -t` first and rolled back if Nginx refuses it. Certificate renewal (`/.well-known/acme-challenge/`) is exempt from every rule. Passwords for site access are stored only as hashes.

## Traffic protection

Open **Websites → (site) → Traffic protection**. A traffic limit stops one visitor from using up a website: above the rate you set, the web server answers with an error instead of loading the page. Limits suit login pages, search and APIs.

![The Traffic protection page of a website (NimVor panel, version 2.16.1)](/assets/docs/panel-traffic.jpg)

:::steps
1. Under **Add or change a limit** enter a **Rule name** (an existing name is changed), such as `login`.
2. Choose **Applies to**: **A folder and below** or **One exact address**, and the **Address** (for example `/wp-login.php`).
3. Set **Allow** a number of requests per **second** or **minute**, and a **Burst** of extra requests allowed at once (default 20 per second and a burst of 40).
4. Optionally tick **Count an address and its browser together** or **Also count images, style sheets, scripts and fonts** (off by default, so a page with many files does not use up its own allowance).
5. Click **Save limit**. A website can have up to 20 limits; each one can be turned off or removed.
:::

Under **When a limit is exceeded**, **Visitors get** one of **429 Too Many Requests**, **503 Service Unavailable** or **Close the connection (no answer)**. Several limits can apply to one request and each counts on its own.

> [!WARNING]
> Visitors are counted by address. Behind a CDN or proxy every visitor has the proxy's address, so one limit would hit them all together. For Cloudflare, turn on **Visitor addresses behind Cloudflare** under **Cloudflare** first (see [DNS and SSL](/features/dns-ssl)).

## IP, browser and URL lists

**IP, browser & URL lists** refuse or always serve visitors by **Address** (one address, a network such as `10.0.0.0/8`, or a range like `10.0.0.1-10.0.0.99`, IPv6 too), **Browser** (the User-Agent contains the text) or **URL** (the path starts with it).

- Add an entry with **Type**, **Rule** (**Deny** or **Allow**), the value and an optional note, then **Save entry**. A website can hold up to 200 entries.
- An **allow** entry wins over a deny entry. Where a network and an address inside it disagree, the more specific one decides: deny `10.0.0.0/8` and allow `10.0.0.5` keeps that address in.
- An allowed address is never counted by the website's traffic limits.
- **When a visitor is refused**, visitors get **403 Forbidden**, **404 Not Found** or **Close the connection (no answer)**.
- **Export** downloads the list; **Import a list** reads one entry per line, such as `deny ip 203.0.113.0/24`, `allow url /api/` or `deny ua BadBot  # note`, and either adds to or replaces the list.

An administrator can keep a server-wide list under **Security → Website Access Lists** (up to 1000 entries).

## Country restrictions

**Country restrictions** refuses visitors from chosen countries, or serves only visitors from them. The country of an address comes from the DB-IP country database and is approximate: use it to cut unwanted traffic, not as a legal barrier. If the database is not loaded the page says so; an administrator loads it under **Security → Brute Force Protection → Countries Management**.

## Traffic report

**Traffic report** reads the website's own access log. It shows requests per hour (refused or limited requests in red), the most refused addresses, the busiest addresses, the most refused and most requested URLs, and a country ranking. Next to a refused address, **Deny** adds it to the website's list.

## Site access (password protection)

**Site access** password-protects the whole website or one folder: visitors get the browser's sign-in prompt and need the user name and password you set. Search engines and the public cannot see what is behind it. **Turn off** removes the protection for an address.

## Web firewall and Anti-Intrusion

- **Web firewall** shows ModSecurity's rules and recent events for the website and lets you switch it on or off for that site. Install and tune it under **Security → ModSecurity**; see [ModSecurity](/addons/modsecurity).
- **Security → Anti-Intrusion** logs the programs service and website accounts start and lets you blacklist programs they may not run; see [Anti-Intrusion](/addons/anti-intrusion). A blacklist raises the bar but is not a wall, so use it next to the firewall, the web application firewall and malware scans.
- **Security → Brute Force Protection** watches failed sign-ins to NimVor, webmail, SSH, IMAP/POP3, SMTP and FTP and blocks addresses and accounts that keep failing; it has its own whitelist of addresses that are never blocked.

## Security

- Allow your own address in the lists before you deny a network that contains it.
- Start with a generous rate and burst, and watch the **Traffic report** before tightening.
- Do not rely on country rules as a security boundary.

## Troubleshooting

:::faq
### Visitors get 429 on a busy page
The limit counts too much. Raise the rate and burst, or leave **Also count images, style sheets, scripts and fonts** off.

### All visitors seem to share one limit
The site is behind a CDN or proxy, so every visitor has its address. Restore the real visitor address first.

### I locked myself out with a deny rule
Allow your address in the list (an allow entry wins), or remove the deny entry from **IP, browser & URL lists**.
:::

## Frequently asked questions

:::faq
### What does a traffic limit count?
Requests per second or minute from one address to a folder, a URL or the whole site. Images, style sheets and scripts are not counted unless you ask.

### Do rules block certificate renewal?
Never: certificate renewal is exempt from every rule.

### Do these work on Apache?
The agent has Apache versions of the limits, lists and country rules, so the same pages are used when Apache serves the site.
:::
