<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Database\Connection;
use NimVor\Hosting\Scope;
use NimVor\Support\UserFacingException;
use NimVor\Support\ValidationException;

/**
 * Hosting plans. Administrators manage global plans; resellers manage
 * their own plans and can only assign those to their customers.
 */
final class PlanService
{
    public const FIELDS = [
        'disk_quota_mb' => 'Disk space quota (MB)',
        'bandwidth_mb' => 'Monthly bandwidth (MB)',
        'max_websites' => 'Websites',
        'max_subdomains' => 'Subdomains',
        'max_parked_domains' => 'Parked domains (aliases)',
        'max_addon_domains' => 'Addon domains',
        'max_databases' => 'SQL databases',
        'max_ftp_accounts' => 'FTP accounts',
        'max_email_accounts' => 'Email accounts',
        'max_email_quota_mb' => 'Max quota per email address (MB)',
        'max_cron_jobs' => 'Cron jobs',
        'max_workers' => 'Workers (applications)',
        'max_customers' => 'Customers (resellers)',
        'max_radio_streams' => 'Radio: streams',
        'radio_listeners' => 'Radio: listeners per stream',
        'radio_traffic_mb' => 'Radio: monthly traffic (MB)',
    ];

    /** Resource limits (cgroups): field => [label, minimum when set, maximum, unit] */
    public const LIMITS = [
        'cpu_percent' => ['CPU', 10, 12800, '% (100 = one core)'],
        'memory_mb' => ['Memory', 64, 2097152, 'MB'],
        'tasks_max' => ['Processes and threads', 16, 1048576, ''],
        'io_read_mbps' => ['Disk reads', 1, 100000, 'MB/s'],
        'io_write_mbps' => ['Disk writes', 1, 100000, 'MB/s'],
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * Plans the actor may see and assign.
     *
     * @param array<string, mixed> $actor
     * @return list<array<string, mixed>>
     */
    public function visible(array $actor): array
    {
        $sql = 'SELECT p.*, (SELECT COUNT(*) FROM users u WHERE u.plan_id = p.id) AS users, o.username AS owner_name FROM plans p LEFT JOIN users o ON o.id = p.owner_id';
        return Scope::isAll($actor)
            ? $this->db->fetchAll($sql . ' ORDER BY p.owner_id IS NOT NULL, p.name')
            : $this->db->fetchAll($sql . ' WHERE p.owner_id = ? ORDER BY p.name', [(int) $actor['id']]);
    }

    /**
     * @param array<string, mixed> $actor
     * @return array<string, mixed>|null
     */
    public function find(array $actor, int $id): ?array
    {
        foreach ($this->visible($actor) as $p) {
            if ((int) $p['id'] === $id) {
                return $p;
            }
        }
        return null;
    }

    /** @param array<string, mixed> $actor */
    public function assertAssignable(array $actor, ?int $planId): void
    {
        if ($planId !== null && $this->find($actor, $planId) === null) {
            throw new ValidationException(['plan_id' => 'Choose one of your plans.']);
        }
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $input
     */
    public function save(array $actor, ?int $id, array $input): int
    {
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 60) {
            $errors['name'] = 'Enter a name (up to 60 characters).';
        }
        $desc = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($desc) > 300) {
            $errors['description'] = 'Keep the description under 300 characters.';
        }
        $vals = [];
        foreach (array_keys(self::FIELDS) as $f) {
            $v = filter_var($input[$f] ?? 0, FILTER_VALIDATE_INT);
            if ($v === false || $v < 0 || $v > 10_000_000) {
                $errors[$f] = 'Enter 0 (unlimited) or a positive number.';
                continue;
            }
            $vals[$f] = $v;
        }
        $limits = [];
        foreach (self::LIMITS as $f => [$label, $min, $max]) {
            $v = filter_var($input[$f] ?? 0, FILTER_VALIDATE_INT);
            if ($v === false || ($v !== 0 && ($v < $min || $v > $max))) {
                $errors[$f] = 'Enter 0 (no limit) or ' . $min . '–' . $max . '.';
                continue;
            }
            $limits[$f] = $v;
        }
        $ownerId = Scope::isAll($actor) ? null : (int) $actor['id'];
        if (!Scope::isAll($actor)) {
            $vals['max_customers'] = 0; // customers of resellers cannot resell
        }
        // Feature lists are chosen by administrators; resellers' plans are
        // bounded by the reseller's own plan instead.
        $featureList = null;
        // A reseller chooses only among the lists an administrator allowed them; their customers then get what the list AND the
        // reseller's own plan both include (the feature service intersects the two).
        $setList = Scope::isAll($actor) || array_key_exists('feature_list_id', $input);
        if ($setList && ($input['feature_list_id'] ?? '') !== '') {
            $featureList = (int) $input['feature_list_id'];
            $usable = Scope::isAll($actor) ? '' : ' AND (reseller_usable = 1 OR id = ' . (int) ($id !== null ? $this->db->scalar('SELECT COALESCE(feature_list_id, 0) FROM plans WHERE id = ?', [$id]) : 0) . ')';
            if ($this->db->scalar('SELECT id FROM feature_lists WHERE id = ?' . $usable, [$featureList]) === null) {
                $errors['feature_list_id'] = 'Choose one of the feature lists offered.';
            }
        }
        $dup = $this->db->scalar('SELECT id FROM plans WHERE COALESCE(owner_id, 0) = ? AND name = ? AND id != ?', [$ownerId ?? 0, $name, $id ?? 0]);
        if ($dup !== null) {
            $errors['name'] = 'You already have a plan with this name.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $now = gmdate('c');
        $cols = array_keys(self::FIELDS);
        if ($id === null) {
            $this->db->run(
                'INSERT INTO plans (owner_id, name, description, ' . implode(', ', $cols) . ', created_at, updated_at) VALUES (?, ?, ?, ' . implode(', ', array_fill(0, count($cols), '?')) . ', ?, ?)',
                array_merge([$ownerId, $name, $desc], array_map(static fn (string $c): int => $vals[$c], $cols), [$now, $now])
            );
            $id = $this->db->lastInsertId();
        } else {
            if ($this->find($actor, $id) === null) {
                throw new UserFacingException('Plan not found.');
            }
            $this->db->run(
                'UPDATE plans SET name = ?, description = ?, ' . implode(', ', array_map(static fn (string $c): string => $c . ' = ?', $cols)) . ', updated_at = ? WHERE id = ?',
                array_merge([$name, $desc], array_map(static fn (string $c): int => $vals[$c], $cols), [$now, $id])
            );
        }
        if ($setList) {
            $this->db->run('UPDATE plans SET feature_list_id = ? WHERE id = ?', [$featureList, $id]);
        }
        // FFmpeg: a reseller's plan grants it only while the reseller's own plan does too.
        $ffmpeg = !empty($input['ffmpeg']) && $input['ffmpeg'] !== '0';
        $this->db->run('UPDATE plans SET ffmpeg = ? WHERE id = ?', [$ffmpeg ? 1 : 0, $id]);
        $this->db->run('UPDATE plans SET ' . implode(', ', array_map(static fn (string $c): string => $c . ' = ?', array_keys($limits))) . ' WHERE id = ?', array_merge(array_values($limits), [$id]));
        $this->audit->record('plan.save', 'plan', (string) $id, AuditLogger::SUCCESS, ['name' => $name, 'feature_list_id' => $featureList, 'ffmpeg' => $ffmpeg] + $vals + $limits);
        return $id;
    }

    /** @param array<string, mixed> $actor */
    public function delete(array $actor, int $id): void
    {
        $p = $this->find($actor, $id) ?? throw new UserFacingException('Plan not found.');
        if ((int) $p['users'] > 0) {
            throw new UserFacingException('This plan is still assigned to ' . (int) $p['users'] . ' user(s).', '', 'Move them to another plan first.');
        }
        $this->db->run('DELETE FROM plans WHERE id = ?', [$id]);
        $this->audit->record('plan.delete', 'plan', (string) $id, AuditLogger::SUCCESS, ['name' => $p['name']]);
    }
}
