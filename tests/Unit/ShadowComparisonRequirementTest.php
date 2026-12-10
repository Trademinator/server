<?php

use App\Domain\Intelligence\ShadowComparisonRequirement;

function requirementRun(?string $leader = 'weighted_knn', bool $complete = true, string $status = 'completed', string $kind = 'fair'): array
{
    return [
        'row' => (object) ['market_key' => 'market', 'run_id' => 'run', 'status' => $status],
        'kind' => $kind,
        'report' => ['tasks' => [
            'action' => ['complete_evaluation' => $complete, 'research_leader' => $leader],
            'outcome' => ['complete_evaluation' => true, 'research_leader' => 'random_forest'],
        ]],
    ];
}

function requirementContext(bool $ready = true): array
{
    return ['market' => ['incumbents' => [
        'action' => ['model_id' => 'model', 'algorithm' => 'weighted_knn', 'ready' => $ready, 'policy' => 'approved-knn-policy'],
        'outcome' => ['model_id' => 'model', 'algorithm' => 'weighted_knn', 'ready' => $ready, 'policy' => 'approved-outcome-policy'],
    ]]];
}

it('requires no extra comparison only for retaining the ready approved incumbent, independently per target', function () {
    $service = new ShadowComparisonRequirement;
    $result = $service->assess(requirementRun(), 'action', requirementContext());
    expect($result['state'])->toBe('not_required')
        ->and($result['reason'])->toContain('material policy change')
        ->and($result['basis'])->toBe('current_metadata_advisory_not_promotion_decision')
        ->and($service->assess(requirementRun(), 'outcome', requirementContext())['state'])->toBe('required');
});

it('requires a comparison for a different confirmed leader and distinguishes no challenger from missing evidence', function () {
    $service = new ShadowComparisonRequirement;
    expect($service->assess(requirementRun('random_forest'), 'action', requirementContext())['state'])->toBe('required')
        ->and($service->assess(requirementRun(null), 'action', requirementContext())['state'])->toBe('not_applicable')
        ->and($service->assess(requirementRun(null, false), 'action', requirementContext())['state'])->toBe('pending')
        ->and($service->assess(requirementRun(status: 'running'), 'action', requirementContext())['state'])->toBe('pending')
        ->and($service->assess(requirementRun(kind: 'legacy'), 'action', requirementContext())['state'])->toBe('pending')
        ->and($service->assess(requirementRun(), 'action', requirementContext(), true)['state'])->toBe('pending')
        ->and($service->assess(requirementRun(), 'action', [])['state'])->toBe('blocked')
        ->and($service->assess(requirementRun(), 'action', requirementContext(false))['state'])->toBe('blocked');
});

it('preserves an active acceptance session and prevents duplicate comparisons even across runs without transferring evidence', function () {
    $service = new ShadowComparisonRequirement;
    $context = requirementContext();
    $context['market']['active']['action'] = ['session_id' => 'session', 'run_id' => 'run', 'status' => 'collecting'];
    $result = $service->assess(requirementRun(), 'action', $context);
    expect($result['state'])->toBe('active')
        ->and($result['session_id'])->toBe('session')
        ->and($service->assess(requirementRun(), 'outcome', $context)['state'])->toBe('required');
    $context['market']['active']['action']['run_id'] = 'previous-run';
    $result = $service->assess(requirementRun('random_forest'), 'action', $context);
    expect($result['state'])->toBe('active')->and($result['reason'])->toContain('Review its evidence separately');
});
