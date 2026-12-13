<?php

declare(strict_types=1);

// One-time sign-in links created through the API (a billing system sends its customer to the panel without a password). Only a hash of the
// token is stored; a link works once, for a minute.

return [
    'CREATE TABLE login_links (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        token_hash TEXT NOT NULL UNIQUE,
        user_id INTEGER NOT NULL,
        created_by INTEGER NOT NULL,
        redirect TEXT NOT NULL DEFAULT \'/\',
        created_at INTEGER NOT NULL,
        expires_at INTEGER NOT NULL,
        used_at INTEGER NULL
    )',
    'CREATE INDEX login_links_user ON login_links (user_id, expires_at)',
];
