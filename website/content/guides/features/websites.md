---
title: Websites and domains in NimVor
summary: Host PHP, static and reverse-proxy sites without hand-editing Nginx. Nginx virtual hosts with aliases, redirects and subdomains, and a validated reload (`nginx -t`) with automatic rollback.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Step-by-step screens and exact option names for this feature are not documented here yet and need to be verified against a live server; Screenshots of this feature's pages are still to be added
related: php, dns-ssl, protection
---
Host PHP, static and reverse-proxy sites without hand-editing Nginx.

## Overview

This feature groups what NimVor does for **websites and domains**. Everything below describes what NimVor does today.

## Capabilities

- Nginx virtual hosts with aliases, redirects and subdomains, and a validated reload (`nginx -t`) with automatic rollback
- A separate PHP-FPM pool per site, several PHP versions side by side and per-site settings
- One page per website: files, databases, email, DNS, SSL, PHP, cron, logs and backups
- Take over an existing site: files are copied, Nginx switches in one reload, and the import can be undone
- Discovery finds websites that already run on the server so you can adopt them
- Git deployment with webhooks, and an IP address overview showing which sites use which address
- A page cache for PHP websites and Brotli compression, switched on per website, with a purge button
- Nginx by default, or Apache: every website and the panel are rendered for Apache, tested on a private copy, compared with Nginx and switched with an archive of Nginx's configuration and an automatic return to Nginx if anything differs or the switch is interrupted
- Tomcat for Java applications, kept on 127.0.0.1 behind the web server
- Environment variables per website, and quick PHP-FPM and Nginx settings from the websites list

## How it works

:::steps
1. You create a website (or adopt one that already runs) and NimVor writes its Nginx virtual host, its system user and its own PHP-FPM pool.
2. Every change to Nginx is generated, checked with `nginx -t` and only then reloaded; the previous working file is kept so a refused change is rolled back.
3. The website page gathers files, databases, email, DNS, SSL, PHP, cron, logs and backups for that site in one place.
:::

## Where to find it

In the panel: **Websites, then a website**.

![The website overview (NimVor panel, version 2.16.1)](/assets/docs/panel-site.jpg)

## Benefits

- No hand-edited Nginx files and no reload of a broken configuration
- Sites are isolated from each other by user and PHP-FPM pool
- Existing sites can be taken over without downtime and the import can be undone

## Configuration options

- Site type: PHP, static or reverse proxy
- Aliases, redirects and subdomains
- PHP version and php.ini values per site
- Page cache and Brotli compression per site
- Environment variables
- Web server: Nginx or Apache, and Tomcat for Java

## Who it is for

- Hosts running many sites for customers
- Agencies that adopt existing sites
- Anyone who wants a tested web server configuration

## Frequently asked questions

:::faq
### Can I take over a site that already runs?
Yes. Discovery finds it, files are copied, Nginx switches in one reload, and the import can be undone.

### Does every site get its own PHP?
Each website gets its own system user and PHP-FPM pool, with the PHP version you choose.

### Which web servers are supported?
Nginx by default and Apache as a verified alternative; Tomcat serves Java behind either.

:::
