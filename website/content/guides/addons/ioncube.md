---
title: ionCube Loader add-on for NimVor
summary: Run PHP applications that ship ionCube-encoded files. NimVor downloads the loader for one PHP version at a time, checks that PHP really loads it, puts it first in the load order and undoes everything if PHP-FPM refuses it.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9 · x86-64 and aarch64 · PHP versions ionCube publishes a loader for
status: verified
related: wordpress-toolkit, page-cache
---
The ionCube Loader is a PHP extension that lets PHP run files encoded with ionCube, which commercial PHP scripts and themes often use. Without it, an encoded application stops with a loader error. NimVor installs it for you, one PHP version at a time, and keeps a bad install from ever staying.

## Overview

- It is not in any distribution's or Remi's package repositories, so it is **not** part of the PHP Manager's package lists. You switch it on from each PHP version's own **Extensions** page.
- It is offered for a PHP version when ionCube publishes a loader for it (PHP 8.0 and newer, where ionCube has one).
- The loader only does work when an encoded file is run.
- You do not need it for WordPress or other applications that ship plain PHP.

## How NimVor integrates it

- The agent downloads ionCube's own archive over HTTPS from `downloads.ioncube.com` (the x86-64 or the aarch64 one, to match the server).
- Only the loader for the requested PHP version is taken out of the archive, by exact file name. Nothing else is extracted, no path inside the archive is ever used, and the file must be an ELF shared library. It is kept owned by root and not writable by anyone else.
- PHP is asked to load the loader before anything is switched on, and ionCube's banner must show up. Otherwise nothing is kept.
- The loader is enabled through a file named `00-ioncube.ini` (priority 00), because ionCube must be the first Zend extension.
- PHP-FPM is reloaded and PHP is asked once more, with its real configuration, whether the loader is in use. If PHP-FPM rejects it, the loader and its ini file are removed again and the previous state is restored.
- The download is not pinned to a checksum, because ionCube publishes one rolling archive. The checks above and the HTTPS download from ionCube's own host are what stand between a bad file and PHP.

## Install it for a PHP version

:::steps
1. Open **PHP** in the menu, then the page of the version you want (for example PHP 8.3), then its **Extensions** tab. **PHP Manager** also has an ionCube strip with a button for each installed PHP version that goes straight there.
2. Find **ionCube Loader (runs ionCube-encoded PHP files)**. Its package column says "downloaded from ionCube".
3. Press **Install**. It runs as a background job: it downloads the archive, finds the loader for that version, checks that PHP loads it, switches it on and reloads PHP-FPM.
4. The state becomes **On**. Websites that use that PHP version can now run encoded files.
:::

If ionCube has no loader for that version yet, the install stops with a message like "ionCube has no loader for PHP 8.5 yet (this download covers PHP ...); nothing was installed". Use a covered PHP version for that website, or try again later.

## Switch off, switch on, remove

- **Switch off** and **Switch on** work like any extension: PHP-FPM is checked and reloaded, and a change it rejects is undone. The setting applies to PHP-FPM and to the command line.
- **Remove** deletes the loader file and its ini file and reloads PHP-FPM. Websites that need it will fail afterwards, and the panel warns you before removing.
- It is not a package, so updates do not touch it. To get a newer loader, remove it and install it again.

## Files and locations

| What | Where |
|---|---|
| Loader files | `/usr/local/lib/nimvor/ioncube/<version>/ioncube_loader_lin_<version>.so` |
| ini file, Debian and Ubuntu | `/etc/php/<version>/mods-available/ioncube.ini` (enabled for FPM and CLI in the usual way) |
| ini file, AlmaLinux, Rocky, RHEL | `/etc/opt/remi/php<nn>/php.d/00-ioncube.ini` |
| PHP-FPM service | `php<version>-fpm.service` (Debian and Ubuntu), `php<nn>-php-fpm.service` (RHEL family with Remi) |

The ini file contains one line, `zend_extension = <path to the loader>`, with a comment that ionCube must be the first Zend extension.

```bash
$ php8.3 -v
$ sudo systemctl status php8.3-fpm --no-pager
```

The first command's output should mention ionCube once the loader is on.

## Security

- Only ionCube's own HTTPS host is used, and only the one file for the requested version is taken.
- The loader is owned by root and not writable by websites.
- A loader PHP does not accept is removed again; a broken loader is never kept.

## Troubleshooting

:::faq
### "ionCube has no loader for PHP x.y yet"
The archive ionCube publishes does not include that version yet. The message lists the versions it does cover.

### "The ionCube Loader could not be downloaded from ionCube's website"
The server cannot reach `downloads.ioncube.com` over HTTPS. Check outgoing connections and the firewall, then try again.

### "PHP-FPM x.y did not accept the ionCube Loader, so it was removed again"
PHP-FPM refused it, so NimVor undid the change. The message includes PHP's reason.

### "The ionCube Loader is already installed for PHP x.y"
It is already there. Use **Switch on** if it shows Off.

### An encoded application still fails
Check that the website uses the PHP version you installed it for (**Website → PHP**), and that the encoded files were built for that PHP version.
:::

## Frequently asked questions

:::faq
### Does it slow PHP down?
The loader only does work when an encoded file is run.

### Do I need it for WordPress?
No. Only for applications that ship ionCube-encoded files.

### Is it installed for every PHP version at once?
No. It is set up one PHP version at a time, from that version's Extensions page.
:::
