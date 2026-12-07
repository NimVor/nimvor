---
title: What happens to your other websites when you switch to Apache
slug: what-happens-to-your-other-websites-when-you-switch-to-apache
excerpt: Apache's configuration is written only for the websites NimVor manages. How the switch warns you about the others, and how to import them first.
date: 2026-12-07
---
The switch from Nginx to Apache is checked step by step and returns to Nginx by itself if anything differs. There is one thing the checks cannot repair for you: a website that exists only in a hand-written Nginx file.

## Why they would stop being served

NimVor writes Apache's configuration for the websites it manages. Files named `nimvor-*` in Nginx's configuration are its own. A server that grew before NimVor, or by hand, may also have sites in files NimVor did not create. After the switch Nginx no longer runs, and Apache has no configuration for those sites, so they would stop being served.

## The warning

When you open Server, Web Server, Engines, the page lists every enabled website found in Nginx's configuration that NimVor did not create, and asks you to tick a confirmation before *Switch to Apache*. The agent enforces this too: without the confirmation the switch is refused with the same list. Switching back to Nginx asks for nothing, because Nginx's configuration is archived and restored.

## Keep them: import them first

1. Open Websites. Sites found on the server but not managed by NimVor are listed under *Other websites on this server*.
2. Use *Import existing* for each. NimVor takes it over without downtime and the import can be undone.
3. Open the Web Server page again. When the list is empty, nothing is asked.

Imported websites are written for Apache like any other, and the migration preview shows what cannot be carried over.

## Or accept it

If a listed site is not needed any more, tick the confirmation. After the switch you can still go back to Nginx at any time and the sites are served again.
