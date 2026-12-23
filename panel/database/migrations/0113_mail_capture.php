<?php

declare(strict_types=1);

// Mail capture per website: its PHP mail() goes to the development mail inbox instead of being delivered. Off by default.

return [
    'ALTER TABLE websites ADD COLUMN mail_capture INTEGER NOT NULL DEFAULT 0',
];
