<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_payment_providers', function (Blueprint $table): void {
            $table->string('id', 30)->primary();
            $table->string('provider', 10);
            $table->string('environment', 10);
            $table->boolean('enabled')->default(false);
            $table->boolean('recurring_enabled')->default(false);
            $table->json('currencies');
            $table->text('credentials');
            $table->timestamps();
            $table->unique(['provider', 'environment']);
        });
        Schema::create('commercial_payment_agreements', function (Blueprint $table): void {
            $table->uuid('user_id')->primary();
            $table->uuid('id')->unique();
            $table->uuid('subscription_id');
            $table->string('provider', 10);
            $table->string('environment', 10);
            $table->text('payment_method');
            $table->string('status', 20);
            $table->timestamp('authorized_at');
            $table->timestamps();
        });
        Schema::create('commercial_payment_checkouts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id')->index();
            $table->uuid('purchase_id')->nullable()->unique();
            $table->uuid('subscription_id')->nullable();
            $table->unsignedBigInteger('subscription_revision')->nullable();
            $table->uuid('previous_agreement_id')->nullable();
            $table->string('provider', 10);
            $table->string('environment', 10);
            $table->string('kind', 20);
            $table->string('status', 20);
            $table->string('remote_id', 180)->nullable();
            $table->text('approval_url')->nullable();
            $table->char('currency', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedInteger('credits');
            $table->json('consent');
            $table->dateTime('expires_at');
            $table->dateTime('started_at')->nullable();
            $table->dateTime('checked_at')->nullable();
            $table->string('review_reason', 100)->nullable();
            $table->timestamps();
            $table->unique(['provider', 'environment', 'remote_id'], 'commercial_checkout_remote');
            $table->index(['status', 'checked_at']);
        });
        Schema::create('commercial_payment_attempts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('purchase_id');
            $table->uuid('user_id')->index();
            $table->uuid('agreement_id');
            $table->string('provider', 10);
            $table->string('environment', 10);
            $table->unsignedTinyInteger('number');
            $table->string('status', 20);
            $table->string('remote_id', 180)->nullable();
            $table->dateTime('first_failed_at')->nullable();
            $table->dateTime('next_attempt_at')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('checked_at')->nullable();
            $table->string('review_reason', 100)->nullable();
            $table->timestamps();
            $table->unique(['purchase_id', 'number']);
            $table->index(['status', 'next_attempt_at']);
        });
        Schema::create('commercial_payment_webhooks', function (Blueprint $table): void {
            $table->char('id', 64)->primary();
            $table->string('provider', 10);
            $table->string('environment', 10);
            $table->string('event_id', 180);
            $table->char('payload_hash', 64);
            $table->timestamp('received_at');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Payment and authorization evidence must be retained. Use a forward migration.');
    }
};
