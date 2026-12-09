<?php

declare(strict_types=1);

// Outgoing webhooks: where account events are sent (for billing systems and other automation) and what happened to each delivery.

return [
    <<<'SQL'
    CREATE TABLE outgoing_webhook_endpoints (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        url TEXT NOT NULL,
        secret_enc TEXT NOT NULL,
        events TEXT NOT NULL DEFAULT '*',
        active INTEGER NOT NULL DEFAULT 1,
        created_by INTEGER NULL REFERENCES users(id) ON DELETE SET NULL,
        created_at TEXT NOT NULL,
        last_status INTEGER NULL,
        last_at TEXT NULL
    )
    SQL,
    <<<'SQL'
    CREATE TABLE outgoing_webhook_deliveries (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        endpoint_id INTEGER NOT NULL REFERENCES outgoing_webhook_endpoints(id) ON DELETE CASCADE,
        uid TEXT NOT NULL,
        event TEXT NOT NULL,
        payload TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'pending',
        attempts INTEGER NOT NULL DEFAULT 0,
        response_code INTEGER NULL,
        error TEXT NOT NULL DEFAULT '',
        next_attempt_at INTEGER NOT NULL,
        created_at TEXT NOT NULL,
        delivered_at TEXT NULL
    )
    SQL,
    'CREATE INDEX outgoing_webhook_deliveries_due ON outgoing_webhook_deliveries (status, next_attempt_at)',
    'CREATE INDEX outgoing_webhook_deliveries_endpoint ON outgoing_webhook_deliveries (endpoint_id, id)',
];
