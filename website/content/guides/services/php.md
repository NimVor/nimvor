---
title: PHP and PHP-FPM with NimVor
summary: Run several PHP versions side by side, give each website its own PHP-FPM pool, change php.ini values safely and find the logs and files that matter.
updated: 2.16.1
applies: PHP 8.0 to the newest release · Ubuntu, Debian · AlmaLinux, Rocky Linux and RHEL 9 (Remi packages)
status: verified
related: nginx, mysql, redis, ioncube
---
PHP runs most hosted applications, WordPress among them, and different sites often need different versions. NimVor installs the versions you choose, side by side, and gives every website its own PHP-FPM pool that runs as that website's own user. This guide explains the pieces, how to manage them in the panel, and where to look when something breaks.

## Overview

| Part | What it is |
|---|---|
| PHP version | Any installed version from 8.0 to the newest release. Each website picks one. |
| PHP-FPM | The process manager that runs PHP for the web server. One service per version. |
| Pool | One per website, in its own file, running as the website's system user. |
| Socket | The Unix socket the web server talks to, one per website. |
| PHP Manager | The panel page that installs and updates versions and extensions. |

A website cannot see another website's files, because its pool runs as its own user and is confined to its own folders (`open_basedir`).

## How NimVor integrates it

- **Per-website pools:** NimVor writes one pool file per website and tests PHP-FPM's configuration before using it.
- **Safe updates:** a PHP update is only kept if PHP-FPM still starts afterwards.
- **Whole-change review:** the PHP Manager shows everything an install, update or removal would do before you apply it.
- **Locked security settings:** NimVor sets values such as `open_basedir`, the temporary folders and `disable_functions` as admin values, so no file below the pool can loosen them.

### A real pool file

NimVor generated this for a website on a test server running NimVor 2.16.1.

```ini
# file: /etc/php/8.3/fpm/pool.d/nimvor-shop.test.conf
; Managed by NimVor. Do not edit: changes are overwritten when the website is saved in the panel.
[nimvor-shop.test]
user = shop
group = shop
listen = /run/php/nimvor-shop.test.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = ondemand
pm.max_children = 5
pm.process_idle_timeout = 10s
pm.max_requests = 500
slowlog = /home/nimvor/shop.test/logs/php-slow.log
request_slowlog_timeout = 10s
php_admin_value[open_basedir] = /home/nimvor/shop.test/:/usr/share/php/:/dev/urandom
php_admin_value[upload_tmp_dir] = /home/nimvor/shop.test/tmp
php_admin_value[error_log] = /home/nimvor/shop.test/logs/php-error.log
php_flag[display_errors] = off
php_value[memory_limit] = 128M
php_value[upload_max_filesize] = 2M
php_value[post_max_size] = 2M
php_value[max_execution_time] = 30
php_admin_value[disable_functions] = exec,passthru,shell_exec,system,proc_open,popen,...
```

(Abridged: the session settings and the full `disable_functions` list are left out.) The defaults come from the website's plan and can be changed on the website's **PHP** page.

## Install PHP versions

Open **PHP → PHP Manager**.

![The PHP Manager: installed versions and what each can do (NimVor panel)](/assets/docs/panel-phpmgr.jpg)

:::steps
1. Open **PHP → PHP Manager**.
2. Tick the versions and extensions you want. A version your system's repositories do not offer needs a third-party repository (Ondřej Surý's PPA on Ubuntu, Remi's on the RHEL family); NimVor says so and asks first.
3. Review the plan. It lists every package that would be installed or removed.
4. Apply. The change runs as a background job you can follow; afterwards PHP-FPM must start, or the change is not kept.
:::

:::tabs
== Ubuntu and Debian
```bash
$ php -v
$ php8.3 -m | sort
$ systemctl status php8.3-fpm --no-pager
$ sudo php-fpm8.3 -t
```
== AlmaLinux, Rocky, RHEL
```bash
$ php83 -v
$ systemctl status php83-php-fpm --no-pager
$ sudo php-fpm83 -t
```
:::

> [!NOTE]
> Installing PHP or Composer can switch the system's default `php` command. NimVor's installer puts the default back so cron jobs and scripts that call plain `php` keep their version. Check with `php -v` after you install a version by hand.

## Choose a version for a website

:::steps
1. Open **Websites → (site) → PHP**.
2. Pick the PHP version. Only installed versions are offered.
3. Adjust the limits if needed (see below) and save. NimVor rewrites the pool, tests PHP-FPM and reloads it.
4. Check the result: **Websites → (site) → Files → PHP info** shows the version and loaded extensions the site really runs with.
:::

![A website's PHP page (NimVor panel)](/assets/docs/panel-sitephp.jpg)

## Configuration: the pool and php.ini

NimVor combines settings in a fixed order, lowest to highest:

1. The server's PHP configuration (the version's `php.ini` and its `conf.d`).
2. NimVor's website settings (the plan's defaults and the options on the PHP page).
3. The website folder's `php.ini`, then the document root's `php.ini`.
4. `.user.ini`, which PHP itself applies.

Two details matter in practice:

- PHP-FPM **never** reads a `php.ini` from a website folder; that file belongs to the server. NimVor supports a customer's `php.ini` by *reading* it (never executing it), checking every line against an allow-list and writing the accepted directives into the website's own pool.
- A directive NimVor locks (`open_basedir`, the temp folders, `disable_functions`, the error log, `sendmail_path`) is reported, not applied, if a `php.ini` tries to change it.

Example of a `php.ini` in the website folder that NimVor will accept:

```ini
# file: php.ini
memory_limit = 256M
upload_max_filesize = 64M
post_max_size = 64M
max_execution_time = 120
```

> [!WARNING]
> `upload_max_filesize` and `post_max_size` must be at least as large as the web server's maximum upload size, or large uploads fail with a 413 or silently. See [Nginx](/services/nginx).

### Process settings

On the PHP page you can choose how PHP-FPM manages the website's processes. The generated pool uses `pm = ondemand` by default and these values:

| Setting | Meaning |
|---|---|
| `pm` | `ondemand` starts workers when needed; `dynamic` keeps a few running. |
| `pm.max_children` | The most workers that website may run at once. |
| `pm.process_idle_timeout` | How long an idle worker stays (ondemand). |
| `pm.max_requests` | Recycle a worker after this many requests. |
| `request_slowlog_timeout` | Requests slower than this are written to `php-slow.log`. |

## Where the files are

| What | Ubuntu and Debian | AlmaLinux, Rocky, RHEL |
|---|---|---|
| Version's `php.ini` | `/etc/php/8.3/fpm/php.ini` | `/etc/opt/remi/php83/php.ini` |
| Pool files of NimVor | `/etc/php/8.3/fpm/pool.d/nimvor-<domain>.conf` | `/etc/opt/remi/php83/php-fpm.d/` |
| Service | `php8.3-fpm.service` | `php83-php-fpm.service` |
| Socket of a website | `/run/php/nimvor-<domain>.sock` | `/run/php-fpm/…` |
| A website's PHP error log | `/home/nimvor/<domain>/logs/php-error.log` | the same |
| A website's slow log | `/home/nimvor/<domain>/logs/php-slow.log` | the same |

## Service management and logs

```bash
$ sudo systemctl restart php8.3-fpm
$ sudo systemctl reload php8.3-fpm
$ sudo journalctl -u php8.3-fpm --since "10 minutes ago"
$ sudo tail -f /home/nimvor/example.com/logs/php-error.log
```

In the panel, **Websites → (site) → Logs** shows the logs of the site, and **Server → Services** starts, stops and restarts PHP-FPM. The error log file itself is `logs/php-error.log` in the site's folder.

## Security and optimisation

- **Keep versions patched.** Open a version's page in **PHP** and update it when fixes are pending; remove versions you no longer need.
- **Keep `display_errors` off** in production (it is off by default) and read the error log instead.
- **Use `ondemand` for many small sites** and a modest `pm.max_children`; raise it only for busy sites.
- **Use the page cache** for PHP sites that serve mostly the same pages; see [page cache](/addons/page-cache).
- **Install only the extensions you use.** The ionCube Loader is available for encoded applications; see [ionCube](/addons/ioncube).

## Troubleshooting

:::faq
### 502 Bad Gateway
The web server cannot reach the pool's socket. Check `systemctl status php8.3-fpm`, run `sudo php-fpm8.3 -t` to test the configuration, and look at `journalctl -u php8.3-fpm`. A pool that failed to load usually names the line.

### "PHP X is missing extensions" when installing an application
Install the extension for that version in **PHP → PHP Manager**, apply, then try again.

### A change on the PHP page did not take effect
Check that the setting is not one NimVor locks, and whether a `php.ini` or `.user.ini` in the site overrides it (see the order above). `.user.ini` values are cached by PHP for a short time.

### White page and nothing in the log
Check `php-error.log` in the site's `logs` folder and that `log_errors` is on. Fatal errors in a locked function (for example `exec`) are listed there too.

### Uploads fail
Raise `upload_max_filesize` and `post_max_size` on the PHP page and the web server's maximum upload size.

### An update of PHP was not kept
NimVor keeps an update only if PHP-FPM still starts. The job log says why it did not; fix that (often a broken extension configuration) and update again.
:::

## Frequently asked questions

:::faq
### Can two websites use different PHP versions?
Yes. Each website has its own pool and its own PHP version.

### Which versions are supported?
PHP 8.0 to the newest release, where your system's repositories (or the third-party ones you allow) offer them.

### Can a customer edit php.ini?
A customer can place a `php.ini` in the website folder. NimVor reads it, accepts the allowed directives and ignores or reports the rest.

### Does changing the version restart other sites?
No. Each version has its own FPM service and each website its own pool.

### How do I see which extensions a site has?
**Websites → (site) → Files → PHP info**, or `php8.3 -m` for the command line of that version.
:::
