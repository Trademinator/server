<?php

use App\Console\Commands\ImportKrakenHistory;
use App\Domain\Commercial\AccountClosure;
use App\Domain\Commercial\CommercialHealth;
use App\Domain\Commercial\CommercialMonitor;
use App\Domain\Commercial\CreditLedger;
use App\Domain\Commercial\PaidAvailability;
use App\Domain\Intelligence\WeeklyTournament;
use App\Domain\Operations\PlatformNode;
use App\Jobs\TrainMarketIntelligence;
use App\Models\User;
use App\Notifications\CommercialNotice;
use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('trademinator:commercial-monitor', function (CommercialMonitor $monitor) {
    $monitor->schedule();
})->purpose('Run health checks and queue due commercial audits');

Artisan::command('trademinator:commercial-availability', function (PaidAvailability $availability) {
    $availability->sample();
    $availability->reconcile();
    CommercialHealth::beat('availability');
})->purpose('Sample Action intelligence availability and review completed paid hours');

Artisan::command('trademinator:commercial-purge', function (AccountClosure $closure) {
    $closure->purge();
})->purpose('Remove credentials and anonymize closed accounts due for deletion');

Artisan::command('trademinator:commercial-monthly', function (CreditLedger $ledger) {
    User::whereNull('suspended_at')->whereNotNull('email_verified_at')
        ->whereIn('user_id', DB::table('commercial_notice_preferences')->where('monthly', true)->select('user_id'))
        ->chunkById(100, function ($users) use ($ledger) {
            foreach ($users as $user) {
                CommercialNotice::sendSafely($user, 'Monthly credit balance', 'Your current credit balance is '.$ledger->balance($user).'.');
            }
        }, 'user_id');
})->purpose('Send monthly credit balances to opted-in users');

// Laravel schedule:run creates fresh PHP CLI processes for command() events.
// Explicitly add the same 512M limit to each spawned Artisan process; PHP -d
// options passed to the scheduler itself are not inherited across exec().
$localArtisan = static fn (string $command) => Schedule::exec(sprintf(
    '%s -d memory_limit=512M %s %s',
    ConsoleApplication::phpBinary(),
    ConsoleApplication::artisanBinary(),
    $command,
));

// Every node has its own installed source and runtime metadata file. The command
// uses a local file lock and a shared cache lock around database synchronization.
$localArtisan('trademinator:refresh-exchanges')->hourlyAt(20)->when(fn () => (now()->isTuesday() && now()->hour === 3) || @filemtime(base_path('vendor/composer/installed.php')) > @filemtime(storage_path('framework/ccxt-refresh.ok')));

$node = app(PlatformNode::class);
if (! $node->has('scheduler')) {
    return;
}

$scheduleArtisan = static function (string $command) use ($node, $localArtisan) {
    if ($node->distributed()) {
        $command = match ($command) {
            'trademinator:archive-eligible-tickers' => 'trademinator:dispatch-maintenance archive',
            'trademinator:kraken-history' => 'trademinator:dispatch-maintenance kraken',
            'trademinator:backfill-ohlcv --audit' => 'trademinator:dispatch-maintenance audit',
            default => $command,
        };
    }
    $event = $localArtisan($command);
    if ($node->distributed()) {
        // Independent of absolute PHP, Artisan and checkout paths.
        $event->createMutexNameUsing('framework/schedule-m8-'.sha1($command));
    }

    return $event;
};

$scheduleArtisan('trademinator:commercial-monitor')->everyMinute()->onOneServer()->withoutOverlapping(5)->runInBackground();

$scheduleArtisan('trademinator:commercial-payments')
    ->everyMinute()->onOneServer()->withoutOverlapping(10)->runInBackground();

$scheduleArtisan('trademinator:commercial-renew-hours')
    ->everyMinute()->onOneServer()->withoutOverlapping(10)->runInBackground();

$scheduleArtisan('trademinator:commercial-reconcile --scheduled')
    ->everyTenMinutes()->onOneServer()->withoutOverlapping(10)->runInBackground();

// Dispatch fresh-candle shadow wakeups early; the work stays on the tournament queue.
$scheduleArtisan('trademinator:fair-shadow capture')
    ->everyMinute()->onOneServer()->withoutOverlapping(5);

// Every application node may run schedule:run. The shared cache elects one;
// the feed table's atomic claim also protects against duplicate dispatches.
$scheduleArtisan('trademinator:dispatch-market-feeds')
    ->everyMinute()->onOneServer()->withoutOverlapping(5);

$scheduleArtisan('trademinator:kraken-history')
    ->hourlyAt(15)->when(fn () => (now()->isMonday() && now()->hour === 2) || ImportKrakenHistory::selectionChanged())->onOneServer()->withoutOverlapping(1440)->runInBackground();

$scheduleArtisan('trademinator:backfill-ohlcv --scheduled')
    ->everyFiveMinutes()->onOneServer()->withoutOverlapping(5);

$scheduleArtisan('trademinator:backfill-ohlcv --audit')
    ->everySixHours(11)->onOneServer()->withoutOverlapping(350)->runInBackground();

// Due, outdated and pending selections are reevaluated in small shared-market batches.
// The current selected period remains live until a replacement fully qualifies.
$scheduleArtisan('trademinator:evaluate-candle-period --outdated-only')
    ->hourlyAt(23)->onOneServer()->withoutOverlapping(15);

$scheduleArtisan('trademinator:collect-market-context')
    ->hourly()->onOneServer()->withoutOverlapping(60);

$scheduleArtisan('trademinator:scheduled-events collect')->hourlyAt(17)->onOneServer()->withoutOverlapping(10)->runInBackground();
$scheduleArtisan('trademinator:scheduled-events study')->everyMinute()->onOneServer()->withoutOverlapping(5)->runInBackground();
$scheduleArtisan('trademinator:event-history dispatch')->everyMinute()->onOneServer()->withoutOverlapping(5)->runInBackground();
$scheduleArtisan('trademinator:event-history plan')->hourlyAt(39)->onOneServer()->withoutOverlapping(45)->runInBackground();
$scheduleArtisan('trademinator:event-history seed')->weeklyOn(1, '03:23')->onOneServer()->withoutOverlapping(45)->runInBackground();
if (config('scheduled.chains')) {
    $scheduleArtisan('trademinator:scheduled-events blocks')->everyFiveMinutes()->onOneServer()->withoutOverlapping(5)->runInBackground();
}

// GDELT publishes a new GKG batch roughly every 15 minutes. Poll every
// fifteen minutes; the collector downloads a ZIP only when lastupdate.txt changes.
if (config('news.mode') === 'off') {
    $scheduleArtisan('trademinator:collect-market-events')
        ->cron('3,18,33,48 * * * *')->onOneServer()->withoutOverlapping(15)->runInBackground();
} else {
    $scheduleArtisan('trademinator:news-sources discover')->weeklyOn(1, '02:35')->onOneServer()->withoutOverlapping(60)->runInBackground();
    $scheduleArtisan('trademinator:news-collect live')->everyMinute()->onOneServer()->withoutOverlapping(5)->runInBackground();
    $scheduleArtisan('trademinator:news-pertinence train')->dailyAt('03:15')->onOneServer()->withoutOverlapping(90)->runInBackground();
    $scheduleArtisan('trademinator:news-eligibility analyze')->everyMinute()->onOneServer()->withoutOverlapping(5)->runInBackground();
    $scheduleArtisan('trademinator:news-outcomes acquire')->everyMinute()->onOneServer()->withoutOverlapping(5)->runInBackground();
    $scheduleArtisan('trademinator:news-outcomes verify')->hourlyAt(44)->onOneServer()->withoutOverlapping(10)->runInBackground();
    if (in_array(config('news.mode'), ['shadow', 'paper', 'live'], true)) {
        $scheduleArtisan('trademinator:news-training dispatch')->everyFiveMinutes()->onOneServer()->withoutOverlapping(30)->runInBackground();
        $scheduleArtisan('trademinator:news-training capture')->everyMinute()->onOneServer()->withoutOverlapping(10)->runInBackground();
    }
}

if (config('news.baseline') || config('news.mode') !== 'off') {
    $scheduleArtisan('trademinator:news-baseline')->everyMinute()->onOneServer()->withoutOverlapping(5)->runInBackground();
    $scheduleArtisan('trademinator:news-readiness --snapshot')->everyFifteenMinutes()->onOneServer()->withoutOverlapping(15)->runInBackground();
}

// Reconcile missing feature requests; live candle collection also requests updates.
$scheduleArtisan('trademinator:dispatch-market-features')
    ->cron('2,17,32,47 * * * *')->onOneServer()->withoutOverlapping(5);

$scheduleArtisan('trademinator:dispatch-market-signals')
    ->cron('4,19,34,49 * * * *')->onOneServer()->withoutOverlapping(5);

$scheduleArtisan('trademinator:refresh-market-discovery')
    ->hourlyAt(10)->onOneServer()->withoutOverlapping(15)->runInBackground();

// Refresh the current policy after the Saturday switch and before new comparisons.
$scheduleArtisan('trademinator:dispatch-market-intelligence')
    ->cron(TrainMarketIntelligence::CRON)->timezone(WeeklyTournament::ZONE)->onOneServer()->withoutOverlapping(10);

$scheduleArtisan('trademinator:dispatch-market-intelligence --expired')
    ->everySixHours(37)->onOneServer()->withoutOverlapping(10);

// Refit empirical cross-exchange evidence and its downstream model together.
$scheduleArtisan('trademinator:dispatch-lead-lag')
    ->weeklyOn(3, '03:45')->onOneServer()->withoutOverlapping(10);

$scheduleArtisan('trademinator:prune-access-statistics')
    ->weeklyOn(2, '02:40')->onOneServer()->withoutOverlapping(60);

// M4.3 exports and independently verifies complete old months. It never
// deletes hot rows; archive pruning remains deliberately disabled.
$scheduleArtisan('trademinator:archive-eligible-tickers')
    ->weeklyOn(4, '04:10')->onOneServer()->withoutOverlapping(120)->runInBackground();

// Prune expired multipart export/import staging files and metadata, never permanent archives.
$scheduleArtisan('trademinator:prune-portable-archives')
    ->dailyAt('04:40')->onOneServer()->withoutOverlapping(60)->runInBackground();

// The coordinator advances evidence all week. Activation and new cycles use the Toronto Saturday window.
$scheduleArtisan('trademinator:tournament-weekly')
    ->everyFiveMinutes()->when(fn () => WeeklyTournament::switchWindow() || now()->minute % 15 === 0)->onOneServer()->withoutOverlapping(20)->runInBackground();

// Replenish distributed evaluation steps for manual and weekly runs.
$scheduleArtisan('trademinator:tournament-work')
    ->everyMinute()->when(fn () => now()->minute % 5 === 0 ||
        DB::table('tournament_distributed_runs')->whereNotNull('active_market_key')->exists())->onOneServer()->withoutOverlapping(5);

$scheduleArtisan('trademinator:fair-shadow score')
    ->everyThirtyMinutes()->onOneServer()->withoutOverlapping(15);
$scheduleArtisan('trademinator:fair-shadow labels')
    ->cron('7,37 * * * *')->onOneServer()->withoutOverlapping(15);

// Legacy shadow research remains separate from weekly qualification.
// Jobs run on separate tournament workers via the scheduler's asynchronous connection.
$scheduleArtisan('trademinator:shadow publish')
    ->dailyAt('05:15')->onOneServer()->withoutOverlapping(30);

$scheduleArtisan('trademinator:shadow predict')
    ->everyFiveMinutes()->onOneServer()->withoutOverlapping(5);
$scheduleArtisan('trademinator:shadow score')
    ->hourly()->onOneServer()->withoutOverlapping(20);

$scheduleArtisan('trademinator:commercial-finance')->everySixHours(43)->onOneServer()->withoutOverlapping(30);
$scheduleArtisan('trademinator:commercial-finance --full')->dailyAt('03:15')->timezone('UTC')->onOneServer()->withoutOverlapping(60);

$scheduleArtisan('trademinator:commercial-availability')->everyMinute()->onOneServer()->withoutOverlapping(5)->runInBackground();

$scheduleArtisan('trademinator:commercial-purge')->dailyAt('04:00')->timezone('UTC')->onOneServer()->withoutOverlapping(30);

$scheduleArtisan('trademinator:commercial-monthly')->monthlyOn(1, '08:00')->timezone('UTC')->onOneServer()->withoutOverlapping(60);
