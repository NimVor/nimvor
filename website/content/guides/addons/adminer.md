---
title: Adminer add-on for NimVor
summary: A small database browser in a single PHP file, installed from the panel. It opens MySQL, MariaDB and this server's PostgreSQL databases with one-click sign-in.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9 · MySQL, MariaDB, PostgreSQL
status: partial
review: Adminer's own PostgreSQL driver and sign-in form are described in the NimVor administration guide as tested at the page, role and token level but not run against a real server
related: phpmyadmin
---
Adminer is a database manager that fits in one PHP file: tables, rows, SQL queries, import and export. It is the tool NimVor uses when you want a browser for PostgreSQL, and it also opens MySQL and MariaDB databases.

## Overview

- **Optional and installed by an administrator** from **Databases → Database tools**. NimVor's own **Browse** link works without it.
- **One-click sign-in.** From the Databases page (**More → Adminer**) or the PostgreSQL page, Adminer opens already signed in to that one database.
- **Pinned to this server.** NimVor wraps Adminer so it always connects to `localhost`; the server and driver fields are hidden on its login form.
- Compared with [phpMyAdmin](/addons/phpmyadmin), Adminer is smaller, and it is the only one of the two that handles PostgreSQL.

## How NimVor integrates it

- The agent downloads the newest Adminer release file (`adminer-<version>.php`) from the project's GitHub releases and checks it against the SHA-256 that GitHub reports for that file. It is saved as `adminer.php`.
- NimVor writes its own front page, `index.php`, which fixes the server to `localhost` and then includes `adminer.php`. The raw `adminer.php` accepts any database server, so both web servers answer **404** to `/dbtools/adminer/adminer.php`; only `index.php` is reachable.
- Files live in `/var/lib/nimvor-dbtools/www/dbtools/adminer`, owned by root and not writable by the web server.
- Adminer runs in the `nimvor-dbtools` PHP-FPM pool under the `nimvor-dbtools` account, shared with phpMyAdmin, with `open_basedir` limited to the tools' folder and its temporary files, and shell functions disabled.
- It is served on the panel's own HTTPS address at `/dbtools/adminer/`, through an Nginx snippet (`/etc/nginx/nimvor-dbtools.d/dbtools.conf`) that the panel's site includes. With Apache serving the websites, the agent writes the equivalent rules.
- Installation is validated (`nginx -t`, `php-fpm -t`), checked by loading the page, and rolled back if it fails.

> [!NOTE]
> The tools need the panel to be served over HTTPS by NimVor's own Nginx site. Otherwise **Install** is disabled and the page asks you to run the installer again with `--public-https`.

## Install

![The Database tools page: the built-in browser, phpMyAdmin and Adminer (NimVor panel, version 2.16.1)](/assets/docs/panel-dbtools.jpg)

:::steps
1. Sign in as an administrator and open **Databases → Database tools**.
2. On the **Adminer** card press **Install**. It runs as a background job, and the badge changes to "Installed" when it finishes.
3. Adminer needs a PHP-FPM version with `mysqli`, `mbstring`, `xml` (or `dom`), `session`, `json`, `ctype` and `curl`. NimVor chooses the newest installed version that has them. If none qualifies, the message names what is missing; add it in **PHP Manager**.
:::

![The Databases page of the NimVor panel](/assets/docs/panel-databases.jpg)

## Open a MySQL or MariaDB database

:::steps
1. Open **Databases** and press **More** at the end of the database's row.
2. Choose **Adminer**. It opens in a new tab, already signed in to that database.
:::

NimVor prepares a sign-in account of that database only (a name starting with `nimvor_t_`, a fresh random password each time), writes a one-time token, and sends the browser to `/dbtools/adminer/nimvor-signon.php?t=...`. The token works once and for one minute. That page posts Adminer's own sign-in form for you, then the account is locked again after two hours.

## Open a PostgreSQL database

PostgreSQL databases of this server open in Adminer only.

:::steps
1. Turn on **PostgreSQL (pgsql, PDO)** for the PHP version Adminer runs in: **PHP**, then that version, then **Extensions**. NimVor does not install it for you.
2. Open **PostgreSQL** in the menu. A database's row has an icon button (the tooltip reads "Open Adminer signed in to <name>"). It opens a new tab.
:::

The **Database tools** page shows a "PostgreSQL: available" badge when this works, or "PHP extension missing" with the reason when it does not; the button only appears when it can work. The sign-in role is `nimvor_t_<hash>`: login only, valid for two hours, at most six connections, not a superuser, allowed to connect to that one database, and acting as that database's owner inside it.

It is refused for maintenance databases (`postgres`, `template0`, `template1`), for databases whose owner holds powerful rights, and for databases on a registered remote server. Use the built-in browser for those.

## Files and locations

| What | Where |
|---|---|
| Adminer front page and engine | `/var/lib/nimvor-dbtools/www/dbtools/adminer/index.php`, `adminer.php` |
| Sign-in page | `/var/lib/nimvor-dbtools/www/dbtools/adminer/nimvor-signon.php` |
| Temporary files, sessions, tokens | `/var/lib/nimvor-dbtools/tmp/` |
| PHP error log of the tools | `/var/lib/nimvor-dbtools/tmp/php-error.log` |
| Nginx snippet | `/etc/nginx/nimvor-dbtools.d/dbtools.conf` |
| PHP-FPM pool, Debian and Ubuntu | `/etc/php/<version>/fpm/pool.d/nimvor-dbtools.conf` |
| PHP-FPM pool, AlmaLinux, Rocky, RHEL | `/etc/opt/remi/php<nn>/php-fpm.d/nimvor-dbtools.conf` |

These are managed files ("Do not edit: changes are overwritten").

## Update and remove

- To update, press **Remove** on the card and install again; the card shows only **Open** and **Remove** while installed.
- **Remove** deletes Adminer's files; databases are untouched. The pool and snippet go when the last database tool is removed.

## Security

- Install it only when someone needs it; it shares the panel's address.
- The raw `adminer.php` is blocked, so it cannot be used to connect to other servers.
- Sign-in accounts reach one database only and are locked after two hours. Nothing is logged with the token; the audit log notes that the tool was opened for a database.

## Troubleshooting

:::faq
### "PHP extension missing" next to PostgreSQL
Adminer's PHP version has no `pgsql` extension. Enable "PostgreSQL (pgsql, PDO)" for that version in **PHP Manager** or under **PHP → version → Extensions**, then open the database again.

### "This sign-in link was already used or has expired"
Links work once and for a minute. Open Adminer again from the database's row.

### No Adminer entry on a database row
Adminer is not installed, or (for PostgreSQL) its PHP cannot open PostgreSQL yet, or the database is on a registered remote server.
:::

## Frequently asked questions

:::faq
### Can it connect to any server?
No. The server is fixed to `localhost` and the raw file that could connect elsewhere is blocked.

### Do I need phpMyAdmin as well?
No. Install either, both or neither. NimVor's own browser always works.
:::
