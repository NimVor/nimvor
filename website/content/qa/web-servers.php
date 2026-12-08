<?php

return [
    [
        'id' => 'which-web-server',
        'q' => 'Which web server does NimVor use?',
        'a' => <<<'MD'
Nginx by default. Apache is an optional alternative, and Tomcat serves Java applications behind either.

Nginx and Apache are the two web-server choices; Tomcat is a Java runtime that either of them proxies to, not a third web server.
MD,
        'related' => [['Nginx guide', '/services/nginx'], ['Apache guide', '/services/apache'], ['Tomcat guide', '/services/tomcat']],
        'popular' => true,
        'keywords' => 'nginx apache tomcat default engine',
        'check' => '',
    ],
    [
        'id' => 'switch-to-apache',
        'q' => 'How do I switch to Apache?',
        'a' => <<<'MD'
Open **Server → Web Server**, then the **Engines** tab, and press **Switch to Apache**. NimVor installs Apache privately, tests every website and the panel on a copy, switches, checks again and returns to Nginx by itself if anything differs.

:::steps
1. Open **Server → Web Server**. The **Overview** tab shows which server is active and who owns ports 80 and 443.
2. Optionally open **Migration preview** to see what cannot be carried over. It changes nothing.
3. Open **Engines** and press **Switch to Apache**.
4. Follow the job log (`Step n of 10`). Steps 1 to 8 leave the live web server untouched; only steps 9 and 10 change what serves your sites.
:::

The way back is the same button, **Switch to Nginx**.
MD,
        'related' => [['Apache guide', '/services/apache'], ['Switching the web server', '/resources/blog/switch-the-web-server-between-nginx-and-apache']],
        'popular' => true,
        'keywords' => 'change engine nginx to apache cutover',
        'check' => '',
    ],
    [
        'id' => 'hand-made-sites-on-apache',
        'q' => 'Will websites I created by hand keep working on Apache?',
        'a' => <<<'MD'
No. Apache's configuration is written only for the websites NimVor manages. The switch lists the others and needs your confirmation first; import them on the **Websites** page to keep them.

If you switched anyway, press **Switch to Nginx**, import the sites, then switch again.
MD,
        'related' => [['Other websites when you switch', '/resources/blog/what-happens-to-your-other-websites-when-you-switch-to-apache'], ['Apache guide', '/services/apache']],
        'check' => '',
    ],
    [
        'id' => 'what-differs-on-apache',
        'q' => 'What differs on Apache?',
        'a' => <<<'MD'
A few answers differ from Nginx. The migration preview lists everything that cannot be carried over, and nothing is dropped silently.

The main differences:

- The page cache works on Apache too, but the header differs: `X-Cache` says `HIT` or `MISS`, and `X-Page-Cache` only says `BYPASS`.
- Free-form Nginx directives are not translated.
- Where Nginx closes a connection on a traffic limit (`444`), Apache answers `429`.
- A limit that counts address plus browser counts the address alone on Apache.
- `PATH_INFO` can differ slightly for paths like `/index.php/extra/path`.
MD,
        'related' => [['Apache guide', '/services/apache']],
        'check' => '',
    ],
    [
        'id' => 'openlitespeed',
        'q' => 'Is OpenLiteSpeed supported?',
        'a' => <<<'MD'
No. NimVor does not manage OpenLiteSpeed. Only Nginx and Apache are web-server choices.
MD,
        'related' => [['Apache guide', '/services/apache']],
        'check' => '',
    ],
    [
        'id' => 'nginx-site-files',
        'q' => 'Where are the Nginx files for my websites, and which ones belong to NimVor?',
        'a' => <<<'MD'
NimVor writes only files named `nimvor-*` and leaves everything else in `/etc/nginx` alone. The folders depend on the operating system family.

| What | Ubuntu | AlmaLinux, Rocky, RHEL |
|---|---|---|
| A website's file | `/etc/nginx/sites-available/nimvor-<domain>.conf` | `/etc/nginx/nimvor-available/nimvor-<domain>.conf` |
| Enabled (a link) | `/etc/nginx/sites-enabled/` | `/etc/nginx/conf.d/` |
| Panel's own site | `/etc/nginx/sites-available/nimvor-panel.conf` | `/etc/nginx/nimvor-available/nimvor-panel.conf` |
| Server-wide tuning | `/etc/nginx/conf.d/zz-nimvor-tuning.conf` | same |

A site's document root is `/home/nimvor/<domain>/public_html` and its logs are in `/home/nimvor/<domain>/logs/`. Each generated file starts with a "Managed by NimVor" header.
MD,
        'related' => [['Nginx guide', '/services/nginx']],
        'os' => 'Paths differ between Ubuntu (sites-available) and AlmaLinux, Rocky and RHEL (nimvor-available).',
        'keywords' => 'sites-available sites-enabled conf.d nimvor-panel.conf where config',
        'check' => '',
    ],
    [
        'id' => 'change-nginx-settings',
        'q' => 'How do I change Nginx settings safely?',
        'a' => <<<'MD'
Use the panel, not the files. Every change is generated, checked with `nginx -t` and applied with a reload only if the check passes; if it fails, the previous working file is put back.

- **Server → Nginx**: state of Nginx, **Test config** and **Reload** buttons, and server-wide tuning (max upload size, keep-alive, timeouts, gzip, Brotli, hide the Nginx version).
- **Websites** list, **Nginx** button of a site: that site's timeouts, buffers, gzip and a few allowed extra directives. An empty field keeps the server-wide value.
- A website's **Headers & cache** and **Redirects** pages for security headers, the page cache and redirects.

> [!WARNING]
> Do not edit `nimvor-*.conf` files. They are overwritten the next time the website is saved. Put your own configuration in a file that is not named `nimvor-*`, for example `/etc/nginx/conf.d/my-extras.conf`, then run `sudo nginx -t`.
MD,
        'related' => [['Nginx guide', '/services/nginx']],
        'keywords' => 'edit nginx.conf overwritten hand edit tuning',
        'check' => '',
    ],
    [
        'id' => 'nginx-test-reload',
        'q' => 'How do I test and reload Nginx?',
        'a' => <<<'MD'
In the panel open **Server → Nginx** and press **Test config** (runs `nginx -t`) or **Reload** (tests first, then reloads). From a shell:

```bash
$ sudo nginx -t
$ sudo systemctl reload nginx
```

A reload keeps open connections; a restart drops them, so restart only when Nginx itself misbehaves. Start, stop and restart are under **Server → Services**.
MD,
        'related' => [['Nginx guide', '/services/nginx']],
        'check' => '',
    ],
    [
        'id' => 'nginx-413-upload-size',
        'q' => 'Why do uploads fail with 413 Request Entity Too Large?',
        'a' => <<<'MD'
The request body is bigger than a limit on the way. Raise all the limits that apply, to the same size or more:

:::steps
1. **Server → Nginx**, **Max upload size (MB)** (server-wide), or the website's **Settings → Max request body (MB)** (default 64, range 1 to 4096).
2. The website's PHP page: `upload_max_filesize` and `post_max_size`.
3. Test and reload; the panel does it when you save.
:::

> [!NOTE]
> A very large upload may also need longer timeouts; see the website's **Nginx** window.
MD,
        'related' => [['Nginx guide', '/services/nginx'], ['PHP guide', '/services/php']],
        'keywords' => 'client_max_body_size upload_max_filesize post_max_size 413 too large',
        'check' => 'The default of 64 for the website Settings field and its 1 to 4096 range come from the Websites guide; not re-read in the panel form code line by line.',
    ],
    [
        'id' => 'custom-nginx-directives',
        'q' => 'Can I add my own Nginx directives to a website?',
        'a' => <<<'MD'
Only a safe subset. The website's **Nginx** window (Websites list) has **More directives**, one per line, limited to an allow-list: `client_body_buffer_size`, `client_header_buffer_size`, `large_client_header_buffers`, `client_header_timeout`, `keepalive_requests`, `reset_timedout_connection`, `tcp_nodelay`, `tcp_nopush`, `limit_rate_after`, the `fastcgi_*` and `proxy_*` timeouts and buffers, `proxy_buffering`, and `gzip_min_length`, `gzip_vary`, `gzip_proxied`, `gzip_types`.

Values may use only letters, digits and `. _ : / * + -`, so a line cannot break out of its directive. Free-form `location` blocks and `proxy_pass` lines are not accepted. For anything else use a reverse-proxy website, the redirect and header pages, or your own non-`nimvor-*` file in `conf.d`.
MD,
        'related' => [['Nginx guide', '/services/nginx']],
        'limits' => 'Free-form directives are not translated to Apache.',
        'keywords' => 'location block include snippet proxy_pass extra directives',
        'check' => '',
    ],
    [
        'id' => 'reverse-proxy-site',
        'q' => 'How do I put a website in front of an application on another port?',
        'a' => <<<'MD'
Create a **Reverse proxy** website.

:::steps
1. **Websites → Add site**, choose **Reverse proxy**.
2. Enter the domain and the **Upstream address**, for example `http://127.0.0.1:3000`.
3. Create the site, then issue a certificate on its **SSL / HTTPS** page.
:::

NimVor builds the proxy block and sets the usual headers. For Node.js and Python sites it also runs your application as a service on a port you choose. For Java use [Tomcat](/services/tomcat).
MD,
        'related' => [['Nginx guide', '/services/nginx'], ['Tomcat guide', '/services/tomcat']],
        'keywords' => 'proxy_pass upstream backend port 3000',
        'check' => '',
    ],
    [
        'id' => 'apache-files-htaccess',
        'q' => 'Where are the Apache files, and does .htaccess work?',
        'a' => <<<'MD'
NimVor runs its own Apache instance and does not touch the distribution's Apache.

| What | Path |
|---|---|
| Live configuration | `/etc/nimvor-apache-live/httpd.conf` |
| Staging configuration | `/etc/nimvor-apache/` |
| Live service | `nimvor-apache.service` |
| Logs | `/var/log/nimvor-apache-live/` |

Do not edit these files: they are rewritten from your websites. **`.htaccess` is ignored by default**, because Nginx never reads it and NimVor keeps both servers alike. If an application needs it, open the website's **Advanced** page and choose **.htaccess files (Apache)**: *Common directives* (rewrites, redirects, headers, error pages, expiry) or *Every directive*. Nginx still ignores the file, so the rules stop working if the website goes back to Nginx. Access rules and PHP settings are not accepted in *Common directives*; use the website's own pages for them.

```bash
$ sudo apache2 -t -f /etc/nimvor-apache-live/httpd.conf
$ sudo systemctl reload nimvor-apache
```
MD,
        'related' => [['Apache guide', '/services/apache']],
        'os' => 'The test command is apache2 on Ubuntu and httpd on AlmaLinux, Rocky and RHEL.',
        'keywords' => 'htaccess AllowOverride rewrite rules httpd',
        'check' => '',
    ],
    [
        'id' => 'tomcat-java',
        'q' => 'How do I run a Java application with Tomcat?',
        'a' => <<<'MD'
Install Tomcat from **Server → Web Server → Java (Tomcat)** (press **Install**). NimVor installs the distribution's Tomcat (10 or 9) and keeps every connector on `127.0.0.1`. Deploy your `.war` into Tomcat, then create a **Reverse proxy** website pointing at `http://127.0.0.1:8080` (use the connector port shown on the page).

Never open Tomcat's ports in the firewall: Nginx or Apache stays in front. Removing Tomcat keeps your web applications on disk.
MD,
        'related' => [['Tomcat guide', '/services/tomcat'], ['Run Java with Tomcat', '/resources/blog/run-java-applications-with-tomcat']],
        'keywords' => 'war java servlet tomcat10 tomcat9',
        'check' => '',
    ],
    [
        'id' => 'traffic-limits-static-files',
        'q' => 'Do traffic limits count images, style sheets and scripts?',
        'a' => <<<'MD'
Not since 2.16.0. A traffic limit on `/` used to count every file of a page, so a page with many images used up its own allowance and the rest answered 429. Static files are now skipped on Nginx and Apache unless the rule has **Also count images, style sheets, scripts and fonts** ticked. A rule for exactly one file still applies to that file.

To apply the new behaviour to an older rule, open the website's **Traffic limits** page and save the rule again.
MD,
        'since' => '2.16.0',
        'related' => [['Website protection', '/features/protection'], ['Limits that spare your images', '/resources/blog/set-traffic-limits-that-do-not-block-your-own-images']],
        'keywords' => '429 too many requests images rate limit limit_req',
        'check' => '',
    ],
    [
        'id' => 'security-headers-hsts',
        'q' => 'How do I set security headers and HSTS for a website?',
        'a' => <<<'MD'
Open the website, then **Headers & cache**, **Security headers** tab. You can set framing protection, a Content Security Policy, the referrer policy, the permissions policy and HSTS, then press **Save and apply**. **Restore defaults** removes your choices. `X-Content-Type-Options: nosniff` is always sent.

HSTS needs working HTTPS with plain HTTP redirected to it, so the switch stays disabled until that is set up under **SSL / HTTPS**. Browsers keep the setting for the whole time you choose, so turn it on only when HTTPS works for the site and every subdomain you include.
MD,
        'related' => [['Let\'s Encrypt guide', '/services/letsencrypt']],
        'keywords' => 'Strict-Transport-Security CSP clickjacking X-Frame-Options referrer-policy',
        'check' => '',
    ],
    [
        'id' => 'page-cache',
        'q' => 'How do I turn on the page cache?',
        'a' => <<<'MD'
Open the website, **Headers & cache**, **Cache rules** tab, switch on **Page cache**, choose **Keep a page for** (default 10 minutes) and press **Save and apply**. It is off by default and for PHP websites only. It works on Nginx and on Apache.

Signed-in visitors, carts, admin areas, non-GET requests and any address with a query string are never cached. After you publish a change, press **Empty the page cache**. Check with `curl -sI https://example.com/ | grep -i x-`: on Nginx `X-Page-Cache` reads `MISS` the first time and `HIT` afterwards; on Apache `X-Cache` does, and `X-Page-Cache` says `BYPASS` for a skipped request.
MD,
        'related' => [['Page cache add-on', '/addons/page-cache']],
        'limits' => 'The Apache header is X-Cache, not X-Page-Cache.',
        'keywords' => 'fastcgi_cache X-Page-Cache purge',
        'check' => '',
    ],
    [
        'id' => 'http3',
        'q' => 'Does NimVor support HTTP/3?',
        'a' => <<<'MD'
Yes, on Nginx, from NimVor 2.24. Open **Server → Web server** and use the **HTTP/3 (QUIC)** card. The card says first whether it can work here:

- **Nginx 1.25.1 or newer** built with the HTTP/3 module (`--with-http_v3_module`). Ubuntu 24.04 ships Nginx 1.24, which is too old; nginx.org's packages and newer distributions have it.
- **UDP port 443 open** in the firewall. HTTP/3 uses UDP, not TCP. NimVor shows whether the firewall allows it but does not open it for you (Security → Firewall, UDP, port 443).

Turning it on is one switch for every HTTPS website. Browsers learn about HTTP/3 from an `Alt-Svc` header and switch by themselves; a visitor whose network blocks UDP keeps using HTTP/2, so nothing breaks. The change is checked with `nginx -t` and undone automatically if Nginx refuses it.

Check it with `curl -sI https://example.com/ | grep -i alt-svc`: it should show `h3=":443"`.
MD,
        'related' => [['Nginx guide', '/services/nginx']],
        'limits' => 'Not available on Apache.',
        'os' => 'On AlmaLinux, Rocky and RHEL NimVor also allows the web server to use UDP 443 in SELinux.',
        'keywords' => 'http3 quic udp 443 alt-svc nginx 1.25',
        'check' => '',
    ],
];
