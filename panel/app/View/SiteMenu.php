<?php

declare(strict_types=1);

namespace NimVor\View;

use NimVor\Security\Permissions as P;

/**
 * The website menu: one list for the sidebar, the section header and the
 * dashboard, so each shows the same pages to the same people.
 */
final class SiteMenu
{
    /** [key, label, icon, route, permission] in menu order. */
    private const ITEMS = [
        ['overview', 'Overview', 'speedometer2', 'sites.show', P::WEBSITES_VIEW],
        ['files', 'File manager', 'folder2-open', 'sites.files', P::FILES_MANAGE],
        ['disk', 'Disk usage', 'pie-chart', 'sites.disk', P::FILES_MANAGE],
        ['ftp', 'FTP / SFTP', 'hdd-network', 'sites.ftp', P::FTP_MANAGE],
        ['terminal', 'Terminal', 'terminal', 'sites.terminal', P::FILES_MANAGE],
        ['databases', 'Databases', 'database', 'sites.databases', P::DATABASES_VIEW],
        ['mongo', 'MongoDB', 'database-fill-gear', 'sites.mongo', P::WEBSITES_MANAGE],
        ['mail', 'Email', 'envelope', 'sites.mail', P::MAIL_MANAGE],
        ['dns', 'DNS', 'signpost', 'sites.dns', P::DNS_MANAGE],
        ['subdomains', 'Subdomains', 'diagram-3', 'sites.subdomains', P::WEBSITES_MANAGE],
        ['addons', 'Addon domains', 'plus-square', 'sites.addons', P::WEBSITES_MANAGE],
        ['ssl', 'SSL / HTTPS', 'shield-lock', 'sites.ssl', P::SSL_VIEW],
        ['cloudflare', 'Cloudflare', 'cloud', 'sites.cloudflare', P::WEBSITES_MANAGE],
        ['backups', 'Backups', 'archive', 'sites.backups', P::BACKUPS_VIEW],
        ['staging', 'Staging', 'files', 'sites.staging', P::WEBSITES_MANAGE],
        ['apps', 'Applications', 'grid-3x3-gap', 'sites.apps', P::APPS_INSTALL],
        ['wordpress', 'WordPress', 'wordpress', 'sites.wordpress', P::WEBSITES_VIEW],
        ['git', 'Git deployment', 'git', 'sites.git', P::DEPLOY_MANAGE],
        ['cron', 'Cron jobs', 'clock-history', 'sites.cron', P::CRON_VIEW],
        ['workers', 'Workers', 'gear-wide-connected', 'sites.workers', P::WORKERS_MANAGE],
        ['logs', 'Logs', 'journal-text', 'sites.logs', P::LOGS_VIEW],
        ['stats', 'Statistics', 'bar-chart-line', 'sites.stats', P::LOGS_VIEW],
        ['health', 'Site health', 'heart-pulse', 'sites.health', P::WEBSITES_VIEW],
        ['resources', 'Resource usage', 'cpu', 'sites.resources', P::WEBSITES_VIEW],
        ['security', 'Security', 'shield-check', 'sites.security', P::WEBSITES_VIEW],
        ['malware', 'Malware scan', 'bug', 'sites.malware', P::WEBSITES_VIEW],
        ['firewall', 'Web firewall', 'shield-shaded', 'sites.firewall', P::WEBSITES_VIEW],
        ['access', 'Site access', 'person-lock', 'sites.access', P::WEBSITES_MANAGE],
        ['traffic', 'Traffic protection', 'speedometer2', 'sites.traffic', P::WEBSITES_MANAGE],
        ['accesslists', 'IP, browser & URL lists', 'slash-circle', 'sites.accesslists', P::WEBSITES_MANAGE],
        ['countries', 'Country restrictions', 'globe2', 'sites.countries', P::WEBSITES_MANAGE],
        ['report', 'Traffic report', 'bar-chart-line', 'sites.report', P::WEBSITES_VIEW],
        ['headers', 'Security headers', 'shield-check', 'sites.web_policy', P::WEBSITES_MANAGE],
        ['env', 'Environment', 'braces', 'sites.env', P::WEBSITES_MANAGE],
        ['cache', 'Cache manager', 'lightning', 'sites.cache', P::WEBSITES_VIEW],
        ['cachesettings', 'Cache settings', 'speedometer2', 'sites.cache_settings', P::WEBSITES_MANAGE],
        ['redis', 'Redis browser', 'lightning', 'sites.redis', P::WEBSITES_MANAGE],
        ['memcached', 'Memcached', 'hdd-stack', 'sites.memcached', P::WEBSITES_VIEW],
        ['nodejs', 'Runtime', 'hexagon', 'sites.nodejs', P::WEBSITES_MANAGE],
        ['python', 'Runtime', 'filetype-py', 'sites.python', P::WEBSITES_MANAGE],
        ['php', 'PHP settings', 'filetype-php', 'sites.php', P::WEBSITES_MANAGE],
        ['redirects', 'Redirects', 'signpost-split', 'sites.redirects', P::WEBSITES_MANAGE],
        ['java', 'Java (Tomcat)', 'cup-hot', 'sites.java', P::WEBSITES_MANAGE],
        ['upstream', 'Backend pool', 'diagram-3-fill', 'sites.upstream', P::WEBSITES_MANAGE],
        ['sitemap', 'Sitemap', 'diagram-2', 'sites.sitemap', P::WEBSITES_MANAGE],
        ['settings', 'Settings', 'sliders', 'sites.edit', P::WEBSITES_MANAGE],
        ['advanced', 'Advanced', 'tools', 'sites.advanced', P::WEBSITES_MANAGE],
    ];

    /**
     * Pages that share one menu entry and are shown as tabs of it: the lead page's key => its tabs (page key => tab label), in order. A page
     * that is a tab of another is not a menu entry of its own; it keeps its address and its permission, and is reached from the tab strip.
     */
    private const TAB_GROUPS = [
        'security' => ['security' => 'Security', 'firewall' => 'Web firewall', 'traffic' => 'Traffic protection', 'accesslists' => 'IP, browser & URL lists', 'countries' => 'Country restrictions', 'headers' => 'Security headers'],
        'settings' => ['settings' => 'Settings', 'advanced' => 'Manual settings'],
        'cache' => ['cache' => 'Redis', 'memcached' => 'Memcached', 'cachesettings' => 'Cache settings'],
    ];

    /** Pages that belong to a group without being one of its tabs (the Redis browser opens from the Redis tab). */
    private const GROUP_EXTRAS = ['redis' => 'cache'];

    /** The key of the menu entry a page belongs to (its own key when it is not part of a group). */
    public static function leaderOf(string $key): string
    {
        foreach (self::TAB_GROUPS as $lead => $tabs) {
            if (isset($tabs[$key])) {
                return $lead;
            }
        }
        return self::GROUP_EXTRAS[$key] ?? $key;
    }

    /**
     * The tab strip of the group a page belongs to, or null when it is not in one (or the viewer may open only one of its pages).
     *
     * @param array<string, mixed> $site
     * @return list<array{key: string, label: string, url: string, active: bool}>|null
     */
    public static function tabs(View $view, array $site, string $key): ?array
    {
        $lead = self::leaderOf($key);
        if (!isset(self::TAB_GROUPS[$lead])) {
            return null;
        }
        $all = [];
        foreach (self::all($view, $site) as $i) {
            $all[$i['key']] = $i;
        }
        $out = [];
        foreach (self::TAB_GROUPS[$lead] as $tab => $label) {
            if (isset($all[$tab])) {
                $out[] = ['key' => $tab, 'label' => $label, 'url' => $all[$tab]['url'], 'active' => $tab === $key || (isset(self::GROUP_EXTRAS[$key]) && $tab === $lead)];
            }
        }
        return count($out) > 1 ? $out : null;
    }

    /**
     * Menu entries the viewer may open: one per group of tabbed pages.
     *
     * @param array<string, mixed> $site
     * @return list<array{key: string, label: string, icon: string, url: string}>
     */
    public static function items(View $view, array $site): array
    {
        $tabbed = [];
        foreach (self::TAB_GROUPS as $lead => $tabs) {
            unset($tabs[$lead]);
            foreach (array_keys($tabs) as $k) {
                $tabbed[$k] = true;
            }
        }
        foreach (array_keys(self::GROUP_EXTRAS) as $k) {
            $tabbed[$k] = true;
        }
        return array_values(array_filter(self::all($view, $site), static fn (array $i): bool => !isset($tabbed[$i['key']])));
    }

    /**
     * Every page the viewer may open, tabs of a group included.
     *
     * @param array<string, mixed> $site
     * @return list<array{key: string, label: string, icon: string, url: string}>
     */
    public static function all(View $view, array $site): array
    {
        // The Node.js/Python "Runtime" entry only applies to that app type.
        $appType = \NimVor\Services\WebsiteService::appType($site);
        $out = [];
        foreach (self::ITEMS as [$key, $label, $icon, $route, $perm]) {
            if (($key === 'nodejs' || $key === 'python') && $key !== $appType) {
                continue;
            }
            if ($key === 'java' && !\NimVor\Services\WebsiteService::isJava($site)) {
                continue;
            }
            if ($key === 'upstream' && (($site['kind'] ?? '') !== 'proxy' || \NimVor\Services\WebsiteService::isJava($site))) {
                continue;
            }
            if ($key === 'php' && ($site['kind'] ?? '') !== 'php') {
                continue;
            }
            if ($view->hasRoute($route) && $view->can($perm) && $view->routeAllowed($route)) {
                $out[] = ['key' => $key, 'label' => $label, 'icon' => $icon, 'url' => $view->url($route, ['id' => (int) $site['id']])];
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $site */
    public static function url(View $view, array $site, string $key): ?string
    {
        foreach (self::all($view, $site) as $i) {
            if ($i['key'] === $key) {
                return $i['url'];
            }
        }
        return null;
    }
}
