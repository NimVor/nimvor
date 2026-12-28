<?php

declare(strict_types=1);

namespace NimVor\Services;

/**
 * One-click container applications. Each template is a Docker Compose file with its fields: what the person is asked,
 * what is generated for them (passwords, free local ports) and what each field becomes in the application's .env. The
 * result is deployed like any Compose application, so the same checks apply: ports on 127.0.0.1, no access to the host,
 * pinned image versions. Images are the publishers' own, from Docker Hub, at a version that was verified to exist.
 * Logos are shown only where NimVor has one; otherwise an icon.
 */
final class ContainerTemplateCatalog
{
    /** @var (\Closure(): array<string, array<string, mixed>>)|null */
    private static ?\Closure $custom = null;

    public const CATEGORIES = ['web' => 'Websites and content', 'database' => 'Databases and caches', 'tools' => 'Admin tools', 'automation' => 'Automation and monitoring', 'media' => 'Files and media', 'messaging' => 'Messaging'];

    /** The image that is the application itself (the others are its helpers): approved versions are tags of it. */
    public const MAIN_IMAGE = [
        'bookstack' => 'linuxserver/bookstack', 'wordpress' => 'wordpress', 'nextcloud' => 'nextcloud', 'ghost' => 'ghost', 'gitea' => 'gitea/gitea', 'postgresql' => 'postgres',
        'mariadb' => 'mariadb', 'mysql' => 'mysql', 'redis' => 'redis', 'mongodb' => 'mongo', 'adminer' => 'adminer', 'phpmyadmin' => 'phpmyadmin',
        'n8n' => 'n8nio/n8n', 'uptime-kuma' => 'louislam/uptime-kuma', 'grafana' => 'grafana/grafana-oss', 'prometheus' => 'prom/prometheus',
        'jellyfin' => 'jellyfin/jellyfin', 'vaultwarden' => 'vaultwarden/server', 'rabbitmq' => 'rabbitmq', 'node-red' => 'nodered/node-red',
        'metabase' => 'metabase/metabase', 'joomla' => 'joomla', 'drupal' => 'drupal', 'matomo' => 'matomo', 'wikijs' => 'requarks/wiki',
        'paperless-ngx' => 'paperlessngx/paperless-ngx',
    ];

    /** Memory for each container that a template needs, where the usual 512 MB is too little. */
    public const MEMORY_MB = ['bookstack' => 768, 'metabase' => 2048, 'wordpress' => 768, 'nextcloud' => 768, 'ghost' => 768, 'joomla' => 768, 'drupal' => 768, 'matomo' => 768, 'wikijs' => 768, 'paperless-ngx' => 768, 'n8n' => 768];

    /** Why a template is never offered to hosting accounts. */
    public const NOT_FOR_ACCOUNTS = [
        'postgresql' => 'A database server: hosting accounts already have databases, and its port would be one more way in.',
        'mariadb' => 'A database server: hosting accounts already have databases, and its port would be one more way in.',
        'mysql' => 'A database server: hosting accounts already have databases, and its port would be one more way in.',
        'redis' => 'A data server without per-application isolation; websites have their own Redis.',
        'mongodb' => 'A database server: hosting accounts already have MongoDB databases.',
        'adminer' => 'It connects to any database server it is told to, including ones this server offers.',
        'phpmyadmin' => 'It connects to any database server it is told to, including ones this server offers.',
        'prometheus' => 'It has no login, and can be told to fetch from any address it reaches.',
        'node-red' => 'It runs code its users write and starts with no login.',
        'rabbitmq' => 'A message broker for developers, with a management interface that is not meant for hosting.',
    ];

    /** Things an administrator should know before offering a template to hosting accounts. */
    public const ACCOUNT_NOTES = [
        'wordpress' => 'The first visitor completes the installation and becomes the administrator: open it as soon as it is published.',
        'ghost' => 'The first visitor creates the owner account: open it as soon as it is published.',
        'gitea' => 'The first visitor completes the installation: open it as soon as it is published.',
        'n8n' => 'The first visitor creates the owner account, and its workflows can run code inside its container.',
        'uptime-kuma' => 'The first visitor creates the administrator account. It can be told to check any address it reaches.',
        'grafana' => 'Its data sources can be pointed at any address the container reaches.',
        'jellyfin' => 'The first visitor completes the setup. Video conversion uses much processor time.',
        'vaultwarden' => 'Sign-ups are open until the owner turns them off.',
        'metabase' => 'The first visitor completes the setup; it can connect to any database it reaches.',
        'drupal' => 'The first visitor completes the installation and becomes the administrator: open it as soon as it is published.',
        'matomo' => 'The first visitor completes the installation and becomes the administrator: open it as soon as it is published.',
        'wikijs' => 'The first visitor creates the administrator: open it as soon as it is published.',
    ];

    /**
     * The field that holds the address people open an application with, and how it is written: a URL, a URL ending in "/",
     * or a list of host names. Publishing a domain sets it.
     */
    public const ADDRESS_FIELD = [
        'ghost' => ['SITE_URL', 'url'], 'gitea' => ['ROOT_URL', 'url/'], 'n8n' => ['WEBHOOK_URL', 'url/'], 'paperless-ngx' => ['PUBLIC_URL', 'url'],
        'jellyfin' => ['PUBLIC_URL', 'url'], 'vaultwarden' => ['DOMAIN', 'url'], 'bookstack' => ['APP_URL', 'url'],
    ];

    /**
     * The settings an account may change after deploying: those the application reads at every start. Passwords, names
     * and the like are only used when the data is first created, so changing them later would do nothing or lock the
     * application out of its own database.
     */
    public const EDITABLE = [
        'ghost' => ['SITE_URL'], 'gitea' => ['ROOT_URL'], 'n8n' => ['WEBHOOK_URL'], 'paperless-ngx' => ['PUBLIC_URL'],
        'jellyfin' => ['PUBLIC_URL'], 'vaultwarden' => ['DOMAIN', 'SIGNUPS_ALLOWED'], 'bookstack' => ['APP_URL'], 'node-red' => ['TZ'],
    ];

    /** @return list<array<string, mixed>> the template's fields an account may change */
    public static function editableFields(string $slug): array
    {
        $keys = self::EDITABLE[$slug] ?? [];
        return array_values(array_filter((array) (self::find($slug)['fields'] ?? []), static fn (array $f): bool => in_array($f['key'], $keys, true)));
    }

    /** How many containers a template runs. */
    public static function serviceCount(string $compose): int
    {
        $block = preg_match('/^services:\n((?:(?:[ \t].*)?\n)+)/m', $compose . "\n", $m) ? $m[1] : '';
        return max(1, (int) preg_match_all('/^  [A-Za-z0-9_.-]+:[ \t]*$/m', $block));
    }

    /** The template's compose file with the application's image at another tag. */
    /** The tag the template itself pins for the application's image. */
    public static function defaultVersion(string $slug): string
    {
        $image = self::MAIN_IMAGE[$slug] ?? '';
        $compose = (string) (self::find($slug)['compose'] ?? '');
        return $image !== '' && preg_match('/^\s+image:\s*(?:&\w+\s+)?' . preg_quote($image, '/') . ':(\S+)\s*$/m', $compose, $m) === 1 ? $m[1] : '';
    }

    public static function withVersion(string $slug, string $compose, string $tag): string
    {
        $image = self::MAIN_IMAGE[$slug] ?? '';
        if ($image === '' || !preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}$/', $tag)) {
            return $compose;
        }
        return (string) preg_replace('/^(\s+image:\s*(?:&\w+\s+)?' . preg_quote($image, '/') . '):\S+[ \t]*$/m', '${1}:' . $tag, $compose);
    }

    /**
     * Field types: text, password (generated, 24 letters and digits, shown before deploying), port (a free port on
     * 127.0.0.1, chosen for you), select.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        $custom = [];
        if (self::$custom !== null) {
            try {
                $custom = (self::$custom)();
            } catch (\Throwable) {
                // Before the database is migrated there are only the built-in ones.
            }
        }
        return self::builtIn() + $custom; // a built-in name always wins
    }

    /** Where the applications an administrator added are read from. @param (\Closure(): array<string, array<string, mixed>>)|null $source */
    public static function useCustom(?\Closure $source): void
    {
        self::$custom = $source;
    }

    /** @return array<string, array<string, mixed>> */
    public static function builtIn(): array
    {
        static $all = null;
        if ($all !== null) {
            return $all;
        }
        $pw = static fn (string $key, string $label, string $help = ''): array => ['key' => $key, 'label' => $label, 'type' => 'password', 'help' => $help];
        $port = static fn (string $key, string $label, string $help = ''): array => ['key' => $key, 'label' => $label, 'type' => 'port', 'help' => $help];
        $text = static fn (string $key, string $label, string $default, string $help = '', string $pattern = '[A-Za-z0-9_.@:/ -]{1,120}'): array => ['key' => $key, 'label' => $label, 'type' => 'text', 'default' => $default, 'help' => $help, 'pattern' => $pattern];
        $url = static fn (string $key, string $label, string $help): array => ['key' => $key, 'label' => $label, 'type' => 'text', 'default' => 'http://localhost', 'help' => $help, 'pattern' => 'https?://[A-Za-z0-9.:_/-]{1,200}'];

        $all = [
            'wordpress' => [
                'title' => 'WordPress', 'category' => 'web', 'logo' => 'apps/wordpress.png', 'icon' => 'wordpress',
                'description' => 'The blog and website builder, with its own MariaDB database.', 'image' => 'wordpress 7.2, mariadb 11.8', 'needs' => 'About 1 GB of memory.',
                'fields' => [$port('WEB_PORT', 'Local port', 'The website opens on this port of this computer (127.0.0.1).'), $pw('DB_PASSWORD', 'Database password'), $pw('DB_ROOT_PASSWORD', 'Database administrator password')],
                'storage' => ['WordPress files', 'Database'], 'web_port' => 'WEB_PORT', 'websocket' => false,
                'compose' => <<<'YAML'
services:
  db:
    image: mariadb:11.8
    restart: unless-stopped
    environment:
      MARIADB_DATABASE: wordpress
      MARIADB_USER: wordpress
      MARIADB_PASSWORD: ${DB_PASSWORD}
      MARIADB_ROOT_PASSWORD: ${DB_ROOT_PASSWORD}
    volumes:
      - db-data:/var/lib/mysql
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      interval: 10s
      timeout: 5s
      retries: 10
  wordpress:
    image: wordpress:7.2-apache
    restart: unless-stopped
    depends_on:
      db:
        condition: service_healthy
    environment:
      WORDPRESS_DB_HOST: db
      WORDPRESS_DB_NAME: wordpress
      WORDPRESS_DB_USER: wordpress
      WORDPRESS_DB_PASSWORD: ${DB_PASSWORD}
    ports:
      - "127.0.0.1:${WEB_PORT}:80"
    volumes:
      - wp-data:/var/www/html
volumes:
  db-data: {}
  wp-data: {}
YAML,
            ],
            'nextcloud' => [
                'title' => 'Nextcloud', 'category' => 'media', 'logo' => 'apps/nextcloud.png', 'icon' => 'cloud',
                'description' => 'Your own files, calendar and collaboration, with a MariaDB database.', 'image' => 'nextcloud 35, mariadb 11.8', 'needs' => 'About 1 GB of memory, and disk space for your files.',
                'fields' => [$port('WEB_PORT', 'Local port'), $text('ADMIN_USER', 'Administrator name', 'admin', '', '[A-Za-z0-9_.-]{1,40}'), $pw('ADMIN_PASSWORD', 'Administrator password'), $text('TRUSTED_DOMAINS', 'Addresses you will use', 'localhost', 'Space separated host names Nextcloud may be opened with. Include the domain you will publish it on: it cannot be added here later.', '[A-Za-z0-9._: -]{1,200}'), $pw('DB_PASSWORD', 'Database password'), $pw('DB_ROOT_PASSWORD', 'Database administrator password')],
                'storage' => ['Nextcloud files and data', 'Database'], 'web_port' => 'WEB_PORT', 'websocket' => false,
                'compose' => <<<'YAML'
services:
  db:
    image: mariadb:11.8
    restart: unless-stopped
    command: ["--transaction-isolation=READ-COMMITTED", "--binlog-format=ROW"]
    environment:
      MARIADB_DATABASE: nextcloud
      MARIADB_USER: nextcloud
      MARIADB_PASSWORD: ${DB_PASSWORD}
      MARIADB_ROOT_PASSWORD: ${DB_ROOT_PASSWORD}
    volumes:
      - db-data:/var/lib/mysql
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      interval: 10s
      timeout: 5s
      retries: 10
  nextcloud:
    image: nextcloud:35.0-apache
    restart: unless-stopped
    depends_on:
      db:
        condition: service_healthy
    environment:
      MYSQL_HOST: db
      MYSQL_DATABASE: nextcloud
      MYSQL_USER: nextcloud
      MYSQL_PASSWORD: ${DB_PASSWORD}
      NEXTCLOUD_ADMIN_USER: ${ADMIN_USER}
      NEXTCLOUD_ADMIN_PASSWORD: ${ADMIN_PASSWORD}
      NEXTCLOUD_TRUSTED_DOMAINS: ${TRUSTED_DOMAINS}
    ports:
      - "127.0.0.1:${WEB_PORT}:80"
    volumes:
      - nextcloud-data:/var/www/html
volumes:
  db-data: {}
  nextcloud-data: {}
YAML,
            ],
            'ghost' => [
                'title' => 'Ghost', 'category' => 'web', 'icon' => 'newspaper',
                'description' => 'A publishing platform for blogs and newsletters, with a MySQL database.', 'image' => 'ghost 6, mysql 8.4', 'needs' => 'About 1 GB of memory.',
                'fields' => [$port('WEB_PORT', 'Local port'), $url('SITE_URL', 'Address of the site', 'The address people will open it with, for example https://blog.example.com. Ghost builds its links from it.'), $pw('DB_PASSWORD', 'Database password'), $pw('DB_ROOT_PASSWORD', 'Database administrator password')],
                'storage' => ['Ghost content (themes, images)', 'Database'], 'web_port' => 'WEB_PORT', 'websocket' => false,
                'compose' => <<<'YAML'
services:
  db:
    image: mysql:8.4
    restart: unless-stopped
    environment:
      MYSQL_DATABASE: ghost
      MYSQL_USER: ghost
      MYSQL_PASSWORD: ${DB_PASSWORD}
      MYSQL_ROOT_PASSWORD: ${DB_ROOT_PASSWORD}
    volumes:
      - db-data:/var/lib/mysql
    healthcheck:
      test: ["CMD-SHELL", "mysqladmin ping -h 127.0.0.1 -uroot -p$$MYSQL_ROOT_PASSWORD --silent"]
      interval: 10s
      timeout: 5s
      retries: 12
  ghost:
    image: ghost:6.85-alpine
    restart: unless-stopped
    depends_on:
      db:
        condition: service_healthy
    environment:
      url: ${SITE_URL}
      server__host: 0.0.0.0
      database__client: mysql
      database__connection__host: db
      database__connection__user: ghost
      database__connection__password: ${DB_PASSWORD}
      database__connection__database: ghost
    ports:
      - "127.0.0.1:${WEB_PORT}:2368"
    volumes:
      - ghost-content:/var/lib/ghost/content
volumes:
  db-data: {}
  ghost-content: {}
YAML,
            ],
            'gitea' => [
                'title' => 'Gitea', 'category' => 'tools', 'logo' => 'apps/gitea.png', 'icon' => 'git',
                'description' => 'A self-hosted Git service with issues and pull requests (SQLite database inside).', 'image' => 'gitea 28.5', 'needs' => 'About 512 MB of memory.',
                'fields' => [$port('WEB_PORT', 'Local web port'), $port('SSH_PORT', 'Local SSH port', 'Git over SSH, on 127.0.0.1 only.'), $url('ROOT_URL', 'Address of the site', 'The address people will open it with, for example https://git.example.com/.')],
                'storage' => ['Repositories and settings'], 'web_port' => 'WEB_PORT', 'websocket' => false,
                'compose' => <<<'YAML'
services:
  gitea:
    image: gitea/gitea:28.5
    restart: unless-stopped
    environment:
      USER_UID: "1000"
      USER_GID: "1000"
      GITEA__database__DB_TYPE: sqlite3
      GITEA__server__ROOT_URL: ${ROOT_URL}
    ports:
      - "127.0.0.1:${WEB_PORT}:3000"
      - "127.0.0.1:${SSH_PORT}:22"
    volumes:
      - gitea-data:/data
volumes:
  gitea-data: {}
YAML,
            ],
            'bookstack' => [
                'title' => 'BookStack', 'category' => 'tools', 'icon' => 'book',
                'description' => 'A wiki arranged as shelves, books and pages, with its own MariaDB database. Its published default administrator is replaced with the one you name.', 'image' => 'bookstack 26.12.1, mariadb 11.8', 'needs' => 'About 1 GB of memory. One of its three containers only runs while it starts.',
                'fields' => [$port('WEB_PORT', 'Local port'), $url('APP_URL', 'Address of the site', 'The address people will open it with.'), ['length' => 32] + $pw('APP_KEY', 'Encryption key', 'Keeps stored secrets readable: do not lose it.'), $text('ADMIN_EMAIL', 'Administrator email', 'admin@example.com', '', '[A-Za-z0-9._+-]+@[A-Za-z0-9.-]+'), $pw('ADMIN_PASSWORD', 'Administrator password'), $pw('DB_PASSWORD', 'Database password'), $pw('DB_ROOT_PASSWORD', 'Database administrator password')],
                'storage' => ['Uploads and settings', 'Database'], 'web_port' => 'WEB_PORT', 'websocket' => false,
                'compose' => <<<'YAML'
services:
  db:
    image: mariadb:11.8
    restart: unless-stopped
    environment:
      MARIADB_DATABASE: bookstack
      MARIADB_USER: bookstack
      MARIADB_PASSWORD: ${DB_PASSWORD}
      MARIADB_ROOT_PASSWORD: ${DB_ROOT_PASSWORD}
    volumes:
      - db-data:/var/lib/mysql
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      interval: 10s
      retries: 12
  # Prepares the database and replaces the published default administrator with the one chosen here, then ends.
  # The web application starts only when this has succeeded.
  setup:
    image: &bookstack linuxserver/bookstack:version-v26.12.1
    restart: "no"
    depends_on:
      db:
        condition: service_healthy
    environment:
      APP_KEY: ${APP_KEY}
      DB_HOST: db
      DB_DATABASE: bookstack
      DB_USERNAME: bookstack
      DB_PASSWORD: ${DB_PASSWORD}
      ADMIN_EMAIL: ${ADMIN_EMAIL}
      ADMIN_PASSWORD: ${ADMIN_PASSWORD}
    entrypoint:
      - sh
      - -c
      - |
        set -e
        mkdir -p /config/www/uploads /config/www/files /config/www/images /config/www/themes /config/log/bookstack /config/www/framework/cache /config/www/framework/sessions /config/www/framework/views /config/www/framework/purifier
        cd /app/www
        php artisan migrate --force
        code=0
        php artisan bookstack:create-admin --initial --email="$$ADMIN_EMAIL" --name=Admin --password="$$ADMIN_PASSWORD" || code=$$?
        # 2: there is no default administrator left to replace.
        [ $$code -eq 0 ] || [ $$code -eq 2 ]
    volumes:
      - bookstack-config:/config
  bookstack:
    image: *bookstack
    restart: unless-stopped
    depends_on:
      db:
        condition: service_healthy
      setup:
        condition: service_completed_successfully
    environment:
      APP_URL: ${APP_URL}
      APP_KEY: ${APP_KEY}
      DB_HOST: db
      DB_DATABASE: bookstack
      DB_USERNAME: bookstack
      DB_PASSWORD: ${DB_PASSWORD}
    ports:
      - "127.0.0.1:${WEB_PORT}:80"
    volumes:
      - bookstack-config:/config
volumes:
  db-data: {}
  bookstack-config: {}
YAML,
            ],
            'joomla' => [
                'title' => 'Joomla', 'category' => 'web', 'icon' => 'window-stack',
                'description' => 'A content management system for websites, with its own MariaDB database. It is installed with the administrator you name.', 'image' => 'joomla 5.4, mariadb 11.8', 'needs' => 'About 1 GB of memory.',
                'fields' => [$port('WEB_PORT', 'Local port'), $text('SITE_NAME', 'Name of the site', 'My site', '', '[A-Za-z0-9 ._-]{1,60}'), $text('ADMIN_USER', 'Administrator user name', 'admin', '', '[A-Za-z0-9_.-]{1,40}'), $text('ADMIN_EMAIL', 'Administrator email', 'admin@example.com', '', '[A-Za-z0-9._+-]+@[A-Za-z0-9.-]+'), $pw('ADMIN_PASSWORD', 'Administrator password'), $pw('DB_PASSWORD', 'Database password'), $pw('DB_ROOT_PASSWORD', 'Database administrator password')],
                'storage' => ['Joomla files', 'Database'], 'web_port' => 'WEB_PORT', 'websocket' => false,
                'compose' => <<<'YAML'
services:
  db:
    image: mariadb:11.8
    restart: unless-stopped
    environment:
      MARIADB_DATABASE: joomla
      MARIADB_USER: joomla
      MARIADB_PASSWORD: ${DB_PASSWORD}
      MARIADB_ROOT_PASSWORD: ${DB_ROOT_PASSWORD}
    volumes:
      - db-data:/var/lib/mysql
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      interval: 10s
      timeout: 5s
      retries: 12
  joomla:
    image: joomla:5.4-apache
    restart: unless-stopped
    depends_on:
      db:
        condition: service_healthy
    environment:
      JOOMLA_DB_HOST: db
      JOOMLA_DB_USER: joomla
      JOOMLA_DB_PASSWORD: ${DB_PASSWORD}
      JOOMLA_DB_NAME: joomla
      JOOMLA_SITE_NAME: ${SITE_NAME}
      JOOMLA_ADMIN_USER: ${ADMIN_USER}
      JOOMLA_ADMIN_USERNAME: ${ADMIN_USER}
      JOOMLA_ADMIN_PASSWORD: ${ADMIN_PASSWORD}
      JOOMLA_ADMIN_EMAIL: ${ADMIN_EMAIL}
    ports:
      - "127.0.0.1:${WEB_PORT}:80"
    volumes:
      - joomla-data:/var/www/html
volumes:
  db-data: {}
  joomla-data: {}
YAML,
            ],
            'drupal' => [
                'title' => 'Drupal', 'category' => 'web', 'icon' => 'droplet',
                'description' => 'A content management system, with its own MariaDB database. You finish the installation in the browser (database host: db).', 'image' => 'drupal 11, mariadb 11.8', 'needs' => 'About 1 GB of memory.',
                'fields' => [$port('WEB_PORT', 'Local port'), $pw('DB_PASSWORD', 'Database password'), $pw('DB_ROOT_PASSWORD', 'Database administrator password')],
                'storage' => ['Drupal sites and files', 'Database'], 'web_port' => 'WEB_PORT', 'websocket' => false,
                'compose' => <<<'YAML'
services:
  db:
    image: mariadb:11.8
    restart: unless-stopped
    environment:
      MARIADB_DATABASE: drupal
      MARIADB_USER: drupal
      MARIADB_PASSWORD: ${DB_PASSWORD}
      MARIADB_ROOT_PASSWORD: ${DB_ROOT_PASSWORD}
    volumes:
      - db-data:/var/lib/mysql
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      interval: 10s
      timeout: 5s
      retries: 12
  drupal:
    image: drupal:11.2-apache
    restart: unless-stopped
    depends_on:
      db:
        condition: service_healthy
    ports:
      - "127.0.0.1:${WEB_PORT}:80"
    volumes:
      - drupal-modules:/var/www/html/modules
      - drupal-profiles:/var/www/html/profiles
      - drupal-themes:/var/www/html/themes
      - drupal-sites:/var/www/html/sites
volumes:
  db-data: {}
  drupal-modules: {}
  drupal-profiles: {}
  drupal-themes: {}
  drupal-sites: {}
YAML,
            ],
            'matomo' => [
                'title' => 'Matomo', 'category' => 'web', 'icon' => 'bar-chart-line',
                'description' => 'Web analytics you host yourself, with its own MariaDB database. You finish the installation in the browser.', 'image' => 'matomo 5, mariadb 11.8', 'needs' => 'About 1 GB of memory.',
                'fields' => [$port('WEB_PORT', 'Local port'), $pw('DB_PASSWORD', 'Database password'), $pw('DB_ROOT_PASSWORD', 'Database administrator password')],
                'storage' => ['Matomo files', 'Database'], 'web_port' => 'WEB_PORT', 'websocket' => false,
                'compose' => <<<'YAML'
services:
  db:
    image: mariadb:11.8
    restart: unless-stopped
    environment:
      MARIADB_DATABASE: matomo
      MARIADB_USER: matomo
      MARIADB_PASSWORD: ${DB_PASSWORD}
      MARIADB_ROOT_PASSWORD: ${DB_ROOT_PASSWORD}
    volumes:
      - db-data:/var/lib/mysql
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      interval: 10s
      timeout: 5s
      retries: 12
  matomo:
    image: matomo:5.4-apache
    restart: unless-stopped
    depends_on:
      db:
        condition: service_healthy
    environment:
      MATOMO_DATABASE_HOST: db
      MATOMO_DATABASE_USERNAME: matomo
      MATOMO_DATABASE_PASSWORD: ${DB_PASSWORD}
      MATOMO_DATABASE_DBNAME: matomo
    ports:
      - "127.0.0.1:${WEB_PORT}:80"
    volumes:
      - matomo-data:/var/www/html
volumes:
  db-data: {}
  matomo-data: {}
YAML,
            ],
            'wikijs' => [
                'title' => 'Wiki.js', 'category' => 'tools', 'icon' => 'journal-text',
                'description' => 'A wiki with a visual and Markdown editor, with its own PostgreSQL database. You create the administrator in the browser.', 'image' => 'wiki 2.5, postgres 17', 'needs' => 'About 1 GB of memory.',
                'fields' => [$port('WEB_PORT', 'Local port'), $pw('DB_PASSWORD', 'Database password')],
                'storage' => ['Database'], 'web_port' => 'WEB_PORT', 'websocket' => false,
                'compose' => <<<'YAML'
services:
  db:
    image: postgres:17
    restart: unless-stopped
    environment:
      POSTGRES_DB: wiki
      POSTGRES_USER: wiki
      POSTGRES_PASSWORD: ${DB_PASSWORD}
    volumes:
      - db-data:/var/lib/postgresql/data
    healthcheck:
      test: ["CMD-SHELL", "pg_isready -U wiki"]
      interval: 10s
      timeout: 5s
      retries: 10
  wiki:
    image: requarks/wiki:2.5
    restart: unless-stopped
    depends_on:
      db:
        condition: service_healthy
    environment:
      DB_TYPE: postgres
      DB_HOST: db
      DB_PORT: "5432"
      DB_USER: wiki
      DB_PASS: ${DB_PASSWORD}
      DB_NAME: wiki
    ports:
      - "127.0.0.1:${WEB_PORT}:3000"
volumes:
  db-data: {}
YAML,
            ],
            'paperless-ngx' => [
                'title' => 'Paperless-ngx', 'category' => 'media', 'icon' => 'file-earmark-text',
                'description' => 'Scans and files your documents and makes them searchable. It is installed with the administrator you name.', 'image' => 'paperless-ngx 2.18, redis 8.8', 'needs' => 'About 1.5 GB of memory.',
                'fields' => [$port('WEB_PORT', 'Local port'), $url('PUBLIC_URL', 'Address of the site', 'The address people will open it with, for example https://docs.example.com.'), $text('ADMIN_USER', 'Administrator user name', 'admin', '', '[A-Za-z0-9_.-]{1,40}'), $pw('ADMIN_PASSWORD', 'Administrator password'), $pw('SECRET_KEY', 'Secret key')],
                'storage' => ['Documents', 'Index and database'], 'web_port' => 'WEB_PORT', 'websocket' => false,
                'compose' => <<<'YAML'
services:
  broker:
    image: redis:8.8-alpine
    restart: unless-stopped
    volumes:
      - redis-data:/data
  web:
    image: paperlessngx/paperless-ngx:2.18.4
    restart: unless-stopped
    depends_on:
      - broker
    environment:
      PAPERLESS_REDIS: redis://broker:6379
      PAPERLESS_BIND_ADDR: 0.0.0.0
      GRANIAN_HOST: 0.0.0.0
      PAPERLESS_URL: ${PUBLIC_URL}
      PAPERLESS_ADMIN_USER: ${ADMIN_USER}
      PAPERLESS_ADMIN_PASSWORD: ${ADMIN_PASSWORD}
      PAPERLESS_SECRET_KEY: ${SECRET_KEY}
    ports:
      - "127.0.0.1:${WEB_PORT}:8000"
    volumes:
      - data:/usr/src/paperless/data
      - media:/usr/src/paperless/media
volumes:
  redis-data: {}
  data: {}
  media: {}
YAML,
            ],
            'postgresql' => [
                'title' => 'PostgreSQL', 'category' => 'database', 'logo' => 'services/postgresql.png', 'icon' => 'database',
                'description' => 'The PostgreSQL database server for your own applications.', 'image' => 'postgres 17', 'needs' => 'About 256 MB of memory.',
                'fields' => [$port('DB_PORT', 'Local port', 'Applications on this computer connect to 127.0.0.1 on this port.'), $text('DB_USER', 'Administrator name', 'postgres', '', '[a-z_][a-z0-9_]{0,30}'), $pw('DB_PASSWORD', 'Password')],
                'storage' => ['Database files'], 'web_port' => null,
                'compose' => <<<'YAML'
services:
  postgres:
    image: postgres:17
    restart: unless-stopped
    environment:
      POSTGRES_USER: ${DB_USER}
      POSTGRES_PASSWORD: ${DB_PASSWORD}
    ports:
      - "127.0.0.1:${DB_PORT}:5432"
    volumes:
      - pg-data:/var/lib/postgresql/data
    healthcheck:
      test: ["CMD-SHELL", "pg_isready -U $$POSTGRES_USER"]
      interval: 10s
      timeout: 5s
      retries: 10
volumes:
  pg-data: {}
YAML,
            ],
            'mariadb' => [
                'title' => 'MariaDB', 'category' => 'database', 'logo' => 'services/mariadb.png', 'icon' => 'database',
                'description' => 'The MariaDB database server (long-term support release).', 'image' => 'mariadb 11.8', 'needs' => 'About 256 MB of memory.',
                'fields' => [$port('DB_PORT', 'Local port'), $pw('DB_ROOT_PASSWORD', 'Administrator (root) password')],
                'storage' => ['Database files'], 'web_port' => null,
                'compose' => <<<'YAML'
services:
  mariadb:
    image: mariadb:11.8
    restart: unless-stopped
    environment:
      MARIADB_ROOT_PASSWORD: ${DB_ROOT_PASSWORD}
    ports:
      - "127.0.0.1:${DB_PORT}:3306"
    volumes:
      - db-data:/var/lib/mysql
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      interval: 10s
      timeout: 5s
      retries: 10
volumes:
  db-data: {}
YAML,
            ],
            'mysql' => [
                'title' => 'MySQL', 'category' => 'database', 'icon' => 'database',
                'description' => 'The MySQL database server (long-term support release).', 'image' => 'mysql 8.4', 'needs' => 'About 512 MB of memory.',
                'fields' => [$port('DB_PORT', 'Local port'), $pw('DB_ROOT_PASSWORD', 'Administrator (root) password')],
                'storage' => ['Database files'], 'web_port' => null,
                'compose' => <<<'YAML'
services:
  mysql:
    image: mysql:8.4
    restart: unless-stopped
    environment:
      MYSQL_ROOT_PASSWORD: ${DB_ROOT_PASSWORD}
    ports:
      - "127.0.0.1:${DB_PORT}:3306"
    volumes:
      - db-data:/var/lib/mysql
    healthcheck:
      test: ["CMD-SHELL", "mysqladmin ping -h 127.0.0.1 -uroot -p$$MYSQL_ROOT_PASSWORD --silent"]
      interval: 10s
      timeout: 5s
      retries: 12
volumes:
  db-data: {}
YAML,
            ],
            'redis' => [
                'title' => 'Redis', 'category' => 'database', 'logo' => 'services/redis.png', 'icon' => 'lightning',
                'description' => 'An in-memory cache and message broker, protected by a password and saved to disk.', 'image' => 'redis 8.8', 'needs' => 'Memory as large as your data.',
                'fields' => [$port('REDIS_PORT', 'Local port'), $pw('REDIS_PASSWORD', 'Password')],
                'storage' => ['Saved data'], 'web_port' => null,
                'compose' => <<<'YAML'
services:
  redis:
    image: redis:8.8-alpine
    restart: unless-stopped
    environment:
      REDIS_PASSWORD: ${REDIS_PASSWORD}
    command: ["sh", "-c", "exec redis-server --appendonly yes --requirepass \"$$REDIS_PASSWORD\""]
    ports:
      - "127.0.0.1:${REDIS_PORT}:6379"
    volumes:
      - redis-data:/data
    healthcheck:
      test: ["CMD-SHELL", "redis-cli -a \"$$REDIS_PASSWORD\" ping | grep -q PONG"]
      interval: 10s
      timeout: 5s
      retries: 10
volumes:
  redis-data: {}
YAML,
            ],
            'mongodb' => [
                'title' => 'MongoDB', 'category' => 'database', 'logo' => 'services/mongodb.png', 'icon' => 'database',
                'description' => 'The MongoDB document database, with an administrator account.', 'image' => 'mongo 8.0', 'needs' => 'About 1 GB of memory.',
                'fields' => [$port('DB_PORT', 'Local port'), $text('DB_USER', 'Administrator name', 'admin', '', '[A-Za-z0-9_.-]{1,40}'), $pw('DB_PASSWORD', 'Password')],
                'storage' => ['Database files'], 'web_port' => null,
                'compose' => <<<'YAML'
services:
  mongo:
    image: mongo:8.0
    restart: unless-stopped
    environment:
      MONGO_INITDB_ROOT_USERNAME: ${DB_USER}
      MONGO_INITDB_ROOT_PASSWORD: ${DB_PASSWORD}
    ports:
      - "127.0.0.1:${DB_PORT}:27017"
    volumes:
      - mongo-data:/data/db
volumes:
  mongo-data: {}
YAML,
            ],
            'adminer' => [
                'title' => 'Adminer', 'category' => 'tools', 'icon' => 'table',
                'description' => 'A small web page to look at and edit databases (MySQL, MariaDB, PostgreSQL and more).', 'image' => 'adminer 5.5', 'needs' => 'Almost nothing.',
                'fields' => [$port('WEB_PORT', 'Local port')],
                'storage' => [], 'web_port' => 'WEB_PORT', 'websocket' => false,
                'compose' => <<<'YAML'
services:
  adminer:
    image: adminer:5.5.1
    restart: unless-stopped
    command: ["php", "-S", "0.0.0.0:8080", "-t", "/var/www/html"]
    ports:
      - "127.0.0.1:${WEB_PORT}:8080"
YAML,
            ],
            'phpmyadmin' => [
                'title' => 'phpMyAdmin', 'category' => 'tools', 'icon' => 'table',
                'description' => 'A web page to manage a MySQL or MariaDB server.', 'image' => 'phpmyadmin 5.2', 'needs' => 'About 128 MB of memory.',
                'fields' => [$port('WEB_PORT', 'Local port'), $text('DB_HOST', 'Database server', '', 'The MySQL or MariaDB server to manage: a host name or address it can reach from inside a container (a database published only on 127.0.0.1 of this computer cannot be reached that way).', '[A-Za-z0-9._-]{1,120}'), $text('DB_SERVER_PORT', 'Database port', '3306', '', '[0-9]{1,5}')],
                'storage' => [], 'web_port' => 'WEB_PORT', 'websocket' => false,
                'compose' => <<<'YAML'
services:
  phpmyadmin:
    image: phpmyadmin:5.2-apache
    restart: unless-stopped
    environment:
      PMA_HOST: ${DB_HOST}
      PMA_PORT: ${DB_SERVER_PORT}
    ports:
      - "127.0.0.1:${WEB_PORT}:80"
YAML,
            ],
            'n8n' => [
                'title' => 'n8n', 'category' => 'automation', 'icon' => 'diagram-3',
                'description' => 'Workflow automation: connect services and build automations with a visual editor.', 'image' => 'n8n 3.8', 'needs' => 'About 512 MB of memory.',
                'fields' => [$port('WEB_PORT', 'Local port'), $url('WEBHOOK_URL', 'Address of the site', 'The address people and other services will use, for example https://n8n.example.com/. Webhooks are built from it.'), $pw('ENCRYPTION_KEY', 'Encryption key', 'Protects the credentials n8n stores. Keep a copy: without it they cannot be read.')],
                'storage' => ['Workflows and credentials'], 'web_port' => 'WEB_PORT', 'websocket' => true,
                'compose' => <<<'YAML'
services:
  n8n:
    image: n8nio/n8n:3.8.2
    restart: unless-stopped
    environment:
      N8N_LISTEN_ADDRESS: 0.0.0.0
      N8N_ENCRYPTION_KEY: ${ENCRYPTION_KEY}
      WEBHOOK_URL: ${WEBHOOK_URL}
      N8N_SECURE_COOKIE: "false"
    ports:
      - "127.0.0.1:${WEB_PORT}:5678"
    volumes:
      - n8n-data:/home/node/.n8n
volumes:
  n8n-data: {}
YAML,
            ],
            'uptime-kuma' => [
                'title' => 'Uptime Kuma', 'category' => 'automation', 'icon' => 'activity',
                'description' => 'Watches your websites and services and tells you when one is down.', 'image' => 'uptime-kuma 2.5', 'needs' => 'About 256 MB of memory.',
                'fields' => [$port('WEB_PORT', 'Local port')],
                'storage' => ['Monitors and history'], 'web_port' => 'WEB_PORT', 'websocket' => true,
                'compose' => <<<'YAML'
services:
  uptime-kuma:
    image: louislam/uptime-kuma:2.5.13
    restart: unless-stopped
    ports:
      - "127.0.0.1:${WEB_PORT}:3001"
    volumes:
      - kuma-data:/app/data
volumes:
  kuma-data: {}
YAML,
            ],
            'grafana' => [
                'title' => 'Grafana', 'category' => 'automation', 'icon' => 'graph-up',
                'description' => 'Dashboards and graphs for metrics and logs.', 'image' => 'grafana-oss 13.0', 'needs' => 'About 512 MB of memory.',
                'fields' => [$port('WEB_PORT', 'Local port'), $text('ADMIN_USER', 'Administrator name', 'admin', '', '[A-Za-z0-9_.-]{1,40}'), $pw('ADMIN_PASSWORD', 'Administrator password')],
                'storage' => ['Dashboards and settings'], 'web_port' => 'WEB_PORT', 'websocket' => true,
                'compose' => <<<'YAML'
services:
  grafana:
    image: grafana/grafana-oss:13.0.2
    restart: unless-stopped
    environment:
      GF_SECURITY_ADMIN_USER: ${ADMIN_USER}
      GF_SECURITY_ADMIN_PASSWORD: ${ADMIN_PASSWORD}
    ports:
      - "127.0.0.1:${WEB_PORT}:3000"
    volumes:
      - grafana-data:/var/lib/grafana
volumes:
  grafana-data: {}
YAML,
            ],
            'prometheus' => [
                'title' => 'Prometheus', 'category' => 'automation', 'icon' => 'speedometer2',
                'description' => 'Collects and stores metrics. It starts with its default settings and monitors itself.', 'image' => 'prometheus 3.17', 'needs' => 'About 512 MB of memory, growing with what you monitor.',
                'fields' => [$port('WEB_PORT', 'Local port'), $text('RETENTION', 'Keep data for', '15d', 'For example 15d or 6h.', '[0-9]{1,4}[hdwy]')],
                'storage' => ['Metrics'], 'web_port' => 'WEB_PORT', 'websocket' => false,
                'compose' => <<<'YAML'
services:
  prometheus:
    image: prom/prometheus:v3.17.0
    restart: unless-stopped
    command: ["--config.file=/etc/prometheus/prometheus.yml", "--storage.tsdb.path=/prometheus", "--storage.tsdb.retention.time=${RETENTION}"]
    ports:
      - "127.0.0.1:${WEB_PORT}:9090"
    volumes:
      - prometheus-data:/prometheus
volumes:
  prometheus-data: {}
YAML,
            ],
            'jellyfin' => [
                'title' => 'Jellyfin', 'category' => 'media', 'icon' => 'play-circle',
                'description' => 'A media server for your own films, music and photos.', 'image' => 'jellyfin 12.4', 'needs' => 'About 1 GB of memory; more to convert video.',
                'fields' => [$port('WEB_PORT', 'Local port'), $url('PUBLIC_URL', 'Address of the site', 'The address people will open it with, shown to apps that look for the server.')],
                'storage' => ['Settings', 'Cache', 'Media (a volume named media; copy your files into it)'], 'web_port' => 'WEB_PORT', 'websocket' => true,
                'compose' => <<<'YAML'
services:
  jellyfin:
    image: jellyfin/jellyfin:12.4
    restart: unless-stopped
    environment:
      JELLYFIN_PublishedServerUrl: ${PUBLIC_URL}
    ports:
      - "127.0.0.1:${WEB_PORT}:8096"
    volumes:
      - jellyfin-config:/config
      - jellyfin-cache:/cache
      - media:/media
volumes:
  jellyfin-config: {}
  jellyfin-cache: {}
  media: {}
YAML,
            ],
            'vaultwarden' => [
                'title' => 'Vaultwarden', 'category' => 'tools', 'icon' => 'shield-lock',
                'description' => 'A password manager server that works with the Bitwarden apps.', 'image' => 'vaultwarden 1.38', 'needs' => 'About 128 MB of memory.',
                'fields' => [$port('WEB_PORT', 'Local port'), $url('DOMAIN', 'Address of the site', 'Use the https:// address you will open it with: the apps need HTTPS.'), ['key' => 'SIGNUPS_ALLOWED', 'label' => 'Anyone can create an account', 'type' => 'select', 'options' => ['false' => 'No (recommended once your account exists)', 'true' => 'Yes'], 'default' => 'true', 'help' => 'Turn it off after you have created your account.'], $pw('ADMIN_TOKEN', 'Administration page token', 'Opens /admin. Keep it private.')],
                'storage' => ['Vault data'], 'web_port' => 'WEB_PORT', 'websocket' => true,
                'compose' => <<<'YAML'
services:
  vaultwarden:
    image: vaultwarden/server:1.38.0
    restart: unless-stopped
    environment:
      DOMAIN: ${DOMAIN}
      SIGNUPS_ALLOWED: ${SIGNUPS_ALLOWED}
      ADMIN_TOKEN: ${ADMIN_TOKEN}
    ports:
      - "127.0.0.1:${WEB_PORT}:80"
    volumes:
      - vw-data:/data
volumes:
  vw-data: {}
YAML,
            ],
            'rabbitmq' => [
                'title' => 'RabbitMQ', 'category' => 'messaging', 'icon' => 'envelope-arrow-up',
                'description' => 'A message broker for queues between applications, with its management page.', 'image' => 'rabbitmq 4.3', 'needs' => 'About 512 MB of memory.',
                'fields' => [$port('AMQP_PORT', 'Local broker port'), $port('WEB_PORT', 'Local management port'), $text('MQ_USER', 'User name', 'nimvor', '', '[A-Za-z0-9_.-]{1,40}'), $pw('MQ_PASSWORD', 'Password')],
                'storage' => ['Queues'], 'web_port' => 'WEB_PORT', 'websocket' => false,
                'compose' => <<<'YAML'
services:
  rabbitmq:
    image: rabbitmq:4.3-management
    restart: unless-stopped
    environment:
      RABBITMQ_DEFAULT_USER: ${MQ_USER}
      RABBITMQ_DEFAULT_PASS: ${MQ_PASSWORD}
    ports:
      - "127.0.0.1:${AMQP_PORT}:5672"
      - "127.0.0.1:${WEB_PORT}:15672"
    volumes:
      - mq-data:/var/lib/rabbitmq
volumes:
  mq-data: {}
YAML,
            ],
            'node-red' => [
                'title' => 'Node-RED', 'category' => 'automation', 'icon' => 'bezier2',
                'description' => 'Wire devices, services and APIs together with flows you draw.', 'image' => 'node-red 5.0', 'needs' => 'About 256 MB of memory.',
                'fields' => [$port('WEB_PORT', 'Local port'), $text('TZ', 'Time zone', 'UTC', 'For example Europe/Berlin.', '[A-Za-z0-9_/+-]{1,40}')],
                'storage' => ['Flows and settings'], 'web_port' => 'WEB_PORT', 'websocket' => true,
                'compose' => <<<'YAML'
services:
  node-red:
    image: nodered/node-red:5.0.12
    restart: unless-stopped
    environment:
      TZ: ${TZ}
    ports:
      - "127.0.0.1:${WEB_PORT}:1880"
    volumes:
      - nodered-data:/data
volumes:
  nodered-data: {}
YAML,
            ],
            'metabase' => [
                'title' => 'Metabase', 'category' => 'automation', 'icon' => 'bar-chart',
                'description' => 'Ask questions of your data and share dashboards, with a PostgreSQL database of its own.', 'image' => 'metabase 0.66, postgres 17', 'needs' => 'About 2 GB of memory.',
                'fields' => [$port('WEB_PORT', 'Local port'), $pw('DB_PASSWORD', 'Database password')],
                'storage' => ['Metabase settings and questions (database)'], 'web_port' => 'WEB_PORT', 'websocket' => false,
                'compose' => <<<'YAML'
services:
  db:
    image: postgres:17
    restart: unless-stopped
    environment:
      POSTGRES_DB: metabase
      POSTGRES_USER: metabase
      POSTGRES_PASSWORD: ${DB_PASSWORD}
    volumes:
      - pg-data:/var/lib/postgresql/data
    healthcheck:
      test: ["CMD-SHELL", "pg_isready -U metabase"]
      interval: 10s
      timeout: 5s
      retries: 10
  metabase:
    image: metabase/metabase:v0.66.3
    restart: unless-stopped
    depends_on:
      db:
        condition: service_healthy
    environment:
      MB_DB_TYPE: postgres
      MB_DB_DBNAME: metabase
      MB_DB_PORT: "5432"
      MB_DB_USER: metabase
      MB_DB_PASS: ${DB_PASSWORD}
      MB_DB_HOST: db
    ports:
      - "127.0.0.1:${WEB_PORT}:3000"
volumes:
  pg-data: {}
YAML,
            ],
        ];
        foreach ($all as $slug => &$t) {
            $t['slug'] = $slug;
            $t['logo'] ??= null;
            $t['runtimes'] = ['docker'];
        }
        unset($t);
        return $all;
    }

    /** @return array<string, mixed>|null */
    public static function find(string $slug): ?array
    {
        return self::all()[$slug] ?? null;
    }

    /**
     * Templates matching a search word and category, by title.
     *
     * @return list<array<string, mixed>>
     */
    public static function search(string $q, string $category): array
    {
        $out = [];
        foreach (self::all() as $t) {
            if ($category !== '' && $t['category'] !== $category) {
                continue;
            }
            if ($q !== '' && stripos($t['title'] . ' ' . $t['description'] . ' ' . $t['slug'], $q) === false) {
                continue;
            }
            $out[] = $t;
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['title'], $b['title']));
        return $out;
    }

    public static function password(int $length = 24): string
    {
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $chars[random_int(0, strlen($chars) - 1)];
        }
        return $out;
    }

    /**
     * The .env content for the values given, or the problems with them (field => message).
     *
     * @param array<string, mixed> $template
     * @param array<string, string> $values
     * @return array{env: string, errors: array<string, string>}
     */
    public static function env(array $template, array $values): array
    {
        $env = '';
        $errors = [];
        foreach ($template['fields'] as $f) {
            $k = $f['key'];
            $v = trim((string) ($values[$k] ?? ''));
            switch ($f['type']) {
                case 'password':
                    $length = (int) ($f['length'] ?? 0);
                    if (!preg_match($length > 0 ? '/^[A-Za-z0-9]{' . $length . '}$/' : '/^[A-Za-z0-9]{12,64}$/', $v)) {
                        $errors[$k] = $length > 0 ? "Use exactly {$length} letters and digits." : 'Use 12 to 64 letters and digits.';
                    }
                    break;
                case 'port':
                    if (!preg_match('/^[0-9]{2,5}$/', $v) || (int) $v < 1024 || (int) $v > 65535) {
                        $errors[$k] = 'Use a port from 1024 to 65535.';
                    }
                    break;
                case 'select':
                    if (!isset($f['options'][$v])) {
                        $errors[$k] = 'Choose one of the options.';
                    }
                    break;
                default:
                    if ($v === '' || !preg_match('~^(?:' . $f['pattern'] . ')$~', $v)) {
                        $errors[$k] = 'That value is not valid here.';
                    }
            }
            $env .= $k . '=' . $v . "\n";
        }
        return ['env' => $env, 'errors' => $errors];
    }
}
