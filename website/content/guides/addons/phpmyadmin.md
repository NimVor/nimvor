---
title: phpMyAdmin add-on for NimVor
summary: Browse and edit MySQL and MariaDB databases with phpMyAdmin, signed in with one click and confined to the one database you opened.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9 · MySQL and MariaDB
status: verified
related: adminer, wordpress-toolkit
---
phpMyAdmin is the best-known web interface for MySQL and MariaDB: tables, rows, queries, import and export. NimVor can install it for you, serve it on the panel's own HTTPS address and sign you in to a single database without ever showing or storing a password.

## Overview

- **Optional.** NimVor's own database browser (the **Browse** link next to every database) needs nothing installed. phpMyAdmin is for people who prefer its screens.
- **Installed by an administrator** from **Databases → Database tools**, or by the installer's server setup on the web and full profiles (see below).
- **One-click sign-in.** Next to a database, **More → phpMyAdmin** opens phpMyAdmin already signed in to that database only.
- **MySQL and MariaDB only.** For PostgreSQL use [Adminer](/addons/adminer).

## How NimVor integrates it

- The agent downloads phpMyAdmin's "latest, all languages" archive from phpmyadmin.net and checks it against the SHA-256 file the project publishes. If the check fails, nothing is installed.
- The files go to `/var/lib/nimvor-dbtools/www/dbtools/phpmyadmin`. They are owned by root and are not writable by the web server or by PHP.
- phpMyAdmin runs in its own PHP-FPM pool named `nimvor-dbtools`, under its own system account `nimvor-dbtools` (not the panel's account and not a website's). The pool restricts PHP's `open_basedir` to the tools' folder and its temporary folder, and disables `exec`, `passthru`, `shell_exec`, `system`, `proc_open`, `popen` and `pcntl_exec`.
- It is served on the panel's address at `/dbtools/phpmyadmin/`. An Nginx snippet (`/etc/nginx/nimvor-dbtools.d/dbtools.conf`) is included by the panel's own Nginx site. Only the tool's front-level PHP files run; its `libraries`, `setup`, `vendor`, `templates`, `sql`, `tmp`, `config`, `doc` and `examples` folders, dot files and data files (`.inc`, `.sql`, `.log`, `.json`, `.yml`, `.xml` and similar) are refused. When Apache serves the websites the agent writes the equivalent Apache rules.
- The generated `config.inc.php` has its own random cookie secret and sets `AllowArbitraryServer` to `false`, so phpMyAdmin can only talk to this server. Server 1 is the normal cookie sign-in; server 2, "NimVor sign-in", is the one-click sign-in.
- Everything is checked before it is kept: Nginx and PHP-FPM configuration tests, then a request to the tool's page. On failure the previous configuration is restored.

> [!NOTE]
> The tools need the panel to be served over HTTPS by NimVor's own Nginx site. If it is not, the **Install** button is disabled and the page tells you to run the installer again with `--public-https`.

## Install

![The Database tools page: the built-in browser, phpMyAdmin and Adminer (NimVor panel, version 2.16.1)](/assets/docs/panel-dbtools.jpg)

:::steps
1. Sign in as an administrator and open **Databases → Database tools**.
2. On the **phpMyAdmin** card press **Install**. It runs as a background job and the badge changes from "Not installed" to "Installed" when it is done.
3. NimVor needs a PHP-FPM version that has the extensions `mysqli`, `mbstring`, `xml` (or `dom`), `session`, `json`, `ctype` and `curl`. It picks the newest installed version that has them all. If none does, it says which extension is missing; add it in **PHP Manager** and try again.
:::

The installer can do this for you. On the **web** and **full** server profiles, phpMyAdmin is installed during setup when the panel is served by NimVor's own Nginx site (`--public-https`). Pass `--no-phpmyadmin` to `install.sh` to leave it out; you can add it later from **Databases → Database tools**.

![The Databases page of the NimVor panel](/assets/docs/panel-databases.jpg)

## Open a database in phpMyAdmin

:::steps
1. Open **Databases** and find the database in the list. Only databases NimVor manages show the menu.
2. Open **More** at the end of the row and choose **phpMyAdmin**. It opens in a new browser tab.
3. You land inside that database. There is nothing to type.
:::

What happens behind that click:

- The agent prepares a sign-in account for that one database (a name that starts with `nimvor_t_`, with privileges on that database only) and gives it a fresh random password every time.
- It writes a one-time token that only the tool's own account can read. The link works once and for one minute; reuse or an old link shows "This sign-in link was already used or has expired. Open the tool again from NimVor."
- phpMyAdmin starts its session with that account. After two hours the panel's scheduler locks the account again. Opening the tool a second time gives a new password and ends the earlier window's session.
- The audit log records that phpMyAdmin was opened for that database, never the token.

You can also open `https://your-panel-address/dbtools/phpmyadmin/` directly and sign in with a database user's name and password.

## Files and locations

| What | Where |
|---|---|
| phpMyAdmin files | `/var/lib/nimvor-dbtools/www/dbtools/phpmyadmin` |
| Settings of the tool | `/var/lib/nimvor-dbtools/www/dbtools/phpmyadmin/config.inc.php` (readable by the `nimvor-dbtools` account only) |
| Temporary files, sessions, sign-in tokens | `/var/lib/nimvor-dbtools/tmp/` |
| PHP error log of the tools | `/var/lib/nimvor-dbtools/tmp/php-error.log` |
| What is installed | `/var/lib/nimvor-dbtools/dbtools.json` |
| Nginx snippet | `/etc/nginx/nimvor-dbtools.d/dbtools.conf` |
| PHP-FPM pool, Debian and Ubuntu | `/etc/php/<version>/fpm/pool.d/nimvor-dbtools.conf` |
| PHP-FPM pool, AlmaLinux, Rocky, RHEL | `/etc/opt/remi/php<nn>/php-fpm.d/nimvor-dbtools.conf` |
| Pool socket, Debian and Ubuntu | `/run/php/nimvor-dbtools.sock` |
| Pool socket, AlmaLinux, Rocky, RHEL | `/run/php-fpm/nimvor-dbtools.sock` |

The pool's limits are fixed by NimVor: `pm = ondemand`, at most 8 children, `memory_limit` 512M, `upload_max_filesize` 100M, `post_max_size` 110M and `max_execution_time` 300. Do not edit these files; the header says "Managed by NimVor (database tools). Do not edit: changes are overwritten." The panel's scheduler rewrites them when a release changes them.

## Update and remove

- **Update:** the card shows only **Open** and **Remove** while the tool is installed. To get the current release, remove it and install it again. Keep it updated, because it is third-party software.
- **Remove:** on **Databases → Database tools** press **Remove** on the card and confirm. Its files are deleted, your databases are not touched. When the last tool is removed, the pool, the Nginx snippet and any outstanding sign-in accounts go too.

## Security

- Install it only when someone needs it, and remove it when nobody does. It shares the panel's address, so treat it like any third-party program next to the panel.
- The sign-in accounts never get the database server's root account, only privileges on the one database you opened.
- A customer can open only databases they may manage in NimVor.
- Keep the panel behind HTTPS; the tools are not offered otherwise.

## Troubleshooting

:::faq
### The Install button is greyed out
The panel is not served over HTTPS by NimVor's own Nginx site. Run the installer again with `--public-https`, then reopen **Databases → Database tools**.

### Install fails and mentions missing PHP extensions
Add the named extension for your newest PHP version in **PHP Manager**, apply, and press **Install** again.

### "This sign-in link was already used or has expired"
The link works once and only for one minute. Close the tab and use **More → phpMyAdmin** again.

### A database row has no phpMyAdmin entry
The tool is not installed, or the agent did not answer. **Databases → Database tools** shows what is installed.
:::

## Frequently asked questions

:::faq
### Can a customer see another customer's database?
No. Each sign-in is an account with privileges on one database, and the panel only offers it for databases that user may manage.

### Is there an alternative?
Yes. [Adminer](/addons/adminer) is one small file, and the one NimVor uses to browse PostgreSQL. The built-in browser needs nothing installed.

### Does it work with Apache?
Yes. When Apache serves the websites the agent writes equivalent Apache rules for the same `/dbtools/` address.
:::
