<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Database\Connection;
use NimVor\Hosting\Scope;

/**
 * What each website uses, recorded with the existing monitoring pass (no second collector).
 *
 * Sources (agent action sites.metrics): the PHP-FPM workers of the website's own pool (CPU time, memory, disk
 * bytes: sampled), the website's own access log (requests, status classes, bytes sent) and the cgroup v2 counters
 * of the website's limits account (exact, but per account: the websites of one account share a slice).
 * Nothing is estimated: what was not measured is NULL and charts show a gap.
 */
final class SiteResourceService
{
    /** Range => [seconds, source, bucket seconds]. Raw samples feed 1h and 24h; hourly roll-ups feed the rest. */
    public const RANGES = ['1h' => [3600, 'raw', 60], '4h' => [14400, 'raw', 300], '24h' => [86400, 'raw', 900], '7d' => [604800, 'hourly', 3600], '30d' => [2592000, 'hourly', 21600]];
    /** Ranking sort keys => SQL expression over the aggregated columns. */
    private const SORTS = [
        'cpu' => 'cpu', 'memory' => 'mem_max', 'io' => 'io_b', 'requests' => 'req', 'traffic' => 'bytes', 'errors' => 'errs', 'faults' => 'faults', 'response' => 'rt', 'database' => 'db_q',
    ];
    /** An account is "near" a limit from this share of it (a warning, not a fault). */
    private const NEAR = 0.9;
    /** Share of an interval (percent) in which some task waited for the disk before it is a warning. */
    private const IO_WAIT = 20;
    /** Events of one kind within this many seconds are one event. */
    private const EVENT_GAP = 900;
    /** A sample is a server-error burst when at least this many responses were 5xx and they were at least this share of the requests. */
    private const BURST_MIN = 10;
    private const BURST_RATIO = 0.25;
    /** PHP fatal errors in one sample that are worth telling the owner about. */
    private const FATAL_MIN = 3;

    public function __construct(
        private readonly Connection $db,
        private readonly AgentClient $agent,
        private readonly ServerContext $server,
        private readonly SettingsService $settings,
        private readonly ?NotificationService $notifications = null,
    ) {
    }

    // ---- collection (one call per monitoring pass) --------------------------------------------------------------

    /** @return list<string> log lines of the pass */
    public function collect(?int $now = null): array
    {
        if (!$this->settings->bool('resource_monitoring')) {
            return [];
        }
        $now ??= time();
        $sid = $this->server->id();
        $ids = [];
        $maxChildren = [];
        foreach ($this->db->fetchAll('SELECT id, domain, php_settings FROM websites WHERE server_id = ? AND enabled = 1', [$sid]) as $r) {
            $ids[(string) $r['domain']] = (int) $r['id'];
            $maxChildren[(int) $r['id']] = (int) (((array) json_decode((string) $r['php_settings'], true))['max_children'] ?? 0);
        }
        if ($ids === []) {
            return [];
        }
        try {
            $res = (array) $this->agent->call('sites.metrics', ['domains' => array_keys($ids)], 60);
        } catch (AgentException $e) {
            return ['website resources: not collected (' . $e->getMessage() . ')'];
        }
        $n = 0;
        $interval0 = (float) ($res['interval_seconds'] ?? 0);
        $dbUse = $this->dbUsage($sid, $now);
        // The websites the agent measured, then those only the database statistics know of.
        $entries = [];
        foreach ((array) ($res['sites'] ?? []) as $s) {
            $s = (array) $s;
            if (isset($ids[(string) ($s['domain'] ?? '')])) {
                $entries[$ids[(string) $s['domain']]] = $s;
            }
        }
        $domainOf = array_flip($ids);
        foreach ($dbUse as $wid => $_) {
            if (!isset($entries[$wid]) && isset($domainOf[$wid])) {
                $entries[$wid] = ['domain' => $domainOf[$wid]];
            }
        }
        $this->db->transaction(function () use ($res, $entries, $dbUse, $maxChildren, $now, $sid, &$n): void {
            $interval = (float) ($res['interval_seconds'] ?? 0);
            foreach ($entries as $wid => $s) {
                $php = isset($s['php']) ? (array) $s['php'] : null;
                $web = isset($s['web']) ? (array) $s['web'] : null;
                $dbu = $dbUse[$wid] ?? null;
                if ($php === null && $web === null && $dbu === null) {
                    continue; // nothing was measured for this website: no row, not a row of zeros
                }
                $rates = $interval > 0;
                $fpm = $php !== null && isset($php['fpm']) ? (array) $php['fpm'] : null;
                $rt = $web !== null && $rates && isset($web['timing']) ? (array) $web['timing'] : null;
                $delta = static fn (string $k): ?int => $fpm !== null && $rates && isset($fpm[$k]) ? (int) $fpm[$k] : null;
                $this->db->run(
                    'INSERT INTO site_metric_samples (server_id, website_id, taken_at, account, interval_s, workers, mem_bytes, cpu_s, read_b, write_b, exited, req, s2, s3, s4, s5, bytes_sent,
                                                      fpm_active, fpm_idle, fpm_total, fpm_queue, fpm_max_active, fpm_hits, fpm_slow, fpm_accepted, rt_n, rt_sum, rt_max, rt_slow1, rt_slow3,
                                                      db_cpu, db_busy, db_q, db_rows)
                     VALUES (:sid, :w, :t, :acct, :iv, :workers, :mem, :cpu, :rb, :wb, :ex, :req, :s2, :s3, :s4, :s5, :bytes,
                                                          :fa, :fi, :ft, :fq, :fm, :fh, :fs, :facc, :rtn, :rts, :rtm, :rt1, :rt3, :dcpu, :dbusy, :dq, :drows)',
                    [
                        'dcpu' => $dbu === null ? null : $dbu['cpu'], 'dbusy' => $dbu === null ? null : $dbu['busy'], 'dq' => $dbu === null ? null : $dbu['q'], 'drows' => $dbu === null ? null : $dbu['rows'],
                        'rtn' => $rt === null ? null : (int) ($rt['requests'] ?? 0), 'rts' => $rt === null ? null : (float) ($rt['seconds_total'] ?? 0), 'rtm' => $rt === null ? null : (float) ($rt['seconds_max'] ?? 0),
                        'rt1' => $rt === null ? null : (int) ($rt['slow_over_1s'] ?? 0), 'rt3' => $rt === null ? null : (int) ($rt['slow_over_3s'] ?? 0),
                        'fa' => $fpm === null ? null : (int) ($fpm['active'] ?? 0), 'fi' => $fpm === null ? null : (int) ($fpm['idle'] ?? 0), 'ft' => $fpm === null ? null : (int) ($fpm['total'] ?? 0),
                        'fq' => $fpm === null ? null : (int) ($fpm['queue'] ?? 0), 'fm' => $fpm === null ? null : (int) ($fpm['max_active'] ?? 0),
                        'fh' => $delta('max_children_reached'), 'fs' => $delta('slow_requests'), 'facc' => $delta('accepted'),
                        'sid' => $sid, 'w' => $wid, 't' => $now, 'acct' => ($s['account'] ?? '') !== '' ? (string) $s['account'] : null, 'iv' => $interval,
                        'workers' => $php === null ? null : (int) ($php['workers'] ?? 0), 'mem' => $php === null ? null : (int) ($php['memory_bytes'] ?? 0),
                        'cpu' => $php !== null && $rates ? (float) ($php['cpu_seconds'] ?? 0) : null,
                        'rb' => $php !== null && $rates ? (int) ($php['read_bytes'] ?? 0) : null, 'wb' => $php !== null && $rates ? (int) ($php['write_bytes'] ?? 0) : null,
                        'ex' => $php !== null && $rates ? (int) ($php['workers_exited'] ?? 0) : null,
                        'req' => $web !== null && $rates ? (int) ($web['requests'] ?? 0) : null,
                        's2' => $web !== null && $rates ? (int) ($web['status_2xx'] ?? 0) : null, 's3' => $web !== null && $rates ? (int) ($web['status_3xx'] ?? 0) : null,
                        's4' => $web !== null && $rates ? (int) ($web['status_4xx'] ?? 0) : null, 's5' => $web !== null && $rates ? (int) ($web['status_5xx'] ?? 0) : null,
                        'bytes' => $web !== null && $rates ? (int) ($web['bytes_sent'] ?? 0) : null,
                    ]
                );
                $n++;
                if ($web !== null && $rates) {
                    $this->logAlerts($wid, (string) ($s['domain'] ?? ''), $web, $now);
                }
                if ($fpm !== null) {
                    $this->fpmEvents($sid, $wid, (string) ($s['account'] ?? ''), $fpm, $delta('max_children_reached'), $maxChildren[$wid] ?? 0, $now);
                }
            }
            foreach ((array) ($res['accounts'] ?? []) as $a) {
                $this->ingestAccount((array) $a, $now, $interval, $sid);
            }
        });
        $this->rollup($now);
        $this->prune($now);
        return ['website resources: ' . $n . ' website' . ($n === 1 ? '' : 's') . ' sampled'];
    }

    /**
     * What each website's database users did since the previous pass (MariaDB per-user statistics, when switched on).
     * A database user belongs to one website (database_users.website_id), so the attribution is exact; a user that
     * belongs to no website is not shown. Counters are cumulative: the difference is taken, and a counter that went
     * backwards (the server restarted) gives nothing for that pass.
     *
     * @return array<int, array{cpu: float, busy: float, q: int, rows: int}> by website id
     */
    private function dbUsage(int $sid, int $now): array
    {
        try {
            $r = (array) $this->agent->call('db.user_stats', [], 30);
        } catch (AgentException) {
            return [];
        }
        if (empty($r['enabled'])) {
            return [];
        }
        $owner = [];
        foreach ($this->db->fetchAll('SELECT username, website_id FROM database_users WHERE server_id = ? AND website_id IS NOT NULL', [$sid]) as $u) {
            $owner[(string) $u['username']] = (int) $u['website_id'];
        }
        $out = [];
        foreach ((array) ($r['users'] ?? []) as $u) {
            $u = (array) $u;
            $name = (string) ($u['user'] ?? '');
            $cur = ['cpu' => (float) ($u['cpu_seconds'] ?? 0), 'busy' => (float) ($u['busy_seconds'] ?? 0), 'q' => (int) ($u['statements'] ?? 0), 'rows' => (int) ($u['rows_read'] ?? 0)];
            $prev = $this->db->fetch('SELECT taken_at, counters FROM db_user_state WHERE server_id = ? AND username = ?', [$sid, $name]);
            $this->db->run('INSERT OR REPLACE INTO db_user_state (server_id, username, taken_at, counters) VALUES (?, ?, ?, ?)', [$sid, $name, $now, json_encode($cur)]);
            if (!isset($owner[$name]) || $prev === null || $now - (int) $prev['taken_at'] > 3600) {
                continue;
            }
            $p = (array) json_decode((string) $prev['counters'], true);
            if ($cur['q'] < (int) ($p['q'] ?? 0) || $cur['cpu'] < (float) ($p['cpu'] ?? 0) || $cur['busy'] < (float) ($p['busy'] ?? 0) || $cur['rows'] < (int) ($p['rows'] ?? 0)) {
                continue;
            }
            $w = $owner[$name];
            $out[$w] ??= ['cpu' => 0.0, 'busy' => 0.0, 'q' => 0, 'rows' => 0];
            $out[$w]['cpu'] += $cur['cpu'] - (float) ($p['cpu'] ?? 0);
            $out[$w]['busy'] += $cur['busy'] - (float) ($p['busy'] ?? 0);
            $out[$w]['q'] += $cur['q'] - (int) ($p['q'] ?? 0);
            $out[$w]['rows'] += $cur['rows'] - (int) ($p['rows'] ?? 0);
        }
        return $out;
    }

    /** @param array<string, mixed> $a */
    private function ingestAccount(array $a, int $now, float $interval, int $sid): void
    {
        $account = (string) ($a['account'] ?? '');
        $u = (array) ($a['usage'] ?? []);
        if ($account === '' || empty($u['active'])) {
            return; // no slice (the account has no limits): the kernel keeps nothing to read
        }
        $lim = (array) ($a['limits'] ?? []);
        $cur = [
            'cpu' => (int) ($u['cpu_usage_usec'] ?? 0), 'thr' => (int) ($u['cpu_throttled_usec'] ?? 0), 'nthr' => (int) ($u['cpu_nr_throttled'] ?? 0),
            'high' => (int) ($u['memory_high_events'] ?? 0), 'max' => (int) ($u['memory_max_events'] ?? 0), 'oom' => (int) ($u['oom_kills'] ?? 0),
            'r' => (int) ($u['io_read_bytes'] ?? 0), 'w' => (int) ($u['io_write_bytes'] ?? 0), 'rios' => (int) ($u['io_read_ops'] ?? 0), 'wios' => (int) ($u['io_write_ops'] ?? 0),
            'iostall' => (int) ($u['io_stall_usec'] ?? 0), 'cpustall' => (int) ($u['cpu_stall_usec'] ?? 0),
        ];
        $prev = $this->db->fetch('SELECT taken_at, counters FROM account_metric_state WHERE server_id = ? AND account = ?', [$sid, $account]);
        $this->db->run('INSERT OR REPLACE INTO account_metric_state (server_id, account, taken_at, counters) VALUES (?, ?, ?, ?)', [$sid, $account, $now, json_encode($cur)]);
        // Counters are cumulative: the interval's use is the difference, and only when nothing reset in between.
        $d = null;
        $psi = false; // the stall counters are new: a state saved by an older version has none, so no difference is made from it
        if ($prev !== null && $interval > 0 && $now - (int) $prev['taken_at'] > 0 && $now - (int) $prev['taken_at'] <= 3600) {
            $p = (array) json_decode((string) $prev['counters'], true);
            $psi = !empty($u['pressure_known']) && isset($p['iostall']);
            $ok = true;
            $d = [];
            foreach ($cur as $k => $v) {
                $pv = (int) ($p[$k] ?? 0);
                if (($k === 'iostall' || $k === 'cpustall') && !$psi) {
                    $d[$k] = 0;
                    continue;
                }
                if ($v < $pv) {
                    $ok = false;
                    break;
                }
                $d[$k] = $v - $pv;
            }
            $d = $ok ? $d : null;
            $interval = (float) ($now - (int) $prev['taken_at']);
        }
        $mem = (int) ($u['memory_bytes'] ?? 0);
        $peak = !empty($u['memory_peak_known']) ? (int) $u['memory_peak_bytes'] : null;
        $tasks = (int) ($u['tasks'] ?? 0);
        $memLimit = (int) ($lim['memory_mb'] ?? 0);
        $cpuLimit = (int) ($lim['cpu_percent'] ?? 0);
        $taskLimit = (int) ($lim['tasks_max'] ?? 0);
        $this->db->run(
            'INSERT INTO account_metric_samples (server_id, account, taken_at, interval_s, mem_bytes, mem_peak, tasks, mem_limit_mb, cpu_limit_pct, tasks_limit, cpu_s, throttled_s, nr_throttled, mem_high, mem_max, oom_kills, io_r, io_w, io_rios, io_wios, io_stall, cpu_stall)
             VALUES (:sid, :a, :t, :iv, :mem, :peak, :tasks, :ml, :cl, :tl, :cpu, :thr, :nthr, :high, :max, :oom, :r, :w, :rios, :wios, :iost, :cpust)',
            [
                'sid' => $sid, 'a' => $account, 't' => $now, 'iv' => $d === null ? 0 : $interval, 'mem' => $mem, 'peak' => $peak, 'tasks' => $tasks,
                'ml' => $memLimit ?: null, 'cl' => $cpuLimit ?: null, 'tl' => $taskLimit ?: null,
                'cpu' => $d === null ? null : $d['cpu'] / 1e6, 'thr' => $d === null ? null : $d['thr'] / 1e6, 'nthr' => $d['nthr'] ?? null,
                'high' => $d['high'] ?? null, 'max' => $d['max'] ?? null, 'oom' => $d['oom'] ?? null,
                'iost' => $d !== null && $psi && $interval > 0 ? round(min(100, $d['iostall'] / 1e6 / $interval * 100), 1) : null, 'cpust' => $d !== null && $psi && $interval > 0 ? round(min(100, $d['cpustall'] / 1e6 / $interval * 100), 1) : null,
                'r' => $d['r'] ?? null, 'w' => $d['w'] ?? null, 'rios' => $d['rios'] ?? null, 'wios' => $d['wios'] ?? null,
            ]
        );
        // Faults: a limit was actually hit in this interval. Warnings: a threshold was crossed, nothing was cut off.
        if ($d !== null) {
            if ($d['oom'] > 0) {
                $this->event($sid, $account, 'oom_kill', 'fault', $d['oom'] . ' process' . ($d['oom'] === 1 ? ' was' : 'es were') . ' killed for lack of memory', $now);
            }
            if ($d['max'] > 0) {
                $this->event($sid, $account, 'memory_limit', 'fault', 'The memory limit' . ($memLimit ? ' (' . $memLimit . ' MB)' : '') . ' was reached ' . $d['max'] . ' time' . ($d['max'] === 1 ? '' : 's'), $now);
            }
            if ($d['nthr'] > 0) {
                $this->event($sid, $account, 'cpu_throttled', 'fault', 'CPU was throttled in ' . $d['nthr'] . ' period' . ($d['nthr'] === 1 ? '' : 's') . ' (' . round($d['thr'] / 1e6 * 1000) . ' ms)', $now);
            }
            if ($d['high'] > 0 && $d['max'] === 0) {
                $this->event($sid, $account, 'memory_pressure', 'warning', 'Memory use passed the soft limit ' . $d['high'] . ' time' . ($d['high'] === 1 ? '' : 's') . '; processes were slowed to reclaim memory', $now);
            }
            if ($psi && $interval > 0 && $d['iostall'] / 1e6 / $interval * 100 >= self::IO_WAIT) {
                $io = [];
                if ((int) ($lim['io_read_mbps'] ?? 0) > 0) {
                    $io[] = 'read ' . (int) $lim['io_read_mbps'] . ' MB/s';
                }
                if ((int) ($lim['io_write_mbps'] ?? 0) > 0) {
                    $io[] = 'write ' . (int) $lim['io_write_mbps'] . ' MB/s';
                }
                $this->event($sid, $account, 'io_pressure', 'warning', sprintf('Processes of this account waited for the disk %.0f%% of the time', $d['iostall'] / 1e6 / $interval * 100) . ($io !== [] ? '; the account has disk limits (' . implode(', ', $io) . '), which can be the cause' : ''), $now);
            }
            if ($cpuLimit > 0 && $interval > 0 && ($d['cpu'] / 1e6) / $interval * 100 >= self::NEAR * $cpuLimit && $d['nthr'] === 0) {
                $this->event($sid, $account, 'cpu_near_limit', 'warning', sprintf('CPU use was %.0f%% of one core against a limit of %d%%', ($d['cpu'] / 1e6) / $interval * 100, $cpuLimit), $now);
            }
        }
        if ($memLimit > 0 && $mem >= self::NEAR * $memLimit * 1048576) {
            $this->event($sid, $account, 'memory_near_limit', 'warning', sprintf('Memory use is %.0f%% of the %d MB limit', $mem / ($memLimit * 1048576) * 100, $memLimit), $now);
        }
        if ($taskLimit > 0 && $tasks >= self::NEAR * $taskLimit) {
            $this->event($sid, $account, 'processes_near_limit', 'warning', $tasks . ' of ' . $taskLimit . ' processes allowed', $now);
        }
    }

    /** An account's event (website null) or one website's own (PHP-FPM) event. */
    private function event(int $sid, string $account, string $kind, string $severity, string $detail, int $now, ?int $website = null): void
    {
        $open = $this->db->fetch(
            'SELECT id FROM site_resource_events WHERE server_id = ? AND account = ? AND kind = ? AND ' . ($website === null ? 'website_id IS NULL' : 'website_id = ?') . ' AND last_at >= ? ORDER BY last_at DESC LIMIT 1',
            array_merge([$sid, $account, $kind], $website === null ? [] : [$website], [$now - self::EVENT_GAP])
        );
        if ($open !== null) {
            $this->db->run('UPDATE site_resource_events SET last_at = ?, occurrences = occurrences + 1, detail = ? WHERE id = ?', [$now, $detail, (int) $open['id']]);
            return;
        }
        $this->db->run('INSERT INTO site_resource_events (server_id, account, website_id, kind, severity, first_at, last_at, detail) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [$sid, $account, $website, $kind, $severity, $now, $now, $detail]);
    }

    /**
     * PHP-FPM saturation, from the pool's own status page. A fault is the limit actually hit (the pool wanted more
     * workers than pm.max_children allows); requests waiting and workers nearly all busy are warnings.
     *
     * @param array<string, mixed> $fpm
     */
    private function fpmEvents(int $sid, int $website, string $account, array $fpm, ?int $hits, int $maxChildren, int $now): void
    {
        if ($hits !== null && $hits > 0) {
            $this->event($sid, $account, 'fpm_max_children', 'fault', 'PHP-FPM reached its limit of ' . ($maxChildren > 0 ? $maxChildren . ' workers' : 'workers') . ' ' . $hits . ' time' . ($hits === 1 ? '' : 's') . '; requests had to wait', $now, $website);
        }
        $queue = (int) ($fpm['queue'] ?? 0);
        if ($queue > 0) {
            $this->event($sid, $account, 'fpm_queue', 'warning', $queue . ' request' . ($queue === 1 ? ' was' : 's were') . ' waiting for a free PHP worker', $now, $website);
        }
        $active = (int) ($fpm['active'] ?? 0);
        if ($maxChildren > 0 && $active >= self::NEAR * $maxChildren && ($hits === null || $hits === 0)) {
            $this->event($sid, $account, 'fpm_near_limit', 'warning', $active . ' of ' . $maxChildren . ' PHP workers were busy', $now, $website);
        }
    }

    /**
     * Tells the website's owner about a burst of server errors (HTTP 5xx) or of PHP fatal errors seen in this sample of its logs. A
     * notification is made once per website and hour, so a long incident is one message, not one per pass.
     *
     * @param array<string, mixed> $web the sample's web figures
     */
    private function logAlerts(int $website, string $domain, array $web, int $now): void
    {
        if ($this->notifications === null || $domain === '') {
            return;
        }
        $req = (int) ($web['requests'] ?? 0);
        $s5 = (int) ($web['status_5xx'] ?? 0);
        $fatal = (int) ($web['php_fatals'] ?? 0);
        $burst = $s5 >= self::BURST_MIN && $req > 0 && $s5 / $req >= self::BURST_RATIO;
        if (!$burst && $fatal < self::FATAL_MIN) {
            return;
        }
        $owner = $this->db->scalar('SELECT owner_id FROM websites WHERE id = ?', [$website]);
        $opts = ['website_id' => $website, 'owner_id' => $owner === null || $owner === false ? null : (int) $owner, 'link' => '/sites/' . $website . '/logs'];
        $hour = intdiv($now, 3600);
        if ($burst) {
            $this->notifications->notify('site-5xx:' . $website . ':' . $hour, 'website.errors', 'warning', $domain . ' is returning server errors', $opts + ['body' => $s5 . ' of ' . $req . ' requests in the last pass failed with a server error (HTTP 5xx). Look at the website\'s error log.']);
        }
        if ($fatal >= self::FATAL_MIN) {
            $this->notifications->notify('site-php-fatal:' . $website . ':' . $hour, 'website.php_fatal', 'warning', $domain . ' has PHP fatal errors', $opts + ['body' => $fatal . ' PHP fatal or parse errors were logged in the last pass. Look at the website\'s PHP error log.']);
        }
    }

    /** The current and the previous hour are (re)built from the raw samples: cheap, and a late sample is not lost. */
    public function rollup(int $now): void
    {
        $this->db->transaction(function () use ($now): void {
            foreach ([intdiv($now, 3600) * 3600 - 3600, intdiv($now, 3600) * 3600] as $b) {
                $this->db->run(
                    'INSERT OR REPLACE INTO site_metric_hourly (website_id, bucket, samples, secs_php, secs_web, cpu_s, read_b, write_b, mem_avg, mem_max, workers_max, req, s2, s3, s4, s5, bytes_sent, fpm_active_avg, fpm_active_max, fpm_queue_max, fpm_hits, fpm_slow, rt_n, rt_sum, rt_max, rt_slow1, rt_slow3, secs_db, db_cpu, db_busy, db_q, db_rows)
                     SELECT website_id, :b, COUNT(*), COALESCE(SUM(CASE WHEN cpu_s IS NOT NULL THEN interval_s END), 0), COALESCE(SUM(CASE WHEN req IS NOT NULL THEN interval_s END), 0),
                            SUM(cpu_s), SUM(read_b), SUM(write_b), AVG(mem_bytes), MAX(mem_bytes), MAX(workers), SUM(req), SUM(s2), SUM(s3), SUM(s4), SUM(s5), SUM(bytes_sent),
                            AVG(fpm_active), MAX(fpm_active), MAX(fpm_queue), SUM(fpm_hits), SUM(fpm_slow), SUM(rt_n), SUM(rt_sum), MAX(rt_max), SUM(rt_slow1), SUM(rt_slow3),
                            COALESCE(SUM(CASE WHEN db_q IS NOT NULL THEN interval_s END), 0), SUM(db_cpu), SUM(db_busy), SUM(db_q), SUM(db_rows)
                     FROM site_metric_samples WHERE server_id = :sid AND taken_at >= :b AND taken_at < :e GROUP BY website_id',
                    ['b' => $b, 'e' => $b + 3600, 'sid' => $this->server->id()]
                );
            }
        });
    }

    public function prune(int $now): void
    {
        $raw = $now - $this->settings->int('resource_raw_days') * 86400;
        $hourly = $now - $this->settings->int('resource_hourly_days') * 86400;
        $this->db->run('DELETE FROM site_metric_samples WHERE taken_at < ?', [$raw]);
        $this->db->run('DELETE FROM account_metric_samples WHERE taken_at < ?', [$raw]);
        $this->db->run('DELETE FROM site_metric_hourly WHERE bucket < ?', [$hourly]);
        $this->db->run('DELETE FROM site_resource_events WHERE last_at < ?', [$hourly]);
    }

    // ---- reading --------------------------------------------------------------------------------------------------

    /**
     * Whether PHP-FPM's status page is switched on for the websites' pools (null: the agent cannot say, e.g. an older agent).
     *
     * @return array{enabled: bool, php_sites: int, with_status: int, skipped: list<string>}|null
     */
    public function fpmStatus(): ?array
    {
        try {
            $r = (array) $this->agent->call('sites.fpm_status');
        } catch (AgentException) {
            return null;
        }
        return ['enabled' => !empty($r['enabled']), 'php_sites' => (int) ($r['php_sites'] ?? 0), 'with_status' => (int) ($r['with_status'] ?? 0), 'skipped' => array_map('strval', (array) ($r['skipped'] ?? []))];
    }

    /** @return array{enabled: bool, php_sites: int, with_status: int, skipped: list<string>} */
    public function setFpmStatus(bool $enabled): array
    {
        $r = (array) $this->agent->call('sites.fpm_status_set', ['enabled' => $enabled], 120);
        return ['enabled' => !empty($r['enabled']), 'php_sites' => (int) ($r['php_sites'] ?? 0), 'with_status' => (int) ($r['with_status'] ?? 0), 'skipped' => array_map('strval', (array) ($r['skipped'] ?? []))];
    }

    /**
     * Whether the response-time logs are switched on (null: the agent cannot say, e.g. an older agent).
     *
     * @return array{enabled: bool, sites: int, with_log: int, skipped: list<string>}|null
     */
    public function timingStatus(): ?array
    {
        try {
            $r = (array) $this->agent->call('sites.timing');
        } catch (AgentException) {
            return null;
        }
        return ['enabled' => !empty($r['enabled']), 'sites' => (int) ($r['sites'] ?? 0), 'with_log' => (int) ($r['with_log'] ?? 0), 'skipped' => array_map('strval', (array) ($r['skipped'] ?? []))];
    }

    /** @return array{enabled: bool, sites: int, with_log: int, skipped: list<string>} */
    public function setTiming(bool $enabled): array
    {
        $r = (array) $this->agent->call('sites.timing_set', ['enabled' => $enabled], 120);
        return ['enabled' => !empty($r['enabled']), 'sites' => (int) ($r['sites'] ?? 0), 'with_log' => (int) ($r['with_log'] ?? 0), 'skipped' => array_map('strval', (array) ($r['skipped'] ?? []))];
    }

    /**
     * The live view: what each website the user may see uses right now (a separate sample, taken since the previous
     * poll, never stored). CPU, memory, disk and workers are the website's own PHP workers; requests come from its access
     * log; limits, their use, IOPS and throttling are the account's (shared by its websites).
     *
     * @param array<string, mixed> $user
     * @return array{at: int, interval: float, warming: bool, rows: list<array<string, mixed>>}
     */
    public function live(array $user): array
    {
        [$cond, $params] = Scope::condition($user, 'w.owner_id');
        $sites = $this->db->fetchAll("SELECT w.id, w.domain, w.php_settings, u.username AS owner FROM websites w LEFT JOIN users u ON u.id = w.owner_id WHERE w.server_id = :sid AND w.enabled = 1 AND {$cond} ORDER BY w.domain", ['sid' => $this->server->id()] + $params);
        if ($sites === []) {
            return ['at' => time(), 'interval' => 0.0, 'warming' => false, 'rows' => []];
        }
        $res = (array) $this->agent->call('sites.metrics', ['domains' => array_map(static fn (array $r): string => (string) $r['domain'], $sites), 'live' => true], 30);
        $interval = (float) ($res['interval_seconds'] ?? 0);
        $accounts = [];
        foreach ((array) ($res['accounts'] ?? []) as $a) {
            $a = (array) $a;
            $accounts[(string) ($a['account'] ?? '')] = $a;
        }
        $perAccount = [];
        $bySite = [];
        foreach ((array) ($res['sites'] ?? []) as $m) {
            $m = (array) $m;
            $bySite[(string) ($m['domain'] ?? '')] = $m;
            if (($m['account'] ?? '') !== '') {
                $perAccount[(string) $m['account']] = ($perAccount[(string) $m['account']] ?? 0) + 1;
            }
        }
        $rows = [];
        foreach ($sites as $w) {
            $m = $bySite[(string) $w['domain']] ?? [];
            $php = isset($m['php']) ? (array) $m['php'] : null;
            $web = isset($m['web']) ? (array) $m['web'] : null;
            $acct = ($m['account'] ?? '') !== '' ? ($accounts[(string) $m['account']] ?? null) : null;
            $fpm = $php !== null && isset($php['fpm']) ? (array) $php['fpm'] : null;
            $maxChildren = (int) (((array) json_decode((string) $w['php_settings'], true))['max_children'] ?? 0);
            $rates = $interval > 0;
            $limits = $acct !== null ? (array) ($acct['limits'] ?? []) : [];
            $usage = $acct !== null ? (array) ($acct['usage'] ?? []) : [];
            $ar = $acct !== null && isset($acct['rates']) ? (array) $acct['rates'] : null;
            $memLimit = (int) ($limits['memory_mb'] ?? 0) * 1048576;
            $cpuLimit = (int) ($limits['cpu_percent'] ?? 0);
            $taskLimit = (int) ($limits['tasks_max'] ?? 0);
            $acctMemPct = $acct !== null && $memLimit > 0 ? round((int) ($usage['memory_bytes'] ?? 0) / $memLimit * 100, 1) : null;
            $acctCpuPct = $ar !== null && $cpuLimit > 0 ? round((float) $ar['cpu_percent'] / $cpuLimit * 100, 1) : null;
            $tasks = $acct !== null && isset($usage['tasks']) ? (int) $usage['tasks'] : null;
            $busy = $fpm !== null ? (int) $fpm['active'] : null;
            // A fault is a limit actually hit in the last interval; "near" is 90 % of a limit.
            $reasons = [];
            $status = 'ok';
            if ($ar !== null) {
                if ((int) $ar['throttled_periods'] > 0) {
                    $reasons[] = 'CPU was throttled';
                    $status = 'limit';
                }
                if ((int) $ar['memory_max_events'] > 0) {
                    $reasons[] = 'the memory limit was reached';
                    $status = 'limit';
                }
                if ((int) $ar['oom_kills'] > 0) {
                    $reasons[] = 'a process was killed for lack of memory';
                    $status = 'limit';
                }
            }
            if ($busy !== null && $maxChildren > 0 && $busy >= $maxChildren) {
                $reasons[] = 'all ' . $maxChildren . ' PHP workers are busy';
                $status = 'limit';
            }
            foreach ([[$acctMemPct, 'memory'], [$acctCpuPct, 'CPU'], [$tasks !== null && $taskLimit > 0 ? $tasks / $taskLimit * 100 : null, 'processes'], [$busy !== null && $maxChildren > 0 ? $busy / $maxChildren * 100 : null, 'PHP workers']] as [$pct, $what]) {
                if ($pct !== null && $pct >= 90 && $status === 'ok') {
                    $status = 'near';
                }
                if ($pct !== null && $pct >= 90) {
                    $reasons[] = $what . ' at ' . round($pct) . '% of the limit';
                }
            }
            $rows[] = [
                'id' => (int) $w['id'], 'domain' => (string) $w['domain'], 'owner' => $w['owner'], 'account' => ($m['account'] ?? '') !== '' ? (string) $m['account'] : null,
                'shared' => ($m['account'] ?? '') !== '' ? (int) ($perAccount[(string) $m['account']] ?? 1) : 0,
                'cpu' => $php !== null && $rates ? round((float) $php['cpu_seconds'] / $interval * 100, 1) : null,
                'mem' => $php !== null ? (int) $php['memory_bytes'] : null,
                'read_bps' => $php !== null && $rates ? (int) round((int) $php['read_bytes'] / $interval) : null, 'write_bps' => $php !== null && $rates ? (int) round((int) $php['write_bytes'] / $interval) : null,
                'workers' => $php !== null ? (int) $php['workers'] : null, 'busy' => $busy, 'max_children' => $maxChildren > 0 ? $maxChildren : null,
                'rpm' => $web !== null && $rates ? round((int) $web['requests'] / $interval * 60, 1) : null,
                'has_slice' => $acct !== null && !empty($usage['active']),
                'acct_mem_pct' => $acctMemPct, 'acct_mem' => $acct !== null && !empty($usage['active']) ? (int) ($usage['memory_bytes'] ?? 0) : null, 'mem_limit' => $memLimit > 0 ? $memLimit : null,
                'cpu_limit' => $cpuLimit > 0 ? $cpuLimit : null, 'acct_cpu_pct' => $acctCpuPct, 'acct_cpu' => $ar !== null ? round((float) $ar['cpu_percent'], 1) : null,
                'iops' => $ar !== null ? (int) round((float) $ar['read_iops'] + (float) $ar['write_iops']) : null,
                'io_bps' => $ar !== null ? (int) round((float) $ar['io_read_bps'] + (float) $ar['io_write_bps']) : null,
                'io_wait' => $ar !== null && isset($ar['io_stall_percent']) ? round((float) $ar['io_stall_percent'], 1) : null,
                'tasks' => $tasks, 'task_limit' => $taskLimit > 0 ? $taskLimit : null,
                'status' => $status, 'reasons' => $reasons,
            ];
        }
        return ['at' => (int) ($res['taken_at'] ?? time()), 'interval' => $interval, 'warming' => $interval <= 0, 'rows' => $rows];
    }

    /**
     * Faults and warnings per website over a period: how many of each kind a limit was hit (fault) or nearly hit (warning).
     * Account events count for each of the account's websites (the slice is shared); PHP-FPM events are the website's own.
     *
     * @param array<string, mixed> $user
     * @param array{q?: string, mode?: string} $filter mode: all, faults (a limit was hit) or near (only warnings)
     * @return list<array<string, mixed>>
     */
    public function faults(array $user, string $range, array $filter = [], ?int $now = null): array
    {
        $now ??= time();
        $range = self::range($range);
        $from = $now - self::RANGES[$range][0];
        [$cond, $params] = Scope::condition($user, 'w.owner_id');
        $where = $cond;
        if (($filter['q'] ?? '') !== '') {
            $where .= ' AND w.domain LIKE :q ESCAPE \'\\\'';
            $params['q'] = '%' . addcslashes((string) $filter['q'], '%_\\') . '%';
        }
        $sites = $this->db->fetchAll(
            "SELECT w.id, w.domain, u.username AS owner,
                    (SELECT account FROM site_metric_samples s WHERE s.website_id = w.id AND s.account IS NOT NULL ORDER BY s.taken_at DESC LIMIT 1) AS account
             FROM websites w LEFT JOIN users u ON u.id = w.owner_id WHERE w.server_id = :sid AND {$where} ORDER BY w.domain",
            ['sid' => $this->server->id()] + $params
        );
        $ev = $this->db->fetchAll('SELECT account, website_id, kind, severity, SUM(occurrences) AS n FROM site_resource_events WHERE server_id = ? AND last_at >= ? GROUP BY account, website_id, kind, severity', [$this->server->id(), $from]);
        $byAccount = $bySite = [];
        foreach ($ev as $e) {
            $key = (string) $e['kind'] . '|' . (string) $e['severity'];
            if ($e['website_id'] !== null) {
                $bySite[(int) $e['website_id']][$key] = ($bySite[(int) $e['website_id']][$key] ?? 0) + (int) $e['n'];
            } else {
                $byAccount[(string) $e['account']][$key] = ($byAccount[(string) $e['account']][$key] ?? 0) + (int) $e['n'];
            }
        }
        // The resource each kind belongs to (the columns of the table).
        $col = ['cpu_throttled' => 'cpu', 'cpu_near_limit' => 'cpu', 'memory_limit' => 'memory', 'memory_pressure' => 'memory', 'memory_near_limit' => 'memory', 'oom_kill' => 'oom',
                'processes_near_limit' => 'processes', 'io_pressure' => 'io', 'fpm_max_children' => 'workers', 'fpm_near_limit' => 'workers', 'fpm_queue' => 'workers'];
        $out = [];
        foreach ($sites as $w) {
            $cells = array_fill_keys(['cpu', 'memory', 'oom', 'processes', 'io', 'workers'], ['fault' => 0, 'warning' => 0]);
            $merged = (($w['account'] ?? '') !== '' ? ($byAccount[(string) $w['account']] ?? []) : []);
            foreach (($bySite[(int) $w['id']] ?? []) as $k => $n) {
                $merged[$k] = ($merged[$k] ?? 0) + $n;
            }
            foreach ($merged as $k => $n) {
                [$kind, $sev] = explode('|', $k);
                if (isset($col[$kind])) {
                    $cells[$col[$kind]][$sev === 'fault' ? 'fault' : 'warning'] += $n;
                }
            }
            $faults = array_sum(array_column($cells, 'fault'));
            $warnings = array_sum(array_column($cells, 'warning'));
            $mode = (string) ($filter['mode'] ?? 'all');
            if (($mode === 'faults' && $faults === 0) || ($mode === 'near' && ($warnings === 0 || $faults > 0))) {
                continue;
            }
            $out[] = ['id' => (int) $w['id'], 'domain' => (string) $w['domain'], 'owner' => $w['owner'], 'account' => $w['account'] ?? null, 'cells' => $cells, 'faults' => $faults, 'warnings' => $warnings];
        }
        usort($out, static fn (array $a, array $b): int => [$b['faults'], $b['warnings'], $a['domain']] <=> [$a['faults'], $a['warnings'], $b['domain']]);
        return $out;
    }

    /**
     * Whether MariaDB's per-user statistics are on (null: the agent cannot say; available false: not MariaDB).
     *
     * @return array{available: bool, enabled: bool}|null
     */
    public function dbStatsStatus(): ?array
    {
        try {
            $r = (array) $this->agent->call('db.user_stats', [], 30);
        } catch (AgentException) {
            return null;
        }
        return ['available' => !empty($r['available']), 'enabled' => !empty($r['enabled'])];
    }

    /** Switch the userstat setting through the database server settings (checked, applied at once, rolled back on failure). */
    public function setDbStats(bool $enabled): void
    {
        $this->agent->call('db.server_settings', ['settings' => (object) ['userstat' => $enabled ? 'ON' : 'OFF'], 'restart' => false], 200);
    }

    // ---- accounts (the hosting customer who owns the websites) --------------------------------------------------

    /** Whether the user may see the websites of this owner (and so this account). @param array<string, mixed> $user */
    public function ownerVisible(array $user, int $ownerId): bool
    {
        [$cond, $params] = Scope::condition($user, 'w.owner_id');
        return (int) $this->db->scalar("SELECT COUNT(*) FROM websites w WHERE w.server_id = :sid AND w.owner_id = :o AND {$cond}", ['sid' => $this->server->id(), 'o' => $ownerId] + $params) > 0;
    }

    /** @return array<string, mixed>|null the account's name and what its slice looks like now */
    public function accountInfo(int $ownerId): ?array
    {
        $u = $this->db->fetch('SELECT id, username, display_name FROM users WHERE id = ?', [$ownerId]);
        if ($u === null) {
            return null;
        }
        $slice = $this->db->fetch('SELECT * FROM account_metric_samples WHERE server_id = ? AND account = ? ORDER BY taken_at DESC LIMIT 1', [$this->server->id(), 'acct' . $ownerId]);
        return ['id' => (int) $u['id'], 'name' => (string) ($u['display_name'] !== '' ? $u['display_name'] : $u['username']), 'username' => (string) $u['username'], 'slice' => $slice,
                'websites' => (int) $this->db->scalar('SELECT COUNT(*) FROM websites WHERE server_id = ? AND owner_id = ?', [$this->server->id(), $ownerId])];
    }

    /**
     * Accounts ranked by what their websites used in a range: the websites' sums (CPU over the wall time measured, memory
     * as the sum of the websites' averages and of their peaks), the account's own faults (an account event counts once,
     * not once per website) and, where the account has limits, its slice's memory against the limit.
     *
     * @param array<string, mixed> $user
     * @param array{q?: string, faults?: bool, owner?: int} $filter
     * @return list<array<string, mixed>>
     */
    public function accounts(array $user, string $range, string $sort = 'cpu', array $filter = [], int $limit = 100, ?int $now = null): array
    {
        $now ??= time();
        $range = self::range($range);
        $from = $now - self::RANGES[$range][0];
        [$cond, $params] = Scope::condition($user, 'w.owner_id');
        if (in_array($range, ['1h', '4h'], true)) {
            $agg = 'SELECT website_id, SUM(cpu_s) AS cpu_s, SUM(CASE WHEN cpu_s IS NOT NULL THEN interval_s END) AS secs_php, AVG(mem_bytes) AS mem_avg, MAX(mem_bytes) AS mem_max,
                           SUM(read_b) + SUM(write_b) AS io_b, SUM(req) AS req, SUM(bytes_sent) AS bytes, SUM(s4) AS s4, SUM(s5) AS s5, SUM(db_q) AS db_q FROM site_metric_samples WHERE taken_at >= :from GROUP BY website_id';
        } else {
            $agg = 'SELECT website_id, SUM(cpu_s) AS cpu_s, SUM(secs_php) AS secs_php, AVG(mem_avg) AS mem_avg, MAX(mem_max) AS mem_max,
                           SUM(read_b) + SUM(write_b) AS io_b, SUM(req) AS req, SUM(bytes_sent) AS bytes, SUM(s4) AS s4, SUM(s5) AS s5, SUM(db_q) AS db_q FROM site_metric_hourly WHERE bucket >= :from GROUP BY website_id';
        }
        $where = $cond;
        if (!empty($filter['owner'])) {
            $where .= ' AND w.owner_id = :own';
            $params['own'] = (int) $filter['owner'];
        }
        if (($filter['q'] ?? '') !== '') {
            $where .= ' AND (u.username LIKE :q ESCAPE \'\\\' OR u.display_name LIKE :q ESCAPE \'\\\')';
            $params['q'] = '%' . addcslashes((string) $filter['q'], '%_\\') . '%';
        }
        $rows = $this->db->fetchAll(
            "SELECT w.id AS wid, w.owner_id, u.username, u.display_name, h.cpu_s, h.secs_php, h.mem_avg, h.mem_max, h.io_b, h.req, h.bytes, h.s4, h.s5, h.db_q
             FROM websites w JOIN users u ON u.id = w.owner_id LEFT JOIN ({$agg}) h ON h.website_id = w.id
             WHERE w.server_id = :sid AND w.owner_id IS NOT NULL AND {$where}",
            ['from' => $from, 'sid' => $this->server->id()] + $params
        );
        $acc = [];
        foreach ($rows as $r) {
            $o = (int) $r['owner_id'];
            $acc[$o] ??= ['id' => $o, 'name' => (string) ($r['display_name'] !== '' ? $r['display_name'] : $r['username']), 'username' => (string) $r['username'], 'websites' => 0, 'cpu_s' => null, 'secs' => 0.0, 'mem_avg' => null, 'mem_max' => null, 'io' => null, 'req' => null, 'bytes' => null, 'e4' => null, 'e5' => null, 'db_q' => null];
            $acc[$o]['websites']++;
            $acc[$o]['secs'] = max($acc[$o]['secs'], (float) ($r['secs_php'] ?? 0));
            foreach (['cpu_s' => 'cpu_s', 'mem_avg' => 'mem_avg', 'mem_max' => 'mem_max', 'io' => 'io_b', 'req' => 'req', 'bytes' => 'bytes', 'e4' => 's4', 'e5' => 's5', 'db_q' => 'db_q'] as $k => $col) {
                if ($r[$col] !== null) {
                    $acc[$o][$k] = ($acc[$o][$k] ?? 0) + (float) $r[$col];
                }
            }
        }
        $out = [];
        foreach ($acc as $o => $a) {
            if ($a['cpu_s'] === null && $a['req'] === null && $a['mem_avg'] === null && $a['db_q'] === null) {
                continue; // nothing was measured for any of the account's websites in this range
            }
            $slice = $this->db->fetch('SELECT mem_bytes, mem_limit_mb, cpu_limit_pct, tasks, tasks_limit FROM account_metric_samples WHERE server_id = ? AND account = ? ORDER BY taken_at DESC LIMIT 1', [$this->server->id(), 'acct' . $o]);
            $ev = $this->db->fetchAll("SELECT severity, SUM(occurrences) AS n FROM site_resource_events WHERE server_id = ? AND last_at >= ? AND (account = ? OR website_id IN (SELECT id FROM websites WHERE owner_id = ?)) GROUP BY severity", [$this->server->id(), $from, 'acct' . $o, $o]);
            $evs = array_column($ev, 'n', 'severity');
            $memLimit = $slice !== null && $slice['mem_limit_mb'] !== null ? (int) $slice['mem_limit_mb'] * 1048576 : null;
            $out[] = [
                'id' => $o, 'name' => $a['name'], 'username' => $a['username'], 'websites' => $a['websites'],
                'cpu' => $a['cpu_s'] !== null && $a['secs'] > 0 ? round($a['cpu_s'] / $a['secs'] * 100, 1) : null,
                'mem_avg' => $a['mem_avg'] === null ? null : (int) $a['mem_avg'], 'mem_max' => $a['mem_max'] === null ? null : (int) $a['mem_max'],
                'io_bytes' => $a['io'] === null ? null : (int) $a['io'], 'requests' => $a['req'] === null ? null : (int) $a['req'], 'bytes_sent' => $a['bytes'] === null ? null : (int) $a['bytes'],
                'errors' => $a['req'] === null ? null : (int) ($a['e4'] + $a['e5']), 'db_queries' => $a['db_q'] === null ? null : (int) $a['db_q'],
                'has_slice' => $slice !== null, 'mem_limit' => $memLimit, 'cpu_limit' => $slice !== null && $slice['cpu_limit_pct'] !== null ? (int) $slice['cpu_limit_pct'] : null,
                'slice_mem' => $slice !== null ? (int) $slice['mem_bytes'] : null, 'slice_mem_pct' => $slice !== null && $memLimit ? round((int) $slice['mem_bytes'] / $memLimit * 100, 1) : null,
                'faults' => (int) ($evs['fault'] ?? 0), 'warnings' => (int) ($evs['warning'] ?? 0),
            ];
        }
        if (!empty($filter['faults'])) {
            $out = array_values(array_filter($out, static fn (array $r): bool => $r['faults'] > 0));
        }
        $key = ['cpu' => 'cpu', 'memory' => 'mem_max', 'io' => 'io_bytes', 'requests' => 'requests', 'traffic' => 'bytes_sent', 'errors' => 'errors', 'faults' => 'faults', 'database' => 'db_queries'][$sort] ?? 'cpu';
        usort($out, static function (array $a, array $b) use ($key): int {
            $x = $a[$key] === null ? -1.0 : (float) $a[$key];
            $y = $b[$key] === null ? -1.0 : (float) $b[$key];
            return $y <=> $x ?: strcmp($a['name'], $b['name']);
        });
        return array_slice($out, 0, max(1, min(500, $limit)));
    }

    /** Faults and warnings of an account: its own (slice) and those of its websites. @return list<array<string, mixed>> */
    public function accountEvents(int $ownerId, string $range, int $limit = 100, ?int $now = null): array
    {
        $now ??= time();
        return $this->db->fetchAll(
            'SELECT e.kind, e.severity, e.first_at, e.last_at, e.occurrences, e.detail, w.domain FROM site_resource_events e LEFT JOIN websites w ON w.id = e.website_id
             WHERE e.server_id = ? AND e.last_at >= ? AND (e.account = ? OR w.owner_id = ?) ORDER BY e.severity = \'fault\' DESC, e.last_at DESC LIMIT ' . max(1, min(300, $limit)),
            [$this->server->id(), $now - self::RANGES[self::range($range)][0], 'acct' . $ownerId, $ownerId]
        );
    }

    /**
     * An account's charts: the sums over its websites (CPU, memory, disk, requests, traffic, errors, database), in two
     * steps so that websites sampled in the same pass share its wall time: first per pass (or per hour), then per bucket.
     *
     * @return list<array<string, float|int|null>>
     */
    public function accountTotals(int $ownerId, string $range, ?int $now = null): array
    {
        $now ??= time();
        [$seconds, $source, $size] = self::RANGES[self::range($range)];
        $from = $now - $seconds;
        if ($source === 'raw') {
            $inner = 'SELECT s.taken_at AS t, SUM(s.cpu_s) AS cpu_s, MAX(CASE WHEN s.cpu_s IS NOT NULL THEN s.interval_s END) AS secs_php, MAX(CASE WHEN s.req IS NOT NULL THEN s.interval_s END) AS secs_web,
                             SUM(s.mem_bytes) AS mem, SUM(s.read_b) AS rb, SUM(s.write_b) AS wb, SUM(s.req) AS req, SUM(s.s4) AS s4, SUM(s.s5) AS s5, SUM(s.bytes_sent) AS bytes,
                             MAX(CASE WHEN s.db_q IS NOT NULL THEN s.interval_s END) AS secs_db, SUM(s.db_q) AS dq, SUM(s.db_busy) AS dbusy
                      FROM site_metric_samples s JOIN websites w ON w.id = s.website_id WHERE w.owner_id = :o AND s.taken_at >= :from GROUP BY s.taken_at';
        } else {
            $inner = 'SELECT h.bucket AS t, SUM(h.cpu_s) AS cpu_s, MAX(h.secs_php) AS secs_php, MAX(h.secs_web) AS secs_web,
                             SUM(h.mem_avg) AS mem, SUM(h.read_b) AS rb, SUM(h.write_b) AS wb, SUM(h.req) AS req, SUM(h.s4) AS s4, SUM(h.s5) AS s5, SUM(h.bytes_sent) AS bytes,
                             MAX(h.secs_db) AS secs_db, SUM(h.db_q) AS dq, SUM(h.db_busy) AS dbusy
                      FROM site_metric_hourly h JOIN websites w ON w.id = h.website_id WHERE w.owner_id = :o AND h.bucket >= :from GROUP BY h.bucket';
        }
        $rows = $this->db->fetchAll(
            "SELECT (t - :from) / :size AS b, MIN(t) AS t, SUM(cpu_s) AS cpu_s, SUM(secs_php) AS secs_php, SUM(secs_web) AS secs_web, AVG(mem) AS mem, MAX(mem) AS mem_max, SUM(rb) AS rb, SUM(wb) AS wb,
                    SUM(req) AS req, SUM(s4) AS s4, SUM(s5) AS s5, SUM(bytes) AS bytes, SUM(secs_db) AS secs_db, SUM(dq) AS dq, SUM(dbusy) AS dbusy
             FROM ({$inner}) GROUP BY b ORDER BY b",
            ['o' => $ownerId, 'from' => $from, 'size' => $size]
        );
        $cl = $this->db->fetch('SELECT mem_limit_mb, cpu_limit_pct FROM account_metric_samples WHERE server_id = ? AND account = ? ORDER BY taken_at DESC LIMIT 1', [$this->server->id(), 'acct' . $ownerId]);
        $cpuLimit = $cl !== null && $cl['cpu_limit_pct'] !== null ? (int) $cl['cpu_limit_pct'] : null;
        $memLimit = $cl !== null && $cl['mem_limit_mb'] !== null ? (int) $cl['mem_limit_mb'] * 1048576 : null;
        return array_map(static function (array $r) use ($cpuLimit, $memLimit): array {
            $php = (float) ($r['secs_php'] ?? 0);
            $web = (float) ($r['secs_web'] ?? 0);
            $f = static fn (mixed $v, float $div, int $dec = 2, float $mul = 1.0): ?float => $v === null || $div <= 0 ? null : round((float) $v / $div * $mul, $dec);
            return [
                't' => (int) $r['t'], 'cpu_limit' => $cpuLimit, 'mem_limit' => $memLimit,
                'cpu' => $f($r['cpu_s'], $php, 2, 100.0), 'mem' => $r['mem'] === null ? null : (int) round((float) $r['mem']), 'mem_max' => $r['mem_max'] === null ? null : (int) $r['mem_max'],
                'read' => $f($r['rb'], $php, 0), 'write' => $f($r['wb'], $php, 0),
                'rpm' => $f($r['req'], $web, 2, 60.0), 'bw_out' => $f($r['bytes'], $web, 0), 'e4' => $f($r['s4'], $web, 2, 60.0), 'e5' => $f($r['s5'], $web, 2, 60.0),
                'db_qpm' => $f($r['dq'], (float) ($r['secs_db'] ?? 0), 1, 60.0),
                'db_avg_ms' => $r['dq'] === null || (int) $r['dq'] <= 0 ? null : round((float) $r['dbusy'] / (int) $r['dq'] * 1000, 2),
            ];
        }, $rows);
    }

    public static function range(string $range): string
    {
        return isset(self::RANGES[$range]) ? $range : '24h';
    }

    /**
     * Chart points for one website. A value that was not measured in a bucket is null.
     *
     * @return list<array<string, float|int|null>>
     */
    public function series(int $websiteId, string $range, ?int $now = null): array
    {
        $now ??= time();
        [$seconds, $source, $size] = self::RANGES[self::range($range)];
        $from = $now - $seconds;
        if ($source === 'raw') {
            $sql = 'SELECT (taken_at - :from) / :size AS b, MIN(taken_at) AS t,
                        SUM(cpu_s) AS cpu_s, SUM(CASE WHEN cpu_s IS NOT NULL THEN interval_s END) AS secs_php, SUM(CASE WHEN req IS NOT NULL THEN interval_s END) AS secs_web,
                        AVG(mem_bytes) AS mem, MAX(mem_bytes) AS mem_max, AVG(workers) AS workers, MAX(workers) AS workers_max, SUM(read_b) AS rb, SUM(write_b) AS wb,
                        SUM(req) AS req, SUM(s4) AS s4, SUM(s5) AS s5, SUM(bytes_sent) AS bytes,
                        AVG(fpm_active) AS fa, MAX(fpm_active) AS fam, MAX(fpm_queue) AS fq,
                        SUM(rt_n) AS rtn, SUM(rt_sum) AS rts, MAX(rt_max) AS rtm, SUM(rt_slow1) AS rt1,
                        SUM(CASE WHEN db_q IS NOT NULL THEN interval_s END) AS secs_db, SUM(db_cpu) AS dcpu, SUM(db_busy) AS dbusy, SUM(db_q) AS dq
                    FROM site_metric_samples WHERE website_id = :w AND taken_at >= :from GROUP BY b ORDER BY b';
        } else {
            $sql = 'SELECT (bucket - :from) / :size AS b, MIN(bucket) AS t,
                        SUM(cpu_s) AS cpu_s, SUM(secs_php) AS secs_php, SUM(secs_web) AS secs_web,
                        AVG(mem_avg) AS mem, MAX(mem_max) AS mem_max, NULL AS workers, MAX(workers_max) AS workers_max, SUM(read_b) AS rb, SUM(write_b) AS wb,
                        SUM(req) AS req, SUM(s4) AS s4, SUM(s5) AS s5, SUM(bytes_sent) AS bytes,
                        AVG(fpm_active_avg) AS fa, MAX(fpm_active_max) AS fam, MAX(fpm_queue_max) AS fq,
                        SUM(rt_n) AS rtn, SUM(rt_sum) AS rts, MAX(rt_max) AS rtm, SUM(rt_slow1) AS rt1,
                        SUM(secs_db) AS secs_db, SUM(db_cpu) AS dcpu, SUM(db_busy) AS dbusy, SUM(db_q) AS dq
                    FROM site_metric_hourly WHERE website_id = :w AND bucket >= :from GROUP BY b ORDER BY b';
        }
        $rows = $this->db->fetchAll($sql, ['from' => $from, 'size' => $size, 'w' => $websiteId]);
        // The limits of the website's account as they are now (a dashed line in the charts). Limits are per account.
        $lim = $this->db->fetch('SELECT a.mem_limit_mb, a.cpu_limit_pct FROM account_metric_samples a WHERE a.server_id = ? AND a.account = (SELECT account FROM site_metric_samples WHERE website_id = ? AND account IS NOT NULL ORDER BY taken_at DESC LIMIT 1) ORDER BY a.taken_at DESC LIMIT 1', [$this->server->id(), $websiteId]);
        $cpuLimit = $lim !== null && $lim['cpu_limit_pct'] !== null ? (int) $lim['cpu_limit_pct'] : null;
        $memLimit = $lim !== null && $lim['mem_limit_mb'] !== null ? (int) $lim['mem_limit_mb'] * 1048576 : null;
        return array_map(static function (array $r) use ($cpuLimit, $memLimit): array {
            $php = (float) ($r['secs_php'] ?? 0);
            $web = (float) ($r['secs_web'] ?? 0);
            $f = static fn (mixed $v, float $div, int $dec = 2, float $mul = 1.0): ?float => $v === null || $div <= 0 ? null : round((float) $v / $div * $mul, $dec);
            $i = static fn (mixed $v): ?int => $v === null ? null : (int) round((float) $v);
            return [
                't' => (int) $r['t'], 'cpu_limit' => $cpuLimit, 'mem_limit' => $memLimit,
                'cpu' => $f($r['cpu_s'], $php, 2, 100.0),            // percent of one CPU core
                'cpu_seconds' => $r['cpu_s'] === null ? null : round((float) $r['cpu_s'], 2),
                'mem' => $i($r['mem']), 'mem_max' => $i($r['mem_max']),
                'workers' => $r['workers'] === null ? null : round((float) $r['workers'], 1), 'workers_max' => $i($r['workers_max']),
                'read' => $f($r['rb'], $php, 0), 'write' => $f($r['wb'], $php, 0),   // bytes per second
                'rpm' => $f($r['req'], $web, 2, 60.0),
                'bw_out' => $f($r['bytes'], $web, 0),               // response bytes per second
                'e4' => $f($r['s4'], $web, 2, 60.0), 'e5' => $f($r['s5'], $web, 2, 60.0),   // per minute
                // The pool's own status page (an administrator's opt-in): busy workers = requests being served at once.
                // Database activity of the website's own database users (MariaDB per-user statistics, an administrator's opt-in).
                'db_qpm' => $r['dq'] === null || (float) $r['secs_db'] <= 0 ? null : round((int) $r['dq'] / (float) $r['secs_db'] * 60, 1),
                'db_avg_ms' => $r['dq'] === null || (int) $r['dq'] <= 0 ? null : round((float) $r['dbusy'] / (int) $r['dq'] * 1000, 2),
                'db_cpu' => $r['dcpu'] === null || (float) $r['secs_db'] <= 0 ? null : round((float) $r['dcpu'] / (float) $r['secs_db'] * 100, 2),
                // Response times (an administrator's opt-in): milliseconds, and the share of responses over one second.
                'rt_avg' => $r['rtn'] === null || (int) $r['rtn'] <= 0 ? null : round((float) $r['rts'] / (int) $r['rtn'] * 1000, 1),
                'rt_max' => $r['rtm'] === null ? null : round((float) $r['rtm'] * 1000, 0),
                'rt_slow' => $r['rtn'] === null || (int) $r['rtn'] <= 0 ? null : round((int) $r['rt1'] / (int) $r['rtn'] * 100, 2),
                'fpm_active' => $r['fa'] === null ? null : round((float) $r['fa'], 1), 'fpm_active_max' => $i($r['fam']), 'fpm_queue' => $i($r['fq']),
            ];
        }, $rows);
    }

    /** What the account's slice did, for the limits panel (raw history only: see resource_raw_days). @return list<array<string, mixed>> */
    public function accountSeries(string $account, string $range, ?int $now = null): array
    {
        $now ??= time();
        [$seconds, , $size] = self::RANGES[self::range($range)];
        $seconds = min($seconds, $this->settings->int('resource_raw_days') * 86400);
        $size = max($size, 60);
        $rows = $this->db->fetchAll(
            'SELECT (taken_at - :from) / :size AS b, MIN(taken_at) AS t, AVG(mem_bytes) AS mem, MAX(mem_peak) AS peak, MAX(mem_limit_mb) AS ml,
                    SUM(cpu_s) AS cpu_s, SUM(CASE WHEN cpu_s IS NOT NULL THEN interval_s END) AS secs, MAX(cpu_limit_pct) AS cl, SUM(nr_throttled) AS thr,
                    SUM(io_r) AS r, SUM(io_w) AS w, SUM(io_rios) AS rios, SUM(io_wios) AS wios, AVG(io_stall) AS iost, AVG(cpu_stall) AS cpust
             FROM account_metric_samples WHERE server_id = :sid AND account = :a AND taken_at >= :from GROUP BY b ORDER BY b',
            ['from' => $now - $seconds, 'size' => $size, 'a' => $account, 'sid' => $this->server->id()]
        );
        return array_map(static function (array $r): array {
            $secs = (float) ($r['secs'] ?? 0);
            $per = static fn (mixed $v): ?float => $v === null || $secs <= 0 ? null : round((float) $v / $secs, 1);
            return [
                't' => (int) $r['t'], 'mem' => $r['mem'] === null ? null : (int) $r['mem'], 'mem_peak' => $r['peak'] === null ? null : (int) $r['peak'], 'mem_limit_mb' => $r['ml'] === null ? null : (int) $r['ml'],
                'cpu' => $secs > 0 && $r['cpu_s'] !== null ? round((float) $r['cpu_s'] / $secs * 100, 1) : null, 'cpu_limit_pct' => $r['cl'] === null ? null : (int) $r['cl'],
                'throttled' => $r['thr'] === null ? null : (int) $r['thr'],
                'io_read_bps' => $per($r['r']), 'io_write_bps' => $per($r['w']), 'riops' => $per($r['rios']), 'wiops' => $per($r['wios']),
                'mem_limit' => $r['ml'] === null ? null : (int) $r['ml'] * 1048576, 'io_stall' => $r['iost'] === null ? null : round((float) $r['iost'], 1), 'cpu_stall' => $r['cpust'] === null ? null : round((float) $r['cpust'], 1),
            ];
        }, $rows);
    }

    /** The latest readings of a website and of its account's slice. @return array<string, mixed> */
    public function current(int $websiteId): array
    {
        $s = $this->db->fetch('SELECT * FROM site_metric_samples WHERE website_id = ? ORDER BY taken_at DESC LIMIT 1', [$websiteId]);
        $a = $s !== null && ($s['account'] ?? '') !== '' ? $this->db->fetch('SELECT * FROM account_metric_samples WHERE server_id = ? AND account = ? ORDER BY taken_at DESC LIMIT 1', [$this->server->id(), (string) $s['account']]) : null;
        $shared = $s !== null && ($s['account'] ?? '') !== '' ? (int) $this->db->scalar('SELECT COUNT(DISTINCT website_id) FROM site_metric_samples WHERE account = ? AND taken_at >= ?', [(string) $s['account'], (int) $s['taken_at'] - 900]) : 0;
        return ['site' => $s, 'account' => $a, 'sites_in_account' => $shared];
    }

    /** @return list<array<string, mixed>> */
    public function events(int $websiteId, string $range, int $limit = 50, ?int $now = null): array
    {
        $now ??= time();
        $acct = $this->db->scalar('SELECT account FROM site_metric_samples WHERE website_id = ? AND account IS NOT NULL ORDER BY taken_at DESC LIMIT 1', [$websiteId]);
        // The account's events (shared by its websites) and this website's own.
        return $this->db->fetchAll(
            'SELECT kind, severity, first_at, last_at, occurrences, detail FROM site_resource_events WHERE server_id = ? AND (website_id = ? OR (website_id IS NULL AND account = ? AND account <> \'\')) AND last_at >= ?
             ORDER BY severity = \'fault\' DESC, last_at DESC LIMIT ' . max(1, min(200, $limit)),
            [$this->server->id(), $websiteId, is_string($acct) ? $acct : '', $now - self::RANGES[self::range($range)][0]]
        );
    }

    /**
     * The ranking of websites by what they used in a range, limited to the websites the user may see.
     *
     * @param array<string, mixed> $user
     * @param array{q?: string, faults?: bool, owner?: int} $filter
     * @return list<array<string, mixed>>
     */
    public function ranking(array $user, string $range, string $sort = 'cpu', array $filter = [], int $limit = 100, ?int $now = null): array
    {
        $now ??= time();
        $range = self::range($range);
        $sort = isset(self::SORTS[$sort]) ? $sort : 'cpu';
        [$seconds, $source] = self::RANGES[$range];
        $from = $now - $seconds;
        [$cond, $params] = Scope::condition($user, 'w.owner_id');
        if (in_array($range, ['1h', '4h'], true)) {
            $agg = 'SELECT website_id, SUM(cpu_s) AS cpu_s, SUM(CASE WHEN cpu_s IS NOT NULL THEN interval_s END) AS secs_php, SUM(CASE WHEN req IS NOT NULL THEN interval_s END) AS secs_web,
                           AVG(mem_bytes) AS mem_avg, MAX(mem_bytes) AS mem_max, SUM(read_b) + SUM(write_b) AS io_b, SUM(req) AS req, SUM(bytes_sent) AS bytes, SUM(s4) AS s4, SUM(s5) AS s5,
                           SUM(rt_n) AS rt_n, SUM(rt_sum) AS rt_sum, SUM(db_q) AS db_q, SUM(db_busy) AS db_busy
                    FROM site_metric_samples WHERE taken_at >= :from GROUP BY website_id';
        } else {
            $agg = 'SELECT website_id, SUM(cpu_s) AS cpu_s, SUM(secs_php) AS secs_php, SUM(secs_web) AS secs_web,
                           AVG(mem_avg) AS mem_avg, MAX(mem_max) AS mem_max, SUM(read_b) + SUM(write_b) AS io_b, SUM(req) AS req, SUM(bytes_sent) AS bytes, SUM(s4) AS s4, SUM(s5) AS s5,
                           SUM(rt_n) AS rt_n, SUM(rt_sum) AS rt_sum, SUM(db_q) AS db_q, SUM(db_busy) AS db_busy
                    FROM site_metric_hourly WHERE bucket >= :from GROUP BY website_id';
        }
        $where = $cond;
        if (!empty($filter['owner'])) {
            $where .= ' AND w.owner_id = :own';
            $params['own'] = (int) $filter['owner'];
        }
        if (($filter['q'] ?? '') !== '') {
            $where .= ' AND w.domain LIKE :q ESCAPE \'\\\'';
            $params['q'] = '%' . addcslashes((string) $filter['q'], '%_\\') . '%';
        }
        $rows = $this->db->fetchAll(
            "SELECT w.id, w.domain, u.username AS owner, h.cpu_s, h.secs_php, h.secs_web, h.mem_avg, h.mem_max, h.io_b, h.req, h.bytes, h.s4, h.s5, h.rt_n, h.rt_sum, h.db_q, h.db_busy,
                    CASE WHEN h.secs_php > 0 THEN h.cpu_s / h.secs_php * 100 END AS cpu,
                    CASE WHEN h.rt_n > 0 THEN h.rt_sum / h.rt_n * 1000 END AS rt,
                    CASE WHEN h.db_q > 0 THEN h.db_busy / h.db_q * 1000 END AS dbt,
                    COALESCE(h.s4, 0) + COALESCE(h.s5, 0) AS errs,
                    (SELECT account FROM site_metric_samples s WHERE s.website_id = w.id AND s.account IS NOT NULL ORDER BY s.taken_at DESC LIMIT 1) AS account,
                    (SELECT COUNT(*) FROM site_resource_events e WHERE e.severity = 'fault' AND e.last_at >= :from AND (e.website_id = w.id OR (e.website_id IS NULL AND e.account = (SELECT account FROM site_metric_samples s2 WHERE s2.website_id = w.id AND s2.account IS NOT NULL ORDER BY s2.taken_at DESC LIMIT 1)))) AS faults
             FROM websites w LEFT JOIN users u ON u.id = w.owner_id JOIN ({$agg}) h ON h.website_id = w.id
             WHERE w.server_id = :sid AND {$where}",
            ['from' => $from, 'sid' => $this->server->id()] + $params
        );
        if (!empty($filter['faults'])) {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => (int) $r['faults'] > 0));
        }
        $key = self::SORTS[$sort];
        usort($rows, static function (array $a, array $b) use ($key): int {
            $x = $a[$key] === null ? -1.0 : (float) $a[$key];
            $y = $b[$key] === null ? -1.0 : (float) $b[$key];
            return $y <=> $x ?: strcmp((string) $a['domain'], (string) $b['domain']);
        });
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'domain' => (string) $r['domain'], 'owner' => $r['owner'], 'account' => $r['account'],
            'cpu' => $r['cpu'] === null ? null : round((float) $r['cpu'], 1), 'cpu_seconds' => $r['cpu_s'] === null ? null : round((float) $r['cpu_s'], 1),
            'mem_avg' => $r['mem_avg'] === null ? null : (int) $r['mem_avg'], 'mem_max' => $r['mem_max'] === null ? null : (int) $r['mem_max'],
            'io_bytes' => $r['io_b'] === null ? null : (int) $r['io_b'], 'requests' => $r['req'] === null ? null : (int) $r['req'],
            'bytes_sent' => $r['bytes'] === null ? null : (int) $r['bytes'], 'e4' => $r['s4'] === null ? null : (int) $r['s4'], 'e5' => $r['s5'] === null ? null : (int) $r['s5'],
            'errors' => $r['req'] === null ? null : (int) $r['errs'], 'faults' => (int) $r['faults'],
            'response_ms' => $r['rt'] === null ? null : round((float) $r['rt'], 1),
            'db_queries' => $r['db_q'] === null ? null : (int) $r['db_q'], 'db_avg_ms' => $r['dbt'] === null ? null : round((float) $r['dbt'], 2),
        ], array_slice($rows, 0, max(1, min(500, $limit))));
    }
}
