<?php

declare(strict_types=1);

namespace NimVorSite\Services;

use NimVorSite\Cache\Cache;
use NimVorSite\Support\Markdown;

/**
 * The guides: one Markdown file per service, feature, application and add-on in content/guides/<kind>/<slug>.md.
 * A file starts with a small header (title, summary, updated, applies, status, related) and then the guide in
 * Markdown with the extras of Support\Markdown (callouts, tabs, steps, FAQ, highlighted code, screenshots).
 * The guides hold the content; the views only present it. A product with no guide yet keeps its overview page.
 */
final class Guides
{
    /** Bump when the rendered output changes, so cached guides are built again. */
    private const RENDER = 4;

    public function __construct(private readonly Catalog $catalog, private readonly Cache $cache, private readonly string $dir)
    {
    }

    public function path(string $kind, string $slug): string
    {
        return $this->dir . '/' . $kind . '/' . $slug . '.md';
    }

    public function has(string $kind, string $slug): bool
    {
        return preg_match('/^[a-z0-9-]+$/', $slug) === 1 && isset(Catalog::KINDS[$kind]) && is_file($this->path($kind, $slug));
    }

    /**
     * @return array{meta: array<string, mixed>, html: string, toc: list<array{level: int, id: string, text: string}>, faq: list<array{0: string, 1: string}>, text: string}|null
     */
    public function load(string $kind, string $slug): ?array
    {
        if (!$this->has($kind, $slug)) {
            return null;
        }
        $file = $this->path($kind, $slug);
        $key = 'guide:' . self::RENDER . ':' . Markdown::VERSION . ':' . $kind . ':' . $slug . ':' . filemtime($file);
        $hit = $this->cache->get($key);
        if (is_array($hit) && isset($hit['html'])) {
            return $hit;
        }
        [$meta, $body] = self::parse((string) file_get_contents($file));
        $r = (new Markdown(static fn (string $t): string => $t, true))->render($body);
        $out = ['meta' => $meta, 'html' => $r['html'], 'toc' => $r['toc'], 'faq' => $r['faq'], 'text' => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('>', '> ', $r['html'])), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '')];
        $this->cache->set($key, $out, 3600);
        return $out;
    }

    /** @return array{0: array<string, mixed>, 1: string} the header's fields and the Markdown below it */
    public static function parse(string $raw): array
    {
        $meta = ['title' => '', 'summary' => '', 'updated' => '', 'applies' => '', 'status' => 'verified', 'related' => [], 'review' => []];
        $raw = str_replace("\r\n", "\n", $raw);
        if (!str_starts_with($raw, "---\n")) {
            return [$meta, $raw];
        }
        $end = strpos($raw, "\n---\n", 4);
        if ($end === false) {
            return [$meta, $raw];
        }
        foreach (explode("\n", substr($raw, 4, $end - 4)) as $line) {
            if (preg_match('/^([a-z_]+):[ ]*(.*)$/', $line, $m) !== 1) {
                continue;
            }
            $v = trim($m[2]);
            $meta[$m[1]] = in_array($m[1], ['related'], true) ? array_values(array_filter(array_map('trim', explode(',', $v)))) : ($m[1] === 'review' ? array_values(array_filter(array_map('trim', explode(';', $v)))) : $v);
        }
        return [$meta, ltrim(substr($raw, $end + 5), "\n")];
    }

    /**
     * The sidebar of a kind: its groups with every entry, and whether the entry has a guide.
     *
     * @return array<string, list<array{slug: string, name: string, url: string, guide: bool}>>
     */
    public function groups(string $kind): array
    {
        $groups = [];
        foreach ($this->catalog->all($kind) as $slug => $e) {
            $groups[(string) $e['group']][] = ['slug' => (string) $slug, 'name' => (string) ($e['name'] ?? $e['title']), 'url' => Catalog::KINDS[$kind][2] . '/' . $slug, 'guide' => $this->has($kind, (string) $slug)];
        }
        return $groups;
    }

    /** @return array{0: ?array{name: string, url: string}, 1: ?array{name: string, url: string}} the entries before and after, in sidebar order */
    public function pager(string $kind, string $slug): array
    {
        $flat = [];
        foreach ($this->groups($kind) as $list) {
            foreach ($list as $e) {
                $flat[] = $e;
            }
        }
        $at = array_search($slug, array_column($flat, 'slug'), true);
        if ($at === false) {
            return [null, null];
        }
        return [$flat[$at - 1] ?? null, $flat[$at + 1] ?? null];
    }

    /** @return list<array{kind: string, slug: string, name: string, group: string, url: string, tagline: string, headings: list<string>, text: string, guide: bool}> */
    public function index(): array
    {
        $files = glob($this->dir . '/*/*.md') ?: [];
        $stamp = md5(implode('|', array_map(static fn (string $f): string => $f . filemtime($f), $files)));
        $key = 'guides:index:' . self::RENDER . ':' . $stamp;
        $hit = $this->cache->get($key);
        if (is_array($hit)) {
            return $hit;
        }
        $rows = [];
        foreach (array_keys(Catalog::KINDS) as $kind) {
            foreach ($this->catalog->all($kind) as $slug => $e) {
                $g = $this->load($kind, (string) $slug);
                $rows[] = [
                    'kind' => $kind, 'slug' => (string) $slug, 'name' => (string) ($e['name'] ?? $e['title']), 'group' => (string) $e['group'],
                    'url' => Catalog::KINDS[$kind][2] . '/' . $slug, 'tagline' => (string) ($e['tagline'] ?? ''),
                    'headings' => $g === null ? [] : array_map(static fn (array $t): string => (string) $t['text'], $g['toc']),
                    'text' => $g === null ? (string) ($e['overview'] ?? $e['blurb'] ?? $e['panel_text'] ?? '') : (string) $g['text'], 'guide' => $g !== null,
                ];
            }
        }
        $this->cache->set($key, $rows, 600);
        return $rows;
    }

    /**
     * Guides and product pages matching every word of the query, best first.
     *
     * @return list<array{kind: string, name: string, group: string, url: string, snippet: string, guide: bool, score: int}>
     */
    public function search(string $q, int $limit = 60): array
    {
        $words = array_values(array_filter(preg_split('/\s+/', mb_strtolower(trim($q))) ?: [], static fn (string $w): bool => mb_strlen($w) >= 2));
        if ($words === []) {
            return [];
        }
        $out = [];
        foreach ($this->index() as $row) {
            $title = mb_strtolower($row['name']);
            $head = mb_strtolower(implode(' ', $row['headings']));
            $tag = mb_strtolower($row['tagline'] . ' ' . $row['group'] . ' ' . $row['slug']);
            $body = mb_strtolower($row['text']);
            $score = 0;
            foreach ($words as $w) {
                $s = 0;
                if ($title === $w) {
                    $s += 100;
                } elseif (str_contains($title, $w)) {
                    $s += 60;
                }
                if (str_contains($head, $w)) {
                    $s += 25;
                }
                if (str_contains($tag, $w)) {
                    $s += 15;
                }
                $n = substr_count($body, $w);
                $s += min(20, $n * 2);
                if ($s === 0) {
                    continue 2;
                }
                $score += $s;
            }
            $out[] = ['kind' => $row['kind'], 'name' => $row['name'], 'group' => $row['group'], 'url' => $row['url'], 'snippet' => self::snippet($row['text'] !== '' ? $row['text'] : $row['tagline'], $words[0]), 'guide' => $row['guide'], 'score' => $score];
        }
        usort($out, static fn (array $a, array $b): int => $b['score'] <=> $a['score'] ?: strcmp($a['name'], $b['name']));
        return array_slice($out, 0, $limit);
    }

    private static function snippet(string $text, string $word): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
        $at = mb_stripos($text, $word);
        if ($at === false || mb_strlen($text) <= 180) {
            return mb_substr($text, 0, 180) . (mb_strlen($text) > 180 ? '…' : '');
        }
        $from = max(0, $at - 60);
        return ($from > 0 ? '…' : '') . mb_substr($text, $from, 180) . '…';
    }
}
