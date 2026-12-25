<?php

declare(strict_types=1);

// Which website serves which container or Compose application: a reverse-proxy website whose target is the published
// 127.0.0.1 port of the container. kind is "container" (containers.id) or "compose" (compose_apps.id).

return [
    "CREATE TABLE IF NOT EXISTS container_sites (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        server_id INTEGER NOT NULL,
        kind TEXT NOT NULL,
        ref_id INTEGER NOT NULL,
        website_id INTEGER NOT NULL,
        port INTEGER NOT NULL,
        scheme TEXT NOT NULL DEFAULT 'http',
        created_at TEXT NOT NULL,
        UNIQUE (website_id)
    )",
    'CREATE INDEX IF NOT EXISTS idx_container_sites_ref ON container_sites (server_id, kind, ref_id)',
];
