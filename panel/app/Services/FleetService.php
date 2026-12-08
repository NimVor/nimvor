<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Agent\AgentClient;
use NimVor\Database\Connection;

/**
 * The fleet overview: every server NimVor manages on one page. It reads what the scheduler already records for each server every
 * pass (the status check of a remote server, a metrics sample, the alerts), so showing the page asks no server anything and is fast
 * even when one of them is down. "Check all now" asks every remote server for its health and updates the status shown.
 */
final class FleetService
{
    /** A server whose last metrics sample is older than this (seconds) is shown as not reporting. */
    public const STALE_AFTER = 600;
    /** Points in the CPU history shown for each server (one per hour, the last day). */
    public const HISTORY_HOURS = 24;

    public function __construct(
        private readonly Connection $db,
        private readonly ServerService $servers,
        private readonly AgentClient $agent,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * @return array{servers: list<array<string, mixed>>, totals: array<string, mixed>, alerts: list<array<string, mixed>>}
     */
    public function overview(?int $now = null): array
    {
        $now ??= time();
        $latest = [];
        foreach ($this->db->fetchAll('SELECT m.* FROM metric_samples m JOIN (SELECT server_id, MAX(taken_at) AS t FROM metric_samples GROUP BY server_id) x ON x.server_id = m.server_id AND x.t = m.taken_at') as $r) {
            $latest[(int) $r['server_id']] = $r;
        }
        $alerts = [];
        foreach ($this->db->fetchAll('SELECT server_id, severity, COUNT(*) AS n FROM alerts WHERE resolved_at IS NULL GROUP BY server_id, severity') as $r) {
            $alerts[(int) $r['server_id']][(string) $r['severity']] = (int) $r['n'];
        }
        $history = [];
        $since = $now - self::HISTORY_HOURS * 3600;
        foreach ($this->db->fetchAll('SELECT server_id, taken_at / 3600 AS h, AVG(cpu) AS cpu FROM metric_samples WHERE taken_at >= ? GROUP BY server_id, taken_at / 3600 ORDER BY h', [$since]) as $r) {
            $history[(int) $r['server_id']][(int) $r['h']] = round((float) $r['cpu'], 1);
        }
        $firstHour = intdiv($since, 3600);
        $rows = [];
        $totals = ['servers' => 0, 'online' => 0, 'attention' => 0, 'websites' => 0, 'critical' => 0, 'warning' => 0, 'cpu' => null, 'mem' => null];
        $cpu = $mem = [];
        foreach ($this->servers->all() as $s) {
            $id = (int) $s['id'];
            $m = $latest[$id] ?? null;
            $age = $m !== null ? max(0, $now - (int) $m['taken_at']) : null;
            $fresh = $age !== null && $age <= self::STALE_AFTER;
            $online = $s['kind'] === 'local' || $s['status'] === 'online' || $s['status'] === 'version_mismatch';
            $series = [];
            for ($h = $firstHour; $h <= intdiv($now, 3600); $h++) {
                $series[] = $history[$id][$h] ?? null;
            }
            $crit = (int) ($alerts[$id]['critical'] ?? 0);
            $warn = (int) ($alerts[$id]['warning'] ?? 0) + (int) ($alerts[$id]['info'] ?? 0);
            $problems = [];
            if (!$online) {
                $problems[] = 'The agent does not answer (' . ($s['last_error'] !== '' ? $s['last_error'] : (string) $s['status']) . ').';
            } elseif ($s['status'] === 'version_mismatch') {
                $problems[] = (string) $s['last_error'];
            }
            if ($online && !$fresh) {
                $problems[] = $m === null ? 'No metrics recorded yet: is the scheduler running?' : 'No metrics for ' . intdiv((int) $age, 60) . ' minutes.';
            }
            if ($crit > 0) {
                $problems[] = $crit . ' critical alert(s).';
            }
            $rows[] = [
                'id' => $id, 'name' => (string) $s['name'], 'kind' => (string) $s['kind'], 'url' => (string) $s['url'], 'status' => (string) $s['status'],
                'online' => $online, 'agent_version' => (string) $s['agent_version'], 'last_seen_at' => $s['last_seen_at'], 'websites' => (int) $s['websites'],
                'fresh' => $fresh, 'age' => $age,
                'cpu' => $m !== null ? (float) $m['cpu'] : null, 'mem' => $m !== null ? (float) $m['mem'] : null, 'disk' => $m !== null ? (float) $m['disk'] : null,
                'swap' => $m !== null && $m['swap'] !== null ? (float) $m['swap'] : null,
                'load1' => $m !== null ? (float) $m['load1'] : null, 'rx_bps' => $m !== null ? (float) $m['rx_bps'] : null, 'tx_bps' => $m !== null ? (float) $m['tx_bps'] : null,
                'svc_up' => $m['svc_up'] ?? null, 'svc_total' => $m['svc_total'] ?? null,
                'critical' => $crit, 'warning' => $warn, 'history' => $series, 'problems' => $problems,
            ];
            $totals['servers']++;
            $totals['online'] += $online ? 1 : 0;
            $totals['attention'] += $problems !== [] ? 1 : 0;
            $totals['websites'] += (int) $s['websites'];
            $totals['critical'] += $crit;
            $totals['warning'] += $warn;
            if ($online && $fresh && $m !== null) {
                $cpu[] = (float) $m['cpu'];
                $mem[] = (float) $m['mem'];
            }
        }
        $totals['cpu'] = $cpu === [] ? null : round(array_sum($cpu) / count($cpu), 1);
        $totals['mem'] = $mem === [] ? null : round(array_sum($mem) / count($mem), 1);
        $open = $this->db->fetchAll("SELECT a.id, a.server_id, s.name AS server, a.rule, a.subject, a.severity, a.message, a.first_seen FROM alerts a JOIN servers s ON s.id = a.server_id WHERE a.resolved_at IS NULL ORDER BY CASE a.severity WHEN 'critical' THEN 0 WHEN 'warning' THEN 1 ELSE 2 END, a.first_seen DESC LIMIT 15");
        return ['servers' => $rows, 'totals' => $totals, 'alerts' => $open];
    }

    /**
     * Asks every remote server for its health now and records the answer. The local server is not asked (it is this machine).
     *
     * @return array{checked: int, failed: list<string>}
     */
    public function checkAll(): array
    {
        $checked = 0;
        $failed = [];
        foreach ($this->servers->all() as $s) {
            if ($s['kind'] !== 'remote') {
                continue;
            }
            $checked++;
            if (!$this->servers->check((int) $s['id'], $this->agent)) {
                $failed[] = (string) $s['name'];
            }
        }
        $this->audit->record('server.check_all', 'server', 'fleet', $failed === [] ? AuditLogger::SUCCESS : AuditLogger::FAILURE, ['checked' => $checked, 'failed' => $failed]);
        return ['checked' => $checked, 'failed' => $failed];
    }

    /** The points of a history as an SVG polyline's "x,y" list inside a width × height box (nulls break the line: gaps are skipped). @param list<float|null> $series */
    public static function sparkline(array $series, int $width = 120, int $height = 28): string
    {
        $n = count($series);
        if ($n < 2) {
            return '';
        }
        $pts = [];
        foreach ($series as $i => $v) {
            if ($v === null) {
                continue;
            }
            $x = round($i * ($width - 2) / ($n - 1) + 1, 1);
            $y = round($height - 1 - max(0.0, min(100.0, $v)) / 100 * ($height - 2), 1);
            $pts[] = $x . ',' . $y;
        }
        return count($pts) < 2 ? '' : implode(' ', $pts);
    }
}
