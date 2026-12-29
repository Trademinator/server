<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Ramsey\Uuid\Uuid;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intelligence_outcome_heads', function (Blueprint $table) {
            $table->char('market_key', 64)->primary();
            $table->uuid('outcome_id')->unique();
            // Immutable training package containing this fit and its feature history.
            $table->uuid('model_id');
            $table->foreign('model_id')->references('model_id')->on('intelligence_models')->restrictOnDelete();
            $table->timestamp('updated_at');
        });

        DB::table('intelligence_heads as h')->join('intelligence_models as m', 'm.model_id', '=', 'h.model_id')
            ->where('m.report->outcome->status', 'ready')->select('h.*')
            ->chunkById(100, function ($heads) {
                DB::table('intelligence_outcome_heads')->insert($heads->map(fn ($head) => [
                    'market_key' => $head->market_key, 'model_id' => $head->model_id,
                    'outcome_id' => Uuid::uuid5(Uuid::NAMESPACE_URL, 'trademinator:outcome:'.$head->model_id)->toString(),
                    'updated_at' => $head->updated_at,
                ])->all());
            }, 'h.market_key', 'market_key');
    }

    public function down(): void
    {
        Schema::dropIfExists('intelligence_outcome_heads');
    }
};
