<?php

declare(strict_types=1);

// Database activity per website (MariaDB per-user statistics: a database user belongs to exactly one website) and
// the accounts' pressure stall time (PSI: how long tasks waited for the disk or the CPU). NULL = not measured.

return [
    'ALTER TABLE site_metric_samples ADD COLUMN db_cpu REAL NULL',      // CPU seconds the website's database users used in the interval
    'ALTER TABLE site_metric_samples ADD COLUMN db_busy REAL NULL',     // seconds their statements ran
    'ALTER TABLE site_metric_samples ADD COLUMN db_q INTEGER NULL',     // statements they ran
    'ALTER TABLE site_metric_samples ADD COLUMN db_rows INTEGER NULL',  // rows they read
    'ALTER TABLE site_metric_hourly ADD COLUMN secs_db REAL NULL',      // seconds of interval in which the database users were measured
    'ALTER TABLE site_metric_hourly ADD COLUMN db_cpu REAL NULL',
    'ALTER TABLE site_metric_hourly ADD COLUMN db_busy REAL NULL',
    'ALTER TABLE site_metric_hourly ADD COLUMN db_q INTEGER NULL',
    'ALTER TABLE site_metric_hourly ADD COLUMN db_rows INTEGER NULL',
    'ALTER TABLE account_metric_samples ADD COLUMN io_stall REAL NULL',  // percent of the interval some task waited for the disk
    'ALTER TABLE account_metric_samples ADD COLUMN cpu_stall REAL NULL',
    <<<'SQL'
    CREATE TABLE db_user_state (
        server_id INTEGER NOT NULL DEFAULT 1,
        username TEXT NOT NULL,
        taken_at INTEGER NOT NULL,
        counters TEXT NOT NULL,
        PRIMARY KEY (server_id, username)
    )
    SQL,
];
