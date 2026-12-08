---
title: WordPress and applications in NimVor
summary: Install more than fifty applications from the Applications page, preview every install with a dry run, understand the three install styles, and decide as administrator which applications and categories customers see.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, AlmaLinux, Rocky Linux and RHEL 9
status: partial
review: Menu names, form fields, install styles, compatibility rules and the Application Manager were checked against the panel code; the agent's download verification and the step-by-step install of each individual application were not re-run on a live server; Screenshots of the install window and the Application Manager are still to be added
related: websites, data, php, wordpress-toolkit
---
The **Applications** page of a website installs popular software into that website. It creates the database, puts the files in place as the website's own user and tells you what to do next. Nothing is installed without you pressing **Install**, and you can always look first.

## Overview

| Term | Meaning |
|---|---|
| Application | One entry of the catalog, such as WordPress, Joomla or Laravel. |
| Category | A group in the left-hand list: Blogs & CMS, Forums, E-Commerce, Frameworks, Files & Collaboration, Education, Analytics, Business, CRM & ERP, Finance & Invoicing. |
| Dry run | **Review what it will do**: a preview that changes nothing. |
| Application Manager | The administrator's page that decides what is offered. |

The panel creates the database and its user; the agent installs the application as the website account. For WordPress the installation is done from the command line with a generated administrator password that is shown once, so its web installer is never left open.

## Install an application

:::steps
1. Open **Websites → (site) → Applications**. Pick a category on the left, then find the application.
2. Optional but recommended: press **Review what it will do**. The page *What installing (app) would do* lists the requirements (disk space, licence), the checks, and the changes that would be made, and says *This is a preview. Nothing has been changed.* If something is missing, it says *It cannot be installed yet* and why.
3. Press **Install**. A window opens with the fields for that application (below).
4. After you submit, the installation appears under **Installations** with its version, folder, database and status. Use the links next to it: **Log in** (WordPress) or **Finish setup**.
:::

![The Applications page of a website (NimVor panel)](/assets/docs/panel-apps.jpg)

> [!NOTE]
> An installation into a folder that already has files is refused. Take a backup first if the website holds anything you need (see [Backups](/features/backups)). NimVor has no remove button for an installed application: to remove one you delete its files and its database yourself.

### Which website can host which application

| Application kind | The website must be |
|---|---|
| PHP applications (most of the catalog) | a PHP website with a PHP version installed |
| Programs such as Gitea, Cloudreve, Gopeed, ClickHouse | a plain **Reverse proxy** website |
| Django and FastAPI | a **Python** website (a reverse proxy with a Python runtime) |

If the website does not fit, the application is marked *Needs …* and the page says to change the type under **Settings**. Cards also show the runtime (PHP, Python, Program, Node.js), the database (MySQL/MariaDB, SQLite or no database) and **Native** or **WordPress + plugin** badges. An application still in testing shows a **Testing** badge and is only visible to administrators.

### The three install styles

- **Installed ready to use.** WordPress and the WordPress-based entries (WooCommerce, Tutor LMS, LearnPress, LifterLMS, bbPress, BuddyPress, Easy Digital Downloads, WP Statistics, Koko Analytics, Download Monitor) get a database, the files, the plugin installed and activated, and an administrator account. Fields: **Install on** (this website or one of its subdomains), **Site title**, **Admin user** (default `admin`) and **Admin email**. The application goes into the chosen document root, which must be empty, and the password is shown once.
- **Staged.** Joomla, Drupal, phpBB, SMF, PrestaShop, OpenCart, Nextcloud, Moodle, Matomo, MediaWiki and many more are unpacked with a new database. The credentials appear under **Databases**; finish in the application's own installer (a **Finish setup** link appears once it is ready). Some are served from a subfolder, for example OpenCart from `<folder>/upload` and Laravel from `<folder>/public`. Some applications also show a **Run database migrations** tick box.
- **Native programs.** Gitea, Cloudreve, Gopeed, ClickHouse, Django and FastAPI run as a service under the website's account behind its reverse proxy, listening only on the website's local port. The field **Folder** (default `app`) is a new folder inside the website. The newest stable release is installed and its version is recorded.

## Applications in the catalog

The catalog currently offers 53 applications. The grouped list below uses the same names as the Applications page; each has its own guide.

| Group | Applications |
|---|---|
| WordPress | [WordPress](/apps/wordpress), [WooCommerce](/apps/woocommerce), [bbPress](/apps/bbpress), [BuddyPress](/apps/buddypress), [Tutor LMS](/apps/tutor), [LearnPress](/apps/learnpress), [LifterLMS](/apps/lifterlms), [Easy Digital Downloads](/apps/easy-digital-downloads), [WP Statistics](/apps/wp-statistics), [Koko Analytics](/apps/koko-analytics), [Download Monitor](/apps/download-monitor) |
| CMS and wikis | [Joomla](/apps/joomla), [Drupal](/apps/drupal), [Grav](/apps/grav), [MediaWiki](/apps/mediawiki), [Backdrop](/apps/backdrop), [ProcessWire](/apps/processwire), [Bludit](/apps/bludit), [Kirby](/apps/kirby), [Craft](/apps/craft), [TYPO3](/apps/typo3), [Concrete](/apps/concrete) |
| Forums | [phpBB](/apps/phpbb), [SMF](/apps/smf), [Flarum](/apps/flarum) |
| Shops | [PrestaShop](/apps/prestashop), [OpenCart](/apps/opencart), [AbanteCart](/apps/abantecart), [Bagisto](/apps/bagisto), [Shopware](/apps/shopware) |
| Frameworks | [Laravel](/apps/laravel), [Symfony](/apps/symfony), [CodeIgniter](/apps/codeigniter), [Yii](/apps/yii), [CakePHP](/apps/cakephp), [Slim](/apps/slim), [Django](/apps/django), [FastAPI](/apps/fastapi) |
| Files and tools | [Nextcloud](/apps/nextcloud), [Gitea](/apps/gitea), [Cloudreve](/apps/cloudreve), [Gopeed](/apps/gopeed), [ClickHouse](/apps/clickhouse), [Moodle](/apps/moodle), [Piwigo](/apps/piwigo) |
| Business | [EspoCRM](/apps/espocrm), [SuiteCRM](/apps/suitecrm), [Dolibarr](/apps/dolibarr), [Akaunting](/apps/akaunting), [Invoice Ninja](/apps/invoiceninja), [FacturaScripts](/apps/facturascripts), [Mautic](/apps/mautic), [Matomo](/apps/matomo) |

## WordPress sites

A WordPress site also gets its own **WordPress** entry in the website menu, with updates, security checks and staging copies. See the [WordPress Toolkit guide](/addons/wordpress-toolkit).

## Application Manager (administrators)

**Administration → Application Manager** decides what the installer offers.

- A switch **Application installer** turns the whole installer on or off for customers.
- Each **Category** has an enabled switch; disabling a category hides all of its applications.
- Each application has **Enabled** and **Visible to customers**. Turning an application off hides it from the installer for everyone. Keeping it enabled but not visible to customers lets administrators still install it.

## Troubleshooting

:::faq
### "The application installer is turned off"
An administrator switched it off in the Application Manager. Ask your hosting provider.

### "Applications need a PHP, reverse-proxy or Python website"
The website's type does not fit. Change the type under **Settings**, or create a website of the right type (see [Websites](/features/websites)).

### The install is refused because the folder is not empty
Applications are installed into an empty folder. Move the existing files away with the [File manager](/features/files) or choose another folder.

### The application starts its own setup page
Staged applications finish in their own installer. Use the **Finish setup** link. The database name, user and password are listed under **Databases**.
:::

## Frequently asked questions

:::faq
### How many applications are offered?
53 in the current catalog; see the table above.

### Can customers install them?
Yes, when the Application Manager lists the application as visible to customers and the installer is on.

### Will an install overwrite my site?
No. Installing into a folder that has files is refused.
:::
