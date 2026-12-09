<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;

/**
 * What the installer's details window shows about an application: the curated facts (who makes it, its website, licence, first release,
 * features), its tile and screenshots (files in public/assets/img/apps), and what installing it needs, as the agent's manifest says (the
 * PHP extensions, any PHP version bounds, the free disk space). A fact nobody recorded is left out, never guessed.
 */
final class AppInfoService
{
    /** Free space an installation needs when its manifest does not say (the agent's own default). */
    public const DEFAULT_DISK_MB = 300;

    /** @var array<string, array<string, mixed>>|null */
    private ?array $curated = null;
    /** @var array<string, array<string, mixed>>|null manifests by id, from the agent */
    private ?array $manifests = null;
    private readonly string $publicDir;
    private readonly string $infoFile;

    public function __construct(private readonly AgentClient $agent, private readonly AppShotsService $uploaded, ?string $publicDir = null, ?string $infoFile = null)
    {
        $this->publicDir = $publicDir ?? dirname(__DIR__, 2) . '/public';
        $this->infoFile = $infoFile ?? dirname(__DIR__, 2) . '/resources/apps/info.php';
    }

    /** @return array<string, mixed> author, site, license, since, features: only those recorded */
    public function curated(string $slug): array
    {
        $this->curated ??= is_file($this->infoFile) ? (array) require $this->infoFile : [];
        return (array) ($this->curated[$slug] ?? []);
    }

    /** The tile's path below public/ (for View::asset), or null when there is none. */
    public function logo(string $slug): ?string
    {
        return preg_match('/^[a-z0-9-]{1,60}$/', $slug) === 1 && is_file($this->publicDir . '/assets/img/apps/' . $slug . '.png') ? 'assets/img/apps/' . $slug . '.png' : null;
    }

    /**
     * Screenshots: the ones shipped in public/assets/img/apps/shots/<slug>/ (paths below public/, for View::asset), then the ones an
     * administrator uploaded (absolute paths of the panel's own route).
     *
     * @return list<string>
     */
    public function screenshots(string $slug): array
    {
        if (preg_match('/^[a-z0-9-]{1,60}$/', $slug) !== 1) {
            return [];
        }
        $files = glob($this->publicDir . '/assets/img/apps/shots/' . $slug . '/*.{jpg,jpeg,png,webp,gif}', GLOB_BRACE) ?: [];
        natsort($files);
        $out = array_map(static fn (string $f): string => 'assets/img/apps/shots/' . $slug . '/' . basename($f), array_values($files));
        foreach ($this->uploaded->list($slug) as $f) {
            $out[] = '/apps/shots/' . $slug . '/' . $f;
        }
        return $out;
    }

    /**
     * What installing needs, from the agent's manifest.
     *
     * @return array{php_min: string, php_max: string, extensions: list<string>, disk_mb: int, license: string}
     */
    public function requirements(string $slug): array
    {
        $out = ['php_min' => '', 'php_max' => '', 'extensions' => [], 'disk_mb' => self::DEFAULT_DISK_MB, 'license' => ''];
        if ($this->manifests === null) {
            $this->manifests = [];
            try {
                foreach ((array) ((array) $this->agent->call('apps.manifests'))['manifests'] ?? [] as $e) {
                    $m = (array) (((array) $e)['manifest'] ?? []);
                    if (isset($m['id'])) {
                        $this->manifests[(string) $m['id']] = $m;
                    }
                }
            } catch (AgentException) {
                // The details are shown without it.
            }
        }
        $m = $this->manifests[$slug] ?? $this->manifests['wp-' . $slug] ?? null;
        if ($m === null) {
            return $out;
        }
        $rt = (array) ($m['runtime'] ?? []);
        $out['php_min'] = (string) ($rt['min'] ?? '');
        $out['php_max'] = (string) ($rt['max'] ?? '');
        $out['extensions'] = array_values(array_map('strval', (array) ($rt['extensions'] ?? [])));
        $disk = (int) (((array) ($m['compat'] ?? []))['min_disk_mb'] ?? 0);
        $out['disk_mb'] = $disk > 0 ? $disk : self::DEFAULT_DISK_MB;
        $lic = (string) (((array) ($m['license'] ?? []))['spdx'] ?? '');
        $out['license'] = $lic === 'NOASSERTION' ? '' : $lic;
        return $out;
    }
}
