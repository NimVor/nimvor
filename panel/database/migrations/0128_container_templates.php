<?php

declare(strict_types=1);

// Catalog applications an administrator added. The built-in ones are code and are not stored here.

return [
    'CREATE TABLE container_templates (
        slug TEXT PRIMARY KEY,
        title TEXT NOT NULL,
        description TEXT NOT NULL DEFAULT \'\',
        category TEXT NOT NULL,
        compose TEXT NOT NULL,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    )',
];
