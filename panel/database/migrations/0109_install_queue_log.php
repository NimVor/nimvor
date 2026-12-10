<?php

declare(strict_types=1);

// The end of a finished task's output, kept with it, so the history still shows what happened after the agent has forgotten the job.

return [
    "ALTER TABLE install_queue ADD COLUMN log_tail TEXT NOT NULL DEFAULT ''",
];
