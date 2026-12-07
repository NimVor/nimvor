---
title: ModSecurity add-on for NimVor
summary: A web application firewall with the OWASP Core Rule Set. ModSecurity inspects each web request against rules and can refuse the ones that look like attacks (SQL injection, cross-site scripting, scanners).
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Command-line examples and file locations for this add-on are not documented here yet and need to be verified against a live server; Screenshots of this add-on's pages are still to be added
related: malware-scans, anti-intrusion
---
ModSecurity inspects each web request against rules and can refuse the ones that look like attacks (SQL injection, cross-site scripting, scanners).

## Purpose and benefits

Most break-ins to websites come through the application, not the server. A firewall in front of the application stops many of them before the code sees the request.

## How it integrates with NimVor

NimVor builds and installs the connector for Nginx (or uses mod_security2 on Apache), loads the OWASP Core Rule Set and keeps it in detection-only mode until you allow blocking. Rule changes are validated before they are loaded, and the events view shows what was matched and where.

## What it adds

- The OWASP Core Rule Set, kept up to date from the panel
- Detection only first, blocking when you decide
- An events view with the rule, the address and the URL
- Switch it on or off per website
- The same rule files on Nginx and on Apache

![The ModSecurity page (NimVor panel, version 2.16.1)](/assets/docs/panel-modsec.jpg)

## Requirements and installation

ModSecurity 3 with Nginx; mod_security2 with Apache. It is installed or switched on from the NimVor panel, as the steps below show; nothing is installed until an administrator asks for it.

## How to use it

:::steps
1. Install the connector from Security, ModSecurity.
2. Watch the events in detection-only mode and exclude rules that hit your own application.
3. Turn blocking on when the log is quiet.
:::

## Who it is for

- Sites that run common PHP applications
- Servers hosting other people's code
- Anyone who wants a second layer after patching

## Compatibility

- Stops many automated attacks
- Detection mode shows the effect before anything is refused

**Limits**

- Needs tuning for unusual applications
- The Nginx connector is built on the server, which takes a few minutes

## Frequently asked questions

:::faq
### Will it block my own visitors?
Not at first: it starts in detection-only mode, so requests are only logged. You turn blocking on after reading the events.

### Does it work on Apache too?
Yes. When Apache is the active web server NimVor uses mod_security2 with the same rule files.

### Can I switch it off for one website?
Yes, each website has its own switch.

:::
