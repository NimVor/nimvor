<?php

declare(strict_types=1);

// Removing an installed application: the backup taken first (its agent job) and when the removal finished.

return [
    "ALTER TABLE app_installs ADD COLUMN remove_job TEXT NOT NULL DEFAULT ''",
    'ALTER TABLE app_installs ADD COLUMN removed_at TEXT NULL',
];
