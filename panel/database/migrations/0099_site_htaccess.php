<?php

declare(strict_types=1);

// Whether Apache reads a website's .htaccess files: '' = never (the default, so a website behaves the same on Nginx and
// Apache), 'common' = rewrites, redirects, headers, error pages and expiry, 'all' = every directive. Nginx ignores it.

return [
    "ALTER TABLE websites ADD COLUMN htaccess TEXT NOT NULL DEFAULT ''",
];
