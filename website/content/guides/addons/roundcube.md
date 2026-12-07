---
title: Roundcube webmail add-on for NimVor
summary: Read and send mail in the browser with Roundcube, installed and served by NimVor over HTTPS on a host name of your choice, or on webmail.<domain> for each mail domain.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9 · needs NimVor's Email set up
status: partial
review: The exact package versions of Roundcube vary by distribution and were not checked on a live server for this guide; screenshots of the Webmail dialog and the mail-names card are still to be added
related: phpmyadmin
---
Roundcube is a webmail client with folders, search, contacts and a modern interface. NimVor installs it from your distribution's packages, keeps its own configuration beside the package's files, and serves it over HTTPS in a separate PHP-FPM pool and account.

## Overview

- **Mailbox owners** sign in with their full email address and mailbox password at the webmail host name.
- **Mail stays on this server.** Roundcube reads mail from Dovecot (IMAP on port 993) and sends through Postfix's submission port (587) as the signed-in user, so the usual sender checks and DKIM signing still apply.
- **Needs email first.** If email is not set up, webmail cannot be turned on ("Set up email first").

## How NimVor integrates it

- **Packages.** On Debian and Ubuntu NimVor installs `roundcube-core`, `roundcube-sqlite3`, `roundcube-plugins`, `php-fpm`, `php-sqlite3`, `php-intl`, `php-mbstring` and `php-xml`. On AlmaLinux, Rocky and RHEL it installs `roundcubemail` plus the matching PHP extensions. The package's own database setup is skipped, because NimVor keeps Roundcube's data itself.
- **Nothing in the package is edited.** NimVor writes `config.inc.php` in `/etc/nimvor-webmail` and points Roundcube at it with the `ROUNDCUBE_CONFIG_DIR` setting of its PHP-FPM pool. Where the package hard-codes its configuration folder, NimVor adds a small `nimvor-config-dir.php` instead.
- **Own account and pool.** Roundcube runs as the `nimvor-webmail` system account in a PHP-FPM pool called `nimvor-webmail`, with `open_basedir` set and `exec`, `passthru`, `shell_exec`, `system`, `proc_open`, `popen` and `pcntl_exec` disabled. The pool allows 25 MB uploads (`upload_max_filesize` 25M) and has `memory_limit` 256M.
- **Own database.** An SQLite database, `roundcube.db`, in `/var/lib/nimvor-webmail`. NimVor creates or upgrades it each time you save the webmail settings.
- **Own Nginx site.** `nimvor-webmail.conf` serves only Roundcube's public folder over HTTPS. Only `index.php` runs; other `.php` files, dot files and files that may hold settings are refused. HTTP on port 80 redirects to HTTPS, but the Let's Encrypt challenge path is left open. When Apache serves your sites, the agent writes the equivalent Apache virtual host.
- **Defaults.** The skin is `elastic`, the plugins are `archive` and `zipdownload`, the installer is off, the login rate limit is 3 per minute and the maximum message size is 25M. Folders are Drafts, Sent, Junk and Trash.

## Turn webmail on

:::steps
1. Install the mail server first: open **Email** and press **Install the mail server** (Postfix, Dovecot and OpenDKIM), then add a domain with **Host email for a domain**.
2. In **Email**, press the **Webmail** button in the top bar. It shows an "on" or "off" badge. (It is visible to administrators who can manage the server.)
3. If Roundcube is not installed yet, press **Install Roundcube**. This runs as a job and then says "Then turn webmail on below."
4. Switch **Webmail on**, enter the **Host name** (the placeholder is `webmail.example.com`; it can also be the mail host name) and press **Save**.
5. Point that host name's DNS A record at this server before you save, so a Let's Encrypt certificate can be issued.
:::

On Save NimVor writes the configuration, runs `nginx -t` and `php-fpm -t`, upgrades the database, and loads the sign-in page. If any step fails, the previous configuration is restored. A website that already answers for that host name blocks the change.

> [!NOTE]
> If a Let's Encrypt certificate for the host name exists, it is used. Otherwise NimVor uses a self-signed one and tries to obtain a Let's Encrypt certificate straight away. If that fails, it says so; fix DNS and port 80, then save again.

The **full** server profile includes a **Webmail** step in the setup wizard that does the same for the server's own host name, if that name has a dot in it.

## A webmail address for each domain

By default every domain uses the one webmail host name. An administrator can give a domain its own addresses instead: open the domain under **Email** and use the **Mail names** card to turn on `mail.<domain>` (IMAP and SMTP) and `webmail.<domain>` with one certificate of their own. Both names must point at this server; NimVor adds the two A records itself when it hosts the domain's DNS zone. The card shows "waiting for the certificate" until the certificate is issued. The domain page also has an **Open webmail** link.

![The Email page of the NimVor panel, before the mail server is installed](/assets/docs/panel-mail.jpg)

## Files and locations

| What | Debian and Ubuntu | AlmaLinux, Rocky, RHEL |
|---|---|---|
| NimVor's Roundcube configuration | `/etc/nimvor-webmail/config.inc.php` | same |
| Webmail state | `/etc/nimvor-webmail/webmail.json` | same |
| Roundcube data (database, logs, temp) | `/var/lib/nimvor-webmail` | same |
| Roundcube program files | `/usr/share/roundcube` | `/usr/share/roundcubemail` |
| Web root | `/var/lib/roundcube/public_html` | `/usr/share/roundcubemail/public_html` |
| Nginx site | `/etc/nginx/sites-available/nimvor-webmail.conf` | `/etc/nginx/nimvor-available/nimvor-webmail.conf` |
| PHP-FPM pool | `/etc/php/<version>/fpm/pool.d/nimvor-webmail.conf` | `/etc/opt/remi/php<nn>/php-fpm.d/nimvor-webmail.conf` |
| Pool socket | `/run/php/nimvor-webmail.sock` | `/run/php-fpm/nimvor-webmail.sock` |

A self-signed certificate, when used, is `/etc/nimvor-webmail/tls.crt` with its key `tls.key`. Do not edit the managed files: the header says "Managed by NimVor (webmail). Do not edit: changes are overwritten."

## Logs

```bash
$ tail -n 20 /var/lib/nimvor-webmail/logs/errors.log
$ tail -n 20 /var/lib/nimvor-webmail/logs/php-error.log
$ tail -n 20 /var/log/nginx/nimvor-webmail.error.log
$ tail -n 20 /var/log/nginx/nimvor-webmail.access.log
```

If the sign-in page does not load after Save, the panel's error message includes the tail of these logs and the state of the PHP-FPM service.

## Turn it off

Switch **Webmail on** off and press **Save**. NimVor removes the Nginx site and the pool but keeps users' settings and address books in the SQLite database.

## After a Roundcube update

After the distribution updates Roundcube, open **Email → Webmail** and press **Save** again so NimVor upgrades the database to match.

## Security

- Users type their own mailbox password; there is no separate webmail login system.
- Roundcube's connection to Dovecot and Postfix stays on this machine (127.0.0.1), so it does not check the certificate against that address.
- Repeated failed logins also feed NimVor's brute-force protection.
- Keep HTTPS working; the site sends HSTS and refuses to serve over plain HTTP except for the certificate challenge.

## Troubleshooting

:::faq
### "Set up email first."
Webmail depends on the mail server NimVor manages. Host email for a domain, then return to the **Webmail** button.

### "Roundcube is not installed. Install webmail first."
Press **Install Roundcube** in the **Webmail** dialog. It needs permission to manage packages.

### A browser certificate warning
A self-signed certificate is in use because Let's Encrypt could not issue one. Make the host name's A record point at this server, make sure port 80 is open, and save again.

### The website already answers for that host name
Choose another host name for webmail, or remove it from the website.

### A 502 or 504 page
The panel's error message shows the PHP-FPM and Nginx log lines. Check that the PHP-FPM service of the chosen PHP version runs and that the socket in the table above exists.

### Roundcube stops with "Cannot redeclare function array_first()"
This affects Roundcube 1.6.11 on PHP 8.5 and later. NimVor turns the built-in function off for Roundcube's own pool only; save the webmail settings again to rewrite the pool.
:::

## Frequently asked questions

:::faq
### Do I need a separate database?
No. NimVor keeps Roundcube's data in SQLite under `/var/lib/nimvor-webmail`.

### Which PHP version does Roundcube use?
The newest installed PHP-FPM version that has the `dom`, `intl`, `mbstring`, `openssl` and `pdo_sqlite` extensions. The Webmail dialog shows it next to the address.

### Does it change my websites' PHP?
No. It has its own pool.
:::
