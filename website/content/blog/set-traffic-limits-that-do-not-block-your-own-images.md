---
title: Set traffic limits that do not block your own images
slug: set-traffic-limits-that-do-not-block-your-own-images
excerpt: A limit on the whole site used to count every image, style sheet and script, so a busy page could get 429 for its own pictures. How limits count requests now, and how to choose a sensible rate.
date: 2026-12-07
---
A traffic limit says how many requests one address may make to a folder, a URL or the whole site in a second or a minute. It is the quickest way to slow down scrapers and password guessers. It can also go wrong: one page can load dozens of images, style sheets and scripts at once.

## What changed

A rule on `/` used to count every one of those files. A visitor opening a page with fifty images used up a small allowance on the page itself, and the images that did not fit were answered with `429 Too Many Requests`. The page looked half loaded, although every image existed.

Since release 2.16 a rule **does not count static files** (images, style sheets, scripts, fonts, audio and video) unless you tick *Also count images, style sheets, scripts and fonts*. A rule for exactly one file, such as a login script, still applies to that file. This works the same on Nginx and on Apache.

## Apply it to rules you already have

Existing rules keep their old behaviour until the website's configuration is written again. Open the website, then Traffic limits, and save a rule (or switch it off and on). The rules table now says whether files are counted.

## Choosing a rate

- **Protect the dangerous URLs, not the whole site.** `/wp-login.php`, `/xmlrpc.php` and search pages are better targets than `/`.
- **Allow a burst.** Burst is how many extra requests may arrive at once before the limit answers. A page load is a burst; 10 to 20 suits most sites.
- **Count per browser only when you need to.** Counting an address and its browser together is gentler for offices that share one address.
- **Allow your own addresses.** Entries in the allow list are never limited, and certificate renewal is never blocked by any rule.

## Check the result

The traffic report shows refused requests, the busiest addresses and the URLs they hit. If real visitors appear among the refused, raise the rate or the burst, or move the rule to a narrower path.
