<?php

declare(strict_types=1);

namespace NimVor\Services;

/**
 * Server-wide PHP-FPM profiles (Small, Standard, High) worked out from what the server has: its memory and what one
 * PHP worker of the version actually uses. The one setting that matters for stability is the ceiling on all workers of
 * all pools together (`process.max`): it keeps a traffic spike from pushing the server into swap or the OOM killer.
 * The other settings only decide how quickly PHP-FPM recovers from crashing workers and how it logs.
 *
 * Pure functions: the agent measures (`php.fpm_get` → `detected`), this class only does the arithmetic, so it can be
 * tested without a server.
 */
final class PhpFpmProfiles
{
    public const NAMES = ['small', 'standard', 'high'];

    /** What a worker is assumed to use when none of this version is running, in MB (a typical WordPress-class request). */
    public const DEFAULT_WORKER_MB = 50;

    /** Memory share PHP workers may take, the restart/timeout/log settings and who the profile is for. */
    private const PROFILES = [
        'small' => ['label' => 'Small', 'share' => 0.15, 'threshold' => 5, 'interval' => 60, 'timeout' => 10, 'log' => 'notice', 'for' => 'Small servers (under 2 GB of memory) that also run a database and mail: PHP gets a modest share so the rest keeps working.'],
        'standard' => ['label' => 'Standard', 'share' => 0.35, 'threshold' => 10, 'interval' => 60, 'timeout' => 10, 'log' => 'notice', 'for' => 'Most servers: a web server with PHP sites, a database and a little mail.'],
        'high' => ['label' => 'High', 'share' => 0.55, 'threshold' => 10, 'interval' => 60, 'timeout' => 30, 'log' => 'warning', 'for' => 'Larger or dedicated servers (16 GB or more) where PHP is the main load; slow shutdowns of busy workers get 30 seconds.'],
    ];

    /** @param array<string, mixed> $detected the agent's `detected` block @return array<string, mixed> */
    public static function describe(array $detected): array
    {
        $mem = max(0, (int) ($detected['memory_mb'] ?? 0));
        $avg = max(0, (int) ($detected['avg_worker_mb'] ?? 0));
        $measured = $avg > 0;
        $worker = $measured ? $avg : self::DEFAULT_WORKER_MB;
        $profiles = [];
        foreach (self::PROFILES as $name => $p) {
            $profiles[$name] = [
                'name' => $name, 'label' => $p['label'], 'for' => $p['for'],
                'settings' => self::settings($name, $mem, $worker),
                'workers' => $mem > 0 ? self::cap($mem, $p['share'], $worker) : 0,
            ];
        }
        return [
            'memory_mb' => $mem, 'cores' => max(0, (int) ($detected['cores'] ?? 0)), 'pools' => max(0, (int) ($detected['pools'] ?? 0)),
            'workers' => max(0, (int) ($detected['workers'] ?? 0)), 'worker_mb' => $worker, 'worker_measured' => $measured,
            'largest_worker_mb' => max(0, (int) ($detected['largest_worker_mb'] ?? 0)),
            'recommended' => self::recommend($mem), 'profiles' => $profiles,
        ];
    }

    /** The profile that suits the server's memory (small under 2 GB, high from 16 GB). */
    public static function recommend(int $memoryMb): string
    {
        return $memoryMb > 0 && $memoryMb < 2048 ? 'small' : ($memoryMb >= 16384 ? 'high' : 'standard');
    }

    /** @return array{emergency_restart_threshold: int, emergency_restart_interval_seconds: int, process_control_timeout_seconds: int, process_max: int, log_level: string} */
    public static function settings(string $name, int $memoryMb, int $workerMb): array
    {
        $p = self::PROFILES[$name] ?? self::PROFILES['standard'];
        return [
            'emergency_restart_threshold' => $p['threshold'], 'emergency_restart_interval_seconds' => $p['interval'],
            'process_control_timeout_seconds' => $p['timeout'], 'process_max' => $memoryMb > 0 ? self::cap($memoryMb, $p['share'], max(1, $workerMb)) : 0,
            'log_level' => $p['log'],
        ];
    }

    /**
     * Which profile the saved settings are: a profile when every value equals it, "default" when nothing is set,
     * otherwise "custom". @param array<string, mixed> $current @param array<string, mixed> $described
     */
    public static function current(array $current, array $described): string
    {
        $keys = ['emergency_restart_threshold', 'emergency_restart_interval_seconds', 'process_control_timeout_seconds', 'process_max'];
        $set = array_filter(array_map(static fn (string $k): int => (int) ($current[$k] ?? 0), $keys)) !== [] || (string) ($current['log_level'] ?? '') !== '';
        if (!$set) {
            return 'default';
        }
        foreach ($described['profiles'] as $name => $p) {
            $same = (string) ($current['log_level'] ?? '') === $p['settings']['log_level'];
            foreach ($keys as $k) {
                $same = $same && (int) ($current[$k] ?? 0) === (int) $p['settings'][$k];
            }
            if ($same) {
                return (string) $name;
            }
        }
        return 'custom';
    }

    /** Workers the share of memory holds, never fewer than 8 or more than 2000. */
    private static function cap(int $memoryMb, float $share, int $workerMb): int
    {
        return max(8, min(2000, (int) floor($memoryMb * $share / max(1, $workerMb))));
    }
}
