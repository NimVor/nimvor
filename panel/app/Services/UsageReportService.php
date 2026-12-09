<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Database\Connection;
use NimVor\Repositories\UserRepository;

/** What each hosting account uses against its plan: the figures behind billing and capacity decisions, as a table and as CSV. */
final class UsageReportService
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly PlanLimits $limits,
        private readonly Connection $db,
    ) {
    }

    /**
     * One row per hosting account the actor may manage (customers and resellers).
     *
     * @param array<string, mixed> $actor
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, mixed>>}
     */
    public function build(array $actor): array
    {
        $columns = [];
        $rows = [];
        foreach ($this->users->manageableBy($actor) as $u) {
            if (($u['role_scope'] ?? 'all') !== 'own') {
                continue;
            }
            $usage = [];
            foreach ($this->limits->usage((int) $u['id']) as $r) {
                $usage[$r['key']] = ['used' => (int) $r['used'], 'limit' => (int) $r['limit']];
                $columns[$r['key']] = $r['label'];
            }
            $owners = $this->limits->owners((int) $u['id']);
            $in = implode(',', array_map('intval', $owners));
            $rows[] = [
                'username' => (string) $u['username'], 'email' => (string) $u['email'], 'plan' => (string) ($u['plan_name'] ?? ''),
                'suspended' => !empty($u['suspended']),
                'websites' => $in === '' ? 0 : (int) $this->db->scalar("SELECT COUNT(*) FROM websites WHERE owner_id IN ({$in})"),
                'usage' => $usage,
            ];
        }
        $cols = [];
        foreach ($columns as $k => $label) {
            $cols[] = ['key' => $k, 'label' => $label];
        }
        return ['columns' => $cols, 'rows' => $rows];
    }

    /** CSV text of the report; a cell that a spreadsheet could read as a formula is neutralised. */
    public function csv(array $report): string
    {
        $out = fopen('php://temp', 'w+');
        $head = ['Account', 'Email', 'Plan', 'Suspended', 'Websites'];
        foreach ($report['columns'] as $c) {
            $head[] = $c['label'] . ' used';
            $head[] = $c['label'] . ' limit';
        }
        fputcsv($out, array_map([self::class, 'cell'], $head), ',', '"', '');
        foreach ($report['rows'] as $r) {
            $line = [$r['username'], $r['email'], $r['plan'], $r['suspended'] ? 'yes' : 'no', $r['websites']];
            foreach ($report['columns'] as $c) {
                $u = $r['usage'][$c['key']] ?? null;
                $line[] = $u === null ? '' : $u['used'];
                $line[] = $u === null ? '' : ($u['limit'] > 0 ? $u['limit'] : 'unlimited');
            }
            fputcsv($out, array_map([self::class, 'cell'], $line), ',', '"', '');
        }
        rewind($out);
        return (string) stream_get_contents($out);
    }

    public static function cell(mixed $v): string
    {
        $s = (string) $v;
        return $s !== '' && strpbrk($s[0], "=+-@\t\r") !== false && !is_numeric($s) ? "'" . $s : $s;
    }
}
