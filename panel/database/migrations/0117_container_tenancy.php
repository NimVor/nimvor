<?php

declare(strict_types=1);

// Multi-tenant containers: what a hosting plan allocates (for containers, 0 means none, not unlimited), which
// catalog applications are offered to customers, and what each application reserves.

return [
    'ALTER TABLE plans ADD COLUMN max_containers INTEGER NOT NULL DEFAULT 0',
    'ALTER TABLE plans ADD COLUMN max_running_containers INTEGER NOT NULL DEFAULT 0',
    'ALTER TABLE plans ADD COLUMN container_cpu_percent INTEGER NOT NULL DEFAULT 0',
    'ALTER TABLE plans ADD COLUMN container_memory_mb INTEGER NOT NULL DEFAULT 0',
    'ALTER TABLE plans ADD COLUMN container_storage_mb INTEGER NOT NULL DEFAULT 0',
    'ALTER TABLE plans ADD COLUMN container_backup_mb INTEGER NOT NULL DEFAULT 0',
    'ALTER TABLE plans ADD COLUMN max_container_domains INTEGER NOT NULL DEFAULT 0',
    "CREATE TABLE IF NOT EXISTS container_catalog (
        slug TEXT PRIMARY KEY,
        customer_enabled INTEGER NOT NULL DEFAULT 0,
        deprecated INTEGER NOT NULL DEFAULT 0,
        cpu_percent INTEGER NOT NULL,
        memory_mb INTEGER NOT NULL,
        updated_at TEXT NOT NULL
    )",
    "CREATE TABLE IF NOT EXISTS plan_container_apps (
        plan_id INTEGER NOT NULL REFERENCES plans(id) ON DELETE CASCADE,
        slug TEXT NOT NULL,
        PRIMARY KEY (plan_id, slug)
    )",
    "ALTER TABLE compose_apps ADD COLUMN template TEXT NOT NULL DEFAULT ''",
    "ALTER TABLE compose_apps ADD COLUMN version TEXT NOT NULL DEFAULT ''",
    // What the application holds against its owner's plan; 0 for applications administrators write themselves.
    'ALTER TABLE compose_apps ADD COLUMN containers INTEGER NOT NULL DEFAULT 0',
    'ALTER TABLE compose_apps ADD COLUMN cpu_percent INTEGER NOT NULL DEFAULT 0',
    'ALTER TABLE compose_apps ADD COLUMN memory_mb INTEGER NOT NULL DEFAULT 0',
    'ALTER TABLE compose_apps ADD COLUMN running INTEGER NOT NULL DEFAULT 1',
    'ALTER TABLE compose_apps ADD COLUMN suspended INTEGER NOT NULL DEFAULT 0',
];
