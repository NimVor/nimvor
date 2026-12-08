<?php

return [
    [
        'id' => 'panel-could-not-be-reached-after-switch',
        'q' => '"The panel could not be reached" after a switch',
        'a' => <<<'MD'
The panel restarts during the cutover. The page waits and reconnects by itself; if it does not, reload after a few seconds.
MD,
        'related' => [['Switch the web server', '/resources/blog/switch-the-web-server-between-nginx-and-apache']],
        'check' => '',
    ],
    [
        'id' => 'installation-stopped-part-way',
        'q' => 'An installation stopped part-way',
        'a' => <<<'MD'
Run the installer again with `--reinstall` (or `--resume`) and the same options as before. Finished steps are skipped and nothing is repeated that would damage the server. The installer also prints the exact command to complete an interrupted run. It keeps the existing configuration, agent token, panel key and database and creates only what is missing, and nothing outside NimVor's own files is changed by the installer, so there is nothing else to undo.
MD,
        'related' => [['Installation guide', '/docs/installation']],
        'keywords' => 'install failed interrupted resume reinstall',
        'check' => '',
    ],
    [
        'id' => 'where-are-the-logs',
        'q' => 'Where are the logs?',
        'a' => <<<'MD'
In the panel: **Operations → Logs**, with views for the web server, PHP-FPM, mail, database server, security, SSL / Let's Encrypt, system, services and NimVor itself, and a live tail. On the server:

```bash
$ sudo journalctl -u nimvor-agent
$ sudo journalctl -u nimvor-panel
```

An error page that shows a reference code can be found in the panel log: `grep REFERENCE /var/log/nimvor/panel.log`.
MD,
        'related' => [['Troubleshooting docs', '/docs/troubleshooting']],
        'popular' => true,
        'keywords' => 'journalctl panel.log reference code error log',
        'check' => '',
    ],
    [
        'id' => 'nimvor-doctor-reports-a-problem',
        'q' => '`nimvor doctor` reports a problem',
        'a' => <<<'MD'
Read its message: it names the check that failed and what to do. Run it again after the fix.

```bash
$ sudo nimvor doctor
```

Each line starts with PASS, WARN or FAIL, and the command exits with code 1 when something fails. It checks PHP, the file modes of the key, token, database and sessions, the database schema and integrity, the agent (reachable, same version) and the scheduler.
MD,
        'related' => [['Installation guide', '/docs/installation']],
        'check' => '',
    ],
    [
        'id' => 'images-return-429',
        'q' => 'Why do images return 429 Too Many Requests?',
        'a' => <<<'MD'
A traffic limit on `/` used to count every image, style sheet and script. From 2.16 static files are not counted unless the rule is set to count them; save the rule again to apply it.

To check an older rule open **Websites → (site) → Traffic limits**, then raise the rate or burst or leave **Also count images, style sheets, scripts and fonts** off.
MD,
        'related' => [['Web protection', '/features/protection'], ['Traffic limits that do not block images', '/resources/blog/set-traffic-limits-that-do-not-block-your-own-images']],
        'since' => '2.16.0',
        'keywords' => 'rate limit 429 traffic protection',
        'check' => '',
    ],
    [
        'id' => 'fix-502-bad-gateway',
        'q' => 'My site shows 502 Bad Gateway. What do I do?',
        'a' => <<<'MD'
**Cause:** the web server could not reach the site's PHP-FPM pool, usually because PHP-FPM stopped or its configuration failed to load.

:::steps
1. Check the service (use your PHP version): `sudo systemctl status php8.3-fpm`.
2. Test its configuration: `sudo php-fpm8.3 -t`. A pool that failed to load usually names the file and line.
3. Read the journal: `sudo journalctl -u php8.3-fpm`.
4. Check that the pool socket `/run/php/nimvor-<domain>.sock` exists.
5. Fix the cause, then restart PHP-FPM or use **Reload PHP** on the website. The site's PHP error log usually names the problem.
:::
MD,
        'related' => [['PHP service', '/services/php'], ['Nginx service', '/services/nginx']],
        'os' => 'Service and binary names shown (php8.3-fpm, php-fpm8.3) are the Ubuntu ones; on AlmaLinux, Rocky and RHEL the names differ.',
        'keywords' => 'bad gateway php-fpm socket upstream',
        'check' => 'The socket path and service names come from the Nginx and PHP guides (Ubuntu naming); the RHEL-family service names were not verified.',
    ],
    [
        'id' => 'fix-413-upload-too-large',
        'q' => 'Uploads fail with 413 Request Entity Too Large',
        'a' => <<<'MD'
**Cause:** the file is larger than the web server's maximum request size (2 MB by default in Nginx's `client_max_body_size`) or larger than PHP allows.

**Fix:** raise **Max upload size (MB)** under **Server → Nginx** (or the website's own value), and raise PHP's `upload_max_filesize` and `post_max_size` to match on the website's PHP page. A 413 comes from the web server; if the page loads but PHP rejects the file, the PHP values are the cause.
MD,
        'related' => [['Nginx service', '/services/nginx'], ['PHP service', '/services/php']],
        'keywords' => 'upload limit client_max_body_size upload_max_filesize post_max_size',
        'check' => 'The 2 MB figure is the default shown in the Nginx guide example configuration; a per-site or profile value may differ.',
    ],
    [
        'id' => 'fix-403-404-new-site',
        'q' => 'A new website shows 403 Forbidden, 404 or the wrong site',
        'a' => <<<'MD'
- **A "coming soon" page** is normal: a new empty website gets one. Upload your site to `public_html` (the page says so) and it is replaced.
- **403 Forbidden:** check the folder permissions on **Files**, that an index file exists, and that the request is not for a hidden file such as `.env`, which is refused on purpose. A site whose files are owner-only answers 403; repair it with **Advanced → File permissions → Check → Repair**.
- **The wrong site, or a default page:** check that the domain's DNS points at this server and that it is the primary domain or an alias of the site you expect.
- **Nothing changed after you saved a setting:** NimVor only reloads the web server after the generated configuration passes its test. Read the message on the page and **Logs → Web server**; **Re-apply** on the website's **Advanced** page rewrites a missing site file.
MD,
        'related' => [['Websites and domains', '/features/websites'], ['DNS and SSL', '/features/dns-ssl'], ['Nginx service', '/services/nginx']],
        'keywords' => '403 404 not found forbidden default page permissions',
        'check' => '',
    ],
    [
        'id' => 'fix-ssl-challenge-failed',
        'q' => 'Let\'s Encrypt says "Challenge failed" or "Timeout during connect"',
        'a' => <<<'MD'
**Cause:** Let's Encrypt could not reach port 80 of the domain.

**Fix:** check that the domain's DNS record points at this server, that the [firewall](/services/firewall) and your provider's firewall allow port 80, and that nothing else owns port 80 (**Server → Web Server → Overview** shows who does). If you get "Unauthorized" or a 404 for the challenge file, another server block or a redirect answers `/.well-known/acme-challenge/` before NimVor's; NimVor's generated sites serve it from `/var/www/nimvor-acme`. Behind a CDN or proxy, validation must still reach this server on port 80. "Too many certificates already issued" means a Let's Encrypt rate limit: wait, and use `certbot renew --dry-run` to test.
MD,
        'related' => [['Let\'s Encrypt', '/services/letsencrypt'], ['SSL certificates and TLS settings', '/resources/blog/ssl-certificates-and-tls-settings']],
        'keywords' => 'acme certbot unauthorized dns port 80 rate limit',
        'check' => '',
    ],
    [
        'id' => 'fix-certificate-not-renewing',
        'q' => 'My certificate is not renewing',
        'a' => <<<'MD'
**Cause:** usually the same as a failed issue: the domain no longer points at this server, or port 80 is not reachable. For AutoSSL, a domain whose DNS does not point to this server cannot be validated.

**Fix:** open the **AutoSSL log** (**SSL → AutoSSL**) and read why that domain failed, check DNS and port 80, and see [Let's Encrypt challenge errors](#fix-ssl-challenge-failed). If renewal worked but the site still shows the old certificate, the web server was not reloaded: use the renew button on the SSL page or `sudo systemctl reload nginx`.
MD,
        'related' => [['Let\'s Encrypt', '/services/letsencrypt'], ['DNS and SSL', '/features/dns-ssl']],
        'keywords' => 'renew renewal expired ssl autossl',
        'check' => '',
    ],
    [
        'id' => 'fix-panel-unreachable',
        'q' => 'I cannot open the panel in my browser',
        'a' => <<<'MD'
:::steps
1. On the server, check the services: `sudo systemctl status nimvor-agent nimvor-panel nimvor-scheduler.timer`.
2. Check the panel answers locally: `curl -s http://127.0.0.1:8090/healthz`.
3. Print the address to use: `sudo nimvor url`. After DHCP changes the address, it may differ from the one you saved.
4. If the panel was installed with `--public-https`, it is at `https://SERVER-IP:8443/` (or your chosen port). Allow that port in the firewall and in your provider's firewall.
5. If it was not, the panel listens only on `127.0.0.1:8090`; reach it through an SSH tunnel: `ssh -L 8090:127.0.0.1:8090 you@server`, then open `http://127.0.0.1:8090`.
:::

Signing in over plain HTTP from a non-localhost address fails silently in browsers when the panel's cookies are HTTPS-only (after `--public-https`): use HTTPS.
MD,
        'related' => [['Installation guide', '/docs/installation'], ['Troubleshooting docs', '/docs/troubleshooting']],
        'keywords' => 'cannot connect timeout 8443 8090 url tunnel',
        'check' => '',
    ],
    [
        'id' => 'fix-locked-out-firewall',
        'q' => 'I locked myself out with the firewall or Fail2ban',
        'a' => <<<'MD'
**Firewall:** changes made in the panel roll back unless you confirm them, so if you lost the panel, wait; the unconfirmed change is undone automatically (the documentation says after two minutes). If you confirmed too early, use your provider's console and run `sudo ufw disable` (or `sudo systemctl stop firewalld` on AlmaLinux, Rocky and RHEL), then turn it on again from the panel with the right rules.

**SSH port changes** are validated with `sshd -t` and roll back the same way.

**Banned by Fail2ban:** if you can still reach the panel, open **Security → Brute-force protection** and press **Unban** next to your address; add your own address to the whitelist so it does not happen again.

**Locked out of the panel itself:** after 5 failed sign-ins for a user (or 10 from an address) sign-in is locked for 15 minutes.
MD,
        'related' => [['Firewall', '/services/firewall'], ['Fail2ban', '/services/fail2ban'], ['Configure the firewall', '/resources/blog/configure-the-firewall']],
        'os' => 'The firewall commands differ: ufw on Ubuntu, firewalld on AlmaLinux, Rocky and RHEL.',
        'keywords' => 'ufw firewalld lockout ssh banned unban',
        'check' => '',
    ],
    [
        'id' => 'forgot-admin-password',
        'q' => 'I forgot the administrator password',
        'a' => <<<'MD'
Reset it on the server, as root:

```bash
$ sudo nimvor user:password USERNAME
```

Existing sessions of that user are then invalid. If two-factor sign-in is the problem, turn it off with `sudo nimvor user:2fa-reset USERNAME`. The panel's address, if you lost that too, is shown by `sudo nimvor url`. After 5 failed sign-ins the account is locked for 15 minutes, so wait before trying again.
MD,
        'related' => [['Update and check from the command line', '/resources/blog/update-and-check-nimvor-from-the-command-line']],
        'popular' => true,
        'keywords' => 'reset password lost login 2fa two-factor',
        'check' => '',
    ],
    [
        'id' => 'fix-agent-not-reachable',
        'q' => '"The NimVor agent is not reachable" or "could not authenticate with the agent"',
        'a' => <<<'MD'
- Check the service and its log: `sudo systemctl status nimvor-agent` and `sudo journalctl -u nimvor-agent -n 50`.
- The socket must exist: `ls -l /run/nimvor/agent.sock` should show `srw-rw---- root nimvor`.
- The panel user must be in the socket group: `id nimvor`.
- For "could not authenticate", both sides must read the same `/etc/nimvor/agent.token` (mode 0640, root:nimvor). After rotating the token, restart both services. The agent log shows `rejected request with invalid token` when they differ.
- If the agent refuses to start with "token file must not be world-readable", run `sudo chmod 0640 /etc/nimvor/agent.token`.
MD,
        'related' => [['Troubleshooting docs', '/docs/troubleshooting'], ['The agent', '/docs/agent']],
        'keywords' => 'agent socket token permission denied',
        'check' => '',
    ],
    [
        'id' => 'fix-service-failed-php-mariadb',
        'q' => 'A PHP-FPM or MariaDB service failed. Where do I look?',
        'a' => <<<'MD'
Start with **Operations → Logs** (the **PHP-FPM** and **Database server** views), then the service itself.

```bash
$ sudo systemctl status php8.3-fpm
$ sudo php-fpm8.3 -t
$ sudo journalctl -u php8.3-fpm
$ sudo systemctl status mariadb
```

PHP-FPM: a pool that failed to load usually names the file and line; a broken extension configuration is common after an update, and NimVor keeps a PHP update only if PHP-FPM still starts. MariaDB: the status and its error log say why; a full disk is a common cause (see **Server → Disk usage**). NimVor tests its database settings drop-in before keeping it; if you added a file of your own to the server's include directory, remove it and start again. Services can be started and stopped under **Server → Services**.
MD,
        'related' => [['PHP service', '/services/php'], ['MariaDB', '/services/mariadb']],
        'os' => 'Unit and binary names shown are Ubuntu ones (php8.3-fpm, php-fpm8.3); other systems name them differently.',
        'keywords' => 'systemctl mysql mariadb php-fpm fails to start',
        'check' => 'RHEL-family PHP-FPM unit names were not verified; "Server → Services" is taken from the email guide.',
    ],
    [
        'id' => 'fix-disk-full',
        'q' => 'The disk is full. How do I find what uses the space?',
        'a' => <<<'MD'
Open **Server → Disk usage**. It lists the filesystems (used, size and inodes); press **Scan the disk** to see where the space goes: places, websites (with a link to each website's own **Disk usage**) and the biggest files, from 10 MB up to 1 GB. Deleting selected files cannot be undone, and active log files are emptied instead of removed.

A full disk makes MariaDB stop and breaks backups and updates, so free space first, then start the stopped services. Old backups under `/var/backups/nimvor` and copies kept by schedules are common candidates; lower **Keep the last** on a schedule so fewer are kept.
MD,
        'related' => [['Server management', '/features/server'], ['Backups guide', '/features/backups']],
        'keywords' => 'no space left on device inodes disk usage cleanup',
        'check' => '',
    ],
    [
        'id' => 'fix-mail-not-delivered',
        'q' => 'Mail is not delivered, or lands in spam',
        'a' => <<<'MD'
**Mail to your domain does not arrive:** use **Tools → Mail troubleshooter** with the address, then **Check DNS** on the domain's page (the MX record) and look at the **Mail queue** for deferred messages. Port 25 must be open, also at your provider.

**Mail does not leave the server, or goes to spam:** check that your provider allows outgoing port 25, the SPF, DKIM and DMARC records, and the reverse DNS (PTR record) of the server's address. The **Mail queue** shows why delivery was deferred, and **Email → Mail server → Mail log** shows what Postfix did.

If the page says Postfix is not running, press **Set up and start** or start it from **Server → Services**.
MD,
        'related' => [['Email service', '/services/email'], ['Email set-up guide', '/resources/blog/set-up-email-domains-mailboxes-and-spam-filtering']],
        'keywords' => 'smtp spf dkim dmarc ptr port 25 queue deferred spam',
        'check' => '',
    ],
    [
        'id' => 'fix-old-content',
        'q' => 'My website still shows old content after I changed it',
        'a' => <<<'MD'
Check these in order:

1. **The page cache.** If it is on for the site, press **Empty the page cache** or wait for its lifetime to end. It works while Nginx serves the website.
2. **PHP's own caches.** Use **Reload PHP** on the website, which restarts its PHP processes (for example after changing files PHP caches). `.user.ini` values are cached by PHP for a short time.
3. **DNS.** If you moved the site, check that the domain points at this server; the old server may still answer from some resolvers.
4. **Your browser, CDN or proxy.** Test in a private window; a CDN keeps its own copy.
MD,
        'related' => [['Page cache', '/addons/page-cache'], ['Websites and domains', '/features/websites']],
        'keywords' => 'cache stale not updating cdn',
        'check' => 'Items 3 and 4 are general web advice, not NimVor behaviour.',
    ],
    [
        'id' => 'coming-soon-page',
        'q' => 'Why does my new website show a "coming soon" page?',
        'a' => <<<'MD'
A new, empty website gets a small "coming soon" page so the address does not show an error. It is replaced as soon as you put your own files in: upload your site to `public_html`. The new website also gets a Let's Encrypt certificate automatically once its domain points to this server, if automatic SSL is on.
MD,
        'related' => [['Websites and domains', '/features/websites'], ['Application installer', '/apps']],
        'keywords' => 'default page placeholder public_html index',
        'check' => '',
    ],
];
