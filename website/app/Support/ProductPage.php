<?php

declare(strict_types=1);

namespace NimVorSite\Support;

/**
 * Turns an entry of a catalog (a service, an app, an add-on or a feature group) into the data the shared product page
 * (resources/views/partials/product-page.php) shows. What an entry lacks is left out of the page, never invented.
 */
final class ProductPage
{
    private const STATUS = [
        'integrated' => ['Fully integrated', 'badge-ok', 'Managed from the panel'],
        'optional' => ['Optional integration', 'badge-new', 'Installed on request'],
        'host' => ['Host technology', 'badge-off', 'Used, not managed'],
    ];

    /** @return array<string, mixed> */
    private static function base(): array
    {
        return ['kind' => '', 'crumbs' => [], 'name' => '', 'tagline' => '', 'mark' => null, 'icon' => 'bolt', 'badge' => null, 'overview' => '', 'shot' => '',
            'stats' => [], 'features_title' => '', 'features' => [], 'steps' => [], 'safe_title' => 'Safe by design', 'safe' => '', 'why' => '',
            'audience_title' => 'Perfect for', 'audience' => [], 'pros' => [], 'cons' => [], 'options' => [], 'faq' => [], 'related_title' => 'Related',
            'related' => [], 'cta_title' => 'See it on your own server', 'cta_text' => 'Install NimVor in read-only mode first and look at what it finds. It is free and open source.', 'notes' => ''];
    }

    /**
     * @param array<string, mixed> $s
     * @param array<string, array<string, mixed>> $all
     * @param array<string, mixed> $x the service's extras (steps, audience, faq)
     * @return array<string, mixed>
     */
    public static function service(array $s, array $all, array $x): array
    {
        [$label, $cls, $short] = self::STATUS[$s['status']];
        $related = [];
        foreach ($s['related'] as $k) {
            if (isset($all[$k])) {
                $related[] = ['href' => '/services/' . $all[$k]['slug'], 'name' => $all[$k]['name'], 'tagline' => $all[$k]['tagline'], 'icon' => $all[$k]['icon'], 'kind' => 'services', 'slug' => $all[$k]['slug']];
            }
        }
        return array_merge(self::base(), [
            'kind' => 'Supported service · ' . $s['group'], 'crumbs' => [['Supported services', '/services'], [$s['name'], '']],
            'name' => $s['name'], 'tagline' => $s['tagline'], 'mark' => $s, 'icon' => $s['icon'], 'badge' => [$label, $cls],
            'overview' => $s['overview'], 'shot' => $s['shot'] ?? '',
            'stats' => [['Status', $label], ['In the panel', $short], ['Versions', self::short($s['versions'])], ['Cost', 'Free, MIT']],
            'features_title' => 'Everything you need to manage ' . $s['name'], 'features' => $s['features'],
            'steps' => $x['steps'] ?? [], 'safe_title' => 'How NimVor works with it', 'safe' => $s['integration'], 'why' => $s['why'],
            'audience_title' => 'Perfect for every ' . ($s['group'] === 'Web' ? 'website' : 'server'), 'audience' => $x['audience'] ?? [],
            'pros' => $s['pros'], 'cons' => $s['cons'], 'faq' => $x['faq'] ?? [], 'related_title' => 'Related services', 'related' => $related,
            'notes' => 'The mark of ' . $s['name'] . ' belongs to its owner and is shown to name the software; see Credits.',
        ]);
    }

    /**
     * @param array<string, mixed> $f
     * @param array<string, array<string, mixed>> $all
     * @param array<string, mixed> $x the group's extras (faq, steps, audience)
     * @return array<string, mixed>
     */
    public static function feature(array $f, array $all, array $x): array
    {
        $related = [];
        foreach ($f['related'] as $k) {
            if (isset($all[$k])) {
                $related[] = ['href' => '/features/' . $all[$k]['slug'], 'name' => $all[$k]['title'], 'tagline' => $all[$k]['blurb'], 'icon' => $all[$k]['icon']];
            }
        }
        return array_merge(self::base(), [
            'kind' => 'Feature', 'crumbs' => [['Features', '/features'], [$f['title'], '']], 'name' => $f['title'], 'tagline' => $f['blurb'], 'icon' => $f['icon'],
            'overview' => $f['blurb'], 'shot' => $f['shot'] ?? '',
            'stats' => [['Capabilities', (string) count($f['items'])], ['Included in', 'Every install'], ['Needs', 'No extra licence'], ['Cost', 'Free, MIT']],
            'features_title' => 'Everything ' . lcfirst($f['title']) . ' gives you', 'features' => $f['items'],
            'steps' => $f['how'], 'safe_title' => 'Benefits', 'safe' => implode(' ', array_slice($f['benefits'], 0, 2)),
            'audience_title' => 'Why it matters', 'audience' => $x['audience'] ?? $f['benefits'], 'options' => $f['options'], 'faq' => $x['faq'] ?? [],
            'related_title' => 'Related features', 'related' => $related,
        ]);
    }

    /**
     * @param array<string, mixed> $a
     * @param list<array<string, mixed>> $same the other apps of the same category
     * @return array<string, mixed>
     */
    public static function app(array $a, array $same): array
    {
        $kind = $a['kind'];
        $how = match ($kind) {
            'wordpress' => 'NimVor installs WordPress from the command line, with a new database and a generated administrator password that is shown once, so the web installer is never left open.',
            'wp-plugin' => 'NimVor installs WordPress, then installs and activates the ' . $a['name'] . ' plugin, with a new database and an administrator account.',
            'service' => $a['name'] . ' runs as a service behind a reverse-proxy website; NimVor keeps it on the local address and puts the web server in front.',
            'python' => $a['name'] . ' is installed in a virtual environment behind a Python website.',
            'composer' => 'NimVor installs ' . $a['name'] . ' with Composer as the website\'s own user' . ($a['docroot'] !== '' ? ', and serves the website from `<folder>/' . $a['docroot'] . '`' : '') . '.',
            default => 'NimVor downloads ' . $a['name'] . ' (the download is verified), stages its files into the website\'s folder' . ($a['database'] ? ', creates a new database' : '') . ($a['docroot'] !== '' ? ', and serves the website from `<folder>/' . $a['docroot'] . '`' : '') . '.',
        };
        $steps = match ($kind) {
            'wordpress', 'wp-plugin' => ['Choose a website and ' . $a['name'] . ' in the application installer.', 'Review the plan: the checks, the database, the download and the files.', 'Install; the administrator password is shown once.'],
            'service' => ['Create a reverse-proxy website for the domain.', 'Choose ' . $a['name'] . ' in the application installer.', 'Open the domain and finish setup in the application.'],
            'python' => ['Create a Python website for the domain.', 'Choose ' . $a['name'] . ' in the application installer.', 'Open the domain; the application runs in its own environment.'],
            'composer' => ['Choose a website and ' . $a['name'] . ' in the application installer.', 'Review the plan; Composer runs as the site\'s user.', 'Open the site and start building.'],
            default => ['Choose a website and ' . $a['name'] . ' in the application installer.', 'Review the plan, then install; the files belong to the site\'s user.', $a['finish'] !== '' && $a['finish'] !== '/' ? 'Finish in its own installer at `' . $a['finish'] . '`.' : 'Open the site; it is ready to use.'],
        };
        $features = [$how, 'A dry run lists every check, the database, the download and the files before anything changes', 'Downloads are verified and the files belong to the website\'s user', 'The website gets HTTPS, backups and the web server\'s protections like any other'];
        if ($a['database']) {
            $features[] = 'A new database and user are created for it and can be browsed in phpMyAdmin or Adminer';
        }
        $related = [];
        foreach ($same as $o) {
            if ($o['slug'] !== $a['slug'] && count($related) < 3) {
                $related[] = ['href' => '/apps/' . $o['slug'], 'name' => $o['name'], 'tagline' => $o['about'], 'icon' => 'bolt', 'kind' => 'apps', 'slug' => $o['slug']];
            }
        }
        return array_merge(self::base(), [
            'kind' => 'Application · ' . $a['category'], 'crumbs' => [['Applications', '/apps'], [$a['name'], '']], 'name' => $a['name'], 'tagline' => $a['about'], 'icon' => 'bolt', 'mark' => ['slug' => $a['slug'], 'icon' => 'bolt'], 'mark_kind' => 'apps',
            'badge' => ['Installer-ready', 'badge-ok'], 'overview' => $a['panel_text'],
            'stats' => [['Category', $a['category']], ['Installed by', match ($kind) { 'wordpress', 'wp-plugin' => 'WP-CLI', 'composer' => 'Composer', 'service' => 'A service', 'python' => 'pip', default => 'Staged files' }], ['Database', $a['database'] ? 'Created for you' : 'Not needed'], ['Cost', 'Free, MIT']],
            'features_title' => 'Install ' . $a['name'] . ' without the manual steps', 'features' => $features, 'steps' => $steps,
            'safe_title' => 'How the install stays safe', 'safe' => 'Every install can be reviewed first. Downloads are verified, files belong to the website\'s user rather than root, and nothing outside the website\'s folder is touched. An administrator chooses which applications customers may install.',
            'audience_title' => 'Perfect for', 'audience' => [$a['audience'], 'hosting customers who install it themselves', 'administrators who want it set up the same way each time'],
            'faq' => [
                ['Which web server does it work with?', $a['name'] . ' works with Nginx and with Apache; NimVor writes the website\'s configuration for whichever is active.'],
                ['Who owns the files?', 'The website\'s own user, never root, so a fault in the application cannot reach other sites.'],
                ['Can I see what the installer will do?', 'Yes. A dry run lists the checks, the database, the download and the files before anything is changed.'],
                ['Who can install it?', 'Administrators always, and customers when the Application Manager allows it.'],
            ],
            'related_title' => 'More in ' . $a['category'], 'related' => $related,
            'notes' => 'Names and marks belong to their projects and owners and are used only to name the software. See Credits.',
        ]);
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, array<string, mixed>> $all
     * @return array<string, mixed>
     */
    public static function addon(array $a, array $all): array
    {
        $related = [];
        foreach ($a['related'] as $k) {
            if (isset($all[$k])) {
                $related[] = ['href' => '/addons/' . $all[$k]['slug'], 'name' => $all[$k]['name'], 'tagline' => $all[$k]['tagline'], 'icon' => $all[$k]['icon'], 'kind' => 'addons', 'slug' => $all[$k]['slug']];
            }
        }
        return array_merge(self::base(), [
            'kind' => 'Add-on · ' . $a['group'], 'crumbs' => [['Add-ons', '/addons'], [$a['name'], '']], 'name' => $a['name'], 'tagline' => $a['tagline'], 'icon' => $a['icon'], 'mark' => ['slug' => $a['slug'], 'icon' => $a['icon']], 'mark_kind' => 'addons',
            'badge' => ['Add-on', 'badge-new'], 'overview' => $a['overview'], 'shot' => $a['shot'] ?? '',
            'stats' => [['Group', $a['group']], ['Added', 'On request'], ['Versions', self::short($a['versions'])], ['Cost', 'Free, MIT']],
            'features_title' => 'What ' . $a['name'] . ' adds', 'features' => $a['features'], 'steps' => $a['steps'], 'safe_title' => 'How NimVor works with it', 'safe' => $a['integration'],
            'why' => $a['why'], 'audience' => $a['audience'], 'pros' => $a['pros'], 'cons' => $a['cons'], 'faq' => $a['faq'],
            'related_title' => 'Related add-ons', 'related' => $related,
        ]);
    }

    private static function short(string $text): string
    {
        $text = rtrim($text, '.');
        if (stripos($text, 'operating system') !== false || stripos($text, 'package source') !== false) {
            return 'From your OS packages';
        }
        return mb_strlen($text) > 34 ? mb_substr($text, 0, 31) . '…' : $text;
    }
}
