<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['sqlite', 'mysql', 'mariadb'], true)) {
            throw new RuntimeException('The credit ledger requires SQLite or MySQL/MariaDB immutability guards.');
        }

        Schema::create('commercial_credit_wallets', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            // Retain financial evidence independently of user deletion, like commercial_events.
            $table->uuid('user_id')->primary();
            $table->bigInteger('balance')->default(0);
            $table->bigInteger('revision')->default(0);
            $table->timestamps(6);
        });
        Schema::create('commercial_credit_entries', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('commercial_credit_wallets', 'user_id')->restrictOnDelete();
            $table->bigInteger('sequence');
            $table->string('kind', 30);
            $table->string('operation_key', 180);
            $table->char('operation_hash', 64)->unique();
            $table->char('request_hash', 64);
            $table->bigInteger('quantity');
            $table->bigInteger('delta');
            $table->bigInteger('balance_after');
            $table->bigInteger('loss_delta')->default(0);
            $table->foreignUuid('reverses_entry_id')->nullable()->unique()->constrained('commercial_credit_entries')->restrictOnDelete();
            $table->uuid('actor_id')->nullable();
            $table->string('reason', 1000);
            $table->dateTime('created_at', 6);
            $table->unique(['user_id', 'sequence'], 'credit_entry_sequence');
        });
        Schema::create('commercial_credit_requests', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->char('operation_hash', 64)->primary();
            $table->string('operation_key', 180);
            $table->foreignUuid('entry_id')->constrained('commercial_credit_entries')->restrictOnDelete();
            $table->dateTime('created_at', 6);
        });
        Schema::create('commercial_credit_lots', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('commercial_credit_wallets', 'user_id')->restrictOnDelete();
            $table->foreignUuid('entry_id')->unique()->constrained('commercial_credit_entries')->restrictOnDelete();
            $table->string('origin', 30);
            $table->unsignedSmallInteger('priority');
            $table->string('source_reference', 180);
            $table->char('source_hash', 64)->unique();
            $table->string('provider', 30)->nullable();
            $table->string('environment', 10);
            $table->bigInteger('quantity');
            $table->bigInteger('amount_minor')->nullable();
            $table->char('currency', 3)->nullable();
            $table->dateTime('acquired_at', 6);
            $table->dateTime('created_at', 6);
            $table->index(['user_id', 'priority', 'acquired_at', 'id'], 'credit_lot_fifo');
        });
        Schema::create('commercial_credit_lot_balances', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->foreignUuid('lot_id')->primary()->constrained('commercial_credit_lots')->restrictOnDelete();
            $table->bigInteger('remaining');
            $table->bigInteger('revoked')->default(0);
            $table->bigInteger('loss')->default(0);
        });
        Schema::create('commercial_credit_allocations', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('entry_id')->constrained('commercial_credit_entries')->restrictOnDelete();
            $table->foreignUuid('lot_id')->constrained('commercial_credit_lots')->restrictOnDelete();
            $table->bigInteger('delta');
            $table->bigInteger('revoked_delta')->default(0);
            $table->bigInteger('loss_delta')->default(0);
            $table->dateTime('created_at', 6);
            $table->unique(['entry_id', 'lot_id'], 'credit_allocation_once');
        });

        foreach (['entries', 'requests', 'lots', 'allocations'] as $suffix) {
            foreach (['UPDATE', 'DELETE'] as $action) {
                $this->guard('credit_'.$suffix.'_'.strtolower($action), 'commercial_credit_'.$suffix, $action,
                    '1 = 1', 'Credit history is immutable; append a correction.');
            }
        }
        foreach (['INSERT', 'UPDATE'] as $action) {
            $this->guard('credit_wallet_'.strtolower($action), 'commercial_credit_wallets', $action,
                'NEW.balance < 0 OR NEW.balance > 9007199254740991 OR NEW.revision < 0', 'Invalid credit wallet balance.');
            $this->guard('credit_lot_balance_'.strtolower($action), 'commercial_credit_lot_balances', $action,
                'NEW.remaining < 0 OR NEW.revoked < 0 OR NEW.loss < 0 OR NEW.loss > NEW.revoked'
                .' OR NEW.remaining + NEW.revoked > (SELECT quantity FROM commercial_credit_lots WHERE id = NEW.lot_id)',
                'Invalid credit lot balance.');
        }

        $now = now('UTC');
        DB::table('users')->select('user_id')->chunkById(500, function ($users) use ($now): void {
            DB::table('commercial_credit_wallets')->insert($users->map(fn (object $user): array => [
                'user_id' => $user->user_id, 'balance' => 0, 'revision' => 0, 'created_at' => $now, 'updated_at' => $now,
            ])->all());
        }, 'user_id');
    }

    private function guard(string $name, string $table, string $action, string $condition, string $message): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER {$name} BEFORE {$action} ON {$table} WHEN {$condition} BEGIN SELECT RAISE(ABORT, '{$message}'); END");
        } else {
            DB::unprepared("CREATE TRIGGER {$name} BEFORE {$action} ON {$table} FOR EACH ROW BEGIN IF {$condition} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}'; END IF; END");
        }
    }

    public function down(): void
    {
        if (DB::table('commercial_credit_entries')->exists()) {
            throw new RuntimeException('Preserve credit history with a forward migration.');
        }
        foreach (['allocations', 'lot_balances', 'lots', 'requests', 'entries', 'wallets'] as $suffix) {
            Schema::dropIfExists('commercial_credit_'.$suffix);
        }
    }
};
