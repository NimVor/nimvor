<?php

declare(strict_types=1);

// The check of the copy stored off the server: downloaded from remote storage and read end to end, apart from the check of the local copy.

return [
    "ALTER TABLE backups ADD COLUMN remote_verify_job TEXT NOT NULL DEFAULT ''",
    'ALTER TABLE backups ADD COLUMN remote_verify_ok INTEGER NULL',
    'ALTER TABLE backups ADD COLUMN remote_verified_at TEXT NULL',
    "ALTER TABLE backups ADD COLUMN remote_verify_detail TEXT NOT NULL DEFAULT ''",
];
