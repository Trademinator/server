<?php

use App\Domain\Operations\ServerOptions;

$option ??= new ServerOptions;

return [
    // Private, local/shared filesystem; never expose this directory under public/.
    'path' => $option('RESEARCH_PATH', storage_path('app/private/research')),
    // Backtests load the selected vectors into memory. Fail, never silently truncate.
    'max_rows' => 50000,
    // Durable cursor cadence and cooperative queued-job work slice; neither caps training history.
    'checkpoint_rows' => 512,
    'checkpoint_work_seconds' => 240,
    // Maximum dataset build duration per attempt in seconds.
    'dataset_max_seconds' => 540,
];
