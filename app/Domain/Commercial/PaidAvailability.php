<?php

namespace App\Domain\Commercial;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

final class PaidAvailability
{
    public function __construct(private MarketReadiness $readiness, private CreditLedger $ledger) {}

    private function terms()
    {
        return DB::table('commercial_market_terms as t')
            ->join('commercial_market_access as a', 'a.id', '=', 't.access_id')
            ->join('exchanges as e', 'e.class', '=', 'a.exchange_class')
            ->join('markets as m', fn ($join) => $join->on('m.exchange_id', '=', 'e.exchange_id')->on('m.symbol', '=', 'a.symbol'));
    }

    public function sample(): void
    {
        $now = CarbonImmutable::now('UTC');
        $markets = $this->terms()->join('market_feeds as f', 'f.market_id', '=', 'm.market_id')
            ->where('t.paid_hour_starts_at', '<=', $now)->where('t.ends_at', '>=', $now->startOfMinute())
            ->whereNotNull('f.selected_period')->where('f.status', '<>', 'delisted')
            ->distinct()->get(['m.market_id', 'f.selected_period']);

        foreach ($markets as $market) {
            try {
                $ready = $this->readiness->ready($market->market_id);
                if (! $now->isSameMinute(CarbonImmutable::now('UTC'))) {
                    break;
                }
                $key = ['market_id' => $market->market_id, 'minute' => $now->startOfMinute()];
                DB::table('commercial_availability')->insertOrIgnore($key + ['period' => $market->selected_period, 'available' => $ready]);
                if ($ready) {
                    DB::table('commercial_availability')->where($key)->update(['available' => true]);
                }
            } catch (Throwable $error) {
                report($error);
            }
        }
    }

    public function reconcile(): void
    {
        $this->terms()->leftJoin('commercial_term_reviews as r', 'r.term_id', '=', 't.id')
            ->join('users as u', 'u.user_id', '=', 'a.user_id')
            ->whereNull('r.term_id')->whereNull('u.suspended_at')->where('t.ends_at', '<=', now('UTC'))
            ->select('t.*', 'm.market_id', 'a.user_id')->chunkById(100, function ($terms) {
                foreach ($terms as $term) {
                    try {
                        DB::transaction(fn () => $this->review($term), 3);
                    } catch (Throwable $error) {
                        report($error);
                    }
                }
            }, 't.id', 'id');
    }

    private function review(object $term): void
    {
        if (DB::table('commercial_credit_entries')->where('reverses_entry_id', $term->entry_id)->exists()) {
            DB::table('commercial_term_reviews')->insertOrIgnore(['term_id' => $term->id, 'result' => 'reversed', 'reviewed_at' => now('UTC')]);

            return;
        }
        $start = CarbonImmutable::parse($term->paid_hour_starts_at, 'UTC');
        $end = CarbonImmutable::parse($term->ends_at, 'UTC');
        $samples = DB::table('commercial_availability')->where('market_id', $term->market_id)
            ->where('minute', '>=', $start)->where('minute', '<', $end)
            ->selectRaw('count(*) as total, count(distinct period) as periods, max(available) as healthy')->first();
        $result = 'insufficient_evidence';
        if ($samples->healthy) {
            $result = 'available';
        } elseif ($start->addHour()->equalTo($end) && (int) $samples->total === 60 && (int) $samples->periods === 1) {
            $user = User::findOrFail($term->user_id);
            $key = 'outage:'.$term->id;
            $this->ledger->issue($user, $key, 1, ['origin' => 'compensation', 'reference' => $key], 'Full paid hour without Action intelligence');
            $result = 'compensated';
        }
        DB::table('commercial_term_reviews')->insertOrIgnore(['term_id' => $term->id, 'result' => $result, 'reviewed_at' => now('UTC')]);
    }
}
