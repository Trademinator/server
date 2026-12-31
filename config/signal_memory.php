<?php

use App\Domain\Operations\ServerOptions;

$option ??= new ServerOptions;

return [
    // Explicit rollout switch; disabling never changes old journal observations.
    'enabled' => (bool) $option('SIGNAL_MEMORY_ENABLED', false),
];
