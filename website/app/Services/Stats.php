<?php

declare(strict_types=1);

namespace NimVorSite\Services;

use NimVorSite\Cache\Cache;
use NimVorSite\Repositories\Installs;
use NimVorSite\Repositories\Telemetry;

/**
 * The public usage numbers, cached for ten minutes. They are telemetry-confirmed installations and nothing else: an installation whose
 * administrator turned telemetry on and whose first heartbeat has arrived. A registration alone, and every server that never opted in,
 * is not in them (the website cannot know about those), so they are a lower bound and must be labelled so.
 * The reports older installers sent without asking are kept apart as `legacy`; they are not added to anything.
 */
final class Stats
{
    /** Telemetry names the processor the way the system does. */
    private const ARCH = ['x86_64' => 'amd64', 'aarch64' => 'arm64'];

    public function __construct(private readonly Installs $installs, private readonly Telemetry $telemetry, private readonly Cache $cache)
    {
    }

    /** @return array{totals: array{total: int, active_30: int, new_30: int, latest: ?string}, legacy: int, versions: array<string, int>, systems: array<string, int>, arch: array<string, int>, months: array<string, int>} */
    public function public(): array
    {
        $c = $this->cache->get('stats:public:v2');
        if (is_array($c)) {
            return $c;
        }
        $s = [
            'totals' => $this->telemetry->publicTotals(),
            'legacy' => $this->installs->totals()['total'],
            'versions' => $this->telemetry->breakdown('version', 400),
            'systems' => $this->telemetry->breakdown('os', 400),
            'arch' => self::rename($this->telemetry->breakdown('arch', 400), self::ARCH),
            'months' => $this->telemetry->confirmationsPerMonth(12),
        ];
        $this->cache->set('stats:public:v2', $s, 600);
        return $s;
    }

    /**
     * @param array<string, int> $a
     * @param array<string, string> $names
     * @return array<string, int>
     */
    private static function rename(array $a, array $names): array
    {
        $out = [];
        foreach ($a as $k => $n) {
            $k = $names[(string) $k] ?? (string) $k;
            $out[$k] = ($out[$k] ?? 0) + $n;
        }
        arsort($out);
        return array_slice($out, 0, 12, true);
    }

    /** The number of telemetry-confirmed installations worth showing on the home page, or null while it would only say "0". */
    public function headline(): ?int
    {
        $t = $this->public()['totals']['total'];
        return $t > 0 ? $t : null;
    }
}
