---
title: Shopware Community Edition on NimVor
summary: Install Shopware Community Edition on a website with NimVor: requirements, the install steps, domain, database, HTTPS, permissions, updates, backups and fixes for common problems.
updated: 2.16.1
applies: NimVor 2.16 · PHP websites on Ubuntu 22.04/24.04, AlmaLinux, Rocky Linux and RHEL 9
status: verified
related: modsecurity, phpmyadmin
---
An e-commerce platform with a strong storefront and an extension store, community edition. Shopware Community Edition is one of the applications the NimVor application installer offers. This guide shows how to install it on a website, what NimVor sets up for you, and what remains yours to do.

> [!NOTE]
> The installer reviews every install first and installs into an empty folder only. It never overwrites a folder that already has files.

## Overview

- **What it is:** An e-commerce platform with a strong storefront and an extension store, community edition.
- **Suits:** growing shops.
- **Category in NimVor:** Online stores.
- **How NimVor installs it:** with Composer.
- **Source:** NimVor installs it with Composer (`composer create-project shopware/production`) as the website's own user.
- **Database:** NimVor creates a new database and user for it.

## Supported versions

NimVor installs the vendor's current stable release at the time you press **Install**. It does not keep older versions; to run a different version, install it by hand and use the website's own configuration.

## System requirements

| Requirement | Value |
|---|---|
| Website type | PHP application |
| PHP extensions checked before install | `pdo_mysql`, `gd`, `intl`, `mbstring`, `xml`, `curl`, `zip`, `dom`, `fileinfo`, `openssl`, `sodium` |
| Database | MySQL or MariaDB (created for you) |
| Folder | must be empty |
| Web root | `<folder>/public` |
| Finishing page | `/installer` |

## Runtime and PHP compatibility

Choose the PHP version on the website's **PHP** page; each website has its own PHP-FPM pool. NimVor checks that the extensions above are installed for that version **before** it downloads or writes anything. If one is missing the install stops with *PHP X is missing extensions: …*; install it under **PHP → PHP Manager**, then try again. Which PHP versions the application itself supports is stated by its vendor; NimVor does not store a version range for it.

## Install with NimVor

:::steps
1. Create the website for the domain (**Websites → Add site**, type **PHP application**) and choose a PHP version the application supports.
2. Open the website, then **Applications**, and find **Shopware Community Edition** (it is under **E-Commerce** in the left list).
3. Under **Install on**, choose this website or one of its subdomains. The application goes into that website's document root, which must be empty.
4. Press **Review what it will do**. The dry run lists the checks, the database, the download and the files, and says what would stop the install.
5. Press **Install** and follow the job. Open `/installer` on the website and complete the application's own installer. The database credentials appear under **Databases**; a **Finish setup** link appears on the Applications page once the application is ready.
:::

![The Applications page of a website, with the catalog by category and Review/Install buttons (NimVor panel)](/assets/docs/panel-apps.jpg)

> [!TIP]
> Back up the website first if the folder holds anything you need. Installing into a folder that has files is refused, and NimVor has no remove button for an installed application: to remove one you delete its files and its database yourself.

## Domain configuration

Point the domain's `A` record (and `AAAA` if you use IPv6) at the server's address. If NimVor runs the DNS zone, add the record under **DNS**. The website must exist for that domain before the install, because the application is installed into that website's document root (`/home/nimvor/<domain>/public_html` by default).

The application's web root is the `public` folder inside the install folder. After a successful install NimVor points the website's document root there for you.

> [!NOTE]
> Check **Websites → (site) → Overview → Root directory** after the install: it should end in `public`. If you move the application to another folder later, update the document root to match.

## Database

NimVor creates a new database and a user for it on the server's MySQL or MariaDB, and hands the credentials to the installer. Find the database later under **Websites → (site) → Databases**; browse it with phpMyAdmin or Adminer (see [phpMyAdmin](/addons/phpmyadmin) and [Adminer](/addons/adminer)). Keep the credentials out of web-readable files.

```bash
$ sudo mysql -e "SHOW DATABASES;"
```

## SSL and HTTPS

Open **Websites → (site) → SSL / HTTPS** and issue a certificate for the domain once its DNS points at the server. Renewal is automatic. After HTTPS works, set the application's own site address to `https://` (most applications keep a base URL in their settings or configuration file) so it does not generate `http://` links.

## File permissions

Files are owned by the website's own system user, not root, so a fault in this application cannot read another site's files. NimVor creates the install folder with `umask 027`: the owner can read and write, the group can read, others have no access. Do not make folders world-writable; if an application complains that a folder is not writable, fix the owner rather than the mode.

```bash
$ ls -l /home/nimvor/example.com/public_html
```

## Updates

NimVor installs Shopware Community Edition but does not update it afterwards. Update it the way its vendor describes (usually inside the application's own admin area, or by replacing its files), **after making a backup** (see below). NimVor's application installer is for installing, not upgrading.

## Backup and restore

Use **Websites → (site) → Backups**. A website backup covers the site's files and its databases, is encrypted with AES-256-GCM and runs as a background task you can follow. Restore from the same page. Make a backup before every update of the application.

![The website's Backups page (NimVor panel)](/assets/docs/panel-backups.jpg)

## Security recommendations

- Keep the application updated; most compromises of web applications use known, fixed bugs.
- Turn on HTTPS and set the application's base URL to `https://`.
- Use strong, unique administrator passwords and two-factor authentication where the application offers it.
- Enable [ModSecurity](/addons/modsecurity) in detection mode and read its events before turning blocking on.
- Add a [traffic limit](/features/protection) on the login URL of the application.
- Remove installer files the application tells you to remove once setup is finished.

## Common installation problems

:::faq
### The dry run says it cannot be installed yet
Read the list under *It cannot be installed yet*. The usual causes are a folder that already has files, a missing PHP extension, or a website that is not a PHP site. Fix the first item and run **Review what it will do** again.

### "PHP X is missing extensions"
Install the extension for that PHP version on **PHP → PHP Manager** (review and apply the change), then press **Install** again. The required extensions are listed above.

### The folder must be empty
Installing into a folder that has files is refused. Use an empty folder, or back up and empty the existing one first.

### The download failed
The server must reach the vendor's download host. Check outgoing HTTPS from the server (`curl -I https://...`) and your provider's firewall, then retry.

:::

## Troubleshooting

:::faq
### A blank page or HTTP 500 after install
Read the website's PHP error log (**Websites → (site) → Logs**, or `/home/nimvor/<domain>/logs/php-error.log`). A missing extension or a wrong document root are the usual causes.

### HTTP 404 or the default page
Check the website's document root (see Domain configuration). For applications served from a subfolder such as `public`, the document root must point there.

### 502 Bad Gateway
PHP-FPM for the website is not running. Check the PHP version of the website and `systemctl status php8.3-fpm` (use your version).

### The application writes to a folder and fails
The folder is owned by the website's user; check the owner with `ls -l` and that the PHP version runs as that user (it does, via the site's own pool).
:::

## Frequently asked questions

:::faq
### Which web server does Shopware Community Edition work with?
It is installed into a website, so it works with whichever web server NimVor serves that website with, Nginx or Apache.

### Can I install Shopware Community Edition on a subfolder or a second site?
Yes: choose an empty folder when you install. Each install needs its own empty folder and, for most applications, its own database (created for you).

### Can customers install Shopware Community Edition?
When an administrator allows it in the **Application Manager**. Administrators can always install it.

### How do I remove Shopware Community Edition?
NimVor has no remove button for an installed application. To remove one, delete its files from the website's folder (the file manager does this) and drop its database on the **Databases** page. Back up the website first.

### Does NimVor keep Shopware Community Edition up to date?
No. Update it with its own updater and back up first.
:::
