<?php

declare(strict_types=1);

// The same crontab works on every host. SQL controls scheduler and worker eligibility.
$system = $argv[2] ?? null;
if (($argv[1] ?? '') !== 'cron' || $argc > 3 || ($system !== null &&
    (! preg_match('/^--system=([a-z_][a-z0-9_-]{0,31})$/D', $system, $matches) || $matches[1] === 'root'))) {
    fwrite(STDERR, "Usage: php scripts/m8-node.php cron [--system=USER]\n");
    exit(1);
}
$root = dirname(__DIR__);
if (str_contains($root, '%') || str_contains($root, "\n")) {
    throw new RuntimeException('Use a cron-safe checkout path.');
}
$user = $system === null ? '' : $matches[1].' ';
echo '* * * * * '.$user.'cd '.escapeshellarg($root).' && '.escapeshellarg(PHP_BINARY)." artisan trademinator:node-run >> storage/logs/node-run.log 2>&1\n";
