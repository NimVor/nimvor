<?php

declare(strict_types=1);

// Restore drill: the agent job that read a backup end to end, and what it found.

return [
    "ALTER TABLE backups ADD COLUMN verify_job TEXT NOT NULL DEFAULT ''",
    'ALTER TABLE backups ADD COLUMN verify_ok INTEGER NULL',
    'ALTER TABLE backups ADD COLUMN verified_at TEXT NULL',
    "ALTER TABLE backups ADD COLUMN verify_detail TEXT NOT NULL DEFAULT ''",
];
