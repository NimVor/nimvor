<?php

declare(strict_types=1);

// Copies of application backups kept off this server: which backup storages receive them, how many each keeps, and
// what hosting accounts may do with their backups.

return [
    'CREATE TABLE IF NOT EXISTS container_backup_destinations (
        storage_id INTEGER PRIMARY KEY REFERENCES backup_storages(id) ON DELETE CASCADE,
        keep INTEGER NOT NULL DEFAULT 14
    )',
    'CREATE TABLE IF NOT EXISTS container_backup_policy (
        id INTEGER PRIMARY KEY CHECK (id = 1),
        customer_download INTEGER NOT NULL DEFAULT 0,
        customer_delete INTEGER NOT NULL DEFAULT 1
    )',
];
