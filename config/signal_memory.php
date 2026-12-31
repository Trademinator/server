<?php

$option ??= new \App\Domain\Operations\ServerOptions;

return [
    // Explicit rollout switch; disabling never changes old journal observations.
    'enabled' => (bool) $option('SIGNAL_MEMORY_ENABLED', false),
];
