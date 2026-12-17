<?php

namespace App\Domain\Commercial;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

final class CreditBalanceCache
{
    public function balance(User $user): int
    {
        // A revision-qualified key cannot resurrect a stale value after a concurrent commit.
        $wallet = DB::table('commercial_credit_wallets')->where('user_id', $user->getKey())->first(['balance', 'revision']);
        if ($wallet === null) {
            return 0;
        }
        if (DB::transactionLevel() > 0) {
            return (int) $wallet->balance;
        }
        $key = 'commercial:balance:'.$user->getKey().':'.$wallet->revision;
        try {
            return (int) Cache::store(config('commercial.cache_store'))->remember(
                $key, CarbonImmutable::now('UTC')->startOfHour()->addHour(), fn (): int => (int) $wallet->balance,
            );
        } catch (Throwable $error) {
            report($error);

            return (int) $wallet->balance;
        }
    }
}
