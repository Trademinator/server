<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_client_instances', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('user_id');
            $table->uuid('instance_id');
            $table->dateTime('last_seen_at', 6);
            $table->dateTime('stopped_at', 6)->nullable();
            $table->primary(['user_id', 'instance_id']);
        });
        Schema::create('commercial_market_access', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            // Identity survives subscription, market and exchange record recreation.
            $table->char('identity_hash', 64)->unique();
            $table->string('exchange_class', 100);
            $table->string('symbol', 100);
            $table->uuid('instance_id')->nullable();
            $table->string('state', 20)->default('stopped');
            $table->dateTime('activated_at', 6);
            $table->dateTime('paid_until', 6)->nullable();
            $table->dateTime('last_bonus_at', 6)->nullable();
            $table->unsignedInteger('priority')->nullable();
            $table->timestamps(6);
            $table->index(['state', 'paid_until', 'user_id'], 'commercial_hours_due');
            $table->index(['user_id', 'instance_id']);
        });
        Schema::create('commercial_market_terms', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('access_id')->constrained('commercial_market_access')->restrictOnDelete();
            $table->foreignUuid('entry_id')->unique()->constrained('commercial_credit_entries')->restrictOnDelete();
            $table->dateTime('starts_at', 6);
            $table->dateTime('paid_hour_starts_at', 6);
            $table->dateTime('ends_at', 6);
            $table->boolean('activation_bonus');
            $table->dateTime('created_at', 6);
            $table->unique(['access_id', 'ends_at']);
        });
        foreach (['UPDATE', 'DELETE'] as $action) {
            $name = 'commercial_market_terms_'.strtolower($action);
            if (DB::getDriverName() === 'sqlite') {
                DB::unprepared("CREATE TRIGGER {$name} BEFORE {$action} ON commercial_market_terms BEGIN SELECT RAISE(ABORT, 'Paid market history is immutable.'); END");
            } else {
                DB::unprepared("CREATE TRIGGER {$name} BEFORE {$action} ON commercial_market_terms FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Paid market history is immutable.'");
            }
        }
    }

    public function down(): void
    {
        if (DB::table('commercial_market_access')->exists()) {
            throw new RuntimeException('Preserve ownership, paid terms and bonus history with a forward migration.');
        }
        Schema::dropIfExists('commercial_market_terms');
        Schema::dropIfExists('commercial_market_access');
        Schema::dropIfExists('commercial_client_instances');
    }
};
