<?php

declare(strict_types=1);

// Websites an administrator created (or marked) as local development domains.

return [
    'ALTER TABLE websites ADD COLUMN is_local INTEGER NOT NULL DEFAULT 0',
];
