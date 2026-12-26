<?php

declare(strict_types=1);

// The busiest container's share of its CPU limit, for the alert.

return [
    'ALTER TABLE container_usage ADD COLUMN cpu_peak_percent REAL NOT NULL DEFAULT 0',
];
