<?php

/**
 * The categories of the Q&A knowledge base, in the order they are shown. Each one has its entries in content/qa/<slug>.php.
 * 'aliases' keep the anchors of the old page working (the old topics were /resources/community#web-servers and so on).
 */
return [
    ['slug' => 'general', 'title' => 'General & Getting Started', 'icon' => 'book', 'summary' => 'What NimVor is, what it costs and how it works.', 'aliases' => ['getting-started']],
    ['slug' => 'installation', 'title' => 'Installation & System Requirements', 'icon' => 'server', 'summary' => 'Supported systems, memory, installer options and the first login.', 'aliases' => []],
    ['slug' => 'desktop', 'title' => 'Desktop & Laptop Installation', 'icon' => 'bolt', 'summary' => 'Installing on Ubuntu Desktop or a laptop without touching the graphical session.', 'aliases' => ['installing-on-a-desktop-or-laptop']],
    ['slug' => 'server', 'title' => 'Server Management', 'icon' => 'tool', 'summary' => 'The nimvor command, services, packages, cron jobs and monitoring.', 'aliases' => []],
    ['slug' => 'web-servers', 'title' => 'Web Servers', 'icon' => 'globe', 'summary' => 'Nginx, Apache and Tomcat, and how NimVor configures them.', 'aliases' => []],
    ['slug' => 'websites-php', 'title' => 'Websites & PHP', 'icon' => 'code', 'summary' => 'Creating websites, domains, SSL, PHP versions, pools and settings.', 'aliases' => ['websites-and-php']],
    ['slug' => 'applications', 'title' => 'Applications', 'icon' => 'cloud', 'summary' => 'The application installer, WordPress and what is installed where.', 'aliases' => []],
    ['slug' => 'databases', 'title' => 'Databases', 'icon' => 'db', 'summary' => 'MariaDB, MySQL, PostgreSQL, MongoDB, Redis and Memcached.', 'aliases' => []],
    ['slug' => 'email-dns', 'title' => 'Email & DNS', 'icon' => 'mail', 'summary' => 'Mail setup, SPF, DKIM and DMARC, spam filtering and DNS zones.', 'aliases' => ['email-and-dns']],
    ['slug' => 'security', 'title' => 'Security', 'icon' => 'shield', 'summary' => 'Firewall, brute-force protection, malware scans and hardening.', 'aliases' => []],
    ['slug' => 'backups-updates', 'title' => 'Backups & Updates', 'icon' => 'backup', 'summary' => 'Backups, restores and keeping NimVor up to date.', 'aliases' => ['backups-and-updates']],
    ['slug' => 'migration', 'title' => 'Migration', 'icon' => 'arrow', 'summary' => 'Moving websites and databases from another server or panel.', 'aliases' => []],
    ['slug' => 'troubleshooting', 'title' => 'Troubleshooting', 'icon' => 'bell', 'summary' => 'Symptoms, causes and fixes for common problems.', 'aliases' => []],
    ['slug' => 'community', 'title' => 'Community & Development', 'icon' => 'users', 'summary' => 'Source code, contributing, reporting problems and getting help.', 'aliases' => ['community-and-source']],
];
