<?php

use App\Domain\Operations\ServerOptions;
use App\Domain\Operations\TrustedProxyConfiguration;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $values = app()->runningUnitTests() ? [] : ServerOptions::legacy();
        [$config] = ServerOptions::resolve($values);
        if (app()->isProduction()) {
            TrustedProxyConfiguration::assertSafeForProduction($config['operations']['reverse_proxy_enabled'], $config['operations']['trusted_proxies']);
        }
        $sealed = ServerOptions::seal($values);
        if (! Schema::hasColumn('platform_settings', 'server_options')) {
            Schema::table('platform_settings', function (Blueprint $table): void {
                $table->longText('server_options')->nullable();
            });
        }
        DB::table('platform_settings')->where('id', 1)->whereNull('server_options')->update([
            'server_options' => $sealed,
            'revision' => DB::raw('revision + 1'),
        ]);
    }

    public function down(): void
    {
        Schema::table('platform_settings', function (Blueprint $table): void {
            $table->dropColumn('server_options');
        });
    }
};
