<?php

namespace App\Domain\Intelligence;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Immutable comparison manifest and terminal result for each attempt. */
final class TournamentRunStore
{
    public const VERSION = 'tournament-run-v1';

    public function __construct(private TournamentComparison $comparisons) {}

    public function begin(string $cohortHash, array $cohort, array $manifest): string
    {
        if (! hash_equals($cohortHash, ComparisonDigest::hash($cohort))
            || ($manifest['version'] ?? null) !== self::VERSION
            || ($manifest['cohort_sha256'] ?? null) !== $cohortHash
            || ($manifest['dataset_id'] ?? null) !== $cohort['dataset_id']
            || ($manifest['source_rows_sha256'] ?? null) !== $cohort['source_rows_sha256']
            || ($manifest['source_manifest_sha256'] ?? null) !== $cohort['source_manifest_sha256']
            || ($manifest['sample_sha256'] ?? null) !== $cohort['sample_sha256']) {
            throw new RuntimeException('Tournament run manifest does not match its frozen comparison.');
        }
        $id = (string) Str::uuid7();
        $bytes = ComparisonDigest::encode($manifest);
        DB::transaction(function () use ($id, $cohortHash, $cohort, $bytes): void {
            $this->comparisons->assertSource($cohort);
            DB::table('intelligence_tournament_runs')->insert([
                'run_id' => $id, 'dataset_id' => $cohort['dataset_id'],
                'market_key' => TournamentComparison::marketKey($cohort), 'cohort_sha256' => $cohortHash,
                'status' => 'running', 'manifest' => $bytes, 'manifest_sha256' => hash('sha256', $bytes), 'created_at' => now(),
            ]);
        });

        return $id;
    }

    public function complete(string $id, array $cohort, array $report, bool $publishLatest = true): void
    {
        if ($publishLatest && ($report['version'] ?? null) !== ResearchTournament::VERSION) {
            throw new RuntimeException('Only the legacy evaluator may update the compatibility report.');
        }
        if (($report['status'] ?? null) !== 'research_only' || ($report['dataset_id'] ?? null) !== $cohort['dataset_id']
            || ($report['cohort_sha256'] ?? null) !== ComparisonDigest::hash($cohort)
            || ($report['sample_sha256'] ?? null) !== $cohort['sample_sha256']
            || ($report['source_rows_sha256'] ?? null) !== $cohort['source_rows_sha256']) {
            throw new RuntimeException('Tournament result does not match its frozen comparison.');
        }
        $bytes = ComparisonDigest::encode($report);
        DB::transaction(function () use ($id, $cohort, $report, $bytes, $publishLatest): void {
            // Serialize compatibility-view updates for the same dataset.
            $this->comparisons->assertSource($cohort);
            $market = TournamentComparison::marketKey($cohort);
            $run = DB::table('intelligence_tournament_runs')->where('run_id', $id)->lockForUpdate()->first();
            if ($run === null || $run->status !== 'running' || $run->dataset_id !== $cohort['dataset_id']
                || $run->market_key !== $market || $run->cohort_sha256 !== $report['cohort_sha256']
                || $run->manifest_sha256 !== $report['run_manifest_sha256'] || $report['run_id'] !== $id
                || ! hash_equals($run->manifest_sha256, hash('sha256', $run->manifest))) {
                throw new RuntimeException('Tournament run is not an active matching attempt.');
            }

            $manifest = json_decode($run->manifest, true, flags: JSON_THROW_ON_ERROR);
            if (($manifest['evaluator_version'] ?? null) !== ($report['version'] ?? null)
                || ($manifest['qualification'] ?? null) !== ($report['qualification'] ?? null)) {
                throw new RuntimeException('Tournament result evaluator or qualification differs from the frozen manifest.');
            }
            if (! $publishLatest) {
                DB::table('intelligence_tournament_runs')->where('run_id', $id)->where('status', 'running')->update([
                    'status' => 'completed', 'report' => $bytes, 'report_sha256' => hash('sha256', $bytes), 'finished_at' => now(),
                ]);

                return;
            }
            $previous = DB::table('intelligence_tournaments')->where('dataset_id', $cohort['dataset_id'])->lockForUpdate()->first();
            if ($previous !== null) {
                if ($previous->market_key !== $market) {
                    throw new RuntimeException('Tournament report belongs to another market.');
                }
                $this->archiveLegacy($previous);
            }
            DB::table('intelligence_tournament_runs')->where('run_id', $id)->where('status', 'running')->update([
                'status' => 'completed', 'report' => $bytes, 'report_sha256' => hash('sha256', $bytes), 'finished_at' => now(),
            ]);
            // Existing UI and shadow readers retain their latest-report contract.
            // This projection is not the authoritative immutable run history.
            DB::table('intelligence_tournaments')->updateOrInsert(
                ['dataset_id' => $cohort['dataset_id']],
                ['market_key' => $market, 'report' => $bytes,
                    'created_at' => $previous?->created_at ?? now(), 'updated_at' => now()]
            );
        });
    }

    private function archiveLegacy(object $previous): void
    {
        $report = json_decode($previous->report, true);
        $runId = is_array($report) ? ($report['run_id'] ?? null) : null;
        if (is_string($runId)) {
            $saved = DB::table('intelligence_tournament_runs')->where('run_id', $runId)
                ->where('dataset_id', $previous->dataset_id)->where('market_key', $previous->market_key)
                ->where('status', 'completed')->value('report_sha256');
            if (is_string($saved) && hash_equals($saved, ComparisonDigest::hash($report))) {
                return;
            }
        }

        $manifest = ComparisonDigest::encode([
            'version' => self::VERSION, 'kind' => 'legacy_report_snapshot',
            'dataset_id' => $previous->dataset_id, 'market_key' => $previous->market_key,
            'original_created_at' => $previous->created_at, 'original_updated_at' => $previous->updated_at,
            'qualification' => 'legacy_unverified_comparison',
        ]);
        DB::table('intelligence_tournament_runs')->insert([
            'run_id' => (string) Str::uuid7(), 'dataset_id' => $previous->dataset_id, 'market_key' => $previous->market_key,
            'cohort_sha256' => null, 'status' => 'legacy', 'manifest' => $manifest, 'manifest_sha256' => hash('sha256', $manifest),
            // Preserve the old bytes, including metadata that no longer exists in current reports.
            'report' => $previous->report, 'report_sha256' => hash('sha256', $previous->report),
            'created_at' => now(), 'finished_at' => now(),
        ]);
    }

    public function fail(string $id, \Throwable $error): void
    {
        DB::table('intelligence_tournament_runs')->where('run_id', $id)->where('status', 'running')->update([
            'status' => 'failed', 'failure' => substr($error::class.': '.$error->getMessage(), 0, 2000), 'finished_at' => now(),
        ]);
    }
}
