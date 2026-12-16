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
        Schema::create('commercial_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('revision');
            $table->string('mode', 20);
            $table->char('default_currency', 3);
            $table->boolean('tax_inclusive');
            $table->unsignedSmallInteger('confirmation_days');
            $table->unsignedSmallInteger('grace_days');
            $table->unsignedSmallInteger('recovery_days');
            $table->unsignedSmallInteger('transition_days');
            $table->boolean('grandfather_existing');
            $table->boolean('promotion_stacking');
            $table->boolean('public_api_enabled');
            $table->timestamp('updated_at');
        });
        Schema::create('commercial_currencies', function (Blueprint $table): void {
            $table->char('code', 3)->primary();
            $table->boolean('enabled');
        });
        Schema::create('commercial_plans', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('slug', 80)->unique();
            $table->json('translations');
            $table->string('status', 20);
            $table->boolean('is_public');
            $table->boolean('purchasable');
            $table->unsignedSmallInteger('sort_order');
            $table->unsignedInteger('current_version');
            $table->timestamps();
        });
        Schema::create('commercial_plan_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('plan_id')->constrained('commercial_plans')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->unsignedInteger('market_slots');
            $table->unsignedInteger('monthly_onboardings');
            $table->boolean('paper_trading');
            $table->boolean('live_trading');
            $table->json('prices');
            $table->boolean('grandfather_existing');
            $table->timestamp('created_at');
            $table->unique(['plan_id', 'version']);
        });
        Schema::create('commercial_audit', function (Blueprint $table): void {
            $table->unsignedBigInteger('revision')->primary();
            $table->uuid('actor_id')->nullable();
            $table->string('action', 80);
            $table->json('details');
            $table->timestamp('created_at');
        });

        DB::transaction(function (): void {
            $now = now();
            $settings = ['mode' => 'development', 'default_currency' => 'USD', 'tax_inclusive' => false,
                'confirmation_days' => 7, 'grace_days' => 0, 'recovery_days' => 30, 'transition_days' => 30,
                'grandfather_existing' => true, 'promotion_stacking' => false, 'public_api_enabled' => true];
            DB::table('commercial_settings')->insert(['id' => 1, 'revision' => 1, 'updated_at' => $now, ...$settings]);
            DB::table('commercial_currencies')->insert(['code' => 'USD', 'enabled' => true]);

            $plans = [
                ['Free', 1, '0.00', '0.00'], ['Solo', 1, '4.99', '54.89'], ['Basic', 3, '14.97', '164.67'],
                ['Starter', 5, '24.95', '274.45'], ['Standard', 10, '49.90', '548.90'],
                ['Professional', 25, '124.75', '1372.25'], ['Advanced', 50, '249.50', '2744.50'],
                ['Enterprise', 100, '499.00', '5489.00'],
            ];
            foreach ($plans as $order => [$name,$slots,$monthly,$annual]) {
                $id = (string) Str::uuid7();
                $paid = $name !== 'Free';
                $translations = [
                    'en' => ['name' => $name, 'description' => $slots === 1 ? 'Follow one market.' : "Follow up to {$slots} markets.",
                        'features' => ['Real-time intelligence', 'Paper trading', $paid ? 'Live trading API eligibility' : 'Ready markets only']],
                    'fr' => ['name' => $paid ? $name : 'Gratuit', 'description' => $slots === 1 ? 'Suivez un marché.' : "Suivez jusqu’à {$slots} marchés.",
                        'features' => ['Intelligence en temps réel', 'Simulation de transactions', $paid ? 'Accès possible à l’API de négociation réelle' : 'Marchés prêts uniquement']],
                    'es' => ['name' => $paid ? $name : 'Gratis', 'description' => $slots === 1 ? 'Sigue un mercado.' : "Sigue hasta {$slots} mercados.",
                        'features' => ['Inteligencia en tiempo real', 'Operaciones simuladas', $paid ? 'Acceso a la API de operaciones reales sujeto a autorización' : 'Solo mercados listos']],
                ];
                DB::table('commercial_plans')->insert([
                    'id' => $id, 'slug' => strtolower($name), 'translations' => json_encode($translations, JSON_THROW_ON_ERROR),
                    'status' => 'active', 'is_public' => true, 'purchasable' => $paid, 'sort_order' => $order + 1,
                    'current_version' => 1, 'created_at' => $now, 'updated_at' => $now,
                ]);
                DB::table('commercial_plan_versions')->insert([
                    'id' => (string) Str::uuid7(), 'plan_id' => $id, 'version' => 1,
                    'market_slots' => $slots, 'monthly_onboardings' => $paid ? $slots : 0,
                    'paper_trading' => true, 'live_trading' => $paid,
                    'prices' => json_encode(['USD' => compact('monthly', 'annual')], JSON_THROW_ON_ERROR),
                    'grandfather_existing' => true, 'created_at' => $now,
                ]);
            }
            DB::table('commercial_audit')->insert(['revision' => 1, 'actor_id' => null, 'action' => 'catalog.initialized',
                'details' => json_encode(['settings' => $settings, 'plans' => $plans], JSON_THROW_ON_ERROR), 'created_at' => $now]);
        });
    }

    public function down(): void
    {
        if (DB::table('commercial_settings')->where('revision', '>', 1)->exists()) {
            throw new RuntimeException('Preserve commercial revisions and audit data. Use a forward migration.');
        }
        Schema::dropIfExists('commercial_audit');
        Schema::dropIfExists('commercial_plan_versions');
        Schema::dropIfExists('commercial_plans');
        Schema::dropIfExists('commercial_currencies');
        Schema::dropIfExists('commercial_settings');
    }
};
