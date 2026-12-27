<?php

declare(strict_types=1);

// Backups and updates of hosting accounts' applications. Backup space is plans.container_backup_mb (0: no backups).

return [
    'ALTER TABLE plans ADD COLUMN container_updates INTEGER NOT NULL DEFAULT 1',
    "ALTER TABLE compose_apps ADD COLUMN backup_schedule TEXT NOT NULL DEFAULT ''",
    'ALTER TABLE compose_apps ADD COLUMN backup_keep INTEGER NOT NULL DEFAULT 3',
    'ALTER TABLE compose_apps ADD COLUMN backup_last_at INTEGER NOT NULL DEFAULT 0',
    "ALTER TABLE compose_apps ADD COLUMN pending_version TEXT NOT NULL DEFAULT ''",
];
