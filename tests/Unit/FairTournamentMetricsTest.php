<?php

use App\Domain\Intelligence\FairTournamentMetrics;
use App\Domain\Intelligence\FairTournamentRanking;
use App\Domain\Intelligence\ResearchAlgorithmParameters;

it('accounts for every supported observation independently of chart traces', function () {
    $classes = ['buy', 'hodl', 'sell'];
    $points = [];
    for ($i = 0; $i < 400; $i++) {
        $scores = $i < 200 ? ['buy' => 0.8, 'sell' => 0.2] : ($i < 300 ? ['buy' => 0.5, 'sell' => 0.5] : []);
        $points[] = FairTournamentMetrics::observation(['action' => 'buy', 'decision_at_ms' => $i + 1], 'action', $classes, $scores, 0.6);
    }
    $metrics = FairTournamentMetrics::summarize($points, 'action', $classes);
    expect($metrics['trace'])->toHaveCount(180)
        ->and($metrics['evaluated'])->toBe(400)
        ->and($metrics['supported'])->toBe(200)
        ->and($metrics['abstained'])->toBe(200)
        ->and($metrics['coverage'])->toBe(0.5)
        ->and($metrics['directional_precision'])->toEqual(1.0)
        ->and($metrics['directional_recall'])->toBe(0.5)
        ->and($metrics['per_class']['buy']['recall'])->toBe(0.5)
        ->and(array_sum(array_column($metrics['calibration'], 'samples')))->toBe(200)
        ->and($metrics['calibration_error'])->toEqualWithDelta(0.2, 1e-10);
    $pool = FairTournamentMetrics::pooledCalibration([$metrics, $metrics]);
    expect($pool['supported'])->toBe(400)->and($pool['error'])->toEqualWithDelta(0.2, 1e-10);
    $empty = FairTournamentMetrics::summarize(array_slice($points, -100), 'action', $classes);
    expect($empty['directional_precision'])->toBeNull()->and($empty['calibration_error'])->toBeNull()->and($empty['coverage'])->toEqual(0);
    expect(fn () => FairTournamentMetrics::observation(['action' => 'buy', 'decision_at_ms' => 1], 'action', $classes, ['buy' => 0.8], 0.6))
        ->toThrow(RuntimeException::class, 'sum to one');
});

it('ranks complete eligible validation above an incomplete attempt', function () {
    $thresholds = ResearchAlgorithmParameters::validationThresholds('action');
    $rows = [];
    for ($i = 0; $i < 30; $i++) {
        $label = $i % 2 ? 'buy' : 'sell';
        $rows[] = FairTournamentMetrics::observation(['action' => $label, 'decision_at_ms' => $i + 1], 'action', ['buy', 'hodl', 'sell'], [$label => 1.0], 0.6);
    }
    $perfect = FairTournamentMetrics::summarize($rows, 'action', ['buy', 'hodl', 'sell']);
    $baseline = array_fill(0, 3, ['score' => 0.5]);
    $strong = FairTournamentRanking::validate(array_fill(0, 3, $perfect), $baseline, 'action', $thresholds);
    $weak = FairTournamentRanking::validate([$perfect, $perfect, ['status' => 'unavailable']], $baseline, 'action', $thresholds);
    $rank = FairTournamentRanking::order(['weak' => ['validation' => $weak], 'strong' => ['validation' => $strong]]);
    expect($strong['validation_eligible'])->toBeTrue()->and($weak['validation_eligible'])->toBeFalse()
        ->and(array_key_first($rank))->toBe('strong')
        ->and(FairTournamentRanking::confirm($perfect, 'action', $thresholds)['holdout_confirmed'])->toBeTrue();
});
