<?php

declare(strict_types=1);

// What waits for a job to finish: a domain chosen at deployment, and new resource limits being applied.

return [
    "ALTER TABLE compose_apps ADD COLUMN pending_domain TEXT NOT NULL DEFAULT ''",
    'ALTER TABLE compose_apps ADD COLUMN pending_ssl INTEGER NOT NULL DEFAULT 0',
    "ALTER TABLE compose_apps ADD COLUMN pending_limits TEXT NOT NULL DEFAULT ''",
];
