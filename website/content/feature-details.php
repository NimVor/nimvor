<?php

/**
 * What each feature group's own page says beyond the capability list on /features.
 * Keyed by the group's slug. "how" is the way the feature works, "benefits" what it gives the person running the
 * server, "options" what can be configured, "related" the slugs of other groups. Everything here describes what
 * NimVor does today; keep it so.
 */
return [
    'websites' => [
        'shot' => 'websites',
        'how' => [
            'You create a website (or adopt one that already runs) and NimVor writes its Nginx virtual host, its system user and its own PHP-FPM pool.',
            'Every change to Nginx is generated, checked with `nginx -t` and only then reloaded; the previous working file is kept so a refused change is rolled back.',
            'The website page gathers files, databases, email, DNS, SSL, PHP, cron, logs and backups for that site in one place.',
        ],
        'benefits' => ['No hand-edited Nginx files and no reload of a broken configuration', 'Sites are isolated from each other by user and PHP-FPM pool', 'Existing sites can be taken over without downtime and the import can be undone'],
        'options' => ['Site type: PHP, static or reverse proxy', 'Aliases, redirects and subdomains', 'PHP version and php.ini values per site', 'Page cache and Brotli compression per site', 'Environment variables', 'Web server: Nginx or Apache, and Tomcat for Java'],
        'related' => ['php', 'dns-ssl', 'protection'],
    ],
    'protection' => [
        'how' => [
            'Rules you create for a website or for the whole server are turned into Nginx configuration.',
            'Each change is validated with `nginx -t` first and rolled back if it is refused; certificate renewal is never blocked by a rule.',
            'The traffic report reads the site\'s own access log, so what you see is what the server really answered.',
        ],
        'benefits' => ['Slow down or refuse abusive visitors without touching configuration files', 'See who is hitting a site and block them from the report', 'Know what programs a website account runs'],
        'options' => ['Request limits per address, folder, URL or site', 'Allow and deny lists by address, network, browser and path', 'Country allow or deny', 'Programs a website account may not run'],
        'related' => ['security', 'websites', 'monitoring'],
    ],
    'php' => [
        'shot' => 'php',
        'how' => [
            'You choose the PHP versions and extensions the server should have; NimVor shows the whole change before it is applied.',
            'Versions are installed side by side, and each website picks one through its own PHP-FPM pool.',
            'After an update NimVor checks that PHP-FPM still starts before it keeps the change.',
        ],
        'benefits' => ['Run old and new applications on one server', 'Review a change before it touches the server', 'Updates that are checked, not hoped for'],
        'options' => ['Versions from PHP 8.0 to the newest release', 'Extensions per version, including ionCube Loader', 'php.ini values per version or per website'],
        'related' => ['websites', 'apps', 'server'],
    ],
    'apps' => [
        'how' => [
            'Pick an application and a website; a dry run lists the checks, the database, the download and the files before anything is written.',
            'Downloads are verified, the database is created and the files are owned by the site\'s user.',
            'WordPress sites get a toolkit for updates, security checks and staging copies.',
        ],
        'benefits' => ['Install without a manual download and configuration', 'See what will happen before it happens', 'Administrators decide what customers can install'],
        'options' => ['Which applications and categories are on offer', 'Dry run before every install', 'Staging copies of WordPress sites'],
        'related' => ['websites', 'data', 'php'],
    ],
    'email' => [
        'how' => [
            'NimVor sets up Postfix, Dovecot and Rspamd and keeps their domains, mailboxes and aliases in step with the panel.',
            'DKIM keys are created for you and the MX, SPF, DKIM and DMARC records are added to the domain\'s DNS zone in one click.',
            'Mail that claims to come from a domain on the server but was not sent by it can be refused.',
        ],
        'benefits' => ['A complete mail stack without assembling it', 'Mail and DNS stay consistent', 'Sending limits and a queue view help against abuse'],
        'options' => ['Spam handling: Junk folder or refusal', 'Quotas, aliases and catch-all', 'Greylisting and sending limits', 'Sending on port 465 as well as 587'],
        'related' => ['dns-ssl', 'security', 'monitoring'],
    ],
    'dns-ssl' => [
        'how' => [
            'Zones are generated from your records and checked with `named-checkzone` before the name server reloads; the serial is verified afterwards.',
            'You choose the name server software; all of them serve the same zone files, and the previous server is put back if a switch fails.',
            'AutoSSL requests and renews Let\'s Encrypt certificates for every website and logs each renewal.',
        ],
        'benefits' => ['A broken zone never goes live', 'Switch name server software without rebuilding zones', 'Certificates renew on their own'],
        'options' => ['BIND, NSD, Knot DNS or PowerDNS', 'DNSSEC with the DS record for your registrar', 'Custom certificates, keys and CSRs', 'HSTS, TLS protocols and ciphers'],
        'related' => ['websites', 'email', 'security'],
    ],
    'data' => [
        'how' => [
            'Databases and users are created per customer with grants limited to their own databases.',
            'The web browsers (Adminer-style table browsers) are confined to one customer\'s database and offer structure, indexes, rows and bulk actions.',
            'Redis and Memcached are managed with their own settings, statistics and, for Redis, per-site users.',
        ],
        'benefits' => ['Customers can not see each other\'s data', 'Browse and edit data without installing a tool', 'Backups with schedules and retention for PostgreSQL'],
        'options' => ['MySQL, MariaDB, PostgreSQL and MongoDB', 'Remote PostgreSQL servers', 'Redis users and key browser', 'Memcached settings'],
        'related' => ['apps', 'backups', 'monitoring'],
    ],
    'files' => [
        'how' => [
            'Every file operation is confined to the website\'s own folder; a path outside it is refused.',
            'FTPS accounts are chrooted with quotas and TLS required; SFTP uses the site user and gives no shell.',
            'The log viewer reads the server\'s logs, optionally following them live.',
        ],
        'benefits' => ['Safe access that can not escape a site\'s folder', 'Edit, upload and extract in the browser', 'Find problems in logs without SSH'],
        'options' => ['FTPS accounts and quotas', 'Permissions and archives', 'Web terminal for administrators', 'Which log to follow'],
        'related' => ['websites', 'security', 'backups'],
    ],
    'backups' => [
        'how' => [
            'A backup job archives a site, an account or the server\'s configuration and encrypts it with AES-256-GCM.',
            'The archive is sent to the destination you chose: S3-compatible storage, SFTP, FTPS, Google Drive or local disk.',
            'Restores of server configuration go by component and roll back if they fail.',
        ],
        'benefits' => ['Encrypted copies off the server', 'Backups keep running if you close the window', 'Restore what you need, not everything'],
        'options' => ['Destination and credentials', 'Schedule and retention', 'What to include: site, account or server'],
        'related' => ['data', 'migration', 'monitoring'],
    ],
    'migration' => [
        'how' => [
            'Point NimVor at the old server over SSH or hand it a backup file.',
            'Files are copied with rsync, databases are streamed and mail is kept intact; checkpoints let a stopped copy resume.',
            'A validation pass compares what arrived, a report is kept and what was created can be rolled back.',
        ],
        'benefits' => ['Move without hand-copying files and databases', 'Resume after an interruption', 'Know what could not be moved'],
        'options' => ['Source panel or plain Linux server', 'Live copy over SSH or backup-file import', 'Which sites, databases and mailboxes to bring'],
        'related' => ['websites', 'email', 'backups'],
    ],
    'security' => [
        'shot' => 'security',
        'how' => [
            'The security overview rates the server and offers fixes; each fix is applied through a named agent action.',
            'Changes that could lock you out, such as firewall and SSH rules, roll back unless you confirm them.',
            'Every privileged action is written to the audit log.',
        ],
        'benefits' => ['Hardening without locking yourself out', 'A record of who changed what', 'Two-factor sign-in that can be required per role'],
        'options' => ['Firewall rules', 'SSH hardening and Fail2ban', 'ModSecurity and malware scans', 'Password and sign-in policies'],
        'related' => ['protection', 'monitoring', 'hosting'],
    ],
    'streaming' => [
        'how' => [
            'You install Icecast or SHOUTcast from the Streaming page. SHOUTcast is downloaded from its publisher after you accept its licence.',
            'Creating a stream writes its configuration and a systemd service for the website account, picks a free port from 8100 to 8998 and opens that port in the firewall.',
            'The panel reads each server\'s own statistics to record listeners and traffic, and the public player shows what is playing.',
        ],
        'benefits' => ['Offer radio hosting next to websites', 'Each station is isolated as its own service', 'Customers see their own stations only, within their plan'],
        'options' => ['Own domain or subdomain per stream (with a DNS check)', 'Port per stream', 'Format and bitrate', 'Plan limits: streams, listeners per stream, monthly traffic', 'Which stream actions a plan allows'],
        'related' => ['hosting', 'monitoring', 'security'],
    ],
    'dashboard' => [
        'how' => [
            'Widgets read what the monitor and the checks really recorded.',
            'A figure that could not be measured is shown as N/A, never as a made-up zero.',
            'Your layout (order, width and refresh interval) is saved per user.',
        ],
        'benefits' => ['One screen for the whole server', 'Honest gaps instead of invented numbers', 'A forecast only when there is enough history'],
        'options' => ['Show, hide and reorder widgets', 'Refresh interval per widget', 'Leave a site out of the health checks'],
        'related' => ['monitoring', 'security', 'server'],
    ],
    'monitoring' => [
        'how' => [
            'Checks run on the server and raise one open alert per problem.',
            'You acknowledge or resolve alerts, and thresholds are set in one place.',
            'Metrics history is drawn from what was recorded, with gaps shown as gaps.',
        ],
        'benefits' => ['Hear about a problem before customers do', 'One place for every check', 'Limits per account for resources and bandwidth'],
        'options' => ['Alert thresholds', 'Notification settings', 'Resource and bandwidth limits per account'],
        'related' => ['dashboard', 'backups', 'server'],
    ],
    'server' => [
        'how' => [
            'The setup wizard shows what is done and what is left for your server profile.',
            'Components are installed, started and updated through named actions; the panel never runs shell commands itself.',
            'Remote servers are managed through an agent over pinned TLS 1.3.',
            'A service can be removed again: the page lists what goes and what the server holds, the packages are removed but never purged, and the services that were running are started again if the removal fails.',
        ],
        'benefits' => ['See exactly what a server needs', 'Manage several servers from one panel', 'Services and updates in one place'],
        'options' => ['Server profile', 'Components to install and remove', 'Node.js and Python runtimes', 'Remote servers'],
        'related' => ['dashboard', 'security', 'hosting'],
    ],
    'hosting' => [
        'how' => [
            'Plans define quotas and which features customers see; roles define what each person may do.',
            'One form creates a customer, their login and their first website.',
            'Customers only ever see their own sites and data.',
        ],
        'benefits' => ['Run it for customers without them seeing each other', 'Features switched on or off per plan', 'Themes and settings with every default visible'],
        'options' => ['Plans, quotas and feature lists', 'Roles and custom roles', 'Customer themes offered', 'Tweak Settings'],
        'related' => ['security', 'streaming', 'api'],
    ],
    'api' => [
        'how' => [
            'Create a personal access token and call the REST API; the OpenAPI file describes every operation.',
            'Plugins extend the panel; the command-line tool covers administrator tasks on the server.',
        ],
        'benefits' => ['Script anything the panel does', 'Update with one command', 'Extend without forking'],
        'options' => ['Token scopes', 'Plugins', '`nimvor` commands such as update and doctor'],
        'related' => ['hosting', 'server', 'security'],
    ],
];
