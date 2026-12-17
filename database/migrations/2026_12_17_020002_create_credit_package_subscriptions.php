<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commercial_settings', function (Blueprint $table): void {
            $table->unsignedSmallInteger('recurring_discount_bps')->default(800);
            $table->unsignedSmallInteger('paused_price_days')->default(7);
        });
        Schema::table('commercial_currencies', function (Blueprint $table): void {
            $table->json('billing_countries')->nullable();
        });
        Schema::create('commercial_credit_packages', function (Blueprint $table): void {
            $table->string('slug', 32)->primary();
            $table->unsignedInteger('credits');
            $table->unsignedInteger('current_version');
            $table->json('translations');
            $table->boolean('purchasable')->default(false);
            $table->unsignedSmallInteger('sort_order');
            $table->timestamps();
        });
        Schema::create('commercial_credit_prices', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('package_slug', 32);
            $table->foreign('package_slug')->references('slug')->on('commercial_credit_packages')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->json('prices');
            $table->boolean('grandfather_existing');
            $table->timestamp('created_at');
            $table->unique(['package_slug', 'version']);
        });
        Schema::create('commercial_billing_profiles', function (Blueprint $table): void {
            $table->uuid('user_id')->primary();
            $table->foreign('user_id')->references('user_id')->on('users')->cascadeOnDelete();
            $table->char('country', 2);
            $table->string('verification_source', 30);
            $table->string('verification_reference', 180);
            $table->timestamp('verified_at');
        });
        Schema::create('commercial_recurring_subscriptions', function (Blueprint $table): void {
            $table->uuid('user_id')->primary();
            $table->foreign('user_id')->references('user_id')->on('users')->cascadeOnDelete();
            $table->uuid('id')->unique();
            $table->string('status', 20);
            $table->unsignedBigInteger('revision')->default(1);
            $table->foreignUuid('price_id')->constrained('commercial_credit_prices')->restrictOnDelete();
            $table->char('currency', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedTinyInteger('anniversary_day')->nullable();
            $table->dateTime('anniversary_at')->nullable();
            $table->dateTime('next_renewal_at')->nullable()->index();
            $table->dateTime('paused_at')->nullable();
            $table->dateTime('price_retained_until')->nullable();
            $table->json('scheduled_change')->nullable();
            $table->timestamps();
        });
        Schema::create('commercial_credit_purchases', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id')->index();
            $table->uuid('subscription_id')->nullable();
            $table->unsignedBigInteger('subscription_revision')->nullable();
            $table->foreignUuid('price_id')->constrained('commercial_credit_prices')->restrictOnDelete();
            $table->unsignedInteger('credits');
            $table->char('currency', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->string('kind', 20);
            $table->string('status', 20)->default('pending');
            $table->dateTime('scheduled_for');
            $table->dateTime('expires_at');
            $table->json('receipt')->nullable();
            $table->char('payment_hash', 64)->nullable()->unique();
            $table->uuid('credit_entry_id')->nullable();
            $table->timestamps();
            $table->index(['subscription_id', 'status']);
        });

        DB::transaction(function (): void {
            $now = now('UTC');
            DB::table('commercial_currencies')->updateOrInsert(['code' => 'USD'], ['enabled' => true, 'billing_countries' => '[]']);
            DB::table('commercial_currencies')->updateOrInsert(['code' => 'CAD'], ['enabled' => true, 'billing_countries' => '["CA"]']);
            $packages = ['starter' => [750, '10.00', '9.20'], 'basic' => [3750, '50.00', '46.00'],
                'advanced' => [7500, '100.00', '92.00'], 'professional' => [18750, '250.00', '230.00'],
                'business' => [37500, '500.00', '460.00'], 'enterprise' => [75000, '1000.00', '920.00']];
            $order = 0;
            foreach ($packages as $slug => [$credits, $once, $recurring]) {
                DB::table('commercial_credit_packages')->insert([
                    'slug' => $slug, 'credits' => $credits, 'current_version' => 1, 'purchasable' => false,
                    'sort_order' => ++$order, 'created_at' => $now, 'updated_at' => $now,
                    'translations' => json_encode(['en' => ['name' => ucfirst($slug), 'description' => number_format($credits).' credits.',
                        'features' => ['Nonexpiring credits', 'One credit per active market hour', 'Paper and live operation']]], JSON_THROW_ON_ERROR),
                ]);
                DB::table('commercial_credit_prices')->insert([
                    'id' => (string) Str::uuid7(), 'package_slug' => $slug, 'version' => 1,
                    'prices' => json_encode(['USD' => ['one_time' => $once, 'recurring' => $recurring]], JSON_THROW_ON_ERROR),
                    'grandfather_existing' => true, 'created_at' => $now,
                ]);
            }
            $revision = (int) DB::table('commercial_settings')->where('id', 1)->value('revision') + 1;
            DB::table('commercial_settings')->where('id', 1)->update(['revision' => $revision, 'updated_at' => $now]);
            DB::table('commercial_audit')->insert(['revision' => $revision, 'actor_id' => null,
                'action' => 'credit_packages.initialized', 'created_at' => $now,
                'details' => json_encode(['packages' => $packages, 'prices' => 'USD reference prices; owner must enable purchases. CAD requires independent prices.'], JSON_THROW_ON_ERROR)]);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve price revisions, subscription state and purchase evidence. Use a forward migration.');
    }
};
