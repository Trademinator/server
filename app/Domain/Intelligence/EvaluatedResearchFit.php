<?php

namespace App\Domain\Intelligence;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Private, checksum-verified fitted state captured BEFORE the actual holdout predictions. */
final class EvaluatedResearchFit
{
    public const VERSION = 'evaluated-research-fit-v1';

    public const MAX_BYTES = 4 * 1024 * 1024;

    private const MAX_UNPACKED_BYTES = 32 * 1024 * 1024;

    public static function freeze(array $state, array $input): array
    {
        $learner = AlgorithmRegistry::current()->research($input['algorithm'], $input['target']);
        $artifact = [
            'version' => self::VERSION, 'evaluator_version' => $input['version'],
            'algorithm' => $input['algorithm'], 'target' => $input['target'],
            'variant_id' => $input['variant_id'], 'split_sha256' => $input['split_sha256'],
            'policy' => $input['policy'], 'runtime' => $input['runtime'], 'parameters' => $input['parameters'],
            'settings' => $input['settings'], 'seed' => $input['seed'],
            'training_sha256' => ComparisonDigest::hash($input['train']),
            'training_rows' => count($input['train']),
            'trained_until_ms' => max(array_column($input['train'], $input['target'] === 'action' ? 'action_label_available_at_ms' : 'label_available_at_ms')),
            'minimum_probability' => $input['minimum_probability'],
            'state' => $learner instanceof ResearchStateCodec ? $learner->exportState($state) : $state,
        ];
        $bytes = serialize($artifact);
        // KNN retains the training vectors. Keep the stored limit and the exact fitted state.
        if (strlen($bytes) > self::MAX_BYTES && strlen($bytes) <= self::MAX_UNPACKED_BYTES) {
            $bytes = gzencode($bytes, 6) ?: $bytes;
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new RuntimeException('Evaluated fitted artifact exceeds the bounded storage limit.');
        }

        return ['version' => self::VERSION, 'sha256' => hash('sha256', $bytes), 'base64' => base64_encode($bytes)];
    }

    public static function decode(array $fit): array
    {
        $bytes = base64_decode($fit['base64'] ?? '', true);
        if (($fit['version'] ?? null) !== self::VERSION || $bytes === false || strlen($bytes) > self::MAX_BYTES
            || ! is_string($fit['sha256'] ?? null) || ! hash_equals($fit['sha256'], hash('sha256', $bytes))) {
            throw new RuntimeException('Evaluated fit checksum or format mismatch.');
        }
        if (str_starts_with($bytes, "\x1f\x8b")) {
            $bytes = gzdecode($bytes, self::MAX_UNPACKED_BYTES);
            if ($bytes === false) {
                throw new RuntimeException('Invalid or oversized compressed evaluated fit.');
            }
        }
        // Only private artifacts written by the isolated evaluator, verified against
        // the independently recorded checksum, are ever decoded.
        $artifact = unserialize($bytes);
        if (! is_array($artifact) || ($artifact['version'] ?? null) !== self::VERSION
            || ($artifact['evaluator_version'] ?? null) !== FairResearchTournament::VERSION
            || ComparisonDigest::hash($artifact['runtime']) !== ComparisonDigest::hash(FairCandidateEvaluator::runtime())) {
            throw new RuntimeException('Evaluated fit runtime or version mismatch.');
        }
        $definition = AlgorithmRegistry::current()->research($artifact['algorithm'], $artifact['target']);
        if ($artifact['policy'] !== $definition->researchPolicy()
            || ComparisonDigest::hash($artifact['parameters']) !== ComparisonDigest::hash($definition->parameters($artifact['training_rows'], $artifact['settings']))) {
            throw new RuntimeException('Evaluated fit learner policy mismatch.');
        }

        if ($definition instanceof ResearchStateCodec) {
            $artifact['state'] = $definition->restoreState($artifact['state']);
        }

        return $artifact;
    }

    /** Store under the same durable step transaction, with only a small pointer in the report. */
    public function persist(object $step, array $result, array $cohort): array
    {
        $fit = $result['fitted_artifact'] ?? null;
        unset($result['fitted_artifact']);
        if ($fit === null) {
            return $result;
        }
        if ($step->kind !== 'holdout' || ($result['status'] ?? null) !== 'evaluated') {
            throw new RuntimeException('Only evaluated holdout fits may be retained.');
        }
        $artifact = self::decode($fit);
        $split = $cohort['targets'][$step->target]['holdout'];
        $training = TournamentComparison::materialize($cohort['rows'], $split['train']);
        foreach (['algorithm' => $step->algorithm, 'target' => $step->target, 'variant_id' => $step->variant_id,
            'split_sha256' => $step->split_sha256, 'seed' => $result['seed'], 'training_sha256' => ComparisonDigest::hash($training)] as $key => $value) {
            if (($artifact[$key] ?? null) !== $value) {
                throw new RuntimeException('Evaluated fit does not match its holdout step.');
            }
        }
        if (ComparisonDigest::hash($artifact['parameters']) !== ComparisonDigest::hash($result['parameters'])) {
            throw new RuntimeException('Evaluated fit parameters differ from the recorded holdout.');
        }
        DB::table('tournament_evaluated_fits')->insert([
            'step_id' => $step->step_id, 'run_id' => $step->run_id, 'artifact_sha256' => $fit['sha256'],
            'artifact_base64' => $fit['base64'], 'created_at' => now(),
        ]);
        $result['evaluated_fit'] = ['version' => self::VERSION, 'step_id' => $step->step_id, 'sha256' => $fit['sha256'],
            'training_sha256' => $artifact['training_sha256'], 'trained_until_ms' => $artifact['trained_until_ms']];

        return $result;
    }

    public function load(string $run, array $pointer): array
    {
        return $this->verified($run, $pointer)['artifact'];
    }

    public function verified(string $run, array $pointer): array
    {
        $row = DB::table('tournament_evaluated_fits')->where('run_id', $run)->where('step_id', $pointer['step_id'] ?? '')->first();
        if ($row === null || ($pointer['version'] ?? null) !== self::VERSION || ! hash_equals($row->artifact_sha256, $pointer['sha256'] ?? '')) {
            throw new RuntimeException('Exact evaluated fit unavailable; run a new distributed comparison.');
        }
        $encoded = ['version' => self::VERSION, 'sha256' => $row->artifact_sha256, 'base64' => $row->artifact_base64];
        $artifact = self::decode($encoded);
        if (($pointer['training_sha256'] ?? null) !== $artifact['training_sha256'] || ($pointer['trained_until_ms'] ?? null) !== $artifact['trained_until_ms']) {
            throw new RuntimeException('Evaluated fit provenance mismatch.');
        }

        return compact('artifact', 'encoded');
    }
}
