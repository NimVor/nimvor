<?php

declare(strict_types=1);

namespace NimVorSite\Services;

use NimVorSite\Cache\Cache;
use NimVorSite\Support\Markdown;

/**
 * The Q&A knowledge base: the categories of content/qa/categories.php and, for each, its entries in
 * content/qa/<slug>.php. An entry is written in Markdown (the guides' renderer: code with copy buttons,
 * callouts, steps, links) and carries optional version, system and limitation notes and related pages.
 * The page only presents what is stored here.
 */
final class Qa
{
    /** Bump when the rendered output changes, so cached answers are built again. */
    private const RENDER = 1;

    public function __construct(private readonly Cache $cache, private readonly string $dir)
    {
    }

    /**
     * Every category with its entries rendered, in display order.
     *
     * @return list<array{slug: string, title: string, icon: string, summary: string, aliases: list<string>, items: list<array<string, mixed>>}>
     */
    public function categories(): array
    {
        $files = glob($this->dir . '/*.php') ?: [];
        $stamp = md5(implode('|', array_map(static fn (string $f): string => $f . filemtime($f), $files)));
        $key = 'qa:' . self::RENDER . ':' . Markdown::VERSION . ':' . $stamp;
        $hit = $this->cache->get($key);
        if (is_array($hit)) {
            return $hit;
        }
        $out = [];
        $seen = [];
        foreach ((array) require $this->dir . '/categories.php' as $c) {
            $file = $this->dir . '/' . $c['slug'] . '.php';
            $items = [];
            foreach (is_file($file) ? (array) require $file : [] as $e) {
                $id = (string) ($e['id'] ?? '');
                if ($id === '' || isset($seen[$id]) || preg_match('/^[a-z0-9-]+$/', $id) !== 1) {
                    continue; // a bad or repeated id is skipped here and caught by the test
                }
                $seen[$id] = true;
                $items[] = $this->prepare($e, $c);
            }
            $out[] = ['slug' => (string) $c['slug'], 'title' => (string) $c['title'], 'icon' => (string) $c['icon'], 'summary' => (string) $c['summary'], 'aliases' => array_values((array) ($c['aliases'] ?? [])), 'items' => $items];
        }
        $this->cache->set($key, $out, 3600);
        return $out;
    }

    /** @return list<string> every entry id */
    public function ids(): array
    {
        $ids = [];
        foreach ($this->categories() as $c) {
            foreach ($c['items'] as $i) {
                $ids[] = (string) $i['id'];
            }
        }
        return $ids;
    }

    public function has(string $id): bool
    {
        return in_array($id, $this->ids(), true);
    }

    /** The entries marked popular, in category order. @return list<array<string, mixed>> */
    public function popular(int $limit = 8): array
    {
        $out = [];
        foreach ($this->categories() as $c) {
            foreach ($c['items'] as $i) {
                if (!empty($i['popular'])) {
                    $out[] = $i + ['category' => $c['title'], 'category_slug' => $c['slug']];
                }
            }
        }
        return array_slice($out, 0, $limit);
    }

    /**
     * @param array<string, mixed> $e
     * @param array<string, mixed> $c
     * @return array<string, mixed>
     */
    private function prepare(array $e, array $c): array
    {
        $r = (new Markdown(static fn (string $t): string => $t, true))->render(trim((string) ($e['a'] ?? '')));
        $html = (string) $r['html'];
        // The plain text of the answer: for search, and for the structured data, which must say what the page says.
        $plain = preg_replace('#<button\b.*?</button>#s', ' ', $html) ?? $html;
        $plain = trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('>', '> ', $plain)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $related = [];
        foreach ((array) ($e['related'] ?? []) as $rel) {
            if (is_array($rel) && isset($rel[0], $rel[1]) && str_starts_with((string) $rel[1], '/')) {
                $related[] = [(string) $rel[0], (string) $rel[1]];
            }
        }
        $q = (string) ($e['q'] ?? '');
        return [
            'id' => (string) $e['id'], 'q' => $q, 'html' => $html, 'text' => $plain, 'related' => $related,
            'since' => (string) ($e['since'] ?? ''), 'min' => (string) ($e['min'] ?? ''), 'os' => (string) ($e['os'] ?? ''),
            'limits' => (string) ($e['limits'] ?? ''), 'popular' => !empty($e['popular']), 'check' => (string) ($e['check'] ?? ''),
            'keywords' => mb_strtolower((string) ($e['keywords'] ?? '')),
        ];
    }
}
