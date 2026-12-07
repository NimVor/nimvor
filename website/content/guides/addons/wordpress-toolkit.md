---
title: WordPress Toolkit add-on for NimVor
summary: Find every WordPress installation, update core, plugins and themes, run security and health checks, apply reversible hardening, clone to a staging copy and sync it back, with restore points before anything is replaced.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9 · WP-CLI 2.12.0 (downloaded and verified by NimVor)
status: partial
review: The Toolkit's pages and agent logic were read in the code, but its commands (WP-CLI updates, WPVulnerability lookups, clone and sync) were not re-run against a live WordPress site for this guide; a screenshot of the installation page is still to be added
related: page-cache, ioncube
---
The WordPress Toolkit gathers the routine work of WordPress sites in one place: finding installations, updates, security checks, hardening, one-time sign-in links, staging copies and restore points. WordPress itself is installed from the **Applications** page; see the [WordPress application guide](/apps/wordpress) and [WooCommerce](/apps/woocommerce).

## Overview

- **WordPress** in the sidebar lists the installations in the websites you manage, with version, PHP, HTTPS, updates and checks. Each website also has a **WordPress** page in its menu.
- Hosting plans can switch it off with the **WordPress Toolkit** feature.
- Owners and administrators see the installations of their websites. Changes need the permission to create, change and delete websites. A suspended account's WordPress can be viewed but not changed.
- Every change and every sign-in link is recorded in the audit log (the link itself is not).

## How NimVor integrates it

- **WP-CLI.** Commands use WP-CLI 2.12.0. The agent downloads it once from GitHub, verifies it against a SHA-512 checksum built into the agent, and keeps it at `/usr/local/lib/nimvor/wp-cli.phar` (owned by root, mode 0644). A changed copy is not used.
- **As the website's user.** Commands run as the website's own account, in its resource slice, with plugins and themes not loaded (`--skip-plugins --skip-themes`), so their code does not run during management. Plugin names are validated and never passed as options.
- **Scanning.** A scan looks for a folder with `wp-settings.php` and `wp-includes/version.php`, up to four levels below each website folder. It only reads `version.php` and `wp-config.php` as text: WordPress is not loaded and the database password is never read. The scan also asks WordPress.org for the current release.
- **Install.** WordPress is installed from the command line with a generated administrator password that is shown once and not stored, so the web installer is never left open.

## Find installations

![The WordPress page before a scan: Scan all websites finds installations (NimVor panel, version 2.16.1)](/assets/docs/panel-wordpress.jpg)

:::steps
1. Open **WordPress** in the sidebar and press **Scan all websites** (or press **Scan for WordPress** on one website's WordPress page).
2. The list has the tabs **All**, **Updates available** and **To review**, and the columns Website, Folder, Version, PHP, HTTPS, Updates and Checks.
3. Press **Manage** on an installation. Update counts and checks come from its last overview: open it, or use **Check for updates** there.
:::

## Install WordPress

:::steps
1. Open the website and choose **Applications**. Pick **WordPress** (or **WooCommerce**, which installs WordPress plus the WooCommerce plugin).
2. Press **Review what it will do** to see what installing would do. Nothing changes until you install.
3. Press **Install**, fill in the **Site title**, **Admin user** and **Admin email**, and confirm. The target folder must be empty.
4. Note the administrator password when it is shown. It is shown once.
:::

By default new WordPress installs are hardened automatically once the install job finishes: the setting **Harden new WordPress installations automatically** (in **Settings**, Security group) is on by default.

## Manage an installation

The installation page has a header with the version, security, vulnerability and update status, a **Log in to WordPress** button, and a tool strip: **File Manager** (at the installation's folder), **Database**, **Logs**, **Clone**, **Sync**, **Security**, **Back up** and **Restore points**. Its tabs are:

- **Dashboard:** switches for search engine indexing, debugging (`WP_DEBUG`, `WP_DEBUG_LOG`, `WP_DEBUG_DISPLAY`, `SCRIPT_DEBUG`, `SAVEQUERIES`), maintenance mode, password protection, taking over `wp-cron.php`, hotlink protection and vulnerability protection. Also **Automatic WordPress updates**, **Update WordPress** or **Reinstall WordPress core**, **Verify core files** and a list of health checks, most with a **Fix** button. **Change administrator password** sets an administrator's password and signs out their other sessions.
- **Plugins** and **Themes:** update one or all, activate or deactivate, turn automatic updates on or off.
- **Security:** hardening and vulnerabilities (below).
- **Database:** name, size, **Open in database browser**, and **Change database password**.
- **Staging & restore:** **Clone**, **Sync** and **Restore points**.

### Health and security checks

The checks cover outdated core, plugins or themes, an unsupported PHP version, debugging on, the dashboard file editor on, a `wp-config.php` readable by others, a user called `admin`, no HTTPS or an `http://` address, automatic updates off, inactive plugins, maintenance mode, being hidden from search engines, and WordPress.org not being reachable.

**Verify core files** compares WordPress core files with WordPress.org's official checksums. Files that differ, or should not be there, may mean the site is compromised: reinstall core with **Update WordPress** and scan for malware (see [malware scans](/addons/malware-scans)).

### Log in to WordPress

**Log in to WordPress** opens WordPress signed in as the administrator you pick. The agent writes a random one-time file into the installation as the account (mode 0600). The link works for one minute, deletes itself on first use, and is removed if unused. It is built from the website's own domain and needs HTTPS on the website.

### Security hardening

The **Security** tab offers twelve measures, each applied and rolled back on its own. **Secure (recommended)** applies the recommended set at once (nine of the twelve).

| Measure | Kind |
|---|---|
| Block access to sensitive files | web server rule |
| Block access to xmlrpc.php | web server rule (Jetpack and some mobile apps need it) |
| Block author scans | web server rule |
| Forbid PHP in wp-content/uploads | web server rule |
| Forbid PHP in wp-includes | web server rule |
| Block known attack tools | web server rule |
| Turn off the file editor in the dashboard | WordPress setting |
| Turn off pingbacks | WordPress setting |
| Turn off script concatenation for the dashboard | WordPress setting |
| Turn off debugging | WordPress setting |
| Restrict access to wp-config.php (mode 0600) | file mode |
| Change the security keys | cannot be rolled back; everyone is signed out |

Web server rules are checked with `nginx -t` and rolled back on failure. For WordPress settings the toolkit records the value it replaced and puts it back exactly on rollback.

**Vulnerabilities** compares WordPress, the plugins and the themes with the public WPVulnerability database. Only names and versions are sent, and answers are cached for 12 hours. **Vulnerability protection** puts the website behind [ModSecurity](/addons/modsecurity) with the OWASP Core Rule Set in blocking mode and checks the installation every day, notifying new findings. ModSecurity must be installed and on; while Detection only is on server-wide, it only logs.

## Staging, sync and restore points

:::steps
1. Open the **Staging & restore** tab (or the **Clone** tool) and choose **Copy to website**, for example a staging subdomain, and an optional folder in its document root.
2. Keep **Hide the copy from search engines (staging)** ticked and press **Clone**. Files and database are copied, the copy gets its own new database and its address is changed everywhere.
3. Try your changes on the copy. Use **Sync to another installation** to send files and/or the database to the live site. The target keeps its `wp-config.php` and address.
4. Before anything is replaced a restore point (files and database) is saved under `/var/backups/nimvor/wordpress/<domain>/`. The newest five are kept and can be put back from the tab with **Restore**.
:::

Databases are always the panel's own records of the owner's databases, never whatever a `wp-config.php` names. Staging copies use extra disk space.

## Files and locations

| What | Where |
|---|---|
| WP-CLI | `/usr/local/lib/nimvor/wp-cli.phar` |
| Restore points | `/var/backups/nimvor/wordpress/<domain>/` |
| An installation's logs | the **Logs** tool on its page (WordPress's debug log) and the website's own **Logs** page |

## Security

- WordPress is never loaded for scans or management commands, and the database password is never read.
- Sign-in links are one-time, last a minute and are built from the website's own domain.
- Hardening is reversible except for new security keys.
- Keep the vulnerability check on for sites you care about, and pair it with [ModSecurity](/addons/modsecurity) and a [page cache](/addons/page-cache) for load.

## Troubleshooting

:::faq
### No installations are listed
Press **Scan all websites**. WordPress must be a folder with `wp-settings.php` and `wp-includes/version.php` within four levels of a website folder.

### I do not see the WordPress menu
The **WordPress Toolkit** feature may be off for the plan, or you lack the permission to view websites.

### The sign-in link says it is not available
The link needs HTTPS on the website, and works for one minute once.

### The staging copy changes my live site's address
It should not: the copy gets its own database and address. If you used **Sync** to the live site, the target keeps its own `wp-config.php` and address.

### Core files differ from the official release
Reinstall core with **Update WordPress** and run a malware scan. Do not ignore it if you did not change those files.
:::

## Frequently asked questions

:::faq
### Where is the administrator password?
It is shown once after the install and is not stored. You can set a new one with **Change administrator password**.

### Can I try an update first?
Yes. Clone to a staging copy, update it, check it, then sync to the live site. A restore point is saved before anything is replaced.

### Does it need a separate database?
Installing creates one, and cloning gives the copy its own.
:::
