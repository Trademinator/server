<?php

use App\Domain\Operations\ServerOptions;
use App\Domain\Operations\TrainingSettings;
use App\Domain\Operations\WorkerPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        ServerOptions::loadLegacyEnvironment();
        // An upgrade must keep the existing physical queue names. Do not
        // silently strand queued jobs when a site used custom aliases.
        $aliases = [
            'REDIS_QUEUE' => ['queue.connections.redis.queue', 'default'],
            'INTELLIGENCE_QUEUE' => ['intelligence.queue', 'intelligence'],
            'FEATURES_QUEUE' => ['features.queue', 'features'],
            'HISTORY_BACKFILL_QUEUE' => ['history_backfill.queue', 'history'],
            'ARCHIVE_PORTABLE_QUEUE' => ['archive.portable_queue', 'archive'],
            'INTELLIGENCE_SIGNALS_QUEUE' => ['intelligence.signals.queue', 'signals'],
            'INTELLIGENCE_TOURNAMENT_QUEUE' => ['intelligence.tournament.queue', 'tournament'],
            'WORKER_REDIS_CONNECTION' => ['queue_management.workers.connection', 'default'],
        ];
        if (config('queue.default') === 'redis') {
            $aliases['INTELLIGENCE_SIGNALS_CONNECTION'] = ['intelligence.signals.connection', 'redis-signals'];
            $aliases['INTELLIGENCE_TOURNAMENT_CONNECTION'] = ['intelligence.tournament.connection', 'redis-tournament'];
        }
        foreach ($aliases as $key => [$path, $expected]) {
            if (config($path) !== $expected || env($key, $expected) !== $expected) {
                throw new RuntimeException("Review custom $key before migrating worker settings.");
            }
        }
        $training = DB::table('platform_settings')->where('id', 1)->value('training_limits');
        $limits = TrainingSettings::limits(json_decode($training, true, flags: JSON_THROW_ON_ERROR));
        // Only an installation that predates worker policy still needs these environment inputs.
        $legacy = [
            'heartbeat' => 'WORKER_HEARTBEAT_SECONDS', 'overdue' => 'WORKER_OVERDUE_SECONDS',
            'lost' => 'WORKER_LOST_SECONDS', 'lease' => 'WORKER_LEASE_SECONDS', 'retention' => 'WORKER_RETENTION_SECONDS',
            'batch' => 'QUEUE_READ_BATCH_SIZE', 'claims' => 'QUEUE_CLAIM_RETRIES', 'priority' => 'QUEUE_PRIORITY_ENABLED',
            'signal_retry' => 'REDIS_SIGNALS_RETRY_AFTER', 'tournament_retry' => 'REDIS_TOURNAMENT_RETRY_AFTER',
            'grace' => 'OHLCV_PUBLICATION_GRACE_SECONDS', 'retry' => 'OHLCV_PUBLICATION_RETRY_SECONDS', 'feed_wait' => 'OHLCV_MAX_WAIT_SECONDS',
            'candles' => 'FEATURES_QUEUE_CHUNK_CANDLES', 'markets' => 'HISTORY_GAP_SCAN_MARKETS_PER_RUN',
            'repairs' => 'HISTORY_GAP_REPAIR_DISPATCH_LIMIT', 'scan' => 'HISTORY_GAP_SCAN_INTERVAL_MINUTES',
            'probe' => 'HISTORY_BACKFILL_DEPTH_PROBE_CANDLES', 'checkpoint' => 'RESEARCH_CHECKPOINT_ROWS',
            'slice' => 'RESEARCH_CHECKPOINT_WORK_SECONDS', 'gzip' => 'ARCHIVE_GZIP_LEVEL', 'rows' => 'ARCHIVE_PORTABLE_PART_MAX_ROWS',
        ];
        foreach ($legacy as $key => $name) {
            [$path, , $low, $high] = WorkerPolicy::SETTINGS[$key];
            $value = env($name);
            if ($value !== null) {
                // Match the legacy configuration's explicit clamps before the policy validator runs.
                $number = match ($key) {
                    'priority' => (int) (bool) $value,
                    'batch', 'claims', 'gzip' => min($high, max($low, (int) $value)),
                    'candles', 'markets', 'repairs', 'scan', 'probe' => (int) $value,
                    'overdue', 'lost' => max(1, (int) $value),
                    default => max($low, (int) $value),
                };
                config([$path => $number]);
            }
        }
        foreach (config('queue_management.aging_seconds') as $pool => $default) {
            config(['queue_management.aging_seconds.'.$pool => max(60, (int) env('QUEUE_'.strtoupper($pool).'_MAX_WAIT', $default))]);
        }
        $policy = WorkerPolicy::initial();
        $host = strtolower(explode('.', gethostname())[0]);
        $primary = DB::table('platform_nodes')->where('scheduler_rank', 1)->whereNotNull('registered_at')->value('hostname');
        $cron = '/etc/cron.d/trademinator';
        if ($primary === $host && is_file($cron)) {
            $text = file_get_contents($cron);
            if ($text === false) {
                throw new RuntimeException('Cannot read primary worker timings.');
            }
            $policy['pools'] = WorkerPolicy::poolTimings($text, $policy['pools']);
        }
        WorkerPolicy::global($policy, $policy['archive_read_rows'], $limits['redis_retry_after']);
        Schema::create('worker_policy_changes', function (Blueprint $table) {
            $table->id();
            $table->string('operation');
            $table->string('hostname', 128)->nullable();
            $table->string('actor')->nullable();
            $table->json('previous')->nullable();
            $table->json('current_value');
            $table->timestamp('created_at');
        });
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->json('worker_policy')->nullable();
        });
        $json = json_encode($policy, JSON_THROW_ON_ERROR);
        DB::table('platform_settings')->where('id', 1)->update(['worker_policy' => $json, 'revision' => DB::raw('revision + 1')]);
        DB::table('worker_policy_changes')->insert(['operation' => 'migration', 'current_value' => $json, 'created_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('platform_settings', fn (Blueprint $table) => $table->dropColumn('worker_policy'));
        Schema::dropIfExists('worker_policy_changes');
    }
};
