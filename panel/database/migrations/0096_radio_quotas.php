<?php

declare(strict_types=1);

// Radio plan limits: the most listeners one stream of the plan may allow and the traffic the plan's radio streams may
// send in a month (0 = unlimited, as for every plan limit). A sample now records the account of its stream (a plan
// counts by owner) and whether the stream's service was running.

return [
    'ALTER TABLE plans ADD COLUMN radio_listeners INTEGER NOT NULL DEFAULT 0',
    'ALTER TABLE plans ADD COLUMN radio_traffic_mb INTEGER NOT NULL DEFAULT 0',
    "ALTER TABLE radio_samples ADD COLUMN account TEXT NOT NULL DEFAULT ''",
    'ALTER TABLE radio_samples ADD COLUMN active INTEGER NOT NULL DEFAULT 1',
    'CREATE INDEX idx_radio_samples_account ON radio_samples (account, sampled_at)',
];
