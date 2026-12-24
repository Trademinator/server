<?php

declare(strict_types=1);

// The same crontab works on every host. SQL controls scheduler and worker eligibility.
if (($argv[1] ?? '') !== 'cron') {
    fwrite(STDERR, "Usage: php scripts/m8-node.php cron\n");
    exit(1);
}
$root = dirname(__DIR__);
if (str_contains($root, '%') || str_contains($root, "\n")) {
    throw new RuntimeException('Use a cron-safe checkout path.');
}
$prefix = '* * * * * cd '.escapeshellarg($root).' && '.escapeshellarg(PHP_BINARY).' -d memory_limit=512M artisan ';
echo $prefix."schedule:run >> storage/logs/scheduler-cron.log 2>&1\n";
foreach (['default', 'commercial', 'history', 'features', 'signals', 'intelligence', 'tournament', 'archive'] as $queue) {
    [$connection,$timeout,$tries] = match ($queue) {
        'signals' => ['redis-signals', 900, 2],
        'tournament' => ['redis-tournament', 900, 2],
        'intelligence' => ['redis', 2400, 3],
        'history' => ['redis', 120, 1],
        'archive' => ['redis', 900, 3],
        'commercial' => ['redis', 300, 3],
        default => ['redis', 600, 5],
    };
    $lifetime = $queue === 'signals' ? '--max-time=55 --sleep=1' : '--max-time=50 --stop-when-empty';
    echo $prefix."trademinator:queue-work $connection --pool=$queue --slot=1 $lifetime --memory=384 --timeout=$timeout --tries=$tries >> storage/logs/$queue-cron.log 2>&1\n";
}
