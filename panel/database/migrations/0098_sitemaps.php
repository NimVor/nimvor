<?php

declare(strict_types=1);

// Sitemaps of customers' websites: one row per website with how its sitemap.xml is generated (by hand or on a schedule),
// the choices (PHP scripts as pages, folders to leave out, extra addresses, a Sitemap line in robots.txt) and what the last
// generation did. The sitemap itself is a file in the website; the agent builds it from the website's files.

return [
    "CREATE TABLE website_sitemaps (
        website_id INTEGER NOT NULL PRIMARY KEY,
        auto INTEGER NOT NULL DEFAULT 0,
        frequency TEXT NOT NULL DEFAULT 'daily',
        include_php INTEGER NOT NULL DEFAULT 0,
        update_robots INTEGER NOT NULL DEFAULT 1,
        replace_foreign INTEGER NOT NULL DEFAULT 0,
        exclude TEXT NOT NULL DEFAULT '',
        extra TEXT NOT NULL DEFAULT '',
        last_run_at TEXT NULL,
        last_status TEXT NOT NULL DEFAULT '',
        last_message TEXT NOT NULL DEFAULT '',
        last_urls INTEGER NOT NULL DEFAULT 0,
        last_files TEXT NOT NULL DEFAULT ''
    )",
    'CREATE INDEX idx_website_sitemaps_auto ON website_sitemaps (auto)',
];
