<?php

declare(strict_types=1);

// Internet radio (streams run by the agent): the player settings of each stream, a sample of its listeners and traffic
// taken on every scheduler pass or page refresh, and a small counter that limits requests to the public player.
// A stream belongs to its account (the website's system user), which is how customers are matched to their streams.

return [
    'CREATE TABLE radio_settings (
        server_id INTEGER NOT NULL,
        stream_id TEXT NOT NULL,
        player_json TEXT NOT NULL DEFAULT \'{}\',
        updated_at INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (server_id, stream_id)
    )',
    'CREATE TABLE radio_samples (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        server_id INTEGER NOT NULL,
        stream_id TEXT NOT NULL,
        sampled_at INTEGER NOT NULL,
        reachable INTEGER NOT NULL DEFAULT 0,
        online INTEGER NOT NULL DEFAULT 0,
        listeners INTEGER NULL,
        peak INTEGER NULL,
        bitrate INTEGER NULL,
        bytes_total INTEGER NULL,
        bytes_delta INTEGER NULL
    )',
    'CREATE INDEX idx_radio_samples_stream ON radio_samples (server_id, stream_id, sampled_at)',
    'CREATE TABLE radio_hits (
        bucket TEXT NOT NULL,
        minute INTEGER NOT NULL,
        hits INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (bucket, minute)
    )',
];
