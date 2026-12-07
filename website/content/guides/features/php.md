---
title: PHP Manager in NimVor
summary: Choose which PHP versions and extensions the server has, review the whole change before it runs, update versions safely, tune php.ini and PHP-FPM per version, and move a PHP profile to another server.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Page names, buttons, option labels, repository handling and per-version file names were checked against the panel and agent code; the order in which PHP-FPM settings are written and the review page's exact wording were not read line by line; Screenshots of the review step and of a version's Settings page are still to be added
related: websites, apps, server, php, ioncube
---
This guide is about the **server-side** half of PHP: which versions and extensions exist. How a single website uses them (pool files, `php.ini` order, logs) is in the [PHP and PHP-FPM service guide](/services/php).

## Overview

| Page | Menu path | What you do there |
|---|---|---|
| PHP | **Hosting → PHP** | See installed versions and pools, install a version, update one, open a version's settings |
| PHP Manager | **Server → PHP Manager** | Tick the versions and extensions the server should have, review, apply |
| A version's page | **PHP → (version) → Settings** | Extensions, `php.ini` values and PHP-FPM settings of that version |
| A website's PHP settings | **Websites → (site) → PHP settings** | The version and limits of one website |

## How NimVor integrates it

- Versions are installed **side by side**, each with its own PHP-FPM service. A website only runs on a version that has PHP-FPM installed.
- The PHP Manager never changes anything on the first click. **Review changes** shows the plan, and nothing changes until you apply the review.
- After a version is updated, NimVor checks that PHP-FPM still starts before it keeps the change.
- NimVor's own settings go in separate files and the distribution's `php.ini` is never edited.

## Install and remove versions

:::steps
1. Open **Server → PHP Manager**. At the top you see **Installed** (the versions with PHP-FPM) and **Profile last applied**.
2. Under **1. PHP versions**, tick the versions you want. The table shows each version's state (**Installed**, **Can be installed** or **Not offered by the repositories**), how many websites use it and its support state (**Ended** or **Until** a date).
3. Under **2. Extensions**, tick the extensions. A ticked extension is installed and switched on for every ticked version; an unticked one is removed (or switched off when it is part of PHP's base packages). Extensions the panel itself needs are always kept.
4. Press **Review changes**. Read the plan: it lists the packages that would be installed or removed.
5. Apply the review. The change runs as a background job you can follow.
:::

![The PHP Manager (NimVor panel)](/assets/docs/panel-phpmgr.jpg)

> [!WARNING]
> Unticking an installed version removes it, unless websites or the panel itself use it. Those versions are kept, and the table says *(cannot be removed)* next to the number of websites.

The quick way for one version is **Hosting → PHP**: pick a version in the list and press **Install**. The list holds the versions your package repositories offer; FPM, the command line version and common extensions are installed together.

![The PHP page with installed versions and pools (NimVor panel)](/assets/docs/panel-php.jpg)

### Versions the repositories do not offer

Ubuntu offers one PHP version per release. On the **PHP** page an administrator can add a third-party repository, after a confirmation window that explains what it is:

- **Ubuntu:** Ondřej Surý's PPA. NimVor pins its signing key (stored as `/etc/apt/keyrings/nimvor-ondrej-php.asc`) and trusts it for that repository only; the source file is `/etc/apt/sources.list.d/nimvor-ondrej-php.sources`. If APT refuses the repository, it is removed again.
- **AlmaLinux, Rocky, RHEL:** Remi's repository, together with EPEL, which it needs. DNF imports the key from the repository's release package.

Both are third-party sources: their packages are signed by their maintainers, and PHP updates come from them from then on.

## Update a version

On **Hosting → PHP**, **Check for updates** asks the package manager what is pending. A version with a pending update shows **Update available** or **Security update available** with the package names, and an **Update PHP** button. The confirmation says PHP-FPM is reloaded and websites keep running. Each version's card has a **Stop & disable** button and a **Settings** button.

## Extensions of one version

Open **PHP → (version) → Settings**. The page has three tabs: **Extensions**, **php.ini** and **PHP-FPM**.

- **Extensions** lists each extension with its package and state (**Not installed**, **On**, **Off**) and the buttons **Install**, **Remove** and on/off. Install and remove use the server's package manager and only remove the extension's own package. Switching on or off applies to PHP-FPM and the command line; PHP-FPM is checked and reloaded, and a change it rejects is undone. The ionCube Loader is downloaded from ionCube and set up for one PHP version at a time, from that version's own page; see [ionCube](/addons/ioncube).
- **php.ini** has a table of the settings NimVor accepts (value and what PHP-FPM uses now) and a text editor for the same settings, one `setting = value` per line, with `;` starting a comment. Empty fields keep PHP's value. Press **Save and reload PHP-FPM**. These values go into NimVor's own file, loaded after the distribution's `php.ini`. Settings marked *per website* are set by each website.
- **PHP-FPM** has *Profiles*, which set the process ceiling and the emergency-restart values from the server's memory, CPU and the measured size of a worker, and *Server-wide PHP-FPM settings*: **Emergency restart after this many failed processes**, **… within (seconds)**, **Seconds processes get to stop or reload** and **Most processes of all pools together (0: unlimited)**. Each website's process manager and limits are on its own PHP settings page.

## Settings of one website

On **Websites → (site) → PHP settings** the tabs are **Version and limits**, **PHP directives**, **Process profile** and **Configuration files**. The defaults of a new website are **Memory limit (MB)** 256, **Max upload (MB)** 64, **Max execution (s)** 60 and, for administrators, **Max PHP processes** 5. The **PHP security profile** chooses which functions are disabled; **Recommended** disables `exec`, `system`, `shell_exec`, `passthru`, `popen`, `proc_open` and the `proc_*` and `pcntl_*` families, and **Balanced** keeps process control for queue workers. Changing the version restarts that website's PHP processes, so check the application supports the new version first.

![A website's PHP settings (NimVor panel)](/assets/docs/panel-sitephp.jpg)

## Export and import a profile

The PHP Manager has **Export profile** (a file named `nimvor-php-profile.json`) and **Import profile**. Importing shows the review first and nothing is applied until you confirm. Use it to give a second server the same versions and extensions.

## Where the files are

| What | Ubuntu and Debian | AlmaLinux, Rocky, RHEL |
|---|---|---|
| NimVor's `php.ini` values for a version | `/etc/php/<version>/fpm/conf.d/99-nimvor.ini` and `/etc/php/<version>/cli/conf.d/99-nimvor.ini` | the version's `conf.d` as `99-nimvor.ini` |
| Server-wide PHP-FPM settings | `nimvor-global.conf` in the version's pool folder | same file name in that version's pool folder |
| Websites' pool files | `/etc/php/<version>/fpm/pool.d/nimvor-<domain>.conf` | `/etc/opt/remi/php<nn>/php-fpm.d/` |

For services, sockets and logs see [PHP and PHP-FPM](/services/php).

## Troubleshooting

:::faq
### A version is listed as "Not offered by the repositories"
Add the PHP repository on the **PHP** page (Ondřej Surý's PPA on Ubuntu, Remi on the RHEL family), then try again.

### I cannot remove a version
Websites still use it, or the panel runs on it. Move the websites to another version first.

### A website says it has no PHP-FPM
Only the command line version is installed. On **Hosting → PHP**, press **Install PHP-FPM** on that version.

### An extension change was undone
PHP-FPM rejected the new configuration, so NimVor put the old state back. Read the job log for the reason.
:::

## Frequently asked questions

:::faq
### How many versions can I install?
Every version your repositories offer, from PHP 8.0 to the newest release, side by side.

### Is ionCube available?
Yes, as an extension that is set up per version.

### Does updating PHP take sites offline?
PHP-FPM is reloaded and websites keep running; NimVor checks that PHP-FPM starts before it keeps the update.
:::
