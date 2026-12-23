<?php

use App\Domain\Commercial\ClientPresence;
use App\Domain\Commercial\CommercialMonitor;
use App\Domain\Commercial\Emergency;
use App\Jobs\ReconcileCommercialFinance;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require __DIR__.'/RenewFixture.php';
$user = financeUser();
$purchase = financePurchase($user);
$sub = pinMarket($user);
$hours->claim($user, $sub->getKey(), $instance);
$start = now()->toImmutable();
$redis->stop(1);
verify($hours->snapshot($user, $instance)['markets'][0]['paid'], 'Durable paid time');
$redis = startRedis();
app('redis')->purge('cache');
app('redis')->purge('default');
Emergency::store()->put('recovered', 1, 30);
verify((int) Emergency::store()->get('recovered') === 1 && $hours->renew($user) === 0, 'Redis restart');
$result['checks'] = ['G1', 'G2'];
Carbon::setTestNow($start->addMinutes(50));
app(ClientPresence::class)->touch($user, $instance);
Carbon::setTestNow($start->addHour());
$worker = fn ($mode) => child([__DIR__.'/worker.php', $mode, now()->timestamp], 60);
$left = $worker('left');
$right = $worker('right');
try {
    $left->start();
    $right->start();
    $until = microtime(true) + 15;
    while ((! is_file($root.'/left') || ! is_file($root.'/right')) && microtime(true) < $until) {
        usleep(10000);
    }
    verify(is_file($root.'/left') && is_file($root.'/right'), 'Simultaneous renewers');
    touch($root.'/go');
    verify($left->wait() === 0 && $right->wait() === 0 && in_array($left->getOutput().$right->getOutput(), ['01', '10'], true), 'Double renewal');
} finally {
    $left->stop(1);
    $right->stop(1);
}
verify($ledger->balance($user) === 748, 'Race balance');
$result['checks'][] = 'B11';
Carbon::setTestNow($start->addMinutes(110));
app(ClientPresence::class)->touch($user, $instance);
Carbon::setTestNow($start->addHours(2));
$jobs = DB::table('jobs')->where('queue', 'commercial');
verify($jobs->count() === 0, 'Unexpected queued work');
foreach (['renew-crash' => 73, 'finance-crash' => 74] as $mode => $code) {
    if ($code === 73) {
        RenewFixture::dispatch()->onQueue('commercial');
    } else {
        ReconcileCommercialFinance::dispatch('purchase', $purchase->id);
    }
    $process = $worker($mode);
    $rc = $process->run();
    verify($rc === $code && $jobs->value('attempts') === 1, 'Worker interruption '.$mode.' exit '.$rc);
    verify($ledger->balance($user) === 747 && ($code === 73 || DB::table('commercial_money_states')->count() === 1), 'Commit before termination');
    Carbon::setTestNow(now()->addSeconds(4));
    verify($worker('resume')->run() === 0 && ! $jobs->exists() && DB::table('failed_jobs')->count() === 0, 'Worker redelivery');
    verify($ledger->balance($user) === 747 && DB::table('commercial_market_terms')->count() === 3, 'Duplicate after restart');
}
verify(DB::table('commercial_money_observations')->count() === 1, 'Duplicate capture evidence');
$delivery = DB::table('commercial_monitor')->where('name', 'mail:'.$user->getKey().':f5');
verify($worker('mail-queue')->run() === 0 && $delivery->value('value') === 'queued', 'Notice queue');
verify($worker('mail-fail')->run() === 0 && $jobs->value('attempts') === 1 && $jobs->value('available_at') === now()->timestamp + 60, 'Notice retry backoff');
Carbon::setTestNow(now()->addMinute());
verify($worker('mail-resume')->run() === 0 && ! $jobs->exists() && $delivery->value('value') === 'sent', 'Notice recovery');
$result['checks'][] = 'F8';
for ($i = 0; $i < 60; $i++) {
    DB::table('commercial_availability')->insert(['market_id' => $sub->market_id, 'period' => '1h', 'minute' => $start->addMinutes($i), 'available' => false]);
}
DB::table('commercial_availability')->insert(['market_id' => $sub->market_id, 'period' => '1h', 'minute' => $start->addHour(), 'available' => true]);
foreach ([1, 2] as $_) {
    app(CommercialMonitor::class)->run($user, 'payments');
}
verify(DB::table('commercial_credit_lots')->where('origin', 'compensation')->count() === 1, 'Compensation replay');
$result['checks'] = array_merge($result['checks'], ['G4', 'G6', 'G7', 'G13', 'G14']);
$result['ledger'] = reconcileJourney($user, 751, 3);
