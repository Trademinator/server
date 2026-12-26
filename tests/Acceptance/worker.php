<?php

use App\Domain\Commercial\MarketHours;
use App\Models\User;
use App\Notifications\CommercialNotice;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

require __DIR__.'/common.php';
require __DIR__.'/../Support/FinanceFixtures.php';
require __DIR__.'/RenewFixture.php';
$root = workspace();
[, $mode,$timestamp] = $argv;
bootAcceptance('S5');
// Platform settings load during boot. Restore the disposable queue's short crash lease.
config(['queue.connections.database.retry_after' => 2]);
Carbon::setTestNow(Carbon::createFromTimestampUTC((int) $timestamp));
if ($mode === 'mail-queue') {
    $user = User::firstOrFail();
    CommercialNotice::sendSafely($user, 'Test notice', 'F5 isolated mail', true, 'mail:'.$user->getKey().':f5');
    exit;
}
if ($mode === 'mail-fail') {
    Event::listen(MessageSending::class, function () {
        throw new RuntimeException('Simulated transport failure');
    });
} elseif ($mode !== 'mail-resume') {
    Notification::fake();
}
if (in_array($mode, ['left', 'right'], true)) {
    $user = User::firstOrFail();
    touch($root.'/'.$mode);
    $until = microtime(true) + 10;
    while (! is_file($root.'/go') && microtime(true) < $until) {
        usleep(10000);
    }
    verify(is_file($root.'/go'), 'Race barrier');
    echo app(MarketHours::class)->scheduledRenew($user);
    exit;
}
$purchase = DB::table('commercial_credit_purchases')->firstOrFail();
financeFixture($purchase, 'stripe');
if ($mode === 'finance-crash') {
    DB::listen(function ($event) {
        if (preg_match('/^insert into .commercial_money_states./i', $event->sql)) {
            DB::afterCommit(static function () {
                exit(74);
            });
        }
    });
}
$status = Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'commercial', '--once' => true, '--tries' => 3, '--sleep' => 0, '--timeout' => 30]);
if ($mode === 'mail-resume') {
    verify(app('mailer')->getSymfonyTransport()->messages()->count() === 1, 'Captured mail count');
}
exit($status);
