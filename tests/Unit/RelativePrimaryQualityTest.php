<?php

use App\Domain\Intelligence\ComparisonDigest;
use App\Domain\Intelligence\FairTournamentMetrics;
use App\Domain\Intelligence\FairTournamentRanking;
use App\Domain\Intelligence\RelativePrimaryQuality;
use App\Domain\Intelligence\ResearchAlgorithmParameters;

function relativeOutcomeMetrics(int $correct, int $shift = 0): array
{
    $classes = ['super_bear', 'bear', 'neutral', 'bull', 'super_bull'];
    $observations = [];
    // Every observation predicts bear, with 60% confidence. A correctly
    // calibrated low five-class F1 is possible on imbalanced labels.
    for ($i = 0; $i < 20; $i++) {
        $actual = $i < $correct ? 'bear' : 'bull';
        $observations[] = FairTournamentMetrics::observation(
            ['outcome' => $actual, 'decision_at_ms' => $i + 1 + $shift],
            'outcome', $classes, ['bear' => 0.6, 'bull' => 0.4], 0.6,
        );
    }

    return [...FairTournamentMetrics::summarize($observations, 'outcome', $classes),
        'observations' => $observations, 'split_sha256' => str_repeat('a', 64)];
}

function relativeAlternative(array $metrics, int $correct): array
{
    $observations = $metrics['observations'];
    $hits = 0;
    foreach ($observations as &$point) {
        if ($point['actual'] === 'bear' && $hits++ >= $correct) {
            $point['predicted'] = 'bull';
        }
    }
    unset($point);

    // Keep the exact labels/timestamps; this is a different predictor.
    return [...FairTournamentMetrics::summarize($observations, 'outcome', ['super_bear', 'bear', 'neutral', 'bull', 'super_bull']),
        'observations' => $observations, 'split_sha256' => $metrics['split_sha256']];
}

it('removes fixed F1 floors for new fair runs while retaining evidence safeguards and historical thresholds', function () {
    $metrics = relativeOutcomeMetrics(12);
    $old = ResearchAlgorithmParameters::validationThresholds('outcome');
    $new = ResearchAlgorithmParameters::relativeThresholds('outcome');
    expect($metrics['score'])->toBeLessThan(0.20)
        ->and($new)->not->toHaveKeys(['minimum_mean_score', 'minimum_fold_score', 'minimum_holdout_score', 'minimum_baseline_margin_exclusive'])
        ->and($new['quality_policy'])->toBe(RelativePrimaryQuality::VERSION)
        ->and($new['minimum_coverage'])->toBe($old['minimum_coverage'])
        ->and($new['maximum_calibration_error'])->toBe($old['maximum_calibration_error']);
    $folds = array_fill(0, 3, $metrics);
    $baselines = array_fill(0, 3, ['score' => 0.2]);
    expect(FairTournamentRanking::validate($folds, $baselines, 'outcome', $old)['validation_eligible'])->toBeFalse()
        ->and(FairTournamentRanking::validate($folds, $baselines, 'outcome', $new)['validation_eligible'])->toBeTrue()
        ->and(FairTournamentRanking::confirm($metrics, 'outcome', $new)['holdout_confirmed'])->toBeTrue()
        ->and(FairTournamentRanking::confirm([...$metrics, 'coverage' => 0.0], 'outcome', $new)['holdout_confirmed'])->toBeFalse()
        ->and(FairTournamentRanking::confirm([...$metrics, 'calibration_error' => null], 'outcome', $new)['holdout_confirmed'])->toBeFalse();
    expect(fn () => FairTournamentRanking::usesRelativeQuality(['quality_policy' => 'unknown']))->toThrow(RuntimeException::class);
});

it('requires a measurable matched losing learner and accepts equality without a mandatory margin', function () {
    $a = relativeOutcomeMetrics(12);
    $b = relativeAlternative($a, 7);
    $c = relativeAlternative($a, 4);
    expect(RelativePrimaryQuality::sameHoldout($a, $b))->toBeTrue();
    // The highest scoring other learner, not an arbitrarily weaker one.
    $ranked = ['a' => ['holdout' => $a], 'b' => ['holdout' => $b], 'c' => ['holdout' => $c]];
    $expected = $b['score'] >= $c['score'] ? 'b' : 'c';
    $result = RelativePrimaryQuality::research('outcome', 'a', $ranked, true);
    expect($result['comparator_algorithm'])->toBe($expected)
        ->and($result['quality_gate_passed'])->toBe($a['score'] >= max($b['score'], $c['score']));
    $tie = RelativePrimaryQuality::research('outcome', 'a', ['a' => ['holdout' => $a], 'b' => ['holdout' => $a]], true);
    expect($tie['status'])->toBe('equal')->and($tie['quality_gate_passed'])->toBeTrue();
    $bad = relativeOutcomeMetrics(12, 1);
    expect(RelativePrimaryQuality::research('outcome', 'a', ['a' => ['holdout' => $a], 'b' => ['holdout' => $bad]], true)['reason'])
        ->toBe('incomparable_holdout_membership');
    $bad = $a;
    $bad['observations'][0]['actual'] = 'neutral';
    $bad['observations_sha256'] = ComparisonDigest::hash($bad['observations']);
    expect(RelativePrimaryQuality::sameHoldout($a, $bad))->toBeFalse()
        ->and(RelativePrimaryQuality::sameHoldout($a, [...$a, 'observations_sha256' => str_repeat('0', 64)]))->toBeFalse()
        ->and(RelativePrimaryQuality::research('outcome', 'a', ['a' => ['holdout' => $a]], true)['quality_gate_passed'])->toBeNull()
        ->and(RelativePrimaryQuality::research('outcome', 'a', $ranked, false)['quality_gate_passed'])->toBeNull();
});

it('requires complete verified prospective pairs against the actual incumbent and does not turn a quality pass into approval', function () {
    $a = relativeOutcomeMetrics(12);
    $b = relativeAlternative($a, 4);
    [$better,$worse] = $a['score'] > $b['score'] ? [$a, $b] : [$b, $a];
    $metrics = ['challenger' => $better, 'incumbent' => $worse];
    $result = RelativePrimaryQuality::prospective('outcome', $metrics, true, true, true, policyCurrent: true);
    expect($result['status'])->toBe('better')->and($result['quality_gate_passed'])->toBeTrue()
        ->and($result['production_eligible'])->toBeFalse();
    $legacy = RelativePrimaryQuality::prospective('outcome', $metrics, true, true, true, policyCurrent: false);
    expect($legacy['reason'])->toBe('decision_policy_changed')
        ->and($legacy['quality_gate_passed'])->toBeNull()
        ->and($legacy['status'])->toBe('unavailable');
    expect(RelativePrimaryQuality::prospective('outcome', ['challenger' => $worse, 'incumbent' => $better], true, true, true, policyCurrent: true)['status'])->toBe('worse')
        ->and(RelativePrimaryQuality::prospective('outcome', ['challenger' => $a, 'incumbent' => $a], true, true, true, policyCurrent: true)['status'])->toBe('equal')
        ->and(RelativePrimaryQuality::prospective('outcome', $metrics, false, true, true, policyCurrent: true)['reason'])->toBe('paired_evidence_incomplete')
        ->and(RelativePrimaryQuality::prospective('outcome', $metrics, true, false, true, policyCurrent: true)['reason'])->toBe('incumbent_changed_or_missing')
        ->and(RelativePrimaryQuality::prospective('outcome', $metrics, true, true, false, policyCurrent: true)['reason'])->toBe('history_integrity_invalidated')
        ->and(RelativePrimaryQuality::compare('outcome', $a, [...$a, 'supported' => 0], true)['quality_gate_passed'])->toBeNull()
        ->and(RelativePrimaryQuality::compare('outcome', $a, [...$a, 'evaluated' => 21], true)['quality_gate_passed'])->toBeNull();
});

it('does not equate zero directional calls with an Action score of zero', function () {
    $classes = ['buy', 'hodl', 'sell'];
    $points = [];
    for ($i = 0; $i < 30; $i++) {
        $label = $i % 2 ? 'buy' : 'sell';
        $points[] = FairTournamentMetrics::observation(['action' => $label, 'decision_at_ms' => $i + 1], 'action', $classes, [$label => 1.0], 0.6);
    }
    $good = FairTournamentMetrics::summarize($points, 'action', $classes);
    $holds = array_map(fn ($p) => [...$p, 'predicted' => 'hodl'], $points);
    $none = FairTournamentMetrics::summarize($holds, 'action', $classes);
    expect($none['score'])->toBeNull()
        ->and(RelativePrimaryQuality::compare('action', $good, $none, true)['quality_gate_passed'])->toBeNull()
        ->and(FairTournamentRanking::confirm($none, 'action', ResearchAlgorithmParameters::relativeThresholds('action'))['holdout_confirmed'])->toBeFalse();
});
