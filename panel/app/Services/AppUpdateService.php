<?php

declare(strict_types=1);

namespace NimVor\Services;

use Closure;

/**
 * Is a newer release of an installed application out? Only for the applications that publish their newest version in a public feed
 * (WordPress's own version check, and the GitHub releases of the programs the installer runs as services). The answer is kept in a
 * small file, refreshed by the scheduler every twelve hours, so pages never wait for the network. It only tells: nothing is changed, and an
 * application with no feed, or an installation whose version is not known, is never called up to date or out of date.
 */
final class AppUpdateService
{
    public const MAX_AGE = 43200;

    /** slug => feed. "wp" is WordPress's version check; "owner/repo" is that GitHub project's latest release. */
    public const SOURCES = [
        'wordpress' => 'wp',
        'gitea' => 'go-gitea/gitea',
        'clickhouse' => 'ClickHouse/ClickHouse',
        'cloudreve' => 'cloudreve/Cloudreve',
        'gopeed' => 'GopeedLab/gopeed',
        // Container catalog applications. Database servers are left out: their long-term release is a choice, not "the newest".
        'bookstack' => 'BookStackApp/BookStack',
        'nextcloud' => 'nextcloud/server',
        'ghost' => 'TryGhost/Ghost',
        'n8n' => 'n8n-io/n8n',
        'uptime-kuma' => 'louislam/uptime-kuma',
        'grafana' => 'grafana/grafana',
        'prometheus' => 'prometheus/prometheus',
        'jellyfin' => 'jellyfin/jellyfin',
        'vaultwarden' => 'dani-garcia/vaultwarden',
        'node-red' => 'node-red/node-red',
        'metabase' => 'metabase/metabase',
        'wikijs' => 'requarks/wiki',
        'paperless-ngx' => 'paperless-ngx/paperless-ngx',
        'adminer' => 'vrana/adminer',
        'matomo' => 'matomo-org/matomo',
        'joomla' => 'joomla/joomla-cms',
    ];

    /** @var Closure(string): array{0: int, 1: ?string} */
    private Closure $fetch;

    /** @param (Closure(string): array{0: int, 1: ?string})|null $fetch returns [HTTP status, body] */
    public function __construct(private readonly string $file, ?Closure $fetch = null)
    {
        $this->fetch = $fetch ?? static function (string $url): array {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_USERAGENT => 'NimVor application update check', CURLOPT_HTTPHEADER => ['Accept: application/json']]);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            return [$code, is_string($body) ? $body : null];
        };
    }

    /** @return array{checked_at: int, versions: array<string, string>} */
    public function cached(): array
    {
        $d = is_file($this->file) ? json_decode((string) @file_get_contents($this->file), true) : null;
        return is_array($d) ? ['checked_at' => (int) ($d['checked_at'] ?? 0), 'versions' => array_map('strval', (array) ($d['versions'] ?? []))] : ['checked_at' => 0, 'versions' => []];
    }

    public function due(): bool
    {
        return $this->cached()['checked_at'] < time() - self::MAX_AGE;
    }

    /** Asks each feed; one that does not answer keeps its previous value. @return array<string, string> slug => newest version */
    public function refresh(): array
    {
        $versions = $this->cached()['versions'];
        foreach (self::SOURCES as $slug => $src) {
            $v = $src === 'wp' ? $this->wordpress() : $this->github($src);
            if ($v !== null) {
                $versions[$slug] = $v;
            }
        }
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        @file_put_contents($this->file, json_encode(['checked_at' => time(), 'versions' => $versions], JSON_THROW_ON_ERROR), LOCK_EX);
        return $versions;
    }

    /** The newest version when it is newer than the installed one; null when it is not, or either is unknown. */
    public function newer(string $slug, string $installed): ?string
    {
        $latest = $this->cached()['versions'][$slug] ?? null;
        $have = self::normalize($installed);
        if ($latest === null || $have === null) {
            return null;
        }
        return version_compare($latest, $have, '>') ? $latest : null;
    }

    /**
     * The newest release when it is ahead of an image tag. A tag such as "6" or "11.8-alpine" already covers every release under
     * its number, so the release is compared only as far as the tag goes.
     */
    public function newerThanTag(string $slug, string $tag): ?string
    {
        $latest = $this->cached()['versions'][$slug] ?? null;
        if ($latest === null || preg_match('/\d+(?:\.\d+)*/', $tag, $m) !== 1) {
            return null;
        }
        $parts = substr_count($m[0], '.') + 1;
        return version_compare(implode('.', array_slice(explode('.', $latest), 0, $parts)), $m[0], '>') ? $latest : null;
    }

    /** The first dotted number in a version text ("v6.5.2", "WordPress 6.5.2", "24.8.4.13-lts"), or null. */
    public static function normalize(string $v): ?string
    {
        return preg_match('/\d+(?:\.\d+)+/', $v, $m) === 1 ? $m[0] : null;
    }

    private function wordpress(): ?string
    {
        [$code, $body] = ($this->fetch)('https://api.wordpress.org/core/version-check/1.7/');
        $d = $code === 200 && $body !== null ? json_decode($body, true) : null;
        $offer = is_array($d) ? (array) (($d['offers'] ?? [])[0] ?? []) : [];
        return self::normalize((string) ($offer['current'] ?? $offer['version'] ?? ''));
    }

    private function github(string $repo): ?string
    {
        if (preg_match('#^[A-Za-z0-9_.-]{1,100}/[A-Za-z0-9_.-]{1,100}$#', $repo) !== 1) {
            return null;
        }
        [$code, $body] = ($this->fetch)('https://api.github.com/repos/' . $repo . '/releases/latest');
        $d = $code === 200 && $body !== null ? json_decode($body, true) : null;
        return is_array($d) && empty($d['prerelease']) && empty($d['draft']) ? self::normalize((string) ($d['tag_name'] ?? '')) : null;
    }
}
