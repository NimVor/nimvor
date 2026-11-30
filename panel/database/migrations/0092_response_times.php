<?php

declare(strict_types=1);

// Response times (an administrator's opt-in: a second, small Nginx log with the request time). NULL = the timing log
// was off, or had nothing, at that sample.

return [
    'ALTER TABLE site_metric_samples ADD COLUMN rt_n INTEGER NULL',        // responses timed in the interval
    'ALTER TABLE site_metric_samples ADD COLUMN rt_sum REAL NULL',         // their request times added up (seconds)
    'ALTER TABLE site_metric_samples ADD COLUMN rt_max REAL NULL',         // the slowest (seconds)
    'ALTER TABLE site_metric_samples ADD COLUMN rt_slow1 INTEGER NULL',    // over one second
    'ALTER TABLE site_metric_samples ADD COLUMN rt_slow3 INTEGER NULL',    // over three seconds
    'ALTER TABLE site_metric_hourly ADD COLUMN rt_n INTEGER NULL',
    'ALTER TABLE site_metric_hourly ADD COLUMN rt_sum REAL NULL',
    'ALTER TABLE site_metric_hourly ADD COLUMN rt_max REAL NULL',
    'ALTER TABLE site_metric_hourly ADD COLUMN rt_slow1 INTEGER NULL',
    'ALTER TABLE site_metric_hourly ADD COLUMN rt_slow3 INTEGER NULL',
];
