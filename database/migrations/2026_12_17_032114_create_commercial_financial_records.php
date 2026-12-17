<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('commercial_settings')->where('id', 1)->update(['tax_inclusive' => false]);
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('commercial_closed_at')->nullable();
        });
        Schema::table('commercial_billing_profiles', function (Blueprint $table): void {
            $table->json('exemption')->nullable();
        });
        Schema::create('commercial_billing_addresses', function (Blueprint $table): void {
            $table->uuid('user_id')->primary();
            $table->json('address');
            $table->timestamp('updated_at');
        });
        Schema::table('commercial_credit_purchases', function (Blueprint $table): void {
            $table->unsignedBigInteger('total_minor')->nullable();
            $table->json('tax_snapshot')->nullable();
        });
        Schema::create('commercial_invoice_settings', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('revision');
            $table->json('issuer');
            $table->boolean('live_ready')->default(false);
        });
        DB::table('commercial_invoice_settings')->insert(['id' => 1, 'revision' => 1,
            'issuer' => json_encode(['name' => 'OKay Inc.', 'address' => '', 'tax_registration' => '']), 'live_ready' => false]);
        Schema::create('commercial_tax_rules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 80);
            $table->char('country', 2);
            $table->string('province', 80)->default('');
            $table->unsignedInteger('rate_ppm');
            $table->timestamp('effective_at');
            $table->timestamp('ends_at')->nullable();
            $table->uuid('actor_id');
            $table->timestamp('created_at');
            $table->index(['country', 'effective_at']);
        });
        Schema::create('commercial_document_sequences', function (Blueprint $table): void {
            $table->string('id', 40)->primary();
            $table->unsignedBigInteger('last_number')->default(0);
        });
        Schema::create('commercial_documents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id')->index();
            $table->uuid('purchase_id')->index();
            $table->uuid('original_id')->nullable();
            $table->string('number', 50)->unique();
            $table->string('kind', 20);
            $table->string('environment', 10);
            $table->string('purpose_key', 180)->unique();
            $table->char('currency', 3);
            $table->unsignedBigInteger('subtotal_minor');
            $table->unsignedBigInteger('tax_minor');
            $table->unsignedBigInteger('total_minor');
            $table->json('snapshot');
            $table->char('snapshot_hash', 64);
            $table->timestamp('created_at');
            $table->index(['environment', 'created_at']);
        });
        Schema::create('commercial_money_observations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('purchase_id')->index();
            $table->char('evidence_hash', 64)->unique();
            $table->json('evidence');
            $table->timestamp('created_at');
        });
        Schema::create('commercial_money_states', function (Blueprint $table): void {
            $table->uuid('purchase_id')->primary();
            $table->uuid('observation_id');
            $table->string('provider', 10);
            $table->string('environment', 10);
            $table->string('reference', 180);
            $table->string('status', 40);
            $table->char('currency', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedBigInteger('refunded_minor')->default(0);
            $table->unsignedBigInteger('reversed_minor')->default(0);
            $table->bigInteger('fee_minor')->nullable();
            $table->char('fee_currency', 3)->nullable();
            $table->timestamp('checked_at');
            $table->unique(['provider', 'environment', 'reference'], 'commercial_money_reference');
        });
        Schema::create('commercial_refund_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('purchase_id')->index();
            $table->string('operation_key', 180)->unique();
            $table->string('reason', 40);
            $table->text('details');
            $table->uuid('actor_id')->nullable();
            $table->unsignedBigInteger('amount_minor');
            $table->string('status', 30);
            $table->string('remote_id', 180)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'updated_at']);
        });
        Schema::create('commercial_disputes', function (Blueprint $table): void {
            $table->char('id', 64)->primary();
            $table->uuid('user_id')->index();
            $table->uuid('purchase_id')->index();
            $table->string('provider', 10);
            $table->string('environment', 10);
            $table->string('reference', 180);
            $table->string('status', 20);
            $table->json('evidence');
            $table->timestamps();
        });
        Schema::create('commercial_dispute_holds', function (Blueprint $table): void {
            $table->uuid('user_id')->primary();
            $table->timestamp('prior_suspended_at')->nullable();
            $table->uuid('agreement_id')->nullable();
            $table->timestamp('held_at');
            $table->timestamp('resolved_at')->nullable();
        });
        Schema::create('commercial_finance_reviews', function (Blueprint $table): void {
            $table->char('id', 64)->primary();
            $table->uuid('purchase_id')->nullable()->index();
            $table->string('reason', 100);
            $table->json('evidence');
            $table->uuid('actor_id')->nullable();
            $table->text('resolution')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
        Schema::create('commercial_finance_scans', function (Blueprint $table): void {
            $table->char('id', 64)->primary();
            $table->string('provider', 10);
            $table->string('environment', 10);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->string('cursor', 180)->nullable();
            $table->string('status', 20);
            $table->timestamp('updated_at');
        });
        Schema::create('commercial_provider_transactions', function (Blueprint $table): void {
            $table->char('id', 64)->primary();
            $table->string('provider', 10);
            $table->string('environment', 10);
            $table->string('reference', 180);
            $table->uuid('purchase_id')->nullable()->index();
            $table->json('evidence');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Financial evidence must be retained. Use a forward migration.');
    }
};
