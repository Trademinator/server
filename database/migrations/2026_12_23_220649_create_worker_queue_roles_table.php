<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('worker_queue_roles', function (Blueprint $table) {
            $table->string('hostname', 128)->primary();
            $table->json('queues');
            $table->unsignedBigInteger('revision')->default(1);
            $table->timestamp('updated_at')->nullable();
        });

        // Initial assignments only. Never overwrite operator changes on deployment.
        $initial = [
            'tortulio' => ['commercial', 'signals'],
            'andres' => ['default', 'features', 'history'],
            'alma' => ['signals', 'default', 'history', 'features', 'intelligence', 'tournament', 'archive'],
            'tux' => ['default', 'history', 'features', 'intelligence', 'tournament', 'archive'],
            'petra' => ['default', 'features', 'tournament'],
        ];
        foreach ($initial as $host => $queues) {
            DB::table('worker_queue_roles')->insert(['hostname' => $host, 'queues' => json_encode($queues, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('worker_queue_roles');
    }
};
