<?php

/**
 * Questions and answers for /resources/community, by topic: [question, answer] pairs. Short, plain, and true of
 * today's NimVor; link to a guide or page where there is one by writing the path in the answer's "more" (third item).
 */
return [
    'Getting started' => [
        ['What is NimVor?', 'A free, MIT-licensed control panel for Linux servers: websites, PHP, databases, email, DNS, backups, security and more, from one web page. The panel (PHP) never runs commands itself; it asks a small agent (Go) to carry out named actions.', '/features'],
        ['Is it really free?', 'Yes. There are no licence fees, no paid tiers and no feature locks. The source is on GitHub under the MIT licence.', '/resources/community#source'],
        ['Which operating systems are supported?', 'Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL, on x86_64 and aarch64. Newer releases of these are tested on real machines before they are called supported.', '/get-started'],
        ['How do I install it?', 'Run the one-line installer from the Get started page as root. It checks the system, asks before it changes anything, and prints the address of the panel and the administrator password once.', '/get-started'],
        ['How much memory does it need?', 'The panel and agent are light. A hosting server with mail and antivirus wants 4 GB or more (ClamAV alone uses about 1.5 GB); a small web server runs in 2 GB.', ''],
        ['How do I update NimVor?', 'Run `sudo nimvor update`. It fetches the newest release, runs the installer\'s own reinstall and the database migrations, and keeps your configuration. `sudo nimvor update --check` only says whether a newer release exists.', ''],
        ['`sudo nimvor` says command not found on AlmaLinux', 'On some systems sudo does not search /usr/local/bin. Run `sudo /usr/local/bin/nimvor update`, or add that folder to sudo\'s secure_path.', ''],
        ['Where do I get the panel\'s address and password?', 'The installer prints them at the end. The address is read again by `sudo nimvor url`, and a lost password is reset with `sudo nimvor user:password USERNAME`.', ''],
    ],
    'Installing on a desktop or laptop' => [
        ['Can I install NimVor on Ubuntu Desktop or a laptop?', 'Yes. The installer detects a desktop (a display manager that runs or is the boot default) and installs gently: no server profile, no change to the graphical session, and a check that no desktop package is removed or upgraded.', '/resources/blog/install-nimvor-on-a-desktop-or-laptop'],
        ['Why did GNOME show "Oh no! Something has gone wrong" after an older install?', 'Releases before 2.16 could turn on Shell Fork Bomb Protection, a limit of 300 processes and threads for every account from UID 1000. A desktop session needs more. Remove `/etc/security/limits.d/90-nimvor-forkbomb.conf` from a text console (Ctrl+Alt+F3), restart, then update.', '/docs/troubleshooting'],
        ['Which address do I open on a desktop?', 'The computer\'s local address, for example https://192.168.1.100:8443/. `sudo nimvor url` shows the current one after DHCP or a change of network, and falls back to 127.0.0.1 when there is no network.', ''],
        ['Can I keep the panel to this computer only?', 'Yes, install with `--local-only`; the panel then listens on 127.0.0.1 only.', ''],
        ['Will NimVor change my firewall or my network?', 'Not on a desktop. The firewall, automatic upgrades, mail restrictions, root-only compilers and process caps are not applied unless you turn them on yourself.', ''],
    ],
    'Web servers' => [
        ['Which web server does NimVor use?', 'Nginx by default. Apache is an optional alternative, and Tomcat serves Java applications behind either.', '/services/nginx'],
        ['How do I switch to Apache?', 'Open Server, Web Server, Engines and press Switch to Apache. NimVor installs Apache privately, tests every website and the panel on a copy, switches, checks again and returns to Nginx by itself if anything differs.', '/resources/blog/switch-the-web-server-between-nginx-and-apache'],
        ['Will websites I created by hand keep working on Apache?', 'No. Apache\'s configuration is written only for the websites NimVor manages. The switch lists the others and needs your confirmation first; import them on the Websites page to keep them.', ''],
        ['What differs on Apache?', 'A few answers differ from Nginx and the page cache is not translated. The migration preview lists everything that cannot be carried over, and nothing is dropped silently.', ''],
        ['Is OpenLiteSpeed supported?', 'No. NimVor does not manage OpenLiteSpeed.', ''],
        ['Why do images return 429 Too Many Requests?', 'A traffic limit on `/` used to count every image, style sheet and script. From 2.16 static files are not counted unless the rule is set to count them; save the rule again to apply it.', '/features/protection'],
    ],
    'Websites and PHP' => [
        ['Can two websites use different PHP versions?', 'Yes. Each website has its own PHP-FPM pool and PHP version, from 8.0 to the newest release.', '/services/php'],
        ['Can I adopt a website that already exists on the server?', 'Yes. Discovery finds it, you import it, and the import can be undone.', '/features/websites'],
        ['How do I install WordPress?', 'Choose the website and WordPress in the application installer. The administrator password is generated and shown once, and the web installer is never left open.', '/apps/wordpress'],
        ['Which applications can I install?', 'More than fifty, among them WordPress, WooCommerce, Joomla, Drupal, Nextcloud, Gitea, Laravel, Django and Moodle.', '/apps'],
        ['Does it support Node.js and Python?', 'Yes, as websites and workers behind the web server, and Django and FastAPI as ready installs.', '/services/nodejs'],
    ],
    'Databases' => [
        ['Which databases are supported?', 'MySQL or MariaDB, PostgreSQL and MongoDB, plus Redis and Memcached for caching.', '/features/data'],
        ['How do I open a database in the browser?', 'Use the phpMyAdmin or Adminer button on the Databases page. NimVor signs you in for that database only, and the raw Adminer file that could connect to any server is blocked.', '/addons/adminer'],
        ['Can I remove a database server?', 'Yes, from Components, after a plan. A server that holds databases needs an accepted backup warning and a typed confirmation, and the data stays on disk.', ''],
    ],
    'Email and DNS' => [
        ['Do I need port 25?', 'Yes, to deliver mail to other servers. Many providers block it; ask them to open it or relay through a smarthost.', '/features/email'],
        ['Is my own domain protected from forged mail?', 'Yes. NimVor checks and refuses mail that claims to come from your own domains but does not.', '/resources/blog/refuse-forged-mail-from-your-own-domains'],
        ['Which DNS servers can NimVor manage?', 'BIND, NSD, Knot DNS and PowerDNS, as authoritative servers, with DNSSEC and one-click mail records.', '/services/dns'],
        ['Where is webmail?', 'At webmail.example.com on your own domain, over HTTPS, once email and webmail are set up.', '/addons/roundcube'],
    ],
    'Security' => [
        ['Can the firewall lock me out?', 'No. Every firewall change rolls back unless you confirm it, and the ports for SSH and the panel are checked first.', '/services/firewall'],
        ['What does ModSecurity do?', 'It checks web requests against the OWASP Core Rule Set. It starts in detection-only mode so you can read the events before turning blocking on.', '/addons/modsecurity'],
        ['Does NimVor sell live kernel patching?', 'No. It shows and enables the service you already have (Canonical Livepatch or KernelCare) and never installs or removes their clients.', '/addons/secure-kernel'],
        ['How are secrets handled?', 'Passwords, tokens and keys are never written to logs, responses or the audit record, and backups are encrypted with AES-256-GCM.', ''],
        ['How do I report a vulnerability?', 'Privately, never in a public issue; see the security policy.', '/docs/security-policy'],
    ],
    'Backups and updates' => [
        ['Are backups encrypted?', 'Yes, with AES-256-GCM, and you download the backup key. Backups run as background tasks you can follow.', '/features/backups'],
        ['Can I restore a single website?', 'Yes, site backups restore one website without touching the others.', '/resources/blog/set-up-backups-and-restore-a-website'],
        ['Can I move from another panel?', 'Yes, from cPanel, DirectAdmin, Plesk, HestiaCP/VestaCP and others, by login or by importing a backup file.', '/features/migration'],
    ],
    'Troubleshooting' => [
        ['"The panel could not be reached" after a switch', 'The panel restarts during the cutover. The page waits and reconnects by itself; if it does not, reload after a few seconds.', ''],
        ['An installation stopped part-way', 'Run the installer again with `--reinstall`; finished steps are skipped and nothing is repeated that would damage the server.', ''],
        ['Where are the logs?', 'In the panel: Server, Logs, with a live tail. On the server: `journalctl -u nimvor-agent` and `journalctl -u nimvor-panel`.', ''],
        ['`nimvor doctor` reports a problem', 'Read its message: it names the check that failed and what to do. Run it again after the fix.', ''],
    ],
    'Community and source' => [
        ['Where is the source code?', 'On GitHub at NimVor/nimvor, under the MIT licence.', '/resources/community#source'],
        ['How do I report a problem?', 'See Known problems first, then open an issue with the version, your system and what you expected.', '/resources/problems'],
        ['Can I contribute?', 'Yes. Keep each change small, with a test, and describe how it is validated and rolled back. NimVor is original work: do not copy code, interface or wording from other panels.', '/docs/contributing'],
        ['Can the NimVor team do the work for me?', 'Yes, migrations, installs and custom work are offered as build services.', '/resources/build-services'],
    ],
];
