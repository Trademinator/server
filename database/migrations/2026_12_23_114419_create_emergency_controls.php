<?php

use App\Domain\Commercial\Emergency;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('emergency_config', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->unsignedBigInteger('revision');
            $t->json('limits')->nullable();
        });
        DB::table('emergency_config')->insert(['id' => 1, 'revision' => 1]);
        Schema::create('emergency_controls', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->nullable();
            $t->uuid('instance_id')->nullable();
            $t->uuid('actor')->nullable();
            $t->uuid('released_by')->nullable();
            foreach (['action', 'reason', 'source', 'exchange', 'symbol'] as $field) {
                $t->string($field, 80)->nullable();
            }
            $t->dateTime('created_at');
            $t->dateTime('released_at')->nullable();
            $t->dateTime('expires_at')->nullable();
            $t->index(['user_id', 'released_at']);
        });
        Schema::create('emergency_receipts', function (Blueprint $t) {
            $t->uuid('control_id');
            $t->uuid('user_id');
            $t->uuid('instance_id');
            $t->string('state', 24);
            $t->dateTime('updated_at');
            $t->primary(['control_id', 'user_id', 'instance_id']);
            $t->index(['user_id', 'instance_id', 'state']);
        });
        Schema::create('emergency_audit', function (Blueprint $t) {
            $t->id();
            $t->uuid('actor');
            $t->string('event');
            $t->json('details');
            $t->dateTime('created_at');
        });
        Schema::table('client_api_keys', fn (Blueprint $t) => $t->dateTime('emergency_until')->nullable());
        // Provider replay skips unchanged disputes. Seed holds that predate this release.
        DB::table('commercial_dispute_holds as h')->join('users as u', 'u.user_id', '=', 'h.user_id')
            ->whereNull('h.resolved_at')->whereNull('u.commercial_closed_at')->select('h.user_id')
            ->chunkById(100, function ($holds) {
                foreach ($holds as $hold) {
                    DB::transaction(fn () => Emergency::suspend($hold->user_id, 'PAYMENT_DISPUTE_OPENED', 'dispute'));
                }
            }, 'h.user_id', 'user_id');
    }

    public function down(): void
    {
        Schema::table('client_api_keys', fn (Blueprint $t) => $t->dropColumn('emergency_until'));
        foreach (['emergency_audit', 'emergency_receipts', 'emergency_controls', 'emergency_config'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
