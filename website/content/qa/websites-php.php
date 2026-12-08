<?php

return [
    [
        'id' => 'different-php-versions',
        'q' => 'Can two websites use different PHP versions?',
        'a' => <<<'MD'
Yes. Each website has its own PHP-FPM pool and PHP version, from 8.0 to the newest release.

Open **Websites → (site) → PHP settings**, pick an installed version on the **Version and limits** tab and save. Changing the version restarts only that website's PHP processes, so check the application supports the new version first.
MD,
        'related' => [['PHP guide', '/services/php'], ['PHP Manager', '/features/php']],
        'keywords' => 'multiple php versions per site 8.1 8.2 8.3',
        'check' => '',
    ],
    [
        'id' => 'adopt-existing-website',
        'q' => 'Can I adopt a website that already exists on the server?',
        'a' => <<<'MD'
Yes. Discovery finds it, you import it, and the import can be undone.

:::steps
1. Open **Server → Discovery** (or press **Import existing** on **Websites**).
2. Read the plan. It creates the account and folder, copies the files, disables the old configuration (the old file is kept) and enables a new NimVor one, tested with `nginx -t` before the reload.
3. Tick **I reviewed the plan and the new configuration.** and press **Import website**.
:::

If anything fails the old configuration is put back. Afterwards the website's overview shows **Undo import**, which makes the original configuration serve the domain again.

An import registers the application's database too when it finds one in `wp-config.php` or `.env`. It is refused when the configuration file also serves other domains, the site is a catch-all, or the account or folder already exists. To copy a website from *another* server, use [Migration](/features/migration) instead.
MD,
        'related' => [['Websites guide', '/features/websites']],
        'keywords' => 'import existing site discovery undo import',
        'check' => '',
    ],
    [
        'id' => 'nodejs-python-support',
        'q' => 'Does it support Node.js and Python?',
        'a' => <<<'MD'
Yes, as websites and workers behind the web server, and Django and FastAPI as ready installs.

In the **Add site** wizard choose **Node.js** or **Python**, pick the runtime version, the **App port** (1024 to 65535) and an optional **Start command**. NimVor runs the application as a service and puts the web server in front of it.
MD,
        'related' => [['Node.js guide', '/services/nodejs'], ['Python guide', '/services/python']],
        'keywords' => 'node npm gunicorn flask django app port start command',
        'check' => '',
    ],
    [
        'id' => 'create-a-website',
        'q' => 'How do I create a website?',
        'a' => <<<'MD'
Open **Websites** and press **Add site**. The wizard has four steps.

:::steps
1. **Type:** **PHP application**, **Static site**, **Node.js**, **Python** or **Reverse proxy**.
2. **Domain:** the domain (it cannot be changed later) and optional aliases such as `www.example.com`, one per line. Administrators also choose the website owner.
3. **Settings:** the PHP version for PHP sites, the upstream address for a reverse proxy, or the runtime version, **App port** and **Start command** for Node.js and Python.
4. **Review:** check the summary and press **Create website**.
:::

NimVor creates the system user, folder (`/home/nimvor/<domain>/public_html` by default), PHP-FPM pool and web server file. If something fails, the half-built website is removed again. Then point the domain's DNS at the server. A hosting plan can limit how many websites an account may own.
MD,
        'related' => [['Websites guide', '/features/websites']],
        'popular' => true,
        'keywords' => 'add site wizard new domain',
        'check' => '',
    ],
    [
        'id' => 'aliases-subdomains-redirects',
        'q' => 'How do I add aliases, subdomains, addon domains and redirects?',
        'a' => <<<'MD'
- **Aliases** are extra names for the same website, one per line in **Settings**.
- **Subdomains** (website menu): **Create subdomain**. It is a website of its own under the parent's account, with an option to add an A record to the domain's DNS zone.
- **Addon domains**: **Add addon domain** takes another domain you own, with the option **Also answer on www.**.
- **Redirects**: **Add redirect**, choose **Permanent (301)** or **Temporary (302)**, the address to redirect (`/old-page`, or `/` for the home page) and the target. A redirect matches that exact address.

Point the DNS records of every name at this server.
MD,
        'related' => [['Websites guide', '/features/websites'], ['DNS and SSL', '/features/dns-ssl']],
        'keywords' => 'www alias parked domain 301 302 redirect',
        'check' => '',
    ],
    [
        'id' => 'lets-encrypt-website',
        'q' => 'How do I get a Let\'s Encrypt certificate for a website?',
        'a' => <<<'MD'
First make sure the domain's DNS points at this server and port 80 is reachable from the internet. Then:

:::steps
1. Open **Websites → (site) → SSL / HTTPS**.
2. Choose whether to include the aliases and press **Install free certificate**.
3. Follow the job. NimVor adds the HTTPS block to the website's configuration, tests it and reloads the web server.
:::

Certificates are validated with certbot's webroot method (files served from `/var/www/nimvor-acme`) and renewed automatically by a systemd timer. Once HTTPS works, turn on **Redirect HTTP to HTTPS**; **HSTS** is a separate switch, because browsers then refuse plain HTTP for a year.

> [!NOTE]
> Website issuance cannot validate a wildcard certificate. Use certbot with a DNS method yourself if you need one, then install the certificate.
MD,
        'related' => [['Let\'s Encrypt guide', '/services/letsencrypt'], ['SSL and TLS settings', '/resources/blog/ssl-certificates-and-tls-settings']],
        'popular' => true,
        'limits' => 'No wildcard certificates from the website SSL page.',
        'keywords' => 'https certbot free ssl wildcard renewal challenge failed',
        'check' => '',
    ],
    [
        'id' => 'php-fpm-pool-files',
        'q' => 'Where are the PHP-FPM pool files and what do the worker settings mean?',
        'a' => <<<'MD'
Every PHP website has its own pool file, written by NimVor and running as the website's own user.

| What | Ubuntu | AlmaLinux, Rocky, RHEL |
|---|---|---|
| Pool file | `/etc/php/8.3/fpm/pool.d/nimvor-<domain>.conf` | in `/etc/opt/remi/php83/php-fpm.d/` |
| Service | `php8.3-fpm.service` | `php83-php-fpm.service` |
| Socket | `/run/php/nimvor-<domain>.sock` | under `/run/php-fpm/` |

Process settings are on **Websites → (site) → PHP settings**: the **Process manager** (**On demand**, the default, starts processes when requests come and uses the least memory; **Dynamic** keeps some idle) and **Max PHP processes** (`pm.max_children`, 5 by default and changed by administrators). Raise it only for busy sites.

> [!WARNING]
> Pool files carry a "Managed by NimVor" header and are overwritten when the website is saved. Change settings on the PHP settings page instead.
MD,
        'related' => [['PHP guide', '/services/php']],
        'os' => 'Paths shown for PHP 8.3; Ubuntu uses php8.3-fpm, AlmaLinux, Rocky and RHEL use Remi packages (php83-php-fpm).',
        'keywords' => 'pm.max_children ondemand dynamic worker processes 502',
        'check' => '',
    ],
    [
        'id' => 'php-limits-ini',
        'q' => 'How do I change PHP limits such as memory_limit and upload size?',
        'a' => <<<'MD'
Use **Websites → (site) → PHP settings**. New websites start with **Memory limit (MB)** 256, **Max upload (MB)** 64 and **Max execution (s)** 60. Save, and NimVor rewrites the pool, tests PHP-FPM and reloads it.

You can also put a `php.ini` in the website folder. PHP-FPM never reads it directly: NimVor reads it, checks every line against an allow-list and writes the accepted directives into the website's own pool.

```ini
memory_limit = 256M
upload_max_filesize = 64M
post_max_size = 64M
max_execution_time = 120
```

Order, lowest to highest: the server's `php.ini`, NimVor's website settings, the website folder's `php.ini`, the document root's `php.ini`, then `.user.ini` (which PHP applies itself and caches for a short time). Security directives such as `open_basedir`, the temp folders, `disable_functions`, the error log and `sendmail_path` are locked: a `php.ini` that tries to change them is reported, not applied.

> [!TIP]
> If uploads still fail, raise the web server's maximum upload size too, and keep `post_max_size` at least as large as `upload_max_filesize`.
MD,
        'related' => [['PHP guide', '/services/php'], ['Nginx guide', '/services/nginx']],
        'keywords' => 'php.ini user.ini upload_max_filesize post_max_size max_execution_time locked directive disable_functions',
        'check' => '',
    ],
    [
        'id' => 'install-php-versions-extensions',
        'q' => 'How do I install another PHP version or an extension?',
        'a' => <<<'MD'
Use **Server → PHP Manager**.

:::steps
1. Under **PHP versions** tick the versions you want and under **Extensions** the extensions (a ticked extension is installed for every ticked version).
2. Press **Review changes** and read the plan: it lists every package that would be installed or removed.
3. Apply it. The change runs as a background job, and is kept only if PHP-FPM still starts.
:::

A version your system's repositories do not offer needs a third-party repository (Ondřej Surý's PPA on Ubuntu, Remi's on the RHEL family); an administrator adds it on the **PHP** page after a confirmation. To add or remove one extension of one version, open **PHP → (version) → Settings → Extensions**.
MD,
        'related' => [['PHP Manager', '/features/php'], ['PHP guide', '/services/php']],
        'os' => 'Third-party repository: Ondřej Surý\'s PPA on Ubuntu; Remi and EPEL on AlmaLinux, Rocky and RHEL.',
        'keywords' => 'missing extensions imagick intl gd php8.3',
        'check' => '',
    ],
    [
        'id' => 'website-cron-jobs',
        'q' => 'How do I add a cron job to a website?',
        'a' => <<<'MD'
Open **Websites → (site) → Cron jobs** and press **Add cron job**. Choose a **Schedule** (a preset or your own `minute hour day month weekday`), enter the **Command** and save. The job runs as the website's own user (never as root) in the website's folder, and counts against the hosting plan. Each job has a log.

For a program that must keep running, such as a queue consumer, use **Workers** instead of cron.
MD,
        'related' => [['Cron jobs and workers', '/resources/blog/schedule-cron-jobs-and-run-workers']],
        'keywords' => 'crontab scheduler scheduled task wp-cron queue worker',
        'check' => '',
    ],
    [
        'id' => 'files-ftp-sftp',
        'q' => 'How do I upload files: file manager, FTP or SFTP?',
        'a' => <<<'MD'
All three end in the website's own folder, and none can step outside it.

- **File manager** (**Websites → (site) → File manager**): upload, edit, extract `.zip`, `.tar` and `.tar.gz`, compress, and a **Trash** that keeps deleted files for 30 days by default.
- **FTP** (FTPS): an administrator first installs and sets up **Server → FTP server**; then add an account under **FTP / SFTP**. TLS is required by default, so use explicit FTP over TLS on port 21 in passive mode.
- **SFTP**: on **FTP / SFTP**, **SFTP access** lets the website's Linux user log in on port 22 with public keys. It is file transfer only, without a shell, unless an administrator allows one.

```bash
$ sftp shop@server.example.com
```

(The user name is the website's system user.)
MD,
        'related' => [['Files and access', '/features/files']],
        'keywords' => 'filezilla ftps passive ports upload sftp key',
        'check' => '',
    ],
    [
        'id' => 'delete-a-website',
        'q' => 'What happens when I delete a website, and can I undo it?',
        'a' => <<<'MD'
**Advanced → Delete website…** removes the website's server and PHP configuration, its databases and database users, its email domain with all mailboxes, and its cron jobs, workers and statistics. You must type the domain to confirm.

Two options are offered: **Move the website files to the trash** (the folder is `/var/lib/nimvor-agent/trash`, readable by root only) and **Remove the system user** if no other website uses it. The panel has no one-click undo for a deletion, so take a backup first.

> [!WARNING]
> Databases and mailboxes are deleted with the website. Only the files can be kept, in the trash.
MD,
        'related' => [['Websites guide', '/features/websites'], ['Backups', '/features/backups']],
        'check' => 'The absence of a one-click undo for website deletion is inferred from the Advanced page and docs, which offer only the files trash; a restore tool outside the panel was not searched for exhaustively.',
    ],
];
