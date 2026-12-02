<?php

declare(strict_types=1);

// How many radio streams a plan lets a customer have (0 = unlimited, as for every plan limit). Whether the customer may
// create streams at all, start and stop them, see the connection details or the player is decided by the plan's feature list.

return [
    'ALTER TABLE plans ADD COLUMN max_radio_streams INTEGER NOT NULL DEFAULT 0',
];
