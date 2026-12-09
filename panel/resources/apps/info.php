<?php

/**
 * What the application installer's details window says about each application, besides what the catalogue and the agent know (name,
 * description, what it runs on, the database, the PHP extensions and the disk space). Keyed by the catalogue's slug.
 *
 *   author   who makes it
 *   site     its own website (https)
 *   license  an SPDX identifier, only where it is certain
 *   since    the year it was first released, only where it is certain
 *   features short lines about what it does
 *
 * A field that is not here is not shown: nothing is guessed.
 */
return [
    'wordpress' => ['author' => 'The WordPress project', 'site' => 'https://wordpress.org', 'license' => 'GPL-2.0-or-later', 'since' => '2003', 'features' => ['Posts, pages and media library', 'Thousands of themes and plugins', 'Block editor', 'Users with roles', 'Built-in comments and a REST API']],
    'woocommerce' => ['author' => 'Automattic (WooCommerce)', 'site' => 'https://woocommerce.com', 'license' => 'GPL-3.0-or-later', 'since' => '2011', 'features' => ['Online store on WordPress', 'Products, orders and taxes', 'Payment and shipping extensions', 'Customer accounts']],
    'joomla' => ['author' => 'Open Source Matters, Inc. (Joomla project)', 'site' => 'https://www.joomla.org', 'license' => 'GPL-2.0-or-later', 'since' => '2005', 'features' => ['Articles, categories and menus', 'Multilingual sites', 'Extensions and templates', 'Access levels for users']],
    'drupal' => ['author' => 'Drupal Association and community', 'site' => 'https://www.drupal.org', 'license' => 'GPL-2.0-or-later', 'since' => '2001', 'features' => ['Flexible content types and fields', 'Fine-grained roles and permissions', 'Multilingual by design', 'Large module ecosystem']],
    'backdrop' => ['author' => 'Backdrop CMS community', 'site' => 'https://backdropcms.org', 'license' => 'GPL-2.0-or-later', 'since' => '2015', 'features' => ['Lightweight CMS for small sites', 'Configuration in files', 'Layouts and content types', 'Built-in caching']],
    'grav' => ['author' => 'Grav (Trilby Media)', 'site' => 'https://getgrav.org', 'license' => 'MIT', 'since' => '2014', 'features' => ['Flat files, no database', 'Markdown pages', 'Twig templates', 'Plugins and themes']],
    'bludit' => ['author' => 'Diego Najar and contributors', 'site' => 'https://www.bludit.com', 'license' => 'MIT', 'features' => ['Flat-file blog, no database', 'Markdown or HTML editor', 'Plugins and themes']],
    'kirby' => ['author' => 'Kirby GmbH', 'site' => 'https://getkirby.com', 'since' => '2011', 'features' => ['File-based CMS', 'Custom content blueprints', 'Panel for editors']],
    'processwire' => ['author' => 'Ryan Cramer and the ProcessWire community', 'site' => 'https://processwire.com', 'license' => 'MPL-2.0', 'features' => ['API-first CMS', 'Custom fields and templates', 'Page tree', 'Modules']],
    'concrete' => ['author' => 'Concrete CMS', 'site' => 'https://www.concretecms.com', 'license' => 'MIT', 'features' => ['In-context editing', 'Blocks and page templates', 'Permissions and workflows']],
    'craft' => ['author' => 'Pixel & Tonic', 'site' => 'https://craftcms.com', 'since' => '2013', 'features' => ['Content modelling with fields', 'Twig templates', 'Plugin store']],
    'typo3' => ['author' => 'TYPO3 Association', 'site' => 'https://typo3.org', 'license' => 'GPL-2.0-or-later', 'since' => '1998', 'features' => ['Enterprise CMS', 'Multi-site and multilingual', 'Workspaces and permissions', 'Extensions']],
    'mediawiki' => ['author' => 'Wikimedia Foundation and contributors', 'site' => 'https://www.mediawiki.org', 'license' => 'GPL-2.0-or-later', 'since' => '2002', 'features' => ['The wiki engine behind Wikipedia', 'Page history and diffs', 'Templates and categories', 'Extensions']],
    'phpbb' => ['author' => 'phpBB Limited', 'site' => 'https://www.phpbb.com', 'license' => 'GPL-2.0-only', 'since' => '2000', 'features' => ['Forums and sub-forums', 'Private messages', 'Moderation tools', 'Styles and extensions']],
    'smf' => ['author' => 'Simple Machines', 'site' => 'https://www.simplemachines.org', 'license' => 'BSD-3-Clause', 'features' => ['Forum software', 'Built-in search and moderation', 'Themes and modifications']],
    'flarum' => ['author' => 'Flarum Foundation', 'site' => 'https://flarum.org', 'license' => 'MIT', 'features' => ['Modern, fast forum', 'Mobile-friendly', 'Extensions']],
    'bbpress' => ['author' => 'The bbPress project (WordPress)', 'site' => 'https://bbpress.org', 'license' => 'GPL-2.0-or-later', 'features' => ['Forums as a WordPress plugin', 'Topics, replies and subscriptions', 'Uses WordPress users']],
    'buddypress' => ['author' => 'The BuddyPress project (WordPress)', 'site' => 'https://buddypress.org', 'license' => 'GPL-2.0-or-later', 'since' => '2008', 'features' => ['Social network as a WordPress plugin', 'Member profiles and groups', 'Activity streams', 'Private messages']],
    'prestashop' => ['author' => 'PrestaShop', 'site' => 'https://prestashop.com', 'license' => 'OSL-3.0', 'since' => '2007', 'features' => ['Online store', 'Catalogue, orders and carriers', 'Modules and themes', 'Multi-language and multi-currency']],
    'opencart' => ['author' => 'OpenCart Limited', 'site' => 'https://www.opencart.com', 'license' => 'GPL-3.0-or-later', 'features' => ['Online store', 'Multiple stores from one admin', 'Extensions and themes']],
    'abantecart' => ['author' => 'AbanteCart', 'site' => 'https://www.abantecart.com', 'features' => ['Online store', 'Product catalogue and orders', 'Extensions']],
    'bagisto' => ['author' => 'Webkul', 'site' => 'https://bagisto.com', 'license' => 'MIT', 'features' => ['Laravel-based store', 'Multi-channel and multi-language', 'Product and order management']],
    'shopware' => ['author' => 'Shopware AG', 'site' => 'https://www.shopware.com', 'license' => 'MIT', 'features' => ['Online store platform', 'Catalogue, orders and rules', 'Extension store']],
    'easy-digital-downloads' => ['author' => 'Sandhills Development', 'site' => 'https://easydigitaldownloads.com', 'license' => 'GPL-2.0-or-later', 'since' => '2012', 'features' => ['Sell digital products with WordPress', 'Checkout and download delivery', 'Discount codes and licences via extensions']],
    'download-monitor' => ['author' => 'WPChill', 'site' => 'https://www.download-monitor.com', 'features' => ['Manage and count file downloads', 'Download links and shortcodes', 'Version history of files']],
    'laravel' => ['author' => 'Taylor Otwell and Laravel LLC', 'site' => 'https://laravel.com', 'license' => 'MIT', 'since' => '2011', 'features' => ['PHP framework', 'Eloquent ORM and migrations', 'Queues and scheduling', 'Blade templates']],
    'symfony' => ['author' => 'Symfony SAS (Fabien Potencier)', 'site' => 'https://symfony.com', 'license' => 'MIT', 'since' => '2005', 'features' => ['PHP framework and components', 'Dependency injection', 'Console and routing', 'Used by many projects']],
    'yii' => ['author' => 'Yii Software', 'site' => 'https://www.yiiframework.com', 'license' => 'BSD-3-Clause', 'since' => '2008', 'features' => ['PHP framework', 'Active Record', 'Gii code generator', 'Caching']],
    'cakephp' => ['author' => 'Cake Software Foundation', 'site' => 'https://cakephp.org', 'license' => 'MIT', 'since' => '2005', 'features' => ['PHP framework', 'Conventions over configuration', 'ORM and bake code generator']],
    'codeigniter' => ['author' => 'CodeIgniter Foundation', 'site' => 'https://codeigniter.com', 'license' => 'MIT', 'since' => '2006', 'features' => ['Lightweight PHP framework', 'Small footprint', 'MVC structure']],
    'slim' => ['author' => 'Josh Lockhart and contributors', 'site' => 'https://www.slimframework.com', 'license' => 'MIT', 'since' => '2010', 'features' => ['Micro framework for APIs and small apps', 'PSR-7 requests and responses', 'Middleware']],
    'django' => ['author' => 'Django Software Foundation', 'site' => 'https://www.djangoproject.com', 'license' => 'BSD-3-Clause', 'since' => '2005', 'features' => ['Python web framework', 'Admin site', 'ORM and migrations', 'Authentication']],
    'fastapi' => ['author' => 'Sebastián Ramírez (tiangolo)', 'site' => 'https://fastapi.tiangolo.com', 'license' => 'MIT', 'since' => '2018', 'features' => ['Python API framework', 'Automatic interactive docs', 'Type hints for validation']],
    'nextcloud' => ['author' => 'Nextcloud GmbH', 'site' => 'https://nextcloud.com', 'license' => 'AGPL-3.0-or-later', 'since' => '2016', 'features' => ['Files, sharing and sync', 'Calendar and contacts', 'Apps and collaboration', 'Desktop and mobile clients']],
    'cloudreve' => ['author' => 'Cloudreve authors', 'site' => 'https://cloudreve.org', 'license' => 'GPL-3.0', 'features' => ['Self-hosted file manager and cloud storage', 'Sharing links', 'Several storage back ends']],
    'gopeed' => ['author' => 'GopeedLab', 'site' => 'https://gopeed.com', 'license' => 'GPL-3.0', 'features' => ['HTTP, BitTorrent and magnet downloads', 'Web interface', 'Resume and multi-thread']],
    'gitea' => ['author' => 'The Gitea authors', 'site' => 'https://about.gitea.com', 'license' => 'MIT', 'since' => '2016', 'features' => ['Self-hosted Git service', 'Issues, pull requests and wiki', 'Lightweight single program', 'Organisations and teams']],
    'moodle' => ['author' => 'Moodle HQ', 'site' => 'https://moodle.org', 'license' => 'GPL-3.0-or-later', 'since' => '2002', 'features' => ['Learning management system', 'Courses, quizzes and grades', 'Plugins', 'Mobile app']],
    'tutor' => ['author' => 'Themeum', 'site' => 'https://tutorlms.com', 'license' => 'GPL-2.0-or-later', 'features' => ['Courses on WordPress', 'Lessons and quizzes', 'Student dashboard']],
    'learnpress' => ['author' => 'ThimPress', 'site' => 'https://thimpress.com/learnpress/', 'license' => 'GPL-3.0-or-later', 'features' => ['Courses on WordPress', 'Lessons, quizzes and certificates via add-ons', 'Instructor and student roles']],
    'lifterlms' => ['author' => 'LifterLMS', 'site' => 'https://lifterlms.com', 'license' => 'GPL-3.0-or-later', 'features' => ['Courses and memberships on WordPress', 'Quizzes and engagement', 'Payment gateways via add-ons']],
    'matomo' => ['author' => 'Matomo team (InnoCraft)', 'site' => 'https://matomo.org', 'license' => 'GPL-3.0-or-later', 'since' => '2007', 'features' => ['Web analytics you own', 'Real-time visitors', 'Goals and e-commerce tracking', 'Privacy controls']],
    'wp-statistics' => ['author' => 'VeronaLabs (WP Statistics)', 'site' => 'https://wp-statistics.com', 'features' => ['Visitor statistics inside WordPress', 'No external service needed', 'Pages, referrers and browsers']],
    'koko-analytics' => ['author' => 'Danny van Kooten', 'site' => 'https://www.kokoanalytics.com', 'license' => 'GPL-3.0-or-later', 'features' => ['Simple privacy-friendly analytics for WordPress', 'No cookies', 'Fast and light']],
    'espocrm' => ['author' => 'EspoCRM', 'site' => 'https://www.espocrm.com', 'license' => 'AGPL-3.0-or-later', 'since' => '2014', 'features' => ['Customer relationship management', 'Contacts, accounts and opportunities', 'Workflows and email', 'Calendar and reports']],
    'suitecrm' => ['author' => 'SalesAgility', 'site' => 'https://suitecrm.com', 'license' => 'AGPL-3.0-or-later', 'since' => '2013', 'features' => ['Customer relationship management', 'Sales, marketing and support', 'Workflows and reports']],
    'mautic' => ['author' => 'The Mautic community', 'site' => 'https://www.mautic.org', 'license' => 'GPL-3.0-or-later', 'since' => '2014', 'features' => ['Marketing automation', 'Campaigns and email', 'Landing pages and forms', 'Contact segmentation']],
    'dolibarr' => ['author' => 'Dolibarr foundation and community', 'site' => 'https://www.dolibarr.org', 'license' => 'GPL-3.0-or-later', 'features' => ['ERP and CRM for small businesses', 'Invoices, quotes and stock', 'Modules']],
    'akaunting' => ['author' => 'Akaunting', 'site' => 'https://akaunting.com', 'features' => ['Online accounting and invoicing', 'Bills, expenses and reports', 'Multi-currency and apps']],
    'invoiceninja' => ['author' => 'Invoice Ninja', 'site' => 'https://invoiceninja.com', 'features' => ['Invoices, quotes and expenses', 'Client portal', 'Payment gateways']],
    'facturascripts' => ['author' => 'FacturaScripts', 'site' => 'https://facturascripts.com', 'license' => 'LGPL-3.0-or-later', 'features' => ['Invoicing and accounting', 'Stock and customers', 'Plugins']],
    'piwigo' => ['author' => 'Piwigo community', 'site' => 'https://piwigo.org', 'since' => '2002', 'features' => ['Photo gallery', 'Albums, tags and permissions', 'Plugins and themes']],
    'clickhouse' => ['author' => 'ClickHouse, Inc.', 'site' => 'https://clickhouse.com', 'license' => 'Apache-2.0', 'since' => '2016', 'features' => ['Column database for analytics', 'Very fast queries on large data', 'SQL', 'HTTP interface']],
];
