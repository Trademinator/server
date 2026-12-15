<?php

namespace App\Domain\Intelligence;

use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** Bounded, read-only presentation of recorded research; never evaluates or promotes a learner. */
final class OwnerTournamentReport
{
    public const PAGE_SIZE = 12;

    private const MAX_REPORT_BYTES = 8 * 1024 * 1024;

    private const MAX_MANIFEST_BYTES = 2 * 1024 * 1024;

    private const MAX_COHORT_BYTES = 8 * 1024 * 1024;

    public function __construct(private FairShadowSession $shadows, private ShadowComparisonRequirement $shadowRequirement) {}

    public static function label(?string $algorithm): string
    {
        return $algorithm === null ? 'No confirmed leader' : (AlgorithmRegistry::current()->get($algorithm)?->label() ?? $algorithm);
    }

    public static function percentage(mixed $value): string
    {
        return is_numeric($value) && is_finite((float) $value) ? number_format((float) $value * 100, 2).'%' : 'Unavailable';
    }

    public static function value(mixed $value): string
    {
        if ($value === null) {
            return 'Unavailable';
        }
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }
        if (is_array($value)) {
            return json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES) ?: 'Unavailable';
        }

        return (string) $value;
    }

    /** Report code, never a raw exception or a serialized job/lock payload. */
    public static function reason(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            return '—';
        }
        if (preg_match('/^[a-zA-Z][a-zA-Z0-9_.-]{0,159}$/D', $value)) {
            return $value;
        }
        if (str_starts_with($value, 'pair_unavailable: ')) {
            $detail = substr($value, strlen('pair_unavailable: '));
            // These are fixed, non-sensitive application reasons. Unknown
            // exception messages remain in private logs.
            if (in_array($detail, [
                'No published incumbent.', 'Incumbent chronology is not comparable.', 'Incumbent lifetime expired.',
                'Incumbent feature, chronology or label contract not comparable.', 'Incumbent Action label policy not comparable.',
                'Incumbent target is not ready.', 'Pinned incumbent changed or disappeared.',
                'Feature availability or evaluator runtime mismatch.', 'Missing point-in-time features.',
                'Decision candle is missing or not an original closed candle.', 'Challenger fit identity mismatch.',
                'Invalid challenger distribution.', 'History changed during pair inference.',
                'Evaluated fit checksum or format mismatch.', 'Evaluated fit runtime or version mismatch.',
                'Evaluated fit learner policy mismatch.', 'Exact evaluated fit unavailable; run a new distributed comparison.',
                'Evaluated fit provenance mismatch.',
            ], true)) {
                return 'pair_unavailable — '.$detail;
            }

            return 'pair_unavailable — inspect worker logs';
        }

        return 'Recorded error — inspect private worker logs';
    }

    /** JSON columns are longText on MariaDB and SQLite; corrupt legacy data must not break search. */
    private function jsonField(string $column, string $field): string
    {
        $expr = "JSON_EXTRACT($column, '$.$field')";
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $expr = "JSON_UNQUOTE($expr)";
        }

        return "CASE WHEN JSON_VALID($column) THEN $expr ELSE NULL END";
    }

    private function search(Builder $query, string $needle, array $fields): void
    {
        if ($needle === '') {
            return;
        }
        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($needle)).'%';
        $query->where(function (Builder $q) use ($pattern, $fields): void {
            foreach ($fields as $field) {
                $q->orWhereRaw("LOWER($field) LIKE ? ESCAPE '!'", [$pattern]);
            }
        });
    }

    public function weekly(array $filters): LengthAwarePaginator
    {
        $query = DB::table('weekly_tournament_cycles as w')
            ->leftJoin('intelligence_models as m', 'm.model_id', '=', 'w.incumbent_id')->select('w.*');
        $fields = ['w.cycle_id', 'w.run_id', 'w.session_id', 'w.incumbent_id', 'w.activated_id', 'w.state', 'w.reason'];
        if ($filters['market_key'] !== '') {
            $query->where('w.market_key', $filters['market_key']);
        }
        foreach (['exchange', 'symbol', 'period'] as $field) {
            $expr = $this->jsonField('m.report', $field);
            $fields[] = $expr;
            $query->selectRaw("$expr as $field");
        }
        $this->search($query, $filters['q'], $fields);
        $page = $query->orderBy('w.week_start', $filters['direction'])->orderByDesc('w.updated_at')->orderBy('w.cycle_id')->paginate(self::PAGE_SIZE);
        $events = DB::table('weekly_tournament_events')->whereIn('cycle_id', $page->getCollection()->pluck('cycle_id'))
            ->orderBy('created_at')->orderBy('event_id')->get()->groupBy('cycle_id');
        foreach ($page as $row) {
            $row->history = [];
            foreach ($events[$row->cycle_id] ?? [] as $event) {
                $detail = hash_equals($event->sha256, hash('sha256', $event->evidence))
                    ? (json_decode($event->evidence, true)['detail'] ?? null) : null;
                $row->history[] = ['at' => $event->created_at, 'reason' => $event->reason, 'hash' => $event->sha256, 'detail' => $detail];
            }
        }

        return $page;
    }

    public function history(array $filters): LengthAwarePaginator
    {
        $query = DB::table('intelligence_tournament_runs as r');
        $version = $this->jsonField('r.manifest', 'evaluator_version');
        if ($filters['scope'] === 'latest') {
            $query->whereRaw("$version = ?", [FairResearchTournament::VERSION])
                ->whereNotExists(function (Builder $q): void {
                    $newVersion = $this->jsonField('n.manifest', 'evaluator_version');
                    $q->selectRaw('1')->from('intelligence_tournament_runs as n')
                        ->whereColumn('n.market_key', 'r.market_key')->whereRaw("$newVersion = ?", [FairResearchTournament::VERSION])
                        ->where(function (Builder $new): void {
                            $new->whereColumn('n.created_at', '>', 'r.created_at')->orWhere(function (Builder $tie): void {
                                $tie->whereColumn('n.created_at', 'r.created_at')->whereColumn('n.run_id', '>', 'r.run_id');
                            });
                        });
                });
        }
        if ($filters['kind'] === 'fair') {
            $query->whereRaw("$version = ?", [FairResearchTournament::VERSION]);
        } elseif ($filters['kind'] === 'legacy') {
            $query->where(function (Builder $q) use ($version): void {
                $q->where('r.status', 'legacy')->orWhereRaw("$version <> ?", [FairResearchTournament::VERSION]);
            });
        }
        foreach (['status', 'market_key', 'cohort_sha256'] as $field) {
            if ($filters[$field] !== '') {
                $query->where('r.'.$field, $filters[$field]);
            }
        }
        $search = ['r.run_id', 'r.dataset_id', 'r.cohort_sha256'];
        foreach (['exchange', 'symbol', 'period'] as $field) {
            // Archived legacy manifests may not carry stream names.
            $search[] = 'COALESCE('.$this->jsonField('r.manifest', $field).', '.$this->jsonField('r.report', $field).')';
        }
        $this->search($query, $filters['q'], $search);
        $page = $query->orderBy('r.created_at', $filters['direction'])->orderBy('r.run_id', $filters['direction'])
            ->paginate(self::PAGE_SIZE, ['r.run_id', 'r.dataset_id', 'r.market_key', 'r.cohort_sha256', 'r.status', 'r.created_at', 'r.finished_at']);
        $progress = $this->progressFor($page->getCollection()->pluck('run_id')->all());
        $shadowContext = $this->shadowRequirement->context($page->getCollection()->pluck('market_key')->all());
        $page->through(function (object $row) use ($progress, $shadowContext): array {
            $summary = (array) $row;
            $summary += ['integrity' => 'unavailable', 'kind' => 'unknown', 'market' => [], 'leaders' => [], 'mode' => null];
            try {
                $run = $this->readRun($row->run_id);
                $summary['integrity'] = $run['integrity'];
                $summary['kind'] = $run['kind'];
                $summary['market'] = $run['market'];
                $summary['mode'] = $run['manifest']['execution_mode'] ?? null;
                if ($run['kind'] === 'fair') {
                    foreach (TournamentComparison::TARGETS as $target => $_) {
                        $summary['requirements'][$target] = $this->shadowRequirement->assess($run, $target, $shadowContext);
                    }
                }
                if ($run['kind'] === 'fair' && $run['report'] !== null) {
                    foreach (TournamentComparison::TARGETS as $target => $_) {
                        $task = $run['report']['tasks'][$target];
                        $leader = $task['research_leader'];
                        $validation = $task['validation_leader'];
                        $candidate = $leader !== null ? $task['candidates'][$leader] : [];
                        $summary['leaders'][$target] = [
                            'confirmed' => $leader, 'validation' => $validation,
                            'score' => $candidate['holdout']['score'] ?? null,
                            'coverage' => $candidate['holdout']['coverage'] ?? null,
                            'fit_pointer' => isset($candidate['holdout']['evaluated_fit']['sha256']),
                            'complete' => $task['complete_evaluation'],
                            'shadow_requirement' => $summary['requirements'][$target],
                            'relative_holdout' => $task['relative_holdout'] ?? null,
                            'balance_policy' => $task['balance_policy'] ?? null,
                            'balance_tie' => $task['balance_tie'] ?? [],
                            'daily_profit' => isset($task['profit_rank']),
                            'validation_balance' => isset($task['profit_rank'])
                                ? ($task['candidates'][$task['profit_leader']]['holdout']['balance'] ?? null)
                                : ($task['candidates'][$validation]['validation']['balance'] ?? null),
                        ];
                    }
                }
            } catch (Throwable) {
                // Do not present unverifiable scores or expose raw parse/database errors.
                $summary['integrity'] = 'unavailable';
                $summary['leaders'] = [];
                $summary['requirements'] = [];
            }
            $summary['progress'] = $progress[$row->run_id] ?? null;

            return $summary;
        });

        return $page;
    }

    public function legacy(array $filters): LengthAwarePaginator
    {
        $query = DB::table('intelligence_tournaments');
        $fields = ['dataset_id', ...array_map(fn ($f) => $this->jsonField('report', $f), ['exchange', 'symbol', 'period'])];
        $this->search($query, $filters['q'], $fields);
        if ($filters['market_key'] !== '') {
            $query->where('market_key', $filters['market_key']);
        }

        return $query->orderBy('updated_at', $filters['direction'])->orderBy('dataset_id', $filters['direction'])
            ->paginate(self::PAGE_SIZE, ['dataset_id', 'market_key', 'updated_at', 'created_at',
                ...array_map(fn ($field) => DB::raw($this->jsonField('report', $field).' AS '.$field), ['exchange', 'symbol', 'period', 'version', 'run_id'])]);
    }

    public function legacyDetail(string $id): ?array
    {
        $row = DB::table('intelligence_tournaments')->where('dataset_id', $id)->first(['dataset_id', 'market_key', 'created_at', 'updated_at',
            DB::raw('CASE WHEN LENGTH(report) <= '.self::MAX_REPORT_BYTES.' THEN report ELSE NULL END AS report')]);
        if ($row === null) {
            return null;
        }
        try {
            $report = $this->decode($row->report);
        } catch (Throwable) {
            $report = null;
        }

        unset($row->report);

        return ['row' => $row, 'report' => $report === null ? null : $this->compactReport($report),
            'shadows' => $this->legacyShadows($id)];
    }

    private function legacyShadows(string $dataset): array
    {
        $models = DB::table('tournament_shadow_models')->where('dataset_id', $dataset)->orderBy('published_at_ms', 'desc')
            ->limit(50)->get(['shadow_model_id', 'task', 'algorithm', 'version', 'published_at_ms', 'trained_until_ms', 'sha256']);
        $counts = DB::table('tournament_shadow_predictions as p')->leftJoin('tournament_shadow_scores as s', 's.shadow_prediction_id', '=', 'p.shadow_prediction_id')
            ->whereIn('p.shadow_model_id', $models->pluck('shadow_model_id')->all())->groupBy('p.shadow_model_id')
            ->select('p.shadow_model_id')->selectRaw('COUNT(*) AS predictions, SUM(CASE WHEN p.supported = 1 THEN 1 ELSE 0 END) AS supported,
                COUNT(s.shadow_prediction_id) AS scored, SUM(CASE WHEN s.correct = 1 THEN 1 ELSE 0 END) AS correct')->get()->keyBy('shadow_model_id');

        return $models->map(fn ($model) => ['model' => $model, 'counts' => $counts[$model->shadow_model_id] ?? null])->all();
    }

    private function decode(?string $bytes, ?string $digest = null): array
    {
        if ($bytes === null || ($digest !== null && ! hash_equals($digest, hash('sha256', $bytes)))) {
            throw new RuntimeException('Missing, oversized or checksum-invalid evidence.');
        }
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        // Reserve room for decoded arrays, presentation and the next bounded read.
        if ($limit > 0 && memory_get_usage(true) + strlen($bytes) * 12 + 16 * 1024 * 1024 > $limit) {
            throw new RuntimeException('Recorded JSON exceeds the current presentation memory budget.');
        }
        $data = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new RuntimeException('Invalid research evidence.');
        }

        return $data;
    }

    /** No fitted model blobs, source files or full observation rows are needed on history pages. */
    public function readRun(string $id): ?array
    {
        $row = DB::table('intelligence_tournament_runs')->where('run_id', $id)->first([
            'run_id', 'dataset_id', 'market_key', 'cohort_sha256', 'status', 'manifest_sha256', 'report_sha256',
            'failure', 'created_at', 'finished_at',
            DB::raw('CASE WHEN LENGTH(manifest) <= '.self::MAX_MANIFEST_BYTES.' THEN manifest ELSE NULL END AS manifest'),
            DB::raw('CASE WHEN LENGTH(report) <= '.self::MAX_REPORT_BYTES.' THEN report ELSE NULL END AS report'),
        ]);
        if ($row === null) {
            return null;
        }
        $m = $this->decode($row->manifest, $row->manifest_sha256);
        if (($m['dataset_id'] ?? null) !== $row->dataset_id || ($m['cohort_sha256'] ?? null) !== $row->cohort_sha256) {
            throw new RuntimeException('Run manifest identity mismatch.');
        }
        $kind = ($m['evaluator_version'] ?? null) === FairResearchTournament::VERSION ? 'fair' : 'legacy';
        $report = null;
        if ($row->report_sha256 !== null) {
            $report = $this->decode($row->report, $row->report_sha256);
            if ($row->status !== 'legacy' && (
                ($report['run_id'] ?? null) !== $row->run_id || ($report['dataset_id'] ?? null) !== $row->dataset_id
                || ($report['run_manifest_sha256'] ?? null) !== $row->manifest_sha256
                || ($report['cohort_sha256'] ?? null) !== $row->cohort_sha256 || ($report['version'] ?? null) !== ($m['evaluator_version'] ?? null)
                || ($report['sample_sha256'] ?? null) !== ($m['sample_sha256'] ?? null)
                || ($report['source_rows_sha256'] ?? null) !== ($m['source_rows_sha256'] ?? null))) {
                throw new RuntimeException('Run report identity mismatch.');
            }
        } elseif (in_array($row->status, ['completed', 'legacy'], true) || $row->report !== null) {
            throw new RuntimeException('Missing terminal report checksum.');
        }
        $market = [];
        foreach (['exchange', 'symbol', 'period'] as $field) {
            $market[$field] = $m[$field] ?? $report[$field] ?? null;
        }
        if ($row->status !== 'legacy' && (in_array(null, $market, true) || TournamentComparison::marketKey($market) !== $row->market_key)) {
            throw new RuntimeException('Run market identity mismatch.');
        }
        if ($kind === 'fair' && $report !== null) {
            foreach (TournamentComparison::TARGETS as $target => $_) {
                $task = $report['tasks'][$target] ?? null;
                if (! is_array($task) || ! is_array($task['candidates'] ?? null) || ! is_array($task['validation_rank'] ?? null)
                    || count($task['validation_rank']) !== count($task['candidates'])
                    || count(array_unique($task['validation_rank'])) !== count($task['validation_rank'])
                    || array_diff($task['validation_rank'], array_keys($task['candidates'])) !== []
                    || ! array_key_exists('validation_leader', $task) || ! array_key_exists('research_leader', $task)
                    || ! is_bool($task['complete_evaluation'] ?? null)
                    || ($task['validation_leader'] !== null && ! isset($task['candidates'][$task['validation_leader']]))
                    || ($task['research_leader'] !== null && ($task['research_leader'] !== FairTournamentRanking::selectedLeader($task, $target, $m) || ! $task['complete_evaluation']
                        || ! ($task['candidates'][$task['research_leader']]['eligible'] ?? false)
                        || ! ($task['candidates'][$task['research_leader']]['holdout_confirmed'] ?? false)))) {
                    throw new RuntimeException('Recorded research ranking is inconsistent.');
                }
            }
        }
        unset($row->manifest, $row->report);
        if ($report !== null) {
            $report = $this->compactReport($report);
        }

        return ['row' => $row, 'manifest' => $m, 'report' => $report, 'market' => $market, 'kind' => $kind,
            'integrity' => $row->status === 'legacy' ? 'legacy snapshot checksum verified; comparison unverified' : 'recorded checksums verified'];
    }

    private function compactReport(array $report): array
    {
        // The exact stored bytes were checked before decoding. Never carry
        // row-level predictions/labels into the presentation or compare two
        // reports by their chart traces.
        $strip = function (array $part) use (&$strip): array {
            unset($part['observations'], $part['trace'], $part['fitted_artifact']);
            foreach ($part as $key => $value) {
                if (is_array($value)) {
                    $part[$key] = $strip($value);
                }
            }

            return $part;
        };

        return $strip($report);
    }

    /** Side-by-side history only when both candidate search/scoring contracts match. */
    public function compare(string $left, string $right): array
    {
        $runs = [$this->readRun($left), $this->readRun($right)];
        if ($runs[0] === null || $runs[1] === null) {
            throw new RuntimeException('Comparison run missing.');
        }
        $contract = static fn (array $m): string => ComparisonDigest::hash(array_intersect_key($m, array_flip([
            'evaluator_version', 'metrics_version', 'runtime', 'candidates', 'thresholds', 'selection_policy', 'seed_policy',
        ])));
        $a = $runs[0];
        $b = $runs[1];
        $comparable = $a['kind'] === 'fair' && $b['kind'] === 'fair' && $a['row']->status === 'completed' && $b['row']->status === 'completed'
            && $a['row']->cohort_sha256 !== null && $a['row']->cohort_sha256 === $b['row']->cohort_sha256
            && $contract($a['manifest']) === $contract($b['manifest']);
        $targets = [];
        if ($comparable) {
            // Read and verify the frozen source once, including its recorded
            // identities; a damaged cohort must not produce a delta table.
            $this->cohort($a['row']->cohort_sha256, $a);
            foreach (TournamentComparison::TARGETS as $target => $_) {
                $at = $a['report']['tasks'][$target];
                $bt = $b['report']['tasks'][$target];
                if ($at['target_sha256'] !== $bt['target_sha256'] || $at['holdout_split_sha256'] !== $bt['holdout_split_sha256']
                    || array_diff(array_keys($at['candidates']), array_keys($bt['candidates'])) !== []
                    || array_diff(array_keys($bt['candidates']), array_keys($at['candidates'])) !== []) {
                    $comparable = false;
                    $targets = [];
                    break;
                }
                $targets[$target] = ['left' => $at, 'right' => $bt];
            }
        }

        return ['runs' => $runs, 'comparable' => $comparable, 'targets' => $targets];
    }

    public function cohort(?string $hash, array $run): ?array
    {
        if ($hash === null) {
            return null;
        }
        // Verify the complete frozen input, but keep training vectors out of the PHP report.
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        $query = DB::table('tournament_comparison_cohorts')->where('cohort_sha256', $hash)
            ->select(['dataset_id', 'market_key'])
            ->selectRaw("CASE WHEN JSON_VALID(payload) THEN JSON_REMOVE(payload, '$.rows') END AS metadata");
        if ($sqlite) {
            // SQLite has no built-in SHA-256. Bound the checksum read independently of JSON decoding.
            $limit = ini_parse_quantity((string) ini_get('memory_limit'));
            $query->selectRaw('CASE WHEN LENGTH(payload) <= ? THEN payload END AS original', [
                $limit > 0 ? intdiv($limit, 4) : PHP_INT_MAX,
            ]);
        } else {
            $query->selectRaw('SHA2(payload, 256) AS digest');
        }
        $row = $query->first();
        if ($row === null) {
            throw new RuntimeException('Frozen cohort missing.');
        }
        $digest = $sqlite ? hash('sha256', $row->original ?? '') : $row->digest;
        if (! is_string($digest) || ! hash_equals($hash, $digest) || strlen($row->metadata ?? '') > self::MAX_COHORT_BYTES) {
            throw new RuntimeException('Missing, oversized or checksum-invalid evidence.');
        }
        $data = $this->decode($row->metadata);
        if ($row->dataset_id !== $run['row']->dataset_id || $row->market_key !== $run['row']->market_key
            || ($data['dataset_id'] ?? null) !== $row->dataset_id || ($data['sample_sha256'] ?? null) !== ($run['manifest']['sample_sha256'] ?? null)
            || ($data['source_manifest_sha256'] ?? null) !== ($run['manifest']['source_manifest_sha256'] ?? null)
            || ($data['source_rows_sha256'] ?? null) !== ($run['manifest']['source_rows_sha256'] ?? null)
            || TournamentComparison::marketKey($data) !== $row->market_key) {
            throw new RuntimeException('Cohort identity mismatch.');
        }
        $summary = array_intersect_key($data, array_flip(['version', 'source_rows', 'sampled_rows', 'window_rows', 'sample_limit',
            'history_days', 'history_from_ms', 'history_as_of_ms', 'schema', 'feature_keys', 'feature_version', 'normalization',
            'label_definition', 'action_label_analysis', 'sample_policy', 'missing_policy', 'training_policy', 'supplemental_rows']));
        foreach (TournamentComparison::TARGETS as $target => $_) {
            $t = $data['targets'][$target];
            $summary['targets'][$target] = ['eligible_rows' => count($t['indices']), ...array_intersect_key($t, array_flip(['excluded', 'legacy_action_times', 'target_sha256', 'training_from_ms']))];
            foreach ([...$t['folds'], $t['holdout']] as $i => $split) {
                $summary['targets'][$target]['splits'][] = [
                    'name' => $i === count($t['folds'])
                        ? (DailyTournamentWindows::applies($data) && $target === 'action' ? '30-day scoring' : 'Holdout') : 'Fold '.($i + 1),
                    'train' => count($split['train']), 'test' => count($split['test']), 'purged' => $split['purged_rows'],
                    ...array_intersect_key($split, array_flip(['split_sha256', 'test_from_ms', 'test_until_ms', 'train_labels_available_by_ms', 'window_from_ms', 'window_until_ms'])),
                ];
            }
        }

        return $summary;
    }

    /** A digest pointer is not proof that the blob can be loaded or deployed. */
    public function fitPointers(string $run): array
    {
        return DB::table('tournament_evaluated_fits')->where('run_id', $run)
            ->get(['step_id', 'artifact_sha256', DB::raw('LENGTH(artifact_base64) AS encoded_bytes')])->keyBy('step_id')->all();
    }

    public function progressFor(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $result = [];
        foreach (DB::table('tournament_distributed_runs')->whereIn('run_id', $ids)->get(['run_id', 'phase', 'requested_at']) as $row) {
            $result[$row->run_id] = ['phase' => $row->phase, 'requested_at' => (int) $row->requested_at,
                'total' => 0, 'terminal' => 0, 'completed' => 0, 'failed' => 0, 'cancelled' => 0, 'counts' => [], 'retries' => 0, 'redispatches' => 0];
        }
        foreach (DB::table('tournament_evaluation_steps')->whereIn('run_id', $ids)->groupBy('run_id', 'kind', 'status', 'result_status')
            ->select('run_id', 'kind', 'status', 'result_status')
            ->selectRaw('COUNT(*) AS total, SUM(CASE WHEN attempts > 1 THEN attempts - 1 ELSE 0 END) AS retries, SUM(CASE WHEN dispatches > 1 THEN dispatches - 1 ELSE 0 END) AS redispatches')->get() as $row) {
            if (! isset($result[$row->run_id])) {
                continue;
            }
            $p = &$result[$row->run_id];
            $n = (int) $row->total;
            $p['total'] += $n;
            if (in_array($row->status, ['completed', 'failed', 'cancelled'], true)) {
                $p['terminal'] += $n;
                $p[$row->status] += $n;
            }
            $p['retries'] += (int) $row->retries;
            $p['redispatches'] += (int) $row->redispatches;
            $p['counts'][] = ['kind' => $row->kind, 'status' => $row->status, 'result_status' => $row->result_status, 'total' => $n];
            unset($p);
        }

        return $result;
    }

    public function steps(string $run, array $filters): LengthAwarePaginator
    {
        $q = DB::table('tournament_evaluation_steps')->where('run_id', $run);
        foreach (['kind', 'target', 'status'] as $field) {
            if ($filters['step_'.$field] !== '') {
                $q->where($field, $filters['step_'.$field]);
            }
        }

        return $q->orderBy('step_id')->paginate(25, ['step_id', 'kind', 'target', 'algorithm', 'variant_id', 'split_sha256', 'status',
            'result_status', 'result_reason', 'attempts', 'dispatches', 'worker_host', 'started_at_ms', 'elapsed_ms', 'peak_memory_mib',
            'lease_until', 'last_error', 'result_sha256', 'updated_at',
            DB::raw('CASE WHEN LENGTH(attempt_history) <= 65536 THEN attempt_history ELSE NULL END AS attempt_history')], 'step_page');
    }

    /** Attribute actual execution attempts to their recorded hosts, not scheduler wakeups. */
    public function workers(string $run): array
    {
        $hosts = [];
        foreach (DB::table('tournament_evaluation_steps')->where('run_id', $run)
            ->select('step_id', 'status', 'worker_host', 'attempts', 'elapsed_ms', 'peak_memory_mib',
                DB::raw('CASE WHEN LENGTH(attempt_history) <= 65536 THEN attempt_history ELSE NULL END AS attempt_history'))
            ->lazyById(64, 'step_id') as $row) {
            $history = json_decode($row->attempt_history ?? '[]', true);
            foreach (is_array($history) ? $history : [] as $attempt) {
                $host = $attempt['worker_host'] ?? null;
                if (! is_string($host) || $host === '' || ($attempt['prior_state'] ?? null) !== 'running') {
                    continue;
                }
                $hosts[$host] ??= ['host' => $host, 'attempts' => 0, 'completed' => 0, 'other_terminal_attempts' => 0, 'running' => 0,
                    'measured_ms' => 0, 'measured_attempts' => 0, 'peak_committed_mib' => null];
                $h = &$hosts[$host];
                $h['attempts']++;
                $h['completed'] += (int) (($attempt['state'] ?? null) === 'completed');
                $h['other_terminal_attempts'] += (int) (($attempt['state'] ?? null) !== 'completed');
                if (is_numeric($attempt['elapsed_ms'] ?? null)) {
                    $h['measured_ms'] += (int) $attempt['elapsed_ms'];
                    $h['measured_attempts']++;
                }
                unset($h);
            }
            if (is_string($row->worker_host) && $row->worker_host !== '') {
                $host = $row->worker_host;
                $hosts[$host] ??= ['host' => $host, 'attempts' => 0, 'completed' => 0, 'other_terminal_attempts' => 0, 'running' => 0,
                    'measured_ms' => 0, 'measured_attempts' => 0, 'peak_committed_mib' => null];
                if ($row->status === 'running') {
                    $hosts[$host]['running']++;
                    $hosts[$host]['attempts']++;
                }
                if ($row->status === 'completed' && $row->peak_memory_mib !== null) {
                    $hosts[$host]['peak_committed_mib'] = max($hosts[$host]['peak_committed_mib'] ?? 0, (int) $row->peak_memory_mib);
                }
            }
        }
        ksort($hosts);

        return array_values($hosts);
    }

    public function sessions(array $filters, ?string $run = null): LengthAwarePaginator
    {
        $q = DB::table('fair_shadow_sessions as s');
        if ($run !== null) {
            $q->where('s.run_id', $run);
        }
        if (($filters['shadow_status'] ?? '') !== '') {
            $q->where('s.status', $filters['shadow_status']);
        }
        if (($filters['target'] ?? '') !== '') {
            $q->where('s.target', $filters['target']);
        }
        $this->search($q, $filters['q'] ?? '', ['s.session_id', 's.run_id', ...array_map(fn ($f) => $this->jsonField('s.manifest', $f), ['exchange', 'symbol', 'period', 'algorithm'])]);
        $page = $q->orderByDesc('s.created_at')->orderByDesc('s.session_id')->paginate(self::PAGE_SIZE, [
            's.session_id', 's.run_id', 's.status', 's.target', 's.created_at', 's.updated_at', 's.manifest_sha256',
            DB::raw('CASE WHEN LENGTH(s.manifest) <= '.self::MAX_MANIFEST_BYTES.' THEN s.manifest ELSE NULL END AS manifest')], 'shadow_page');
        $ids = $page->getCollection()->pluck('session_id')->all();
        $counts = [];
        foreach (['fair_shadow_observations' => 'status', 'fair_shadow_labels' => 'status', 'fair_shadow_paper_bars' => null] as $table => $field) {
            $group = DB::table($table)->whereIn('session_id', $ids)->select('session_id')->selectRaw('COUNT(*) AS total')->groupBy('session_id');
            if ($field !== null) {
                $group->addSelect($field)->groupBy($field);
            }
            foreach ($group->get() as $row) {
                $counts[$row->session_id][$table][$field === null ? 'marked' : $row->status] = (int) $row->total;
            }
        }
        $page->through(function ($row) use ($counts): array {
            $m = null;
            try {
                $m = $this->decode($row->manifest, $row->manifest_sha256);
                if (($m['run_id'] ?? null) !== $row->run_id || ($m['target'] ?? null) !== $row->target) {
                    $m = null;
                }
            } catch (Throwable) {
            }
            unset($row->manifest);

            return ['row' => $row, 'manifest' => $m === null ? null : array_intersect_key($m, array_flip(['exchange', 'symbol', 'period', 'algorithm', 'expected_candles', 'first_decision_ms', 'last_decision_ms'])),
                'counts' => $counts[$row->session_id] ?? []];
        });

        return $page;
    }

    public function shadow(string $id): ?array
    {
        $row = DB::table('fair_shadow_sessions')->where('session_id', $id)->first(['session_id', 'run_id', 'status', 'target',
            DB::raw('LENGTH(manifest) AS manifest_bytes')]);
        if ($row === null) {
            return null;
        }
        if ($row->manifest_bytes > self::MAX_MANIFEST_BYTES) {
            throw new RuntimeException('Session manifest exceeds presentation budget.');
        }
        $totalBytes = 0;
        foreach (['fair_shadow_observations', 'fair_shadow_labels', 'fair_shadow_paper_bars'] as $table) {
            $budget = DB::table($table)->where('session_id', $id)->selectRaw('COUNT(*) AS rows_count, SUM(LENGTH(evidence)) AS bytes')->first();
            $totalBytes += (int) $budget->bytes;
            if ($budget->rows_count > FairShadowSession::MAX_CANDLES || $totalBytes > self::MAX_REPORT_BYTES) {
                throw new RuntimeException('Session evidence exceeds presentation budget.');
            }
        }

        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit > 0 && memory_get_usage(true) + $totalBytes * 12 + 16 * 1024 * 1024 > $limit) {
            throw new RuntimeException('Session evidence exceeds the current presentation memory budget.');
        }

        return $this->shadows->inspect($id);
    }

    /** Bounded drill-down: link matching evidence and verify checksums, never display raw feature vectors. */
    public function shadowObservations(string $id): LengthAwarePaginator
    {
        $page = DB::table('fair_shadow_observations as o')->where('o.session_id', $id)
            ->leftJoin('fair_shadow_labels as l', function ($join): void {
                $join->on('l.session_id', '=', 'o.session_id')->on('l.decision_at_ms', '=', 'o.decision_at_ms');
            })->leftJoin('fair_shadow_paper_bars as b', function ($join): void {
                $join->on('b.session_id', '=', 'o.session_id')->on('b.decision_at_ms', '=', 'o.decision_at_ms');
            })->orderByDesc('o.decision_at_ms')->paginate(25, ['o.decision_at_ms', 'o.recorded_at_ms', 'o.status', 'o.reason',
                'o.evidence_sha256', 'l.evidence_sha256 as label_sha256', 'b.evidence_sha256 as bar_sha256',
                DB::raw('CASE WHEN LENGTH(o.evidence) <= 65536 THEN o.evidence ELSE NULL END AS evidence'),
                DB::raw('CASE WHEN LENGTH(l.evidence) <= 65536 THEN l.evidence ELSE NULL END AS label_evidence'),
                DB::raw('CASE WHEN LENGTH(b.evidence) <= 65536 THEN b.evidence ELSE NULL END AS bar_evidence')], 'observation_page');
        $page->through(function ($row): array {
            try {
                $point = $this->decode($row->evidence, $row->evidence_sha256);
                $label = $row->label_sha256 === null ? null : $this->decode($row->label_evidence, $row->label_sha256);
                $bar = $row->bar_sha256 === null ? null : $this->decode($row->bar_evidence, $row->bar_sha256);
                if ((int) $row->decision_at_ms !== $point['decision_at_ms']
                    || ($label !== null && $label['observation_sha256'] !== $row->evidence_sha256)
                    || ($bar !== null && $bar['observation_sha256'] !== $row->evidence_sha256)) {
                    throw new RuntimeException('Observation identity mismatch.');
                }
            } catch (Throwable) {
                $point = $label = $bar = null;
            }
            unset($row->evidence, $row->label_evidence, $row->bar_evidence);

            return ['row' => $row, 'point' => $point, 'label' => $label, 'bar' => $bar];
        });

        return $page;
    }
}
