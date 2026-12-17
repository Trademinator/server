<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commercial_settings', fn (Blueprint $table) => $table->timestamp('credits_started_at')->nullable());
    }

    public function down(): void
    {
        if (DB::table('commercial_settings')->whereNotNull('credits_started_at')->exists()) {
            throw new RuntimeException('Active credit cutover requires a coordinated restore.');
        }
        Schema::table('commercial_settings', fn (Blueprint $table) => $table->dropColumn('credits_started_at'));
    }
};
