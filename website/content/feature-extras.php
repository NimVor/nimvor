<?php

/**
 * Questions and "who it is for" for each feature group's page, keyed by the group's slug (see features.php).
 * Describes today's behaviour only.
 */
return [
    'websites' => ['audience' => ['Hosts running many sites for customers', 'Agencies that adopt existing sites', 'Anyone who wants a tested web server configuration'],
        'faq' => [['Can I take over a site that already runs?', 'Yes. Discovery finds it, files are copied, Nginx switches in one reload, and the import can be undone.'], ['Does every site get its own PHP?', 'Each website gets its own system user and PHP-FPM pool, with the PHP version you choose.'], ['Which web servers are supported?', 'Nginx by default and Apache as a verified alternative; Tomcat serves Java behind either.']]],
    'protection' => ['audience' => ['Sites under scanning or scraping', 'Shared servers', 'Shops that must keep some countries out'],
        'faq' => [['What does a traffic limit count?', 'Requests per second or minute from one address to a folder, a URL or the whole site. Images, style sheets and scripts are not counted unless you ask.'], ['Do rules block certificate renewal?', 'Never: certificate renewal is exempt from every rule.'], ['Do these work on Apache?', 'Yes, limits, lists and country rules are translated for Apache.']]],
    'php' => ['audience' => ['Hosts offering several PHP versions', 'Agencies with old and new applications'],
        'faq' => [['How many versions can I install?', 'From PHP 8.0 to the newest release, side by side.'], ['Is ionCube available?', 'Yes, as an extension of each version.']]],
    'apps' => ['audience' => ['Anyone installing WordPress and popular applications', 'Hosts who let customers install apps'],
        'faq' => [['How many applications are offered?', 'More than fifty; see the Applications page.'], ['Can customers install them?', 'Yes, when the Application Manager allows it.']]],
    'email' => ['audience' => ['Businesses with their own domain', 'Hosting providers selling mailboxes'],
        'faq' => [['Which software runs the mail?', 'Postfix and Dovecot, with Rspamd for spam, DKIM signing and Roundcube for webmail.'], ['Is forged mail from my own domain refused?', 'Yes, NimVor checks and refuses it.']]],
    'dns-ssl' => ['audience' => ['Every site with a domain', 'Hosts running their own name servers'],
        'faq' => [['Which DNS servers?', 'BIND, NSD, Knot DNS and PowerDNS as authoritative servers.'], ['Are certificates renewed automatically?', 'Yes, with Let\'s Encrypt, and renewal follows whichever web server is active.']]],
    'data' => ['audience' => ['Applications with databases', 'Customers who manage their own data'],
        'faq' => [['Which databases?', 'MySQL or MariaDB, PostgreSQL, MongoDB, Redis and Memcached.'], ['Can customers see each other\'s data?', 'No. Databases, roles and keys are kept apart per customer.']]],
    'files' => ['audience' => ['Site owners without technical tools', 'Developers making small fixes'],
        'faq' => [['Is FTP encrypted?', 'Yes: FTPS accounts require TLS, and SFTP works for the site user without a shell.']]],
    'backups' => ['audience' => ['Anyone with data to lose'],
        'faq' => [['Are backups encrypted?', 'Yes, with AES-256-GCM, and you download the backup key.'], ['Can I restore one website only?', 'Yes, site backups restore a single website.']]],
    'migration' => ['audience' => ['Anyone leaving another control panel', 'Hosts consolidating servers'],
        'faq' => [['Which panels can I move from?', 'Several, including cPanel, DirectAdmin, Plesk and HestiaCP/VestaCP backups; see the Moving page.'], ['Do I need login access to the old server?', 'Not for backup files; they can be imported directly.']]],
    'security' => ['audience' => ['Servers on the public internet', 'Teams with audit duties'],
        'faq' => [['Can I lock myself out with the firewall?', 'Every firewall change rolls back unless you confirm it.'], ['Is there live kernel patching?', 'NimVor shows and enables the live patching service you already have; see the Secure Kernel add-on.']]],
    'streaming' => ['audience' => ['Internet radio stations', 'Hosts selling streaming'],
        'faq' => [['Which servers?', 'Icecast and SHOUTcast.'], ['Can each station have its own domain?', 'Yes, with its own host name and port.']]],
    'dashboard' => ['audience' => ['Administrators checking a server at a glance'],
        'faq' => [['Can I arrange it?', 'Yes. Cards can be moved and tabs shown or hidden.']]],
    'monitoring' => ['audience' => ['Anyone who wants to hear about problems first'],
        'faq' => [['What triggers an alert?', 'A site that stops answering or gets slow, a stale backup, pending security updates, a stuck mail queue, a filling disk.']]],
    'server' => ['audience' => ['Administrators running one or many servers'],
        'faq' => [['Can I remove an installed service?', 'Yes, after a plan; its data stays on disk and nothing else is removed with it.'], ['Is there a command line?', 'Yes: `sudo nimvor update`, `doctor`, `url` and more.']]],
    'hosting' => ['audience' => ['Hosting providers', 'Agencies with client accounts'],
        'faq' => [['Can I limit what customers do?', 'Yes, with plans and feature lists.']]],
    'api' => ['audience' => ['Teams automating the panel', 'Developers extending it'],
        'faq' => [['Is there an API reference?', 'Yes, at API reference, generated from the panel\'s own definition.']]],
];
