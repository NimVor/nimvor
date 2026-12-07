<?php

declare(strict_types=1);

namespace NimVorSite\Services;

use NimVorSite\Cache\Cache;
use NimVorSite\Repositories\Installs;
use NimVorSite\Repositories\Telemetry;

/**
 * The public usage numbers, cached for ten minutes. Two sources are added: the anonymous reports older installers sent
 * (`installs`), and the installations that opted in to telemetry (registered, heard from lately). No installer sends the old report any
 * more, so without the second source a new installation would never change these numbers.
 */
final class Stats
{
    /** Telemetry names the processor the way the system does; the old reports used the packaging names. */
    private const ARCH = ['x86_64' => 'amd64', 'aarch64' => 'arm64'];

    public function __construct(private readonly Installs $installs, private readonly Telemetry $telemetry, private readonly Cache $cache)
    {
    }

    /** @return array{totals: array{total: int, active_30: int, new_30: int, latest: ?string}, versions: array<string, int>, systems: array<string, int>, arch: array<string, int>, months: array<string, int>} */
    public function public(): array
    {
        $c = $this->cache->get('stats:public');
        if (is_array($c)) {
            return $c;
        }
        $old = $this->installs->totals();
        $tel = $this->telemetry->publicTotals();
        // When the last report of either source came in.
        $latest = max((string) $old['latest'], (string) $tel['latest']);
        $latest = $latest === '' ? null : $latest;
        $months = $this->installs->perMonth(12);
        foreach ($this->telemetry->registrationsPerMonth(12) as $m => $n) {
            $months[$m] = ($months[$m] ?? 0) + $n;
        }
        $s = [
            'totals' => ['total' => $old['total'] + $tel['total'], 'active_30' => $old['active_30'] + $tel['active_30'], 'new_30' => $old['new_30'] + $tel['new_30'], 'latest' => $latest],
            'versions' => self::merge($this->installs->breakdown('version'), $this->telemetry->breakdown('version', 400)),
            'systems' => self::merge($this->installs->breakdown('os'), $this->telemetry->breakdown('os', 400)),
            'arch' => self::merge($this->installs->breakdown('arch'), $this->telemetry->breakdown('arch', 400), self::ARCH),
            'months' => $months,
        ];
        $this->cache->set('stats:public', $s, 600);
        return $s;
    }

    /**
     * Adds two value => count lists, most first, at most 12 as before.
     *
     * @param array<string, int> $a
     * @param array<string, int> $b
     * @param array<string, string> $rename names of the second list to the first list's names
     * @return array<string, int>
     */
    private static function merge(array $a, array $b, array $rename = []): array
    {
        foreach ($b as $k => $n) {
            $k = $rename[(string) $k] ?? (string) $k;
            $a[$k] = ($a[$k] ?? 0) + $n;
        }
        uksort($a, static fn (string $x, string $y): int => [$a[$y], $y] <=> [$a[$x], $x]);
        return array_slice($a, 0, 12, true);
    }

    /** A count worth showing on the home page, or null while it would only say "0". */
    public function headline(): ?int
    {
        $t = $this->public()['totals']['total'];
        return $t > 0 ? $t : null;
    }
}
