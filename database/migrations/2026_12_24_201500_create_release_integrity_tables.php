<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('release_publications', function (Blueprint $table) {
            $table->id();
            $table->string('hostname');
            $table->string('digest', 64)->index();
            $table->string('source', 64);
            $table->string('settings', 64);
            $table->timestamp('created_at');
        });
        Schema::create('release_verifications', function (Blueprint $table) {
            $table->string('hostname')->primary();
            $table->string('verified_digest', 64)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->string('local_digest', 64)->nullable();
            $table->string('published_digest', 64)->nullable();
            $table->string('reason', 64);
            $table->unsignedInteger('duration_ms');
            $table->timestamp('checked_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('release_verifications');
        Schema::dropIfExists('release_publications');
    }
};
