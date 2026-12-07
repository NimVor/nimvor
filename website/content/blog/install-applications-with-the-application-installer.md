---
title: Install applications with the application installer
slug: install-applications-with-the-application-installer
excerpt: Pick a website and an application, read the plan, install. WordPress, Joomla, Nextcloud, Gitea, Laravel and fifty more, owned by the site's user.
date: 2026-12-07
---
The application installer puts a ready application on a website without a manual download, a database to create by hand or files owned by root.

## Choose the website and the application

Open the website and choose Applications. More than fifty are offered: content management (WordPress, Joomla, Drupal), shops (WooCommerce, PrestaShop, OpenCart), forums (phpBB, Flarum), business tools (EspoCRM, Dolibarr, Invoice Ninja), learning (Moodle), files and collaboration (Nextcloud, Gitea), frameworks (Laravel, Symfony, Django, FastAPI) and more. The full list is on the [applications page](/apps).

## Read the plan

Before anything changes, a dry run lists the checks, the database it would create, the download and the files. A download is verified before it is used.

## Install

- **WordPress and its plugins** are installed from the command line with a generated administrator password that is shown once, so its web installer is never left open. WooCommerce, LearnPress and similar are WordPress plus the plugin, installed and activated.
- **Staged applications** (Joomla, Drupal, phpBB and others) are placed in the site's folder with a new database, and you finish in their own installer at the address the page shows.
- **Composer applications** (Laravel, Symfony and others) are installed with Composer as the site's own user and served from their `public` folder.
- **Services** (Gitea, Cloudreve and others) run behind a reverse-proxy website, and Python applications in their own virtual environment.

## Who owns the files

The website's own user, never root, so a fault in one application cannot reach another site.

## Choosing what customers may install

An administrator decides which applications and categories customers can see in the Application Manager.
