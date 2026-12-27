<?php

declare(strict_types=1);

// What happens when an account's applications hold more than its plan's container storage.
return [
    'CREATE TABLE IF NOT EXISTS container_enforcement (id INTEGER PRIMARY KEY CHECK (id = 1), stop_over_storage INTEGER NOT NULL DEFAULT 0)',
];
