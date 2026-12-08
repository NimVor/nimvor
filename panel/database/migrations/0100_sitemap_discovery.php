<?php

declare(strict_types=1);

// Sitemap discovery: how a website's sitemap is built ('files' = from its files, 'discover' = by visiting its pages from the
// server itself, for websites whose pages a script makes), the page limit of a discovery and the agent job of the run that is
// in progress.

return [
    "ALTER TABLE website_sitemaps ADD COLUMN mode TEXT NOT NULL DEFAULT 'files'",
    'ALTER TABLE website_sitemaps ADD COLUMN max_pages INTEGER NOT NULL DEFAULT 5000',
    "ALTER TABLE website_sitemaps ADD COLUMN last_job TEXT NOT NULL DEFAULT ''",
];
