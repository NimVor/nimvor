<?php

declare(strict_types=1);

namespace NimVorSite\Services;

/**
 * The four catalogs of what NimVor works with, read from content/: services, features, applications and
 * add-ons. One place loads them so the product pages, the guides, the search and the sitemap agree.
 */
final class Catalog
{
    /** Kind → [label, singular, path prefix]. The order is the order of the tabs and the search groups. */
    public const KINDS = [
        'services' => ['Services', 'Service', '/services'],
        'features' => ['Features', 'Feature', '/features'],
        'apps' => ['Apps', 'Application', '/apps'],
        'addons' => ['Add-ons', 'Add-on', '/addons'],
    ];

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $cache = [];

    public function __construct(private readonly string $root)
    {
    }

    /** @return array<string, array<string, mixed>> entries of a kind by slug, each with name, tagline and group added */
    public function all(string $kind): array
    {
        if (isset($this->cache[$kind])) {
            return $this->cache[$kind];
        }
        $out = [];
        switch ($kind) {
            case 'services':
                foreach ((array) require $this->root . '/content/services.php' as $s) {
                    $out[(string) $s['slug']] = $s + ['kind' => 'services'];
                }
                break;
            case 'apps':
                foreach ((array) require $this->root . '/content/apps.php' as $a) {
                    $out[(string) $a['slug']] = $a + ['kind' => 'apps', 'group' => $a['category'], 'tagline' => $a['about']];
                }
                break;
            case 'addons':
                foreach ((array) require $this->root . '/content/addons.php' as $a) {
                    $out[(string) $a['slug']] = $a + ['kind' => 'addons'];
                }
                break;
            case 'features':
                $details = (array) require $this->root . '/content/feature-details.php';
                foreach ((array) require $this->root . '/content/features.php' as [$slug, $icon, $title, $blurb, $items]) {
                    $out[(string) $slug] = ['slug' => $slug, 'icon' => $icon, 'title' => $title, 'name' => $title, 'blurb' => $blurb, 'tagline' => $blurb, 'items' => $items, 'group' => 'Features', 'kind' => 'features']
                        + ($details[$slug] ?? ['how' => [], 'benefits' => [], 'options' => [], 'related' => []]);
                }
                break;
            default:
                return [];
        }
        return $this->cache[$kind] = $out;
    }

    /** @return array<string, mixed>|null */
    public function find(string $kind, string $slug): ?array
    {
        return $this->all($kind)[$slug] ?? null;
    }
}
