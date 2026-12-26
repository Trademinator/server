<?php

use App\Domain\Commercial\Billing\Reconciliation;
use App\Domain\Commercial\ClientPresence;
use App\Domain\Commercial\CommercialAccounts;
use App\Domain\Commercial\CommercialAudit;
use App\Domain\Commercial\CreditLedger;
use App\Domain\Commercial\Emergency;
use App\Domain\Commercial\MarketHours;
use App\Domain\Commercial\MarketReadiness;
use App\Domain\Commercial\PaidAvailability;
use App\Domain\Commercial\Payments\PaymentProcessing;
use App\Domain\Commercial\RecurringSubscriptions;
use App\Jobs\ProcessCommercialPayment;
use App\Jobs\ReconcileCommercialFinance;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require __DIR__.'/common.php';
require __DIR__.'/../Support/MarketHoursFixtures.php';
require __DIR__.'/../Support/PaymentsFixtures.php';
require __DIR__.'/../Support/FinanceFixtures.php';

function advanceHour(User $user, string $instance, int $expected): void
{
    Carbon::setTestNow(now('UTC')->addMinutes(50));
    app(ClientPresence::class)->touch($user, $instance);
    Carbon::setTestNow(now('UTC')->addMinutes(10));
    verify(app(MarketHours::class)->renew($user) === $expected, 'Hourly renewal '.now()->toDateTimeString());
}
function pinMarket(User $user): object
{
    $sub = marketHoursSubscription($user);
    app()->instance(MarketReadiness::class, Mockery::mock(MarketReadiness::class)->shouldReceive('ready')->andReturnTrue()->getMock());
    app(CommercialAccounts::class)->setFallback($user, $sub->market_id);

    return $sub;
}
function launchServer(string $scenario): array
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) explode(':', stream_socket_get_name($socket, false))[1];
    fclose($socket);
    $web = child(['-S', '127.0.0.1:'.$port, __DIR__.'/router.php']);
    $web->setEnv(['F5_SCENARIO' => $scenario]);
    $web->setTimeout(null);
    $web->start();
    for ($i = 0; $i < 150 && $web->isRunning(); $i++) {
        $socket = @fsockopen('127.0.0.1', $port);
        if ($socket) {
            fclose($socket);

            return [$web, $port];
        }
        usleep(20000);
    }
    throw new DomainException('Loopback server startup');
}
function probe(string $mode, bool $paid): string
{
    global $stage,$port,$key,$sub,$web;
    verify($web->isRunning(), 'Server process exited');
    file_put_contents(workspace().'/clock', now()->timestamp);
    $p = child([getenv('F5_CLIENT').'/tests/commercial-acceptance.php']);
    $p->setInput(json_encode(compact('mode', 'paid', 'port', 'key') + ['time' => now()->timestamp, 'subscription' => $sub->getKey(), 'scenario' => $stage]));
    $p->run();
    $answer = json_decode($p->getOutput(), true);
    verify($p->isSuccessful() && ($answer['ok'] ?? false) && Str::isUuid($answer['instance'] ?? ''), 'Client '.$mode.' at '.(int) ($answer['line'] ?? 0));

    return $answer['instance'];
}
function reconcileJourney(User $user, int $credits, int $terms): array
{
    // The disposable database was empty at startup. Refresh query plans after bulk growth.
    $id = $user->getKey();
    $entries = DB::table('commercial_credit_entries')->where('user_id', $id);
    $in = (int) (clone $entries)->where('delta', '>', 0)->sum('delta');
    $out = -(int) (clone $entries)->where('delta', '<', 0)->sum('delta');
    $balance = app(CreditLedger::class)->balance($user);
    verify($in === $credits && $out === $terms && $balance === $credits - $terms && DB::table('commercial_market_terms')->count() === $terms, 'Ledger or term totals');
    // Replay synthetic healthy minutes through the real availability reviewer.
    // S5 supplies its own evidence, including a fully unavailable hour.
    if ($GLOBALS['stage'] !== 'S5') {
        $healthy = DB::table('commercial_market_terms as t')->join('commercial_market_access as a', 'a.id', '=', 't.access_id')
            ->join('exchanges as x', 'x.class', '=', 'a.exchange_class')->join('markets as m', fn ($q) => $q->on('m.exchange_id', '=', 'x.exchange_id')->on('m.symbol', '=', 'a.symbol'))
            ->where('t.ends_at', '<=', now('UTC'))->selectRaw("m.market_id,t.paid_hour_starts_at,'1h',1");
        DB::table('commercial_availability')->insertUsing(['market_id', 'minute', 'period', 'available'], $healthy);
        DB::statement('ANALYZE');
        app(PaidAvailability::class)->reconcile();
    }
    if (in_array($GLOBALS['stage'], ['S1', 'S3'], true)) {
        foreach (DB::table('commercial_credit_purchases')->where('status', 'confirmed')->get() as $purchase) {
            financeFixture($purchase, 'stripe');
            app(Reconciliation::class)->purchase($purchase->id);
        }
    }
    DB::statement('ANALYZE');
    $issues = [];
    foreach (['financial', 'billing', 'ownership', 'payments', 'emergency'] as $group) {
        foreach (app(CommercialAudit::class)->inspect($user->fresh(), $group) as $issue) {
            $code = $issue['code'];
            $issues[$code] = ($issues[$code] ?? 0) + 1;
            verify(! in_array($issue['severity'], ['critical', 'error', 'unverifiable'], true), 'Integrity '.$group.' '.$code);
        }
    }
    verify(DB::table('failed_jobs')->count() === 0 && ! DB::table('commercial_diagnostics')->whereIn('status', ['review', 'retrying'])->exists(), 'Unresolved findings');

    return ['opening' => 0, 'credits' => $in, 'market_hours' => $out, 'closing' => $balance, 'expected' => $credits - $terms, 'notices' => $issues];
}

$root = workspace();
[, $stage,$markets,$days] = $argv;
$result = ['passed' => false, 'checks' => []];
$redis = $web = null;
try {
    $redis = startRedis();
    // This process creates the schema. Boot as an installer until migrations exist.
    $originalArgs = $_SERVER['argv'];
    try {
        $_SERVER['argv'] = [__FILE__, 'migrate'];
        bootAcceptance($stage);
    } finally {
        $_SERVER['argv'] = $originalArgs;
    }
    verify(Artisan::call('migrate', ['--force' => true]) === 0, 'Migration');
    Emergency::store()->put('probe', 'isolated', 30);
    verify(Emergency::store()->get('probe') === 'isolated', 'Redis ping');
    Notification::fake();
    Carbon::setTestNow('2027-01-31 12:00:00 UTC');
    $hours = app(MarketHours::class);
    $ledger = app(CreditLedger::class);
    $instance = (string) Str::uuid7();
    if (in_array($stage, ['S1', 'S4'], true)) {
        $user = $stage === 'S1' ? paymentBuyer() : financeUser();
        $key = 'tmk_'.Str::random(43);
        $user->clientApiKeys()->create(['label' => 'F5', 'prefix' => substr($key, 0, 12), 'secret_hash' => hash('sha256', $key)]);
        $sub = pinMarket($user);
        [$web,$port] = launchServer($stage);
    }
    switch ($stage) {
        case 'S1':
            verify($ledger->balance($user) === 0 && app(CommercialAccounts::class)->current($user)->type === 'free', 'Initial free account');
            $instance = probe('claim', false);
            $result['checks'] = ['A1', 'A2', 'A3', 'A4', 'A5', 'B7', 'B8', 'B9', 'C9', 'F14'];
            stripeFixture();
            $payments = app(PaymentProcessing::class);
            $checkout = $payments->prepare($user, paymentInput(), ['channel' => 'web']);
            $payments->processCheckout($checkout->id);
            $payments->processCheckout($checkout->id);
            verify($ledger->balance($user) === 750 && $hours->renew($user) === 1, 'Verified purchase funding');
            verify(probe('snapshot', true) === $instance, 'Client restart');
            for ($i = 1; $i < 750; $i++) {
                advanceHour($user, $instance, 1);
            }
            verify($ledger->balance($user) === 0 && probe('snapshot', true) === $instance, 'Paid time at zero');
            advanceHour($user, $instance, 0);
            probe('snapshot', false);
            marketHoursFund($user, 2);
            verify($hours->renew($user) === 1, 'Restore after top up');
            probe('snapshot', true);
            $result['ledger'] = reconcileJourney($user, 752, 751);
            break;
        case 'S2':
        case 'stress':
            $stress = $stage === 'stress';
            $count = $stress ? (int) $markets : 31;
            $user = User::factory()->create();
            $sub = pinMarket($user);
            marketHoursFund($user, $stress ? 1000000000 : 34);
            for ($n = 0; $n < $count; $n++) {
                $s = $n ? marketHoursSubscription($user, 'M'.$n.'/USD') : $sub;
                $hours->claim($user, $s->getKey(), $instance);
            }
            $order = $hours->renewalOrder($user)->pluck('id')->reverse()->values()->all();
            $hours->prioritize($user, $order);
            if ($stress) {
                for ($hour = 1; $hour < (int) $days * 24; $hour++) {
                    advanceHour($user, $instance, $count);
                }
                $result['ledger'] = reconcileJourney($user, 1000000000, $count * (int) $days * 24);
            } else {
                advanceHour($user, $instance, 3);
                $rows = $hours->snapshot($user, $instance)['markets'];
                verify(array_column(array_filter($rows, fn ($m) => $m['paid']), 'id') === [end($order), $order[0], $order[1]], 'Priority allocation');
                advanceHour($user, $instance, 0);
                verify(count(array_filter($hours->snapshot($user, $instance)['markets'], fn ($m) => $m['free_fallback'])) === 1, 'Fallback count');
                marketHoursFund($user, 31);
                verify($hours->renew($user) === 31, 'Replenished priority');
                $result['checks'] = ['B2', 'B6', 'B8', 'B9'];
                $result['ledger'] = reconcileJourney($user, 65, 65);
            }
            break;
        case 'S3':
            $user = paymentBuyer();
            $state = stripeFixture();
            $first = authorizePayment($user);
            settlePaymentAttempt($first->purchase_id);
            Queue::fake([ProcessCommercialPayment::class, ReconcileCommercialFinance::class]);
            Carbon::setTestNow('2027-02-28 12:00 UTC');
            dispatchPaymentWork();
            $renewal = DB::table('commercial_credit_purchases')->where('kind', 'renewal')->firstOrFail();
            $state->fail = true;
            settlePaymentAttempt($renewal->id);
            verify($ledger->balance($user) === 750, 'Failed renewal');
            Carbon::setTestNow('2027-03-01 12:00 UTC');
            dispatchPaymentWork();
            settlePaymentAttempt($renewal->id);
            verify($state->charges === 3 && $ledger->balance($user) === 750, 'First retry');
            $state->fail = false;
            Carbon::setTestNow('2027-03-03 12:00 UTC');
            dispatchPaymentWork();
            dispatchPaymentWork();
            verify($state->charges === 3 && app(RecurringSubscriptions::class)->current($user)->status === 'active', 'Late success must prevent additional collection');
            $result['checks'] = ['D3', 'D5', 'D7'];
            $result['ledger'] = reconcileJourney($user, 1500, 0);
            break;
        case 'S4':
            $purchase = financePurchase($user);
            $state = financeFixture($purchase, 'stripe');
            $instance = probe('claim', true);
            $state->disputes = [['reference' => 'hold1', 'status' => 'active', 'amount_minor' => 1000]];
            $service = app(Reconciliation::class);
            $service->purchase($purchase->id);
            verify(Emergency::missingDisputeControls($user->getKey()) === [] && DB::table('emergency_receipts')->where('state', 'PENDING')->exists(), 'Offline hold');
            verify(probe('dispute', true) === $instance, 'Dispute identity');
            verify(DB::table('emergency_receipts')->where('state', 'COMPLETED')->exists() && $user->fresh()->suspended_at !== null, 'Untrusted acknowledgement');
            $state->disputes[0]['status'] = 'won';
            $service->purchase($purchase->id);
            verify($user->fresh()->suspended_at === null && probe('snapshot', true) === $instance, 'Dispute release');
            $result['checks'] = ['E1', 'E2', 'E3', 'E4', 'E5', 'E8', 'E9', 'E10', 'E13'];
            $result['ledger'] = reconcileJourney($user, 750, 1);
            break;
        case 'S5':
            require __DIR__.'/recovery.php';
            break;
        default: throw new DomainException('Unknown simulation');
    }
    $result['passed'] = true;
} catch (Throwable $error) {
    $result['failure'] = safeFailure($error);

} finally {
    $web?->stop(1);
    $redis?->stop(1);
}
file_put_contents($root.'/'.$stage.'.json', json_encode($result, JSON_THROW_ON_ERROR));
exit($result['passed'] ? 0 : 1);
