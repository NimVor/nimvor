---
title: Nginx with NimVor
summary: How NimVor writes, tests and reloads Nginx, where every file lives, how to create sites and reverse proxies, read logs and fix the common errors.
updated: 2.16.1
applies: Ubuntu 22.04 and 24.04 · AlmaLinux, Rocky Linux and RHEL 9
status: verified
related: apache, php, letsencrypt, firewall
---
Nginx is the web server NimVor builds every website's configuration for. You never edit those files by hand: you change a setting in the panel, NimVor generates the file, checks it with `nginx -t`, and reloads Nginx only when the check passes. This guide explains the parts you need to run it: where things are, how to do the everyday tasks and what to do when something fails.

## How NimVor uses Nginx

NimVor does not take over Nginx. It adds files of its own, all named `nimvor-*`, and leaves everything else in `/etc/nginx` alone. A change goes through the same steps every time:

1. **Detect:** NimVor reads the current state.
2. **Back up:** the previous working file is kept.
3. **Validate:** the new file is written and `nginx -t` runs.
4. **Apply:** only if the test passes, Nginx is reloaded.
5. **Verify and roll back:** if the test fails, the previous file is put back and Nginx is not reloaded.

> [!NOTE]
> Because of this, an invalid setting can never take your sites down. If a change is refused, the page shows Nginx's own error and the website keeps its previous settings.

### What runs where

| Part | What it does |
|---|---|
| NimVor panel (PHP) | Shows the pages and asks the agent for a change. It never runs commands. |
| NimVor agent (Go) | Writes the Nginx files, runs `nginx -t`, reloads, restores on failure. |
| Nginx | Serves the sites on ports 80 and 443 and proxies PHP to PHP-FPM or to an application. |
| PHP-FPM | One pool per website, reached through a Unix socket. |

## Install and enable

NimVor works with the Nginx your operating system provides.

- **Installed by the setup:** the web, full and minimal setup profiles install Nginx. The installer asks before it sets a server up.
- **From the panel:** open **Server → Components**, find the web server and press install. The installation shows a plan first.
- **Already installed by hand:** NimVor detects it and leaves your files alone. Only sites NimVor creates, or sites you import on the Websites page, are managed.

:::tabs
== Ubuntu
```bash
$ sudo apt install nginx
$ systemctl is-active nginx
active
```
== AlmaLinux, Rocky, RHEL
```bash
$ sudo dnf install nginx
$ systemctl is-active nginx
active
```
:::

> [!TIP]
> On a desktop or laptop the installer detects the graphical session and does not apply a server profile. Install Nginx from **Server → Components** there.

## Where the files are

Paths differ by operating system family. NimVor writes only the `nimvor-*` files.

| What | Ubuntu | AlmaLinux, Rocky, RHEL |
|---|---|---|
| Main configuration | `/etc/nginx/nginx.conf` | `/etc/nginx/nginx.conf` |
| A website's configuration | `/etc/nginx/sites-available/nimvor-<domain>.conf` | `/etc/nginx/nimvor-available/nimvor-<domain>.conf` |
| Enabled (a link to the file above) | `/etc/nginx/sites-enabled/` | `/etc/nginx/conf.d/` |
| The panel's own HTTPS site | `/etc/nginx/sites-available/nimvor-panel.conf` | `/etc/nginx/nimvor-available/nimvor-panel.conf` |
| Server-wide tuning (once saved) | `/etc/nginx/conf.d/zz-nimvor-tuning.conf` | `/etc/nginx/conf.d/zz-nimvor-tuning.conf` |
| Website document root | `/home/nimvor/<domain>/public_html` | `/home/nimvor/<domain>/public_html` |
| Website logs | `/home/nimvor/<domain>/logs/access.log` and `error.log` | the same |
| Nginx's own logs | `/var/log/nginx/error.log`, `access.log` | the same |
| PHP-FPM socket of a site | `/run/php/nimvor-<domain>.sock` | `/run/php-fpm/…` |

### A real generated website file

This is the file NimVor wrote for a PHP website on a test server running NimVor 2.16.1, shortened: the include lines for ModSecurity and traffic limits, the `php.ini` rule and the PHP read timeout are left out. It starts with a header that says it is managed.

```nginx
# file: /etc/nginx/sites-available/nimvor-shop.test.conf
# Managed by NimVor. Do not edit: changes are overwritten when the website is saved in the panel.
server {
    listen 192.0.2.2:80;
    server_name shop.test;
    root /home/nimvor/shop.test/public_html;
    disable_symlinks if_not_owner from=$document_root;
    index index.php index.html index.htm;
    access_log /home/nimvor/shop.test/logs/access.log;
    error_log /home/nimvor/shop.test/logs/error.log warn;
    client_max_body_size 2m;
    add_header X-Content-Type-Options "nosniff" always;
    location ^~ /.well-known/acme-challenge/ {
        root /var/www/nimvor-acme;
        default_type "text/plain";
        try_files $uri =404;
    }
    location ~ /\.(?!well-known) { deny all; }
    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ {
        try_files $uri =404;
        fastcgi_split_path_info ^(.+\.php)(/.+)$;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_param PATH_INFO $fastcgi_path_info;
        fastcgi_pass unix:/run/php/nimvor-shop.test.sock;
    }
}
```

Points worth knowing:

- The `listen` line uses the website's IPv4 address; HTTPS adds a second `server` block once a certificate is installed.
- Hidden files (`/.git`, `/.env`) are refused, except `/.well-known`, which certificate renewal needs.
- Certificate validation files are served from `/var/www/nimvor-acme`, so renewal keeps working whatever else the site does.
- `disable_symlinks if_not_owner` stops a site from serving a file through a link to another user's files.

## Manage Nginx from the panel

Open **Server → Nginx**. The page shows whether Nginx runs and whether its configuration is valid, with a **Test config** and a **Reload** button.

![Server, Nginx: state, Test config, Reload and the server-wide tuning (NimVor panel)](/assets/docs/panel-nginx.jpg)

:::steps
1. Open **Server → Nginx**. The line under the buttons reads *Running · configuration valid* when all is well.
2. Press **Test config** to run `nginx -t` and see the result.
3. Press **Reload** to reload Nginx. It reloads only if the test passes.
4. For start, stop and restart, open **Server → Services**.
:::

### Server-wide tuning

The **Tuning** box changes settings for every website. NimVor writes them to a managed file in `conf.d` and tests it. A value that would make the configuration invalid is rolled back.

| Setting | What it does |
|---|---|
| Max upload size (MB) | The largest request body Nginx accepts (`client_max_body_size`). |
| Keep-alive timeout (s) | How long an idle connection stays open (`keepalive_timeout`). |
| Request body timeout (s) | How long Nginx waits for the body of a request (`client_body_timeout`). |
| Send timeout (s) | How long Nginx waits to send a response (`send_timeout`). |
| Gzip compression | Compresses text responses. |
| Brotli compression | Smaller than gzip for browsers that support it. It needs the Nginx Brotli module; the page says when it is missing and links to **Packages**. |
| Hide Nginx version | Sets `server_tokens off`. |

> [!WARNING]
> A very low timeout breaks slow uploads and long PHP requests. Raise **Max upload size** here only as far as you need; PHP has its own limits (`upload_max_filesize`, `post_max_size`) that must be at least as large.

### Per-website settings

On the **Websites** list, the Nginx button of a site opens a window with that site's read timeout, send timeout, body timeout, keep-alive, FastCGI buffer size, gzip, gzip level and a rate limit. A field left empty keeps the server-wide value. The same window has **More directives**: up to 20 lines, limited to an allow-list of directives such as `client_body_buffer_size`, `keepalive_requests`, `proxy_buffering` and `gzip_types`. Values may contain only letters, digits and `. _ : / * + -`, so a line cannot break out of its directive.

## HTTP/3 (QUIC)

HTTP/3 is the newest HTTP, carried over UDP port 443. Open **Server → Web server** and use the **HTTP/3 (QUIC)** card to turn it on for every HTTPS website at once. The card first checks that it can work:

- Nginx must be **1.25.1 or newer** and built with `--with-http_v3_module` (Ubuntu 24.04's Nginx 1.24 is too old; nginx.org's packages have it). The card says which of the two is missing.
- The firewall must allow **UDP 443**. NimVor shows whether it does; open it under Security → Firewall.

NimVor writes one snippet (`/etc/nginx/nimvor-http3.conf`) that every HTTPS website includes: the QUIC listeners, `http3 on`, `quic_retry on` and an `Alt-Svc` header. A separate default server owns the `reuseport` socket and refuses names no website serves. Browsers learn about HTTP/3 from `Alt-Svc` and switch by themselves; a visitor on a network that blocks UDP keeps using HTTP/2. The change is checked with `nginx -t`, reloaded, and put back if Nginx refuses it. Websites need HTTPS; Apache has no HTTP/3 in NimVor.

## Create a virtual host

You do not write a `server` block. You create a website, and NimVor writes it.

:::steps
1. Open **Websites** and choose **Add site**.
2. Choose the type: **PHP application**, **Static site**, **Node.js**, **Python** or **Reverse proxy**.
3. Enter the domain (for example `example.com`). Add aliases such as `www.example.com` if you want them.
4. For a PHP site choose the PHP version. For Node.js or Python choose the runtime, the port and the start command.
5. Review the summary and create the site. NimVor creates the site's system user, folder, PHP-FPM pool and the Nginx file, tests it and reloads.
6. Point your DNS `A` record at the server. Then open the site's **SSL / HTTPS** page and issue a certificate.
:::

![The website overview: root directory, handler, SSL and the tiles for each tool (NimVor panel)](/assets/docs/panel-site.jpg)

Check the result:

```bash
$ sudo nginx -t
nginx: configuration file /etc/nginx/nginx.conf test is successful
$ ls -l /etc/nginx/sites-enabled/ | grep example.com
$ curl -I http://example.com/
```

## Configure a reverse proxy

A **Reverse proxy** website sends a domain to an application that already runs on a local port or on another server.

:::steps
1. **Websites → Add site**, choose **Reverse proxy**.
2. Enter the domain and the address to proxy to, for example `http://127.0.0.1:3000`.
3. Create the site, then issue a certificate on its **SSL / HTTPS** page.
:::

For Node.js and Python sites NimVor runs your application as a service on a port you choose and puts Nginx in front of it. For Java, see [Tomcat](/services/tomcat).

> [!NOTE]
> Free-form `proxy_pass` lines are not accepted in **More directives**. Use the reverse-proxy site type, which builds the proxy block for you and sets the usual headers.

## Manage configuration files

- **Do not edit** the `nimvor-*.conf` files. They are overwritten the next time the website is saved.
- To add your own Nginx configuration, put it in a file of your own that is not named `nimvor-*`, for example `/etc/nginx/conf.d/my-extras.conf`, test it with `sudo nginx -t` and reload. NimVor never touches files it did not create.
- To see exactly what NimVor generated for a site, read its file under `sites-available` (Ubuntu) or `nimvor-available` (RHEL family).
- Redirects, access lists, traffic limits and security headers have their own pages under each website. They are written into the generated file or its include files; they are not things to add by hand.

## Validate, reload and restart

```bash
$ sudo nginx -t
$ sudo systemctl reload nginx
$ sudo systemctl restart nginx
$ systemctl status nginx --no-pager
```

- A **reload** keeps connections open and loads the new configuration. Use it for every configuration change.
- A **restart** drops connections. Use it only when Nginx itself misbehaves.
- The panel's **Reload** button does the test first, so it is the safer choice.

## Logs and monitoring

| Log | Where | What it is for |
|---|---|---|
| A website's access log | `/home/nimvor/<domain>/logs/access.log` | Every request to the site |
| A website's error log | `/home/nimvor/<domain>/logs/error.log` | Errors for that site (level `warn` and above) |
| Nginx's global error log | `/var/log/nginx/error.log` | Start-up and configuration errors |
| The PHP error log of a site | `/home/nimvor/<domain>/logs/php-error.log` | PHP errors for that site |

Read them in the panel: **Websites → (site) → Logs** shows a site's logs, and **Server → Logs** has the system logs with a live tail. On the server:

```bash
$ sudo tail -f /home/nimvor/example.com/logs/error.log
$ sudo journalctl -u nginx --since "10 minutes ago"
```

The **Traffic report** of each website (requests per hour, refused requests, busiest addresses) reads that site's own access log, so it shows what the server really answered.

## Security and optimisation

- **HTTPS:** issue a certificate per site; renewal is automatic. See [Let's Encrypt](/services/letsencrypt).
- **Rate limits:** each website has traffic limits that answer `429`. Static files are not counted unless you ask. See [Website protection](/features/protection).
- **ModSecurity:** an optional web application firewall. See [ModSecurity](/addons/modsecurity).
- **Hide the version:** keep **Hide Nginx version** on.
- **Compression and caching:** keep gzip on; a per-website **page cache** is available for PHP sites.
- **Firewall:** only ports 80 and 443 (and what you need) should be open. See [Firewall](/services/firewall).

## Troubleshooting

:::faq
### The panel says the configuration is invalid
Press **Test config** and read the first error. It names a file and a line. If the file is a `nimvor-*.conf`, the change that caused it was already rolled back; fix the setting in the panel and save again. If the file is one of your own (not `nimvor-*`), correct it and run `sudo nginx -t`.

### 502 Bad Gateway on a PHP site
Nginx cannot reach the site's PHP-FPM socket. Check `systemctl status php8.3-fpm` (use your version), that the pool file exists and that the socket `/run/php/nimvor-<domain>.sock` is present. The PHP error log of the site usually names the cause.

### 403 Forbidden
Check the site's folder permissions on **Files**, that an index file exists, and that the request is not for a hidden file such as `.env`, which is refused on purpose.

### 413 Request Entity Too Large
Raise **Max upload size** under **Server → Nginx** (or the site's own value), and raise PHP's `upload_max_filesize` and `post_max_size` to match.

### 429 Too Many Requests
A traffic limit of the website answered. Open **Websites → (site) → Traffic limits**, look at the rules, and raise the rate or burst, or narrow the path. Images, style sheets and scripts are not counted unless the rule counts them.

### "bind() to 0.0.0.0:80 failed (Address already in use)"
Another program owns the port. **Server → Web Server → Overview** shows which program owns ports 80 and 443.

### Certificate renewal fails
Check that the domain's DNS points at this server and that port 80 is reachable. Renewal validation files are served from `/var/www/nimvor-acme`, whatever other rules the site has.

### Nginx will not start after a change outside NimVor
Run `sudo nginx -t`. NimVor only rolls back its own files; a file you added by hand has to be fixed by you.
:::

## Frequently asked questions

:::faq
### Does NimVor change my existing Nginx sites?
No. It only edits files it created, named `nimvor-*`. To manage an existing site in the panel, import it on the **Websites** page; the import can be undone.

### Can I use Apache instead?
Yes. See [Apache](/services/apache). Nginx stays the default and you can switch back at any time.

### Where can I add my own `location` blocks?
Not in the generated files. Use the allow-listed **More directives** for tuning, the redirect and header pages for common needs, or your own non-`nimvor-*` file in `conf.d`.

### Which Nginx version does it use?
The version your operating system provides. The version shown on **Server → Web Server** is the one that runs.

### Does a change cause downtime?
A reload keeps existing connections. A change that fails the test is never applied.
:::
