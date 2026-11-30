<?php

declare(strict_types=1);

namespace NimVor\Services;

/**
 * Process-manager profiles of one website's PHP-FPM pool: low traffic (on demand), balanced (dynamic) and high traffic
 * (static). The number of processes comes from what the website may use: its fair share of the server's PHP process
 * ceiling (the PHP version's `process.max`, or the Standard profile's share of memory when none is set), the account's
 * memory limit where its plan has one, and the size of a PHP worker. Pure arithmetic over what the agent measured.
 */
final class SitePhpProfiles
{
    public const NAMES = ['low', 'balanced', 'high'];
    private const MAX_CHILDREN = 200;
    /** Share of the account's memory limit the PHP workers may use; the rest is left for cron jobs, SSH and the like. */
    private const ACCOUNT_SHARE = 0.8;

    /**
     * @param array<string, mixed> $server the agent's `detected` block of the website's PHP version
     * @param int $processMax the version's saved `process.max` (0: none)
     * @param int $accountMemoryMb the account's plan memory limit (0: none)
     * @return array<string, mixed>
     */
    public static function describe(array $server, int $processMax, int $accountMemoryMb): array
    {
        $mem = max(0, (int) ($server['memory_mb'] ?? 0));
        $cores = max(1, (int) ($server['cores'] ?? 1));
        $pools = max(1, (int) ($server['pools'] ?? 1));
        $avg = max(0, (int) ($server['avg_worker_mb'] ?? 0));
        $worker = $avg > 0 ? $avg : PhpFpmProfiles::DEFAULT_WORKER_MB;

        $ceiling = $processMax > 0 ? $processMax : ($mem > 0 ? (int) floor($mem * 0.35 / $worker) : 0);
        $byServer = $ceiling > 0 ? max(2, intdiv($ceiling, $pools)) : self::MAX_CHILDREN;
        $byAccount = $accountMemoryMb > 0 ? max(2, (int) floor($accountMemoryMb * self::ACCOUNT_SHARE / $worker)) : self::MAX_CHILDREN;
        $budget = max(2, min($byServer, $byAccount, self::MAX_CHILDREN));

        $start = max(1, (int) ceil($budget * 0.25));
        $min = min($start, max(1, (int) ceil($budget * 0.15)));
        $maxSpare = min($budget, max($start, (int) ceil($budget * 0.5)));
        return [
            'known' => $mem > 0, 'worker_mb' => $worker, 'worker_measured' => $avg > 0, 'budget' => $budget,
            'limited_by' => $byAccount < $byServer ? 'account' : ($ceiling > 0 ? 'server' : 'none'),
            'account_memory_mb' => $accountMemoryMb, 'server_ceiling' => $ceiling, 'pools' => $pools,
            'profiles' => [
                'low' => ['name' => 'low', 'label' => 'Low traffic', 'for' => 'Quiet sites and many sites on one server: processes start when requests come and stop when idle, so a site that is not visited uses almost no memory.',
                    'settings' => ['pm' => 'ondemand', 'max_children' => $budget, 'idle_timeout_seconds' => 10, 'max_requests' => 500, 'start_servers' => 0, 'min_spare_servers' => 0, 'max_spare_servers' => 0]],
                'balanced' => ['name' => 'balanced', 'label' => 'Balanced', 'for' => 'Sites with steady visitors: a few processes stay ready, so a request never waits for one to start.',
                    'settings' => ['pm' => 'dynamic', 'max_children' => $budget, 'idle_timeout_seconds' => 10, 'max_requests' => 500, 'start_servers' => $start, 'min_spare_servers' => $min, 'max_spare_servers' => $maxSpare]],
                'high' => ['name' => 'high', 'label' => 'High traffic', 'for' => 'Busy sites: a fixed set of processes always runs (fastest, and the memory is always in use), at most six per CPU core.',
                    'settings' => ['pm' => 'static', 'max_children' => max(2, min($budget, $cores * 6)), 'idle_timeout_seconds' => 10, 'max_requests' => 1000, 'start_servers' => 0, 'min_spare_servers' => 0, 'max_spare_servers' => 0]],
            ],
        ];
    }

    /** Which profile the website's saved settings are ("custom" when none matches). @param array<string, mixed> $php @param array<string, mixed> $described */
    public static function current(array $php, array $described): string
    {
        $keys = ['pm', 'max_children', 'start_servers', 'min_spare_servers', 'max_spare_servers', 'idle_timeout_seconds', 'max_requests'];
        // A website that never saved these has the panel's defaults.
        $defaults = ['pm' => 'ondemand', 'max_children' => 5, 'start_servers' => 0, 'min_spare_servers' => 0, 'max_spare_servers' => 0, 'idle_timeout_seconds' => 10, 'max_requests' => 500];
        foreach ($described['profiles'] as $name => $p) {
            $same = true;
            foreach ($keys as $k) {
                $same = $same && (string) ($php[$k] ?? $defaults[$k]) === (string) $p['settings'][$k];
            }
            if ($same) {
                return (string) $name;
            }
        }
        return 'custom';
    }
}
