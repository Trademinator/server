<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_accounts', function (Blueprint $table): void {
            $table->uuid('user_id')->primary();
            $table->foreign('user_id')->references('user_id')->on('users')->cascadeOnDelete();
            $table->foreignUuid('plan_version_id')->constrained('commercial_plan_versions')->restrictOnDelete();
            $table->string('type', 20);
            $table->string('status', 20);
            $table->string('interval', 10)->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable()->index();
            $table->dateTime('allowance_anchor');
            $table->uuid('fallback_market_id')->nullable();
            $table->foreign('fallback_market_id')->references('market_id')->on('markets')->nullOnDelete();
            $table->json('scheduled_change')->nullable();
            $table->json('retention')->nullable();
            $table->json('recovery')->nullable();
            $table->dateTime('last_payment_at')->nullable();
            $table->string('last_payment_reference', 180)->nullable();
            $table->timestamps();
        });

        Schema::create('commercial_payments', function (Blueprint $table): void {
            $table->string('reference', 180)->collation(DB::getDriverName() === 'sqlite' ? 'binary' : 'utf8mb4_bin')->primary();
            $table->uuid('user_id')->index();
            $table->json('details');
            $table->dateTime('created_at');
        });
        Schema::create('commercial_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('actor_id')->nullable();
            $table->string('action', 90);
            $table->json('details');
            $table->dateTime('created_at');
            $table->index(['user_id', 'created_at']);
        });
        $free = DB::table('commercial_plans as p')
            ->join('commercial_plan_versions as v', 'p.id', '=', 'v.plan_id')
            ->whereColumn('p.current_version', 'v.version')->where('p.slug', 'free')->firstOrFail(['v.id']);
        $now = now('UTC');
        DB::table('users')->select('user_id')->chunkById(500, function ($users) use ($free, $now): void {
            DB::table('commercial_accounts')->insert($users->map(fn (object $user): array => [
                'user_id' => $user->user_id, 'plan_version_id' => $free->id, 'type' => 'free', 'status' => 'active',
                'starts_at' => $now, 'allowance_anchor' => $now, 'created_at' => $now, 'updated_at' => $now,
            ])->all());
        }, 'user_id');
    }

    public function down(): void
    {
        if (DB::table('commercial_events')->exists() || DB::table('commercial_payments')->exists()) {
            throw new RuntimeException('Preserve commercial history with a forward migration.');
        }
        Schema::dropIfExists('commercial_events');
        Schema::dropIfExists('commercial_payments');
        Schema::dropIfExists('commercial_accounts');
    }
};
