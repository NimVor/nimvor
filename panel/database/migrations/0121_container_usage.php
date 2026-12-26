<?php

declare(strict_types=1);

// What hosting accounts' applications used, sampled by the scheduler and kept for a week, and the last measured size of
// each application's volumes.

return [
    'CREATE TABLE container_usage (
        app_id INTEGER NOT NULL,
        sampled_at INTEGER NOT NULL,
        cpu_percent REAL NOT NULL,
        mem_bytes INTEGER NOT NULL,
        mem_peak_percent REAL NOT NULL,
        net_rx_bytes INTEGER NOT NULL,
        net_tx_bytes INTEGER NOT NULL,
        down INTEGER NOT NULL,
        restarts INTEGER NOT NULL
    )',
    'CREATE INDEX container_usage_app ON container_usage (app_id, sampled_at)',
    'ALTER TABLE compose_apps ADD COLUMN storage_mb REAL NOT NULL DEFAULT 0',
    'ALTER TABLE compose_apps ADD COLUMN storage_at INTEGER NOT NULL DEFAULT 0',
];
