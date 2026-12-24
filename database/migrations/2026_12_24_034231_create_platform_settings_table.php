<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('revision')->default(1);
            $table->string('api_host')->nullable();
            $table->text('rpm');
        });
        Schema::create('platform_nodes', function (Blueprint $table) {
            $table->string('hostname', 128)->primary();
            $table->string('roles')->default('worker');
            $table->unsignedTinyInteger('scheduler_rank')->nullable()->unique();
            $table->string('availability')->default('stable');
            $table->unsignedInteger('max_seconds')->default(60);
            $table->string('grade')->default('auto');
            $table->timestamp('registered_at')->nullable();
        });
        DB::table('platform_settings')->insert(['id' => 1, 'rpm' => 'exchange=30,coingecko=20,gdelt=10,kraken-assets=6,stripe=60,paypal=60']);
        // Preserve the existing deployment plan without counting templates as registrations.
        foreach (['tortulio' => 'web,api,scheduler,worker', 'andres' => 'scheduler,worker', 'alma' => 'scheduler,worker', 'tux' => 'worker', 'petra' => 'worker'] as $host => $roles) {
            DB::table('platform_nodes')->insert(['hostname' => $host, 'roles' => $roles, 'availability' => $host === 'petra' ? 'intermittent' : 'stable']);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_nodes');
        Schema::dropIfExists('platform_settings');
    }
};
