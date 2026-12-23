<?php

namespace App\Domain\Commercial;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Forecast only. No reservation, debit or assumed future deposit. */
final class CreditCoverage
{
    public function __construct(private MarketHours $hours) {}

    public function forecast(User $user, ?array $snapshot = null): array
    {
        $now = CarbonImmutable::now('UTC');
        $id = $user->getKey();
        $wallet = DB::table('commercial_credit_wallets')->where('user_id', $id)->first(['balance', 'revision']);
        $balance = (int) ($wallet->balance ?? 0);
        $funded = $wallet && ($balance > 0 || ($snapshot['ever_funded'] ?? DB::table('commercial_credit_entries')->where('user_id', $id)->where('delta', '>', 0)->exists()));
        $empty = ['first_at' => null, 'last_at' => null, 'affected' => 0, 'first_market' => null, 'renewing' => 0, 'balance' => $balance, 'leader' => null];
        if (! $funded || ! $user->hasVerifiedEmail() || $user->suspended_at || $user->commercial_closed_at) {
            return $empty;
        }
        // Reuse the authenticated snapshot on the normal polling path. When a term
        // is due, the billing service also checks the activation bonus history.
        $markets = [];
        if ($snapshot !== null) {
            if ($snapshot['fallback_required']) {
                return $empty;
            }
            foreach ($snapshot['markets'] as $row) {
                if (! $row['renewal_enabled']) {
                    continue;
                }
                $due = $row['paid_until'] === null ? 0 : strtotime($row['paid_until']);
                if ($due <= $now->timestamp) {
                    $snapshot = null;
                    break;
                }
                $markets[] = ['due' => $due, 'next' => intdiv($due, 3600) * 3600 + 3600, 'name' => $row['exchange'].' · '.$row['symbol']];
            }
        }
        if ($snapshot === null) {
            $markets = $this->hours->forecastMarkets($user, $now);
        }
        if (! $markets) {
            return $empty;
        }
        // Content addressing invalidates projections immediately, including offline grace transitions.
        $leader = $markets[0]['instance'] ?? null;
        $times = array_map(static fn ($m) => [$m['due'], $m['next'], $m['name']], $markets);
        $key = 'f3:'.$id.':'.hash('sha256', json_encode([$wallet->revision, $balance, $times], JSON_THROW_ON_ERROR));
        $ttl = max(1, min(300, min(array_column($markets, 'due')) - $now->timestamp));
        $count = (int) Emergency::cached($key.':count', min(60, $ttl), fn () => count($markets));
        $projection = Emergency::cached($key.':forecast', $ttl, fn () => self::project($markets, $balance));

        return $projection + ['renewing' => $count, 'balance' => $balance, 'leader' => $leader];
    }

    /** Input is in billing priority order. Each entry gives the next two due times in UTC seconds.
     * After its first renewal, a market renews on hourly boundaries. Find the first unfunded
     * batch by counting whole renewals, without iterating over a potentially billion-credit wallet.
     */
    public static function project(array $markets, int $balance): array
    {
        $low = min(array_column($markets, 'due'));
        $calendarEnd = 253402300799;
        $hours = min(intdiv($calendarEnd, 3600), intdiv($balance, count($markets)));
        $high = max(array_column($markets, 'next')) + $hours * 3600;
        $cost = static function (array $m, int $at): int {
            if ($at < $m['due']) {
                return 0;
            }

            return $at < $m['next'] ? 1 : 2 + intdiv($at - $m['next'], 3600);
        };
        // Beyond the supported calendar, avoid reporting a fictitious exhaustion date.
        $high = min($high, $calendarEnd);
        while ($low < $high) {
            $mid = $low + intdiv($high - $low, 2);
            $needed = 0;
            foreach ($markets as $market) {
                $needed += $cost($market, $mid);
                if ($needed > $balance) {
                    break;
                }
            }
            if ($needed > $balance) {
                $high = $mid;
            } else {
                $low = $mid + 1;
            }
        }
        $due = [];
        $last = $low;
        foreach ($markets as $market) {
            $paid = $cost($market, $low - 1);
            $balance -= $paid;
            $expiry = $paid === 0 ? $market['due'] : $market['next'] + ($paid - 1) * 3600;
            if ($expiry === $low) {
                $due[] = $market;
            }
            $last = max($last, $expiry);
        }
        if (! isset($due[$balance])) {
            return ['first_at' => null, 'last_at' => null, 'affected' => 0, 'first_market' => null];
        }
        foreach (array_slice($due, 0, $balance) as $market) {
            $last = max($last, $market['due'] === $low ? $market['next'] : $low + 3600);
        }

        return ['first_at' => $low, 'last_at' => $last > $calendarEnd ? null : $last, 'affected' => count($due) - $balance, 'first_market' => $due[$balance]['name']];
    }
}
