<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Import only on the migrating host. Store the floors, never the computed timeout.
        $limits = [
            'algorithm_seconds' => (int) config('intelligence.max_seconds', 1800),
            'dataset_seconds' => (int) config('research.dataset_max_seconds', 540),
            'job_timeout_floor' => max(0, (int) config('queue.training_floors.import_job', env('INTELLIGENCE_JOB_TIMEOUT', 0))),
            'redis_retry_floor' => max(0, (int) config('queue.training_floors.import_redis', env('REDIS_QUEUE_RETRY_AFTER', 2400))),
        ];
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->json('training_limits')->nullable();
        });
        DB::table('platform_settings')->where('id', 1)->update([
            'training_limits' => json_encode($limits, JSON_THROW_ON_ERROR),
            'revision' => DB::raw('revision + 1'),
        ]);
    }

    public function down(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn('training_limits');
        });
    }
};
