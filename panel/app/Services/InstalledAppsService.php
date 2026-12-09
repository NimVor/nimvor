<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Database\Connection;
use NimVor\Hosting\Scope;

/** Every application the installer put on the websites a person may see: one list across all of them. */
final class InstalledAppsService
{
    public function __construct(private readonly Connection $db, private readonly ServerContext $server)
    {
    }

    /**
     * Finished, running and being-removed installations (a removed or failed one is not an installed application), newest first.
     *
     * @param array<string, mixed> $user
     * @return list<array<string, mixed>>
     */
    public function forActor(array $user, string $search = ''): array
    {
        [$cond, $params] = Scope::condition($user, 'w.owner_id');
        $rows = $this->db->fetchAll(
            "SELECT a.*, w.domain, w.https, d.name AS database_name, u.username AS owner_name
             FROM app_installs a
             JOIN websites w ON w.id = a.website_id
             LEFT JOIN databases d ON d.id = a.database_id
             LEFT JOIN users u ON u.id = w.owner_id
             WHERE w.server_id = :server AND a.status IN ('succeeded', 'running', 'removing') AND {$cond}
             ORDER BY a.id DESC",
            ['server' => $this->server->id()] + $params
        );
        $search = mb_strtolower(trim($search));
        if ($search === '') {
            return $rows;
        }
        return array_values(array_filter($rows, static fn (array $r): bool => str_contains(mb_strtolower((string) $r['app'] . ' ' . (AppInstallerService::APPS[$r['app']]['title'] ?? '') . ' ' . $r['domain'] . ' ' . $r['path']), $search)));
    }
}
