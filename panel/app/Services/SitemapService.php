<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Database\Connection;
use NimVor\Support\UserFacingException;
use NimVor\Support\ValidationException;

/**
 * A website's sitemap.xml, by hand ("Generate now") or on a schedule (daily or weekly, from `bin/nimvor schedule:run`).
 * The agent builds it from the website's files, so no request reaches the web server: a traffic limit, a country rule, the
 * firewall or a login cannot block it, and it costs the website's visitors nothing. An existing sitemap.xml that NimVor did
 * not write is kept unless the customer chose to replace it.
 */
final class SitemapService
{
    public const FREQUENCIES = ['daily' => ['Every day', 86400], 'weekly' => ['Every week', 604800]];
    public const MAX_LIST = 200;

    public function __construct(
        private readonly Connection $db,
        private readonly AgentClient $agent,
        private readonly ServerContext $server,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * @return array{auto: bool, frequency: string, include_php: bool, update_robots: bool, replace_foreign: bool, exclude: string, extra: string, last_run_at: ?string, last_status: string, last_message: string, last_urls: int, last_files: list<string>}
     */
    public function settings(int $websiteId): array
    {
        $r = $this->db->fetch('SELECT * FROM website_sitemaps WHERE website_id = ?', [$websiteId]) ?? [];
        return [
            'auto' => (int) ($r['auto'] ?? 0) === 1,
            'frequency' => isset(self::FREQUENCIES[(string) ($r['frequency'] ?? '')]) ? (string) $r['frequency'] : 'daily',
            'include_php' => (int) ($r['include_php'] ?? 0) === 1,
            'update_robots' => (int) ($r['update_robots'] ?? 1) === 1,
            'replace_foreign' => (int) ($r['replace_foreign'] ?? 0) === 1,
            'exclude' => (string) ($r['exclude'] ?? ''),
            'extra' => (string) ($r['extra'] ?? ''),
            'last_run_at' => isset($r['last_run_at']) ? (string) $r['last_run_at'] : null,
            'last_status' => (string) ($r['last_status'] ?? ''),
            'last_message' => (string) ($r['last_message'] ?? ''),
            'last_urls' => (int) ($r['last_urls'] ?? 0),
            'last_files' => array_values(array_filter(explode(',', (string) ($r['last_files'] ?? '')))),
        ];
    }

    /**
     * Saves the choices (not a generation).
     *
     * @param array<string, mixed> $site
     * @param array<string, mixed> $in
     */
    public function save(array $site, array $in): void
    {
        $errors = [];
        $freq = (string) ($in['frequency'] ?? 'daily');
        if (!isset(self::FREQUENCIES[$freq])) {
            $errors['frequency'] = 'Choose every day or every week.';
        }
        $exclude = $this->lines((string) ($in['exclude'] ?? ''), $errors, 'exclude');
        $extra = $this->lines((string) ($in['extra'] ?? ''), $errors, 'extra');
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $this->db->run(
            'INSERT INTO website_sitemaps (website_id, auto, frequency, include_php, update_robots, replace_foreign, exclude, extra) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(website_id) DO UPDATE SET auto = excluded.auto, frequency = excluded.frequency, include_php = excluded.include_php, update_robots = excluded.update_robots,
             replace_foreign = excluded.replace_foreign, exclude = excluded.exclude, extra = excluded.extra',
            [(int) $site['id'], !empty($in['auto']) ? 1 : 0, $freq, !empty($in['include_php']) ? 1 : 0, !empty($in['update_robots']) ? 1 : 0, !empty($in['replace_foreign']) ? 1 : 0, implode("\n", $exclude), implode("\n", $extra)]
        );
        $this->audit->record('sitemap.settings', 'website', (string) $site['id'], AuditLogger::SUCCESS, ['domain' => $site['domain'], 'auto' => !empty($in['auto']), 'frequency' => $freq]);
    }

    /**
     * @param array<string, string> $errors
     * @return list<string> addresses that start with /, one per line, without spaces or quotes
     */
    private function lines(string $text, array &$errors, string $field): array
    {
        $out = [];
        foreach (preg_split('/\R/', $text) ?: [] as $l) {
            $l = trim($l);
            if ($l === '') {
                continue;
            }
            if ($l[0] !== '/') {
                $l = '/' . $l;
            }
            if (strlen($l) > 300 || preg_match('#[\s<>"\'\\\\\x00-\x1f]#', $l) || str_contains($l, '..')) {
                $errors[$field] = 'Use addresses that start with / and have no spaces, for example /private/ or /shop/offers.';
                return [];
            }
            $out[$l] = true;
        }
        if (count($out) > self::MAX_LIST) {
            $errors[$field] = 'At most ' . self::MAX_LIST . ' lines.';
            return [];
        }
        return array_keys($out);
    }

    /**
     * Builds the sitemap now. $by is the person who asked (null for the schedule).
     *
     * @param array<string, mixed> $site
     * @return array{urls: int, files: list<string>, skipped: int, robots: string}
     */
    public function generate(array $site, bool $manual = true): array
    {
        $s = $this->settings((int) $site['id']);
        $docroot = trim((string) ($site['document_root'] ?? ''));
        $root = trim((string) ($site['root'] ?? ''));
        $rel = $root !== '' && str_starts_with($docroot, rtrim($root, '/') . '/') ? substr($docroot, strlen(rtrim($root, '/')) + 1) : 'public_html';
        $params = [
            'domain' => (string) $site['domain'],
            'root' => $rel,
            'base_url' => (!empty($site['https']) ? 'https://' : 'http://') . $site['domain'],
            'include_php' => $s['include_php'],
            'update_robots' => $s['update_robots'],
            'overwrite' => $s['replace_foreign'],
            'exclude' => $s['exclude'] === '' ? [] : explode("\n", $s['exclude']),
            'extra' => $s['extra'] === '' ? [] : explode("\n", $s['extra']),
        ];
        try {
            /** @var array<string, mixed> $r */
            $r = (array) $this->agent->call('files.sitemap', $params);
        } catch (AgentException $e) {
            $this->record((int) $site['id'], 'failed', $e->getMessage(), 0, []);
            $this->audit->record('sitemap.generate', 'website', (string) $site['id'], AuditLogger::FAILURE, ['domain' => $site['domain'], 'manual' => $manual, 'error' => $e->getMessage()]);
            throw new UserFacingException($e->getMessage());
        }
        $out = ['urls' => (int) ($r['urls'] ?? 0), 'files' => array_map('strval', (array) ($r['files'] ?? [])), 'skipped' => (int) ($r['skipped'] ?? 0), 'robots' => (string) ($r['robots'] ?? '')];
        $this->record((int) $site['id'], 'ok', sprintf('%d page(s) listed%s.', $out['urls'], $out['skipped'] > 0 ? ', ' . $out['skipped'] . ' left out (noindex, robots.txt or your list)' : ''), $out['urls'], $out['files']);
        $this->audit->record('sitemap.generate', 'website', (string) $site['id'], AuditLogger::SUCCESS, ['domain' => $site['domain'], 'manual' => $manual, 'urls' => $out['urls']]);
        return $out;
    }

    /** @param list<string> $files */
    private function record(int $id, string $status, string $message, int $urls, array $files): void
    {
        $this->db->run(
            "INSERT INTO website_sitemaps (website_id, last_run_at, last_status, last_message, last_urls, last_files) VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT(website_id) DO UPDATE SET last_run_at = excluded.last_run_at, last_status = excluded.last_status, last_message = excluded.last_message, last_urls = excluded.last_urls, last_files = excluded.last_files",
            [$id, gmdate('c'), $status, mb_substr($message, 0, 400), $urls, implode(',', $files)]
        );
    }

    /**
     * The scheduled generations that are due (called on every scheduler pass). A failed website never stops the others.
     *
     * @param array<string, mixed> $site
     */
    public static function isDue(array $row, int $now): bool
    {
        if ((int) ($row['auto'] ?? 0) !== 1) {
            return false;
        }
        $every = self::FREQUENCIES[(string) ($row['frequency'] ?? 'daily')][1] ?? 86400;
        $last = isset($row['last_run_at']) && $row['last_run_at'] !== null ? strtotime((string) $row['last_run_at']) : false;
        return $last === false || $now - $last >= $every;
    }

    /** @return list<string> */
    public function run(?int $now = null): array
    {
        $now ??= time();
        $log = [];
        $rows = $this->db->fetchAll(
            'SELECT w.*, s.auto, s.frequency, s.last_run_at FROM websites w JOIN website_sitemaps s ON s.website_id = w.id WHERE w.server_id = ? AND s.auto = 1 ORDER BY w.id',
            [$this->server->id()]
        );
        foreach ($rows as $w) {
            if (!self::isDue($w, $now) || empty($w['enabled'])) {
                continue;
            }
            // Hydrate the few fields generate() needs the way the repository does (https flag is stored as 0/1).
            $w['https'] = (int) ($w['https'] ?? 0) === 1;
            try {
                $r = $this->generate($w, false);
                $log[] = sprintf('Sitemap of %s: %d page(s).', $w['domain'], $r['urls']);
            } catch (\Throwable $e) {
                $log[] = sprintf('Sitemap of %s not generated: %s', $w['domain'], $e->getMessage());
            }
        }
        return $log;
    }
}
