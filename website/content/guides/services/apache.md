---
title: Apache with NimVor
summary: Switch your websites and the panel from Nginx to Apache with a checked, reversible switch; where the files are, what differs and how to fix problems.
updated: 2.16.1
applies: Ubuntu 22.04 and 24.04 · AlmaLinux, Rocky Linux and RHEL 9 · Apache 2.4 (Event MPM)
status: verified
related: nginx, tomcat, php, letsencrypt
---
Nginx is NimVor's default web server and stays the default. If you or your applications prefer Apache, NimVor can run it instead: from a private Apache instance of its own, with every website and the panel tested first, and Nginx put back automatically if anything goes wrong. This guide explains how that works, how to do it, and how to operate Apache afterwards.

## Overview

- **A separate instance.** NimVor does not use or change the Apache package's own service or configuration. It runs its own instance from its own folders, so a distribution Apache you already use is left alone.
- **PHP stays PHP-FPM.** Apache hands PHP to the same per-website PHP-FPM pools Nginx uses.
- **Nothing is switched blindly.** The switch is one button that runs a fixed list of checks, one step at a time.
- **Nginx stays available.** Its configuration is archived at the switch, and you can go back at any time.

> [!NOTE]
> OpenLiteSpeed is not managed by NimVor. Only Nginx and Apache are web-server choices; Tomcat is a Java runtime that either of them proxies to.

## How it works

1. NimVor **renders every website and the panel for Apache** (virtual hosts, aliases, redirects, HTTPS, security headers, access lists, ModSecurity, traffic limits, country rules, reverse proxies).
2. It starts a **staging copy** on the loopback address only (ports 8088 for HTTP, 8445 for HTTPS and 8444 for the panel), so nothing public changes.
3. It **asks Apache and Nginx the same questions** about every website and the panel and compares the answers.
4. If all agree, **the switch** archives Nginx's configuration, stops Nginx, starts Apache on ports 80 and 443 and asks again.
5. If any answer differs, or the agent is interrupted, **Nginx is started again** by itself.

## Where the files are

| What | Path |
|---|---|
| Staging configuration | `/etc/nimvor-apache/` (`httpd.conf`, `sites/`, `panel.d/`, `modsec.conf`, `countries/`) |
| Staging service | `nimvor-apache-stage.service` |
| Live configuration | `/etc/nimvor-apache-live/httpd.conf` |
| Live service | `nimvor-apache.service` |
| Logs | `/var/log/nimvor-apache/` (staging) and `/var/log/nimvor-apache-live/` (live) |
| A website's logs | `/home/nimvor/<domain>/logs/access.log` and `error.log` |
| Document root of a website | `/home/nimvor/<domain>/public_html` |

> [!WARNING]
> Do not edit the files in `/etc/nimvor-apache*`. NimVor writes them from what it knows about your websites and overwrites your changes.

## Install and enable

Apache is installed by the switch itself: step 1 installs its program and modules if they are missing, **without** starting an Apache service on port 80 or 443. You do not install or configure it by hand.

## Switch to Apache

:::steps
1. Open **Server → Web Server**. The **Overview** tab shows which server is active and which program owns ports 80 and 443.
2. Optionally open **Migration preview**. It translates each website's Nginx settings to Apache form and lists what cannot be carried over. Nothing is installed, written or switched by the preview.
3. Open the **Engines** tab. There is one button: **Switch to Apache** while Nginx serves, **Switch to Nginx** while Apache does.
4. If websites exist that NimVor did not create, the page lists them and asks you to tick a confirmation (see the next section).
5. Press the button. A window shows the job log with `Step n of 10`, each step marked ✓ when it passes.
:::

![Server, Web Server, Overview: the active server, its state and who owns ports 80 and 443 (NimVor panel)](/assets/docs/panel-webserver.jpg)

### The ten steps (Nginx to Apache)

1. Install Apache if it is missing (program and modules only).
2. Prepare SELinux on AlmaLinux, Rocky Linux and RHEL: allow the ports Apache uses for web servers, and let Apache connect to the panel and applications.
3. Write every website and the panel for Apache and test the result, on the private copy listening on 127.0.0.1.
4. Start that copy and check it keeps running. If it exits at once, the job stops and shows the service's own log.
5. Ask Apache and Nginx the same questions about every website and the panel, and compare the answers.
6. Check that nothing else blocks the switch (certificate renewal, the host-name site, the backup of Nginx's configuration).
7. Write the live Apache configuration, test it, and note what Nginx answers.
8. Archive Nginx's configuration.
9. Stop Nginx and start Apache.
10. Ask Apache the same questions. If any answer differs, Nginx is started again.

**Steps 1 to 8 leave the web server untouched: if one fails, the job stops there, says which step and why, and Nginx keeps serving.** Only steps 9 and 10 change what serves your websites, and a failure there puts Nginx back. The panel may be unreachable for a few seconds at the end; the page reconnects by itself.

### Websites NimVor did not create

Apache's configuration is written only for the websites NimVor manages. A website that exists only in a hand-written Nginx file would stop being served after the switch. The Engines tab lists such websites and asks for a confirmation before **Switch to Apache**; the agent enforces it too, refusing the switch without the confirmation. To keep them, import them first on the **Websites** page. The way back to Nginx asks nothing.

## Switch back to Nginx

Press **Switch to Nginx** on the same tab. It has four steps: bring Nginx's configuration up to date with the websites, note what Apache answers, stop Apache and start Nginx, and ask Nginx the same questions. If an answer differs, Apache is started again.

## If the switch is interrupted

The switch leaves a marker until Apache has been verified. If the agent stops or the server restarts in the middle, the agent finds the marker when it starts and puts Nginx back.

## Daily operation

```bash
$ systemctl status nimvor-apache --no-pager
$ sudo apache2 -t -f /etc/nimvor-apache-live/httpd.conf
$ sudo systemctl reload nimvor-apache
$ sudo tail -f /var/log/nimvor-apache-live/error.log
```

On AlmaLinux, Rocky Linux and RHEL the program is `httpd`, not `apache2`: `sudo httpd -t -f /etc/nimvor-apache-live/httpd.conf`.

- **Websites you create or change** are written for the active server.
- **Certificate renewal** reloads whichever server is running, only after its own configuration test.
- **ModSecurity** works with the same rule files (as `mod_security2`); **traffic limits** use ModSecurity counters; **country rules** use network files plus ModSecurity.
- **Database tools** (phpMyAdmin, Adminer) and **radio streams** are written for Apache as well. The raw `adminer.php` file is refused on both servers.
- **Dashboard and pages follow the active server:** the Web server card, the Websites list and the Nginx pages say which server serves.

## What differs from Nginx

NimVor checks that each website answers like it did on Nginx, but a few things differ and are reported rather than hidden:

| Difference | Detail |
|---|---|
| Page cache | Translated (mod_cache_disk, same rules). The header is `X-Cache` (`HIT`/`MISS`) instead of `X-Page-Cache`. |
| Free-form Nginx directives | Not translated; reported. |
| Closing a connection on a limit | Nginx can answer `444` (close the connection); Apache answers `429`. |
| Per-browser traffic limits | A limit that counts an address together with its browser counts the address alone on Apache (stricter). |
| `.htaccess` | Ignored by default; a website can allow it on Apache (*Advanced*). Nginx never reads it. |
| `PATH_INFO` | Slightly different for a path like `/index.php/extra/path`. |
| Encoded path traversal | The status code answered can differ. |

## Security and optimisation

- Keep **ModSecurity** in detection mode first, then block; see [ModSecurity](/addons/modsecurity).
- Keep the firewall limited to the ports you need; see [Firewall](/services/firewall).
- Use HTTPS everywhere; see [Let's Encrypt](/services/letsencrypt).
- Apache uses the **Event MPM** with PHP-FPM, the efficient combination. Do not install `mod_php`.

## Troubleshooting

:::faq
### The switch stopped before step 9
Nothing changed on the live server. The job log names the step and the reason. Fix it (for example a missing certificate file or a failed comparison), then press the button again.

### "The panel could not be reached" at the end
The panel restarts during the cutover. The page waits and reconnects; if it does not, reload after a few seconds.

### A website answers differently on Apache
The comparison in step 5 and 10 stops the switch when an answer differs, and the job log shows which website and what differed. Check the migration preview for that website.

### The staging Apache would not start
Step 4 shows the service's own log. Common causes are a port that is already used, or on RHEL-family systems an SELinux denial; step 2 allows the ports NimVor uses.

### Sites I made by hand stopped working
They were not created by NimVor, so Apache had no configuration for them. Switch back to Nginx, import them on the **Websites** page, then switch again.

### I want to go back
Press **Switch to Nginx** on the Engines tab. Your Nginx configuration was archived at the switch and is brought up to date.
:::

## Frequently asked questions

:::faq
### Does NimVor use the Apache that came with my system?
No. It runs a private instance of its own and leaves the distribution's Apache alone.

### Is it safe to try?
The first eight steps change nothing on the live server, and the switch returns to Nginx automatically if anything differs or is interrupted.

### Does Apache need extra ports open?
No. It takes ports 80 and 443 from Nginx. The staging copy listens on the loopback address only.

### Can websites use `.htaccess`?
Not by default: NimVor writes `AllowOverride None`, so the files are ignored exactly as on Nginx, which never reads them. If an application needs them, open the website's **Advanced** page and choose **.htaccess files (Apache)**. *Common directives* allows rewrites, redirects, headers, error pages and expiry, and refuses access rules and PHP settings; *Every directive* allows everything. Nginx still ignores the file, so its rules stop working if the website goes back to Nginx.

### Which is faster?
Both serve PHP through the same PHP-FPM pools. Choose by what your applications expect, not by speed.
:::
