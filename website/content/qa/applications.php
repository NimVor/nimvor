<?php

return [
    [
        'id' => 'install-wordpress',
        'q' => 'How do I install WordPress?',
        'a' => <<<'MD'
Choose the website and WordPress in the application installer. The administrator password is generated and shown once, and the web installer is never left open.

:::steps
1. Create a **PHP application** website (**Websites → Add site**) and choose a PHP version.
2. Open **Websites → (site) → Applications**, find **WordPress** and enter the **Site title**, **Admin user** (default `admin`) and **Admin email**.
3. Optionally press **Review what it will do** for a dry run that changes nothing.
4. Press **Install**, copy the password when it is shown, and sign in at `/wp-admin/`.
:::

NimVor creates the database and its user, downloads the current WordPress release from wordpress.org and installs it as the website's own user.
MD,
        'related' => [['WordPress guide', '/apps/wordpress'], ['WordPress Toolkit', '/addons/wordpress-toolkit']],
        'popular' => true,
        'keywords' => 'wp-admin wordpress install admin password',
        'check' => '',
    ],
    [
        'id' => 'which-applications',
        'q' => 'Which applications can I install?',
        'a' => <<<'MD'
More than fifty, among them WordPress, WooCommerce, Joomla, Drupal, Nextcloud, Gitea, Laravel, Django and Moodle.

They are grouped as WordPress and WordPress plugins (such as WooCommerce and bbPress), CMS and wikis, forums, shops, frameworks, files and tools, and business applications. The full list is on the applications page.
MD,
        'related' => [['All applications', '/apps'], ['Applications guide', '/features/apps']],
        'popular' => true,
        'check' => '',
    ],
    [
        'id' => 'how-the-installer-works',
        'q' => 'How does the application installer work?',
        'a' => <<<'MD'
Open **Websites → (site) → Applications**, pick an application and press **Install**. You can press **Review what it will do** first: a dry run that lists the checks and the changes and says *This is a preview. Nothing has been changed.*

The checks are, among others, that the target folder is empty, that the PHP extensions the application needs are installed for the website's PHP version, and that there is enough free disk space. The extension check runs before anything is downloaded or written. If one is missing, the install stops with *PHP X is missing extensions: …*; install it under **Server → PHP Manager** and try again.

The panel creates the database and its user (when the application needs one), then the agent installs the application as the website's own user. Look for the result under **Installations** on the same page, and use **Finish setup** or **Log in** next to it.
MD,
        'related' => [['Applications guide', '/features/apps'], ['Installer walkthrough', '/resources/blog/install-applications-with-the-application-installer']],
        'keywords' => 'dry run preview empty folder missing extensions composer',
        'check' => '',
    ],
    [
        'id' => 'install-into-a-subfolder',
        'q' => 'Can I install an application into a subfolder?',
        'a' => <<<'MD'
It depends on the application.

- **WordPress, the WordPress-based entries and the staged applications** (Joomla, Drupal, Nextcloud and most others) install into the document root of the website you choose under **Install on**, which must be empty. That can be the main domain or one of its subdomains. To put one in a subfolder of an existing site, create a subdomain (or another website) for it.
- **Laravel, Django, FastAPI, Gitea, Cloudreve, Gopeed and ClickHouse** ask for a **Folder** (default `app`): a new folder inside the website.
- Several applications are served from a subfolder of their own, for example Laravel from `<folder>/public` and OpenCart from `<folder>/upload`; NimVor points the website's document root there after a successful install.

The folder must not hold other files (NimVor's own placeholder page is fine).
MD,
        'related' => [['Applications guide', '/features/apps'], ['Websites guide', '/features/websites']],
        'keywords' => 'folder directory path docroot public upload',
        'check' => 'Changing the document root of an existing website to an empty folder (instead of a subdomain) was not tested; only the subdomain route is described.',
    ],
    [
        'id' => 'apps-database-or-runtime',
        'q' => 'Which applications need a database or a special runtime?',
        'a' => <<<'MD'
- **PHP applications** (most of the catalog) need a **PHP application** website. NimVor creates a MySQL or MariaDB database and user for them; the credentials appear under **Databases**.
- **No database is created** for Grav, Bludit and Kirby (flat files), for the Composer starters Symfony, CodeIgniter, Yii, CakePHP and Slim, and for Gitea, Cloudreve, Gopeed, ClickHouse, Django and FastAPI (Gitea, Cloudreve and Django use SQLite).
- **Gitea, Cloudreve, Gopeed and ClickHouse** are programs that run as a service behind a plain **Reverse proxy** website.
- **Django and FastAPI** need a **Python** website.
- **Laravel and the other Composer-based applications** also need Composer on the server; if it is missing the install says so and points to **Packages**.

If the website is the wrong type, the application is marked *Needs …* and the page tells you to change the type under **Settings**.
MD,
        'related' => [['Applications guide', '/features/apps'], ['Run Node.js and Python', '/resources/blog/run-nodejs-and-python-applications']],
        'keywords' => 'sqlite mysql mariadb composer python reverse proxy binary',
        'check' => 'The no-database list comes from the catalog migrations (needs_db = 0); applications added or changed later than those migrations were not re-checked.',
    ],
    [
        'id' => 'update-an-installed-app',
        'q' => 'How do I update an installed application?',
        'a' => <<<'MD'
Only WordPress has update tooling in NimVor. The **WordPress** page of the website (the WordPress Toolkit) checks and applies updates for WordPress core, plugins and themes, can make a staging copy first and keeps restore points. This also covers WooCommerce and the other WordPress-based applications.

For every other application the Applications page installs but does not update: use the application's own updater (or its documented upgrade steps), and take a backup under **Backups** first.
MD,
        'related' => [['WordPress Toolkit', '/addons/wordpress-toolkit'], ['Backups', '/features/backups']],
        'limits' => 'No update button for applications other than WordPress.',
        'keywords' => 'upgrade joomla drupal nextcloud update version',
        'check' => '',
    ],
    [
        'id' => 'wordpress-toolkit',
        'q' => 'What is the WordPress Toolkit?',
        'a' => <<<'MD'
A set of tools for WordPress sites, under **WordPress** in the sidebar and on each website's **WordPress** page. It finds WordPress installations, updates core, plugins and themes, runs security and health checks, applies reversible hardening, creates one-time sign-in links, and makes a staging copy that can be synced back, with restore points before anything is replaced.

Commands run as the website's own user through WP-CLI. Hosting plans can switch the Toolkit off with the **WordPress Toolkit** feature.
MD,
        'related' => [['WordPress Toolkit', '/addons/wordpress-toolkit'], ['Manage WordPress', '/resources/blog/manage-wordpress-with-the-wordpress-toolkit']],
        'keywords' => 'wp-cli staging clone hardening restore point',
        'check' => '',
    ],
    [
        'id' => 'remove-an-app',
        'q' => 'How do I remove an installed application?',
        'a' => <<<'MD'
The Applications page has no remove button. Remove it by hand, after a backup:

:::steps
1. Take a backup under **Backups**.
2. Delete the application's files with the **File manager** (they sit in the folder shown under **Installations**).
3. Delete its database and user under **Databases**, if it had one.
4. For Gitea, Cloudreve, Gopeed, ClickHouse, Django and FastAPI, also remove the service NimVor created from the website's **Workers** page.
:::

To remove a whole website with everything in it, see how deleting a website works.
MD,
        'related' => [['Websites guide', '/features/websites'], ['Files and access', '/features/files']],
        'check' => 'Verified that the panel routes and the Applications view have no remove action. The step of removing a native application\'s service from Workers is inferred from the installer adopting the service into the website\'s workers; not run on a live server.',
    ],
    [
        'id' => 'laravel-install',
        'q' => 'How does the Laravel install work?',
        'a' => <<<'MD'
Laravel is installed with Composer into a new folder (default `app`) inside a **PHP application** website, as the website's own user. NimVor creates a database, writes its details into `.env`, and after a successful install points the website's document root at `<folder>/public`. A **Run database migrations** tick box runs `php artisan migrate --force`.

The PHP extensions `pdo_mysql`, `mbstring`, `xml`, `curl` and `zip` must be installed for the website's PHP version, and Composer must be installed on the server.
MD,
        'related' => [['Laravel guide', '/apps/laravel']],
        'keywords' => 'artisan composer .env public php framework',
        'check' => 'The extension list is from the Laravel guide; not re-read in the agent manifest.',
    ],
    [
        'id' => 'django-fastapi',
        'q' => 'How do I install Django or FastAPI?',
        'a' => <<<'MD'
Both need a **Python** website (**Websites → Add site → Python**, with a runtime version and an app port).

:::steps
1. Open the website, then **Applications**, and choose **Django** or **FastAPI**.
2. Enter the **Folder** (default `app`). Django also asks for the admin user and email; the password is shown once.
3. Press **Install**. NimVor creates a Python virtual environment in the folder, installs the framework and runs it as a service under the website's account, behind the website's reverse proxy on its local port.
:::

Django uses SQLite; neither application gets a MySQL database. One website can run only one such application behind its reverse proxy. Django's admin is at `/admin/` and FastAPI's interactive documentation at `/docs`.
MD,
        'related' => [['Django guide', '/apps/django'], ['FastAPI guide', '/apps/fastapi'], ['Python guide', '/services/python']],
        'keywords' => 'gunicorn venv uvicorn python virtualenv',
        'check' => '',
    ],
    [
        'id' => 'install-refused',
        'q' => 'Why is my application install refused?',
        'a' => <<<'MD'
Run **Review what it will do** first: it lists what stops the install. The usual reasons:

- **The folder is not empty.** Use an empty folder or move the files away with the File manager.
- **The website is the wrong type.** PHP applications need a PHP website, Gitea and similar programs a reverse-proxy website, Django and FastAPI a Python website.
- **PHP extensions are missing.** Install them under **Server → PHP Manager**.
- **Composer is not installed** (Laravel and the Composer-based applications).
- **Not enough free disk space.**
- **The installer is off, or the application is hidden.** An administrator controls this in **Administration → Application Manager**.
- **An installation is already in progress** in that website, or (for programs and Python applications) the website already runs one behind its reverse proxy.
- **A program needs a local port.** Set the website's application port first.
MD,
        'related' => [['Applications guide', '/features/apps']],
        'keywords' => 'cannot be installed yet error not empty needs a php website',
        'check' => '',
    ],
];
