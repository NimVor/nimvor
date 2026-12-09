<?php

declare(strict_types=1);

// The installation queue: package, component and PHP extension installs wait here and run one after another, whatever page they were started from.

return [
    <<<'SQL'
    CREATE TABLE install_queue (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        server_id INTEGER NOT NULL DEFAULT 1,
        label TEXT NOT NULL,
        action TEXT NOT NULL,
        params TEXT NOT NULL DEFAULT '{}',
        task_key TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'queued',
        job_id TEXT NOT NULL DEFAULT '',
        error TEXT NOT NULL DEFAULT '',
        user_id INTEGER NULL REFERENCES users(id) ON DELETE SET NULL,
        created_at TEXT NOT NULL,
        started_at TEXT NULL,
        finished_at TEXT NULL
    )
    SQL,
    'CREATE INDEX install_queue_status ON install_queue (server_id, status, id)',
];
