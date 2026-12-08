---
title: Page cache add-on for NimVor
summary: Let Nginx keep finished PHP pages and serve repeat visits without starting PHP or touching the database, per website, with a lifetime you choose and a button to empty it.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, AlmaLinux, Rocky Linux and RHEL 9 · PHP websites served by Nginx
status: verified
related: wordpress-toolkit, modsecurity
---
A page cache keeps the finished HTML of a page so that later visits do not run PHP or the database again. NimVor uses Nginx's own FastCGI cache, switched on per website.

## Overview

- **Per PHP website.** The switch is on a website's **Headers & cache** page, on the **Cache rules** tab. It is only for websites whose type is PHP.
- **Off by default.**
- **Only plain public pages are kept.** Personal and sensitive pages are never cached (see below).
- **A purge button** empties one website's cache at once.
- **Nginx and Apache.** Apache uses mod_cache_disk with the same rules; the header is `X-Cache` instead of `X-Page-Cache`.

## How NimVor integrates it

- NimVor writes a `fastcgi_cache_path` and cache settings into the website's Nginx configuration, and a separate cache zone for each website. The host name is part of every cache key, so one website can never be served another's pages.
- Each website has its own cache folder under `/var/cache/nimvor-fastcgi/`, owned by the web server's account with mode 0700, so no website's PHP account can read another's cached pages. Each cache is limited to 256 MB on disk.
- Cached responses are for status 200 and 301 and only for `GET` and `HEAD`. While PHP is slow or failing, a stale page can be served for a short time.
- Like every other website change, the configuration is checked with `nginx -t` and the previous working file is kept if anything fails.
- Turning the cache off, or deleting the website, removes its cached pages.

## Turn it on

:::steps
1. Open the website and choose **Headers & cache** in its menu, then the **Cache rules** tab.
2. Switch on **Page cache (Nginx keeps finished pages and serves them without running PHP)**.
3. Choose **Keep a page for**: 1 minute, 5 minutes, 10 minutes (recommended, the default), 30 minutes, 1 hour, 6 hours or 1 day.
4. Press **Save and apply**.
:::

Check that it works by loading a public page twice and looking at the response header `X-Page-Cache`:

```bash
$ curl -sI https://example.com/ | grep -i x-page-cache
x-page-cache: MISS
$ curl -sI https://example.com/ | grep -i x-page-cache
x-page-cache: HIT
```

The header can be `HIT`, `MISS`, `BYPASS`, `EXPIRED` or `STALE`. `BYPASS` means the request was deliberately skipped.

## What is never cached

Whatever you choose, these always go to PHP and are not stored:

- sign-in, registration and password pages, administration areas (`/wp-admin`, `/administrator`, `/admin` and similar), accounts, carts and checkouts, and API endpoints;
- extra paths you list under the Cache rules tab as never cached publicly;
- requests with an `Authorization` header or a session or sign-in cookie, so visitors who are signed in always get live pages;
- every request that is not `GET` or `HEAD`;
- any address with a query string, a `%`-encoded character or a `;`;
- any response that sets a cookie or that the application marks private or no-store.

Paths are matched on the address the visitor asked for, so `/my-account/` is recognised even when it is rewritten to `index.php`.

> [!WARNING]
> If a website's PHP code shows personal content without a cookie (for example content by IP address or by browser), leave the page cache off for it.

## Empty the cache

When the cache is on, the same tab has **Empty the page cache**. It removes everything cached for that website, after a confirmation, and changes nothing else. Do this after publishing or changing a page, because a changed page can show its old version until its lifetime is over. It is refused with "The page cache is not turned on for this website" when the cache is off.

## Files and locations

| What | Where |
|---|---|
| A website's cached pages | `/var/cache/nimvor-fastcgi/<id>/` (a hashed name, never the domain) |
| The website's Nginx configuration | `nimvor-<domain>.conf` in NimVor's Nginx folder (`/etc/nginx/sites-available` on Ubuntu, `/etc/nginx/nimvor-available` on RHEL family) |

```bash
$ sudo ls /var/cache/nimvor-fastcgi/
$ sudo nginx -t
```

## Security

- Each website has its own folder and cache key, so websites cannot read each other's pages.
- Signed-in visitors, carts and sensitive paths are never cached.
- The cache is checked and rolled back like any other Nginx change.

## Troubleshooting

:::faq
### I do not see the Page cache switch
It is shown only for PHP websites, and the website needs the **Headers & cache** page (it needs permission to manage the website).

### "The page cache is for PHP websites"
The website's type is not PHP. Static websites do not use it.

### The header always says BYPASS
The request matched a rule that skips the cache: a query string, a cookie, an `Authorization` header, a non-GET method or a sensitive path. Test with a plain public address and no cookies.

### I published a change and visitors still see the old page
Press **Empty the page cache**, or wait for the lifetime to end.

### Does it work on Apache?
It does work on Apache since 2.21.0, with the same rules; look at the `X-Cache` header (`HIT` or `MISS`) instead of `X-Page-Cache`. On an older version it only works while Nginx serves the website.
:::

## Frequently asked questions

:::faq
### Will it show stale pages?
For up to the lifetime you chose, unless you empty the cache. Visitors with a session, login or cart cookie bypass it.

### Is Brotli part of this?
No. Brotli compression is a separate switch on the same tab and is on by default when the Nginx Brotli module is loaded.

### How much disk does it use?
At most 256 MB per website.
:::
