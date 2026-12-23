<?php

declare(strict_types=1);

// Print a deployment example for this checkout. Never edit .env or crontab.
$profiles = [
    'tortulio' => ['web,api,scheduler,worker', 1, ['commercial', 'signals']],
    'andres' => ['scheduler,worker', 2, ['default', 'features', 'history']],
    'alma' => ['scheduler,worker', 3, ['signals', 'default', 'history', 'features', 'intelligence', 'tournament', 'archive']],
    'tux' => ['worker', 1, ['default', 'history', 'features', 'intelligence', 'tournament', 'archive']],
    'petra' => ['worker', 1, ['default', 'features', 'tournament']],
    'api' => ['api', 1, []],
    'web' => ['web', 1, []],
];

$mode = $argv[1] ?? '';
$host = strtolower(explode('.', gethostname())[0]);
$profile = $argv[2] ?? $host;
if (! isset($profiles[$profile]) || ! in_array($mode, ['env', 'cron'], true) || ! preg_match('/^[a-z0-9_-]+$/D', $host)) {
    fwrite(STDERR, 'Usage: php scripts/m8-node.php env|cron ['.implode('|', array_keys($profiles))."]\n");
    exit(1);
}
[$roles,$rank,$queues] = $profiles[$profile];
if ($mode === 'env') {
    echo "PLATFORM_DISTRIBUTED=true\nPLATFORM_ROLES=$roles\nWORKER_HOSTNAME=$host\n";
    echo "PLATFORM_SCHEDULER_RANK=$rank\nPLATFORM_CAPACITY=auto\nPLATFORM_MAX_SECONDS=60\n";
    echo 'PLATFORM_AVAILABILITY='.($profile === 'petra' ? 'intermittent' : 'stable')."\n";
    echo 'PLATFORM_QUEUES='.($queues ? implode(',', $queues) : 'null')."\n";
    echo "INTELLIGENCE_SIGNALS_CONNECTION=redis-signals\nINTELLIGENCE_TOURNAMENT_CONNECTION=redis-tournament\n";
    exit(0);
}

$root = dirname(__DIR__);
if (str_contains($root, '%') || str_contains($root, "\n")) {
    throw new RuntimeException('Use a cron-safe checkout path.');
}
$prefix = '* * * * * cd '.escapeshellarg($root).' && '.escapeshellarg(PHP_BINARY).' -d memory_limit=512M artisan ';
echo $prefix."schedule:run >> storage/logs/scheduler-cron.log 2>&1\n";
foreach ($queues as $queue) {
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
    echo $prefix."trademinator:queue-work $connection --queue=$queue --slot=1 $lifetime --memory=384 --timeout=$timeout --tries=$tries >> storage/logs/$queue-cron.log 2>&1\n";
}
