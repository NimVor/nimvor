<?php

declare(strict_types=1);

// A proxy website's pool of local backends (several copies of its application), as JSON; empty means the website's single target.

return [
    "ALTER TABLE websites ADD COLUMN upstream TEXT NOT NULL DEFAULT ''",
];
