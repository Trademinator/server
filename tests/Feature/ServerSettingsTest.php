<?php

use App\Domain\Operations\PlatformRegistry;
use App\Domain\Operations\ServerOptionEditor;
use App\Domain\Operations\ServerOptionRules;
use App\Domain\Operations\ServerOptions;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function serverSettingsOwner(): User
{
    $user = User::factory()->create();
    config(['operations.owner_uuid' => $user->user_id]);
    DB::table('platform_settings')->where('id', 1)->update(['server_options' => ServerOptions::seal(['OWNER_UUID' => $user->user_id])]);

    return $user;
}

function serverSettingsInput(string $key, mixed $value, string $operation = 'save'): array
{
    return ['revision' => DB::table('platform_settings')->value('revision'), 'key' => $key, 'value' => $value, 'operation' => $operation];
}

it('projects every Server default through its original config without changing Laravel', function () {
    [$config, $fields] = ServerOptions::resolve([]);
    $defaults = array_merge(...array_values($fields));
    expect($defaults)->toHaveCount(111)->not->toHaveKeys(['APP_KEY', 'DB_PASSWORD', 'QUEUE_CONNECTION', 'MAIL_MAILER', 'INTELLIGENCE_JOB_TIMEOUT'])
        ->and($config['intelligence']['max_signal_age_periods'])->toBe(2)
        ->and($config['intelligence']['max_signal_age_seconds'])->toBe(86400);
    foreach ($defaults as $key => $default) {
        if ($bounds = ServerOptionRules::bounds($key, $default)) {
            expect($default)->toBeGreaterThanOrEqual($bounds[0])->toBeLessThanOrEqual($bounds[1]);
        }
    }
    $appKey = config('app.key');
    ServerOptions::apply(ServerOptions::seal(['APP_KEY' => 'bad', 'INTELLIGENCE_MAX_SIGNAL_AGE_PERIODS' => '60',
        'INTELLIGENCE_MAX_SIGNAL_AGE_SECONDS' => '2678400', 'SCHEDULED_ETH_RPC' => false,
        'CANDLE_PERIOD_EVALUATION_DAYS' => '120', 'ARCHIVE_PORTABLE_LINE_MAX_KB' => '2048',
        'TRUSTED_PROXIES' => '10.0.0.1, 10.0.0.2', 'NEWS_DOWNLOADS' => true]));
    expect(config('app.key'))->toBe($appKey)
        ->and(config('intelligence.max_signal_age_periods'))->toBe(60)
        ->and(config('intelligence.max_signal_age_seconds'))->toBe(2678400)
        ->and(config('scheduled.chains'))->not->toHaveKey('ETH')
        ->and(config('archive.portable_line_max_bytes'))->toBe(2097152)
        ->and(config('operations.reverse_proxy_enabled'))->toBeTrue()
        ->and(config('news.downloads'))->toBeTrue();
});

it('limits reads and updates to recently confirmed verified owners', function () {
    $owner = serverSettingsOwner();
    $input = serverSettingsInput('NEWS_DOWNLOADS', 'true');
    $this->actingAs(User::factory()->create())->get('/owner/server-settings')->assertForbidden();
    $this->put('/owner/server-settings', $input)->assertForbidden();
    $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => 0])->put('/owner/server-settings', $input)->assertRedirect('/confirm-password');
    $this->withSession(['auth.password_confirmed_at' => time()])->get('/owner/server-settings')
        ->assertOk()->assertSee('INTELLIGENCE_MAX_SIGNAL_AGE_PERIODS')->assertSee('max="5"', false)->assertDontSee('DB_PASSWORD');
});

it('saves one encrypted setting, redacts audit and html, rejects stale writes and resets to default', function () {
    $this->actingAs(serverSettingsOwner())->withSession(['auth.password_confirmed_at' => time()]);
    $input = serverSettingsInput('COINGECKO_API_KEY', 'fixture_key_98765');
    $this->put('/owner/server-settings', $input)->assertRedirect()->assertSessionHasNoErrors();
    $row = DB::table('platform_settings')->first();
    expect($row->server_options)->not->toContain($input['value'])
        ->and(json_encode(DB::table('worker_policy_changes')->get()))->not->toContain($input['value']);
    app(PlatformRegistry::class)->load();
    expect(config('features.coingecko.api_key'))->toBe($input['value']);
    $this->get('/owner/server-settings')->assertOk()->assertDontSee($input['value']);
    $this->put('/owner/server-settings', $input)->assertStatus(409);
    $this->put('/owner/server-settings', serverSettingsInput('COINGECKO_API_KEY', null, 'reset'))->assertSessionHasNoErrors();
    app(PlatformRegistry::class)->load();
    expect(config('features.coingecko.api_key'))->toBeNull();
});

it('rejects malformed, out-of-range, inconsistent or privileged edits atomically', function (string $key, mixed $value) {
    $this->actingAs(serverSettingsOwner())->withSession(['auth.password_confirmed_at' => time()]);
    $before = DB::table('platform_settings')->first();
    $this->put('/owner/server-settings', serverSettingsInput($key, $value))->assertSessionHasErrors()->assertSessionMissing('_old_input');
    expect(DB::table('platform_settings')->first())->toEqual($before);
})->with([
    ['APP_KEY', 'test'], ['DB_HOST', 'invalid'], ['OWNER_UUID', (string) Str::uuid()],
    ['INTELLIGENCE_MAX_SIGNAL_AGE_PERIODS', '60'], ['INTELLIGENCE_MAX_SIGNAL_AGE_SECONDS', '2678400'],
    ['INTELLIGENCE_MAX_SIGNAL_AGE_PERIODS', '2.5'], ['INTELLIGENCE_MAX_SIGNAL_AGE_PERIODS', '2e0'],
    ['INTELLIGENCE_MAX_SIGNAL_AGE_PERIODS', '0'], ['CANDLE_PERIOD_QUALITY_THRESHOLD', '1.01'],
    ['CANDLE_PERIOD_SHORTER_REENTRY_FLAT_RATIO', '0.11'], ['GDELT_HTTP_CONNECT_TIMEOUT', '31'],
    ['INTELLIGENCE_COINGECKO_MIN_HOLDOUT', '192'], ['ARCHIVE_PORTABLE_LINE_MAX_KB', '32769'],
    ['INTELLIGENCE_ACTION_ALGORITHM', 'invalid'], ['INTELLIGENCE_SCHEMA', 'unknown'],
    ['COINGECKO_API_KEY', 'wrong password!'], ['TRUSTED_PROXIES', '*'], ['REVERSE_PROXY_ENABLED', 'true'],
    ['SCHEDULED_ETH_RPC', 'file:///etc/passwd'], ['NEWS_MODE', 'invalid'], ['ACTION_SYSLOG_IDENT', "invalid\nentry"],
    ['INTELLIGENCE_PATH', '/../bad'], ['NEWS_DOWNLOADS', 'yes'], ['CLIENT_PAPER_INITIAL_QUOTE', '0.00'],
    ['CLIENT_DEFAULT_MAX_SIGNAL_DRIFT_BPS', '0'], ['NEWS_BATCH', ['1']],
]);

it('permits boundaries, decimal quotes and valid cross-field changes', function () {
    $actor = (string) Str::uuid();
    $settings = ['OWNER_UUID' => $actor];
    foreach (['INTELLIGENCE_MAX_SIGNAL_AGE_PERIODS' => '1', 'INTELLIGENCE_MAX_SIGNAL_AGE_SECONDS' => '172800',
        'CLIENT_PAPER_INITIAL_QUOTE' => '100.000000000000000000000001', 'COINGECKO_ENABLED' => 'false',
        'TRUSTED_PROXIES' => '10.0.0.1/24, 2001:db8::1', 'REVERSE_PROXY_ENABLED' => 'true',
        'GDELT_HTTP_CONNECT_TIMEOUT' => '30', 'CANDLE_PERIOD_SHORTER_REENTRY_FLAT_RATIO' => '0.1'] as $key => $value) {
        $settings = ServerOptionEditor::change($settings, $key, $value, false, $actor, []);
    }
    expect($settings['INTELLIGENCE_MAX_SIGNAL_AGE_PERIODS'])->toBe(1)
        ->and($settings['COINGECKO_ENABLED'])->toBeFalse()
        ->and($settings['CLIENT_PAPER_INITIAL_QUOTE'])->toBe('100.000000000000000000000001');
});

it('blocks removing the last owner through a reset', function () {
    $actor = (string) Str::uuid();
    ServerOptionEditor::change(['OWNER_UUID' => $actor], 'OWNER_UUID', null, true, $actor, []);
})->throws(ValidationException::class);

it('bootstraps only a first verified owner and never replaces an existing one', function () {
    $invalid = User::factory()->unverified()->create();
    $owner = User::factory()->create();
    $this->artisan('trademinator:owner-init', ['user-uuid' => $invalid->user_id])->assertFailed();
    $this->artisan('trademinator:owner-init', ['user-uuid' => $owner->user_id])->assertSuccessful();
    $this->artisan('trademinator:owner-init', ['user-uuid' => $invalid->user_id])->assertFailed();
    app(PlatformRegistry::class)->load();
    expect($owner->isOwner())->toBeTrue();
});
