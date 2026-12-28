<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Database\Connection;
use NimVor\Support\ValidationException;

/**
 * What administrators decide about the catalog: which templates accounts may deploy, what each reserves, its wording,
 * the versions approved for it, whether it is deprecated, and which plans include it. The templates themselves (images,
 * volumes, ports, health checks) are reviewed code, not editable here.
 */
final class ContainerCatalogPolicy
{
    private const DEFAULTS = ['customer_enabled' => 0, 'deprecated' => 0, 'cpu_percent' => 50, 'memory_mb' => 512, 'title' => '', 'description' => '', 'versions' => '', 'allow_updates' => 0];

    public function __construct(private readonly Connection $db, private readonly AuditLogger $audit)
    {
    }

    /** @return array<string, mixed> the stored policy, or the defaults */
    public function get(string $slug): array
    {
        return $this->db->fetch('SELECT * FROM container_catalog WHERE slug = ?', [$slug]) ?? ['slug' => $slug, 'memory_mb' => ContainerTemplateCatalog::MEMORY_MB[$slug] ?? self::DEFAULTS['memory_mb']] + self::DEFAULTS;
    }

    /** The upstream release ahead of the newest version accounts can get here, if any. */
    public function newerRelease(AppUpdateService $releases, string $slug): ?string
    {
        return $releases->newerThanTag($slug, self::versions($this->get($slug))[0] ?? ContainerTemplateCatalog::defaultVersion($slug));
    }

    /**
     * Tells administrators, once for each version, about releases of the applications offered to accounts.
     */
    public function announceReleases(AppUpdateService $releases, NotificationService $notifications): void
    {
        foreach ($this->all() as $slug => $policy) {
            $version = (int) $policy['customer_enabled'] === 1 ? $this->newerRelease($releases, (string) $slug) : null;
            if ($version !== null) {
                $notifications->notify("container-release-{$slug}-{$version}", 'container', 'info', "A newer release of {$slug} is out: {$version}", [
                    'body' => 'Accounts keep the approved versions until you add this one.', 'link' => '/containers/catalog/' . $slug,
                ]);
            }
        }
    }

    /** @return array<string, array<string, mixed>> policies stored, by slug */
    public function all(): array
    {
        return array_column($this->db->fetchAll('SELECT * FROM container_catalog'), null, 'slug');
    }

    /** The template with the administrator's wording. @param array<string, mixed> $t @return array<string, mixed> */
    public function worded(array $t, ?array $policy = null): array
    {
        $policy ??= $this->get((string) $t['slug']);
        foreach (['title', 'description'] as $k) {
            if ((string) ($policy[$k] ?? '') !== '') {
                $t[$k] = (string) $policy[$k];
            }
        }
        return $t;
    }

    /** @return list<string> */
    public static function versions(array $policy): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", (string) ($policy['versions'] ?? '')))));
    }

    /**
     * @param array<string, string> $input
     */
    public function save(string $slug, array $input, int $actorId): void
    {
        $errors = [];
        $int = static function (string $key, int $min, int $max, string $what) use ($input, &$errors): int {
            $v = filter_var($input[$key] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
            if ($v === false) {
                $errors[$key] = "$what: enter a number from $min to $max.";
                return $min;
            }
            return $v;
        };
        $cpu = $int('cpu_percent', 5, 6400, 'CPU');
        $memory = $int('memory_mb', 64, 262144, 'Memory');
        $title = trim((string) ($input['title'] ?? ''));
        $description = trim(preg_replace('/\s+/', ' ', (string) ($input['description'] ?? '')) ?? '');
        if (mb_strlen($title) > 60) {
            $errors['title'] = 'At most 60 characters.';
        }
        if (mb_strlen($description) > 300) {
            $errors['description'] = 'At most 300 characters.';
        }
        $versions = [];
        foreach (preg_split('/[\s,]+/', (string) ($input['versions'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $tag) {
            if (!preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}$/', $tag) || $tag === 'latest') {
                $errors['versions'] = 'Give image tags such as 6.85-alpine, one per line. “latest” is not a version.';
                break;
            }
            $versions[$tag] = true;
        }
        if (count($versions) > 10) {
            $errors['versions'] = 'At most 10 versions.';
        }
        $enabled = ($input['customer_enabled'] ?? '') === '1';
        if ($enabled && isset(ContainerTemplateCatalog::NOT_FOR_ACCOUNTS[$slug])) {
            $errors['customer_enabled'] = ContainerTemplateCatalog::NOT_FOR_ACCOUNTS[$slug];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $row = [$slug, $enabled ? 1 : 0, ($input['deprecated'] ?? '') === '1' ? 1 : 0, $cpu, $memory, $title, $description, implode("\n", array_keys($versions)), ($input['allow_updates'] ?? '') === '1' ? 1 : 0, gmdate('c')];
        $this->db->run(
            'INSERT INTO container_catalog (slug, customer_enabled, deprecated, cpu_percent, memory_mb, title, description, versions, allow_updates, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(slug) DO UPDATE SET customer_enabled = excluded.customer_enabled, deprecated = excluded.deprecated, cpu_percent = excluded.cpu_percent, memory_mb = excluded.memory_mb,
             title = excluded.title, description = excluded.description, versions = excluded.versions, allow_updates = excluded.allow_updates, updated_at = excluded.updated_at',
            $row
        );
        $this->audit->record('container_catalog.save', 'container_catalog', $slug, AuditLogger::SUCCESS, ['offered' => $enabled, 'cpu_percent' => $cpu, 'memory_mb' => $memory], $actorId);
    }

    /** Whether the plan's feature list turns Containers on (it is off unless a list does). */
    public function planShowsContainers(int $planId): bool
    {
        return $this->db->scalar("SELECT 1 FROM plans p JOIN feature_list_enabled f ON f.list_id = p.feature_list_id AND f.feature = 'containers' WHERE p.id = ?", [$planId]) !== null;
    }

    /** Every plan, with what it allocates to containers and the applications it lists. @return list<array<string, mixed>> */
    public function plans(): array
    {
        $plans = $this->db->fetchAll('SELECT p.id, p.name, p.max_containers, p.max_running_containers, p.container_cpu_percent, p.container_memory_mb, p.container_storage_mb, p.max_container_domains, p.container_backup_mb, p.container_updates, u.username AS owner_name FROM plans p LEFT JOIN users u ON u.id = p.owner_id ORDER BY u.username IS NOT NULL, u.username, p.name');
        foreach ($plans as &$p) {
            $p['apps'] = array_column($this->db->fetchAll('SELECT slug FROM plan_container_apps WHERE plan_id = ? ORDER BY slug', [(int) $p['id']]), 'slug');
        }
        return $plans;
    }

    /**
     * The numbers of a plan's container allocation, checked.
     *
     * @param array<string, string> $input
     * @return array<string, int>
     */
    public static function planValues(array $input): array
    {
        $values = [];
        foreach (['max_containers' => 1000, 'max_running_containers' => 1000, 'container_cpu_percent' => 100000, 'container_memory_mb' => 2097152, 'container_storage_mb' => 104857600, 'max_container_domains' => 1000, 'container_backup_mb' => 104857600] as $k => $max) {
            $v = filter_var(($input[$k] ?? '') === '' ? '0' : $input[$k], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => $max]]);
            if ($v === false) {
                throw new ValidationException([$k => "Enter a number from 0 to $max."]);
            }
            $values[$k] = $v;
        }
        return $values;
    }

    /**
     * @param array<string, string> $input
     * @param list<string> $apps the applications the plan is limited to; none means every offered one
     */
    public function savePlan(int $planId, array $input, array $apps, int $actorId): void
    {
        if ($this->db->scalar('SELECT id FROM plans WHERE id = ?', [$planId]) === null) {
            throw new ValidationException(['plan' => 'That plan no longer exists.']);
        }
        $values = self::planValues($input);
        $apps = array_values(array_unique(array_filter($apps, static fn ($a): bool => is_string($a) && ContainerTemplateCatalog::find($a) !== null && !isset(ContainerTemplateCatalog::NOT_FOR_ACCOUNTS[$a]))));
        $this->db->transaction(function () use ($planId, $values, $apps, $input): void {
            $this->db->run('UPDATE plans SET max_containers = ?, max_running_containers = ?, container_cpu_percent = ?, container_memory_mb = ?, container_storage_mb = ?, max_container_domains = ?, container_backup_mb = ?, container_updates = ?, updated_at = ? WHERE id = ?', [...array_values($values), ($input['container_updates'] ?? '') === '1' ? 1 : 0, gmdate('c'), $planId]);
            $this->db->run('DELETE FROM plan_container_apps WHERE plan_id = ?', [$planId]);
            foreach ($apps as $slug) {
                $this->db->run('INSERT INTO plan_container_apps (plan_id, slug) VALUES (?, ?)', [$planId, $slug]);
            }
        });
        $this->audit->record('container_catalog.plan', 'plan', (string) $planId, AuditLogger::SUCCESS, $values + ['apps' => $apps], $actorId);
    }
}
