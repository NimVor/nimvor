<?php

declare(strict_types=1);

// Why a tenant application is suspended: '' (it is not), 'admin', or 'account' (its owner's account is suspended,
// so it comes back when the account does).

return [
    "ALTER TABLE compose_apps ADD COLUMN suspended_reason TEXT NOT NULL DEFAULT ''",
];
