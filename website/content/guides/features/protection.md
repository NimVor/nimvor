---
title: Website protection in NimVor
summary: Decide who may reach a site, how fast, and what its accounts may run. Traffic limits per website: requests per second or minute from one address to a folder, a URL or the whole site, answered with 429, 503 or a closed connection.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Step-by-step screens and exact option names for this feature are not documented here yet and need to be verified against a live server; Screenshots of this feature's pages are still to be added
related: security, websites, monitoring
---
Decide who may reach a site, how fast, and what its accounts may run.

## Overview

This feature groups what NimVor does for **website protection**. Everything below describes what NimVor does today.

## Capabilities

- Traffic limits per website: requests per second or minute from one address to a folder, a URL or the whole site, answered with 429, 503 or a closed connection
- IP, browser and URL lists, per website and server-wide: allow and deny by address, network or range, by User-Agent and by path, with import and export
- Country restrictions: refuse visitors from chosen countries, or serve only visitors from them
- A traffic report per website: requests per hour, refused requests, the busiest addresses, URLs and browsers, a country ranking and ModSecurity events, with a Deny button
- Anti-Intrusion: a log of every program a service or website account starts, and a blacklist of programs it may not run
- Every change to Nginx is checked with `nginx -t` and rolled back if it is refused; certificate renewal is never blocked

## How it works

:::steps
1. Rules you create for a website or for the whole server are turned into Nginx configuration.
2. Each change is validated with `nginx -t` first and rolled back if it is refused; certificate renewal is never blocked by a rule.
3. The traffic report reads the site's own access log, so what you see is what the server really answered.
:::

## Where to find it

In the panel: **Websites → (site) → Traffic limits, Access lists and Security**.

![The Traffic limits page of a website (NimVor panel, version 2.16.1)](/assets/docs/panel-traffic.jpg)

## Benefits

- Slow down or refuse abusive visitors without touching configuration files
- See who is hitting a site and block them from the report
- Know what programs a website account runs

## Configuration options

- Request limits per address, folder, URL or site
- Allow and deny lists by address, network, browser and path
- Country allow or deny
- Programs a website account may not run

## Who it is for

- Sites under scanning or scraping
- Shared servers
- Shops that must keep some countries out

## Frequently asked questions

:::faq
### What does a traffic limit count?
Requests per second or minute from one address to a folder, a URL or the whole site. Images, style sheets and scripts are not counted unless you ask.

### Do rules block certificate renewal?
Never: certificate renewal is exempt from every rule.

### Do these work on Apache?
Yes, limits, lists and country rules are translated for Apache.

:::
