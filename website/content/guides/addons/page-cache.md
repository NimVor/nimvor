---
title: Page cache add-on for NimVor
summary: Serve repeat visits to PHP pages straight from the web server. A page cache keeps the finished HTML of a page so that later visits do not run PHP or the database again.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Command-line examples and file locations for this add-on are not documented here yet and need to be verified against a live server; Screenshots of this add-on's pages are still to be added
related: wordpress-toolkit, modsecurity
---
A page cache keeps the finished HTML of a page so that later visits do not run PHP or the database again.

## Purpose and benefits

It makes busy pages faster and lets a small server carry more visitors.

## How it integrates with NimVor

It is switched on per website with Nginx's own cache; a purge button clears it. Logged-in visitors and other personal pages are not cached. On Apache it is not translated, and the migration preview says so.

## What it adds

- Per website, with a purge button
- Brotli compression beside it
- Pages for logged-in visitors are not cached
- Reported in the Apache migration preview

![A website's Settings page (NimVor panel, version 2.16.1)](/assets/docs/panel-siteset.jpg)

## Requirements and installation

Built into Nginx. It is installed or switched on from the NimVor panel, as the steps below show; nothing is installed until an administrator asks for it.

## How to use it

:::steps
1. Open the website and switch the page cache on.
2. Visit a page twice; the second answer comes from the cache.
3. Purge after a big change.
:::

## Who it is for

- Blogs and brochure sites
- Busy WordPress sites

## Compatibility

- Big speed-up for repeat visits
- Easy to purge

**Limits**

- Not available while Apache serves

## Frequently asked questions

:::faq
### Will it show stale pages?
Use the purge button after publishing; visitors with a session, login or cart cookie bypass the cache.

:::
