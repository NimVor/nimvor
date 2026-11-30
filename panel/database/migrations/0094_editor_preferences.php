<?php

declare(strict_types=1);

// Per-user code editor settings (theme, font size, tab size, word wrap, minimap, auto-save, ...) as one JSON object.
// Empty means the editor's defaults.
return [
    "ALTER TABLE users ADD COLUMN editor_prefs TEXT NOT NULL DEFAULT ''",
];
