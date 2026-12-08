<?php

declare(strict_types=1);

// Who suspended an account: a reseller may lift only a suspension they made themselves, never an administrator's.

return [
    'ALTER TABLE users ADD COLUMN suspended_by INTEGER',
];
