<?php

declare(strict_types=1);

// What an administrator may change about a catalog application: its wording, the versions approved for it (tags of its
// main image, one per line) and whether accounts may update it themselves.

return [
    "ALTER TABLE container_catalog ADD COLUMN title TEXT NOT NULL DEFAULT ''",
    "ALTER TABLE container_catalog ADD COLUMN description TEXT NOT NULL DEFAULT ''",
    "ALTER TABLE container_catalog ADD COLUMN versions TEXT NOT NULL DEFAULT ''",
    'ALTER TABLE container_catalog ADD COLUMN allow_updates INTEGER NOT NULL DEFAULT 0',
];
