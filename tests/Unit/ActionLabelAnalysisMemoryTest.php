<?php

use Symfony\Component\Process\Process;

it('labels a full year of one-minute history within the 512 MiB worker budget', function (int $retainedMiB) {
    $process = new Process([
        PHP_BINARY, '-d', 'memory_limit=512M',
        dirname(__DIR__).'/Support/action-label-analysis-memory-check.php', '527041', 'alternating', (string) $retainedMiB,
    ], dirname(__DIR__, 2));
    $process->setTimeout(120);

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput().$process->getOutput());
    $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    // The final supplied candle is still open at the cutoff. Closed indices
    // 1..527037 alternate BUY/SELL; each becomes available at the next pivot's
    // close, except the final pivot, which has no opposite pivot yet.
    expect($result)->toMatchArray(['rows' => 527041, 'memory_limit' => '512M', 'retained_bytes' => $retainedMiB * 1024 * 1024,
        'actions_sha256' => '29468342119139ec30ac8c65bc120b98c0e6ce9303894819bd38fa76e40e18e0']);
    expect($result['peak_bytes'])->toBeLessThan(($retainedMiB === 0 ? 400 : 512) * 1024 * 1024);
    expect($result['diagnostics'])->toMatchArray([
        'candles_examined' => 527040,
        'horizon' => 1, 'distance_observations' => 527036, 'pivot_count' => 527037,
        'action_counts' => ['buy' => 263519, 'hold' => 0, 'sell' => 263518],
    ]);
})->with(['isolated labeling' => 0, 'worker with retained state' => 192]);
