<?php

declare(strict_types=1);

// Compose applications created through NimVor: who owns each one and how its last deployment went. The files and the
// containers live on the server; environment values are never stored here.

return [
    "CREATE TABLE IF NOT EXISTS compose_apps (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        server_id INTEGER NOT NULL,
        owner_user_id INTEGER NOT NULL,
        name TEXT NOT NULL,
        job_id TEXT,
        status TEXT NOT NULL DEFAULT 'deploying',
        deployed INTEGER NOT NULL DEFAULT 0,
        error TEXT NOT NULL DEFAULT '',
        public_ports INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL,
        UNIQUE (server_id, name)
    )",
    'CREATE INDEX IF NOT EXISTS idx_compose_apps_owner ON compose_apps (server_id, owner_user_id)',
];
