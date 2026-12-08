<?php

declare(strict_types=1);

// Feature lists an administrator allows resellers to put on their own plans.

return [
    'ALTER TABLE feature_lists ADD COLUMN reseller_usable INTEGER NOT NULL DEFAULT 0',
];
