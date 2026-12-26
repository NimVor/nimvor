<?php

declare(strict_types=1);

// The local ports of a hosting account's application, as ",20001,20002,". A stopped application keeps them, and no other
// account's website may point at them.

return [
    "ALTER TABLE compose_apps ADD COLUMN ports TEXT NOT NULL DEFAULT ''",
];
