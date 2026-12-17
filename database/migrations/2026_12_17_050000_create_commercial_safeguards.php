<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_notice_preferences', function (Blueprint $t) {
            $t->uuid('user_id')->primary();
            $t->boolean('grants')->default(false);
            $t->boolean('compensation')->default(false);
            $t->boolean('monthly')->default(false);
            $t->boolean('marketing')->default(false);
            $t->dateTime('updated_at');
        });
        Schema::create('commercial_acceptances', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->index();
            $t->uuid('checkout_id')->nullable();
            $t->string('document', 40);
            $t->string('version', 40);
            $t->char('digest', 64);
            $t->text('body');
            $t->string('ip', 45)->nullable();
            $t->text('user_agent');
            $t->string('channel');
            $t->string('language');
            $t->dateTime('accepted_at');
        });
        Schema::create('commercial_closures', function (Blueprint $t) {
            $t->uuid('user_id')->primary();
            $t->dateTime('closed_at');
            $t->dateTime('purge_after')->nullable()->index();
            $t->dateTime('purged_at')->nullable();
        });
        Schema::create('commercial_availability', function (Blueprint $t) {
            $t->uuid('market_id');
            $t->string('period', 20);
            $t->dateTime('minute');
            $t->boolean('available');
            $t->primary(['market_id', 'minute']);
            $t->index('minute');
        });
        Schema::create('commercial_term_reviews', function (Blueprint $t) {
            $t->uuid('term_id')->primary();
            $t->string('result');
            $t->dateTime('reviewed_at');
        });
        foreach (['commercial_events', 'commercial_acceptances', 'commercial_term_reviews'] as $table) {
            foreach (['UPDATE', 'DELETE'] as $action) {
                $name = 'com8_'.$table.'_'.strtolower($action);
                $guard = DB::getDriverName() === 'sqlite'
                    ? "BEGIN SELECT RAISE(ABORT, 'Commercial evidence is immutable.'); END"
                    : "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Commercial evidence is immutable.'";
                DB::unprepared("CREATE TRIGGER $name BEFORE $action ON $table $guard");
            }
        }
    }

    public function down(): void
    {
        if (DB::table('commercial_acceptances')->exists() || DB::table('commercial_closures')->exists() || DB::table('commercial_term_reviews')->exists()) {
            throw new RuntimeException('Cannot remove retained commercial evidence.');
        }
        foreach (['update', 'delete'] as $action) {
            DB::unprepared("DROP TRIGGER IF EXISTS com8_commercial_events_$action");
        }
        foreach (['notice_preferences', 'term_reviews', 'availability', 'closures', 'acceptances'] as $table) {
            Schema::dropIfExists('commercial_'.$table);
        }
    }
};
