<?php

declare(strict_types=1);

// Which NimVor versions this panel has run, in order: the "New" badges mark what came with the last two updates applied here.

return [
    'CREATE TABLE version_history (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        version TEXT NOT NULL,
        seen_at TEXT NOT NULL,
        assumed INTEGER NOT NULL DEFAULT 0
    )',
];
