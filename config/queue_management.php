<?php

// WorkerPolicy owns the live values. These are the initial installation defaults.
return [
    'priority_enabled' => true,
    'read_batch_size' => 100,
    'claim_retries' => 5,
    'aging_seconds' => [
        'default' => 3600,
        'features' => 120,
        'signals' => 120,
        'intelligence' => 3600,
        'history' => 1800,
        'tournament' => 7200,
    ],
    'feed_publication_grace_seconds' => 5,
    'feed_publication_retry_seconds' => 60,
    'feed_max_wait_seconds' => 300,
    'workers' => [
        'connection' => 'default',
        'heartbeat_seconds' => 10,
        'overdue_seconds' => 30,
        'lost_seconds' => 60,
        'lease_seconds' => 90,
        'retention_seconds' => 604800,
        'ip' => null,
    ],
];
