<?php

declare(strict_types=1);

// Containers created through NimVor (Docker or Podman): who owns each one, where it runs, and how its creation went.
// What a container is and how it runs stays in the runtime; this table is the ownership and history record.
// Environment values are never stored here.

return [
    "CREATE TABLE IF NOT EXISTS containers (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        server_id INTEGER NOT NULL,
        owner_user_id INTEGER NOT NULL,
        runtime TEXT NOT NULL,
        name TEXT NOT NULL,
        image TEXT NOT NULL,
        website_id INTEGER,
        job_id TEXT,
        status TEXT NOT NULL DEFAULT 'creating',
        error TEXT NOT NULL DEFAULT '',
        public_ports INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL,
        UNIQUE (server_id, runtime, name)
    )",
    'CREATE INDEX IF NOT EXISTS idx_containers_owner ON containers (server_id, owner_user_id)',
];
