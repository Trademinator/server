<?php

namespace App\Domain\Commercial;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class CommercialAudit
{
    public const GROUPS = ['financial' => 'B', 'billing' => 'C', 'ownership' => 'D', 'payments' => 'E', 'emergency' => 'F', 'health' => 'G'];

    public static function finding(string $code, string $ref, mixed $expected, mixed $actual, string $action, ?string $severity = null): array
    {
        $severity ??= match ($code) {
            'C5','D3','D6','E8','E9','F3','F7','F9','G6','G7' => 'warning',
            'B10','C10','D2','D4','D5','E3','F4','F6','F8','G8','G9' => 'error',
            default => 'critical'
        };

        return compact('code', 'ref', 'expected', 'actual', 'action', 'severity');
    }

    public function inspect(User $user, string $category, ?CarbonImmutable $from = null, bool $repair = false): array
    {
        $out = [];
        $issue = function (...$args) use (&$out) {
            if (count($out) >= 500) {
                if (count($out) === 500) {
                    $out[] = self::finding('LIMIT', 'audit', 500, 'more than 500', 'Narrow audit window.', 'error');
                }

                return;
            }
            $out[] = self::finding(...$args);
        };
        match ($category) {
            'financial' => app(CreditIntegrity::class)->inspect($user, $issue, $repair),
            'billing' => $this->billing($user, $from, $issue),
            'ownership' => $this->ownership($user, $issue),
            'payments' => $this->payments($user, $issue),
            'emergency' => $this->emergency($user, $issue),
            default => throw new \InvalidArgumentException('Unknown diagnostic category.')
        };
        if ($category === 'payments') {
            $this->outages($user, $from, $issue);
        }

        return $out;
    }

    private function billing(User $user, ?CarbonImmutable $from, callable $issue): void
    {
        $id = $user->getKey();
        $orphan = DB::table('commercial_credit_entries as e')->leftJoin('commercial_market_terms as t', 'e.id', '=', 't.entry_id')
            ->where('e.user_id', $id)->where('e.operation_key', 'like', 'market-hour:%')->whereNull('t.id')->when($from, fn ($q) => $q->where('e.created_at', '>=', $from));
        foreach ($orphan->select('e.id')->lazyById(200, 'e.id', 'id') as $entry) {
            $issue('C2', $entry->id, 'one paid term', 'absent', 'Trace the debit before issuing a correction.');
        }
        $terms = DB::table('commercial_market_access as a')->join('commercial_market_terms as t', 't.access_id', '=', 'a.id')
            ->leftJoin('commercial_credit_entries as e', 'e.id', '=', 't.entry_id')->leftJoin('commercial_renewal_evidence as v', 'v.term_id', '=', 't.id')
            ->where('a.user_id', $id)->when($from, fn ($q) => $q->where('t.ends_at', '>=', $from->subDay()))
            ->select('t.*', 'v.executed_at', 'v.last_seen_at', 'v.position', 'v.opening', 'v.access_state', 'v.subscription_id', 'v.bonus_window', 'v.offline_grace', 'v.fallback', 'v.continuous', 'v.previous_end',
                'a.symbol', 'a.exchange_class', 'e.user_id as buyer', 'e.kind', 'e.delta', 'e.operation_key', 'e.balance_after')
            ->orderBy('a.id')->orderBy('t.ends_at');
        $access = null;
        $bonus = null;
        $last = null;
        $unknown = false;
        foreach ($terms->lazy(250) as $t) {
            if ($access !== $t->access_id) {
                $access = $t->access_id;
                $last = $bonus = null;
            }
            $start = CarbonImmutable::parse($t->starts_at, 'UTC');
            $end = CarbonImmutable::parse($t->ends_at, 'UTC');
            $paid = CarbonImmutable::parse($t->paid_hour_starts_at, 'UTC');
            $ref = $t->id.' '.$t->exchange_class.' '.$t->symbol;
            if (! $from || $end->gte($from)) {
                $key = 'market-hour:'.$access.':'.$end->timestamp;
                if ($t->buyer !== $id || $t->kind !== 'debit' || $t->delta != -1 || $t->operation_key !== $key) {
                    $issue('C1', $ref, $key, $t->entry_id, 'Check original one-credit debit.');
                }
                if ($last && $paid->startOfHour()->eq($last->subSecond()->startOfHour())) {
                    $issue('C3', $ref, 'one debit per paid hour', $t->entry_id, 'Verify overlapping charges.');
                }
                if ($start->gte($end) || ($last && $start->lt($last))) {
                    $issue('C4', $ref, 'non-overlapping periods', $t->starts_at, 'Review period evidence.');
                }
                if ($last && $start->gt($last) && $start->lte($last->addSeconds(60))) {
                    $issue('C5', $ref, 'continuous coverage', $start->timestamp - $last->timestamp.'s gap', 'Check renewal timing and eligibility.');
                }
                if ($t->activation_bonus && ($paid->lte($start) || ! $paid->addHour()->eq($end) || ($bonus && $start->lt($bonus->addSeconds($t->bonus_window ?? config('commercial.activation_bonus_window_seconds')))))) {
                    $issue('C6', $ref, 'one permitted partial hour', $t->starts_at, 'Review activation history.');
                }
                if (! $t->executed_at && ! $unknown) {
                    foreach (['C7', 'C8', 'C9', 'C10', 'C11', 'C12'] as $code) {
                        $issue($code, $id, 'historical eligibility', 'pre-audit terms', 'Preserve history. No inferred repairs.', 'unverifiable');
                    }
                    $unknown = true;
                }
                if ($t->executed_at) {
                    $executed = CarbonImmutable::parse($t->executed_at, 'UTC');
                    if (CarbonImmutable::parse($t->last_seen_at, 'UTC')->addSeconds($t->offline_grace)->lte($executed)) {
                        $issue('C8', $ref, 'online instance', $t->last_seen_at, 'Review presence.');
                    }
                    if ($t->access_state !== 'active' || ! $t->subscription_id) {
                        $issue('C9', $ref, 'active subscription', $t->access_state, 'Review subscription history.');
                    }
                    if ($t->position > $t->opening || $t->balance_after != $t->opening - $t->position || ($t->fallback && $t->position != 1)) {
                        $issue('C10', $ref, 'funded priority order', $t->position, 'Verify renewal order.');
                    }
                    if ($t->fallback && $t->opening < $t->position) {
                        $issue('C11', $ref, 'no free debit', $t->entry_id, 'Reconcile fallback.');
                    }
                    if ($start->lt($executed->startOfSecond()) && (! $t->continuous || $start->addSeconds(60)->lt($executed) || ! $start->eq($t->previous_end))) {
                        $issue('C12', $ref, 'no back-charge', $t->starts_at, 'Check execution time.');
                    }
                }
            }
            if ($t->activation_bonus) {
                $bonus = $start;
            }
            $last = $end;
        }
        $blocked = DB::table('commercial_market_terms as t')->join('commercial_market_access as a', 'a.id', '=', 't.access_id')
            ->join('commercial_renewal_evidence as v', 'v.term_id', '=', 't.id')->join('emergency_controls as c', function ($join) {
                $join->whereColumn('c.created_at', '<', 'v.executed_at')->where(fn ($q) => $q->whereNull('c.user_id')->orWhereColumn('c.user_id', 'a.user_id'));
            })->where('a.user_id', $id)->when($from, fn ($q) => $q->where('v.executed_at', '>=', $from))
            ->where(fn ($q) => $q->whereNull('c.released_at')->orWhereColumn('c.released_at', '>', 'v.executed_at'))
            ->where(fn ($q) => $q->whereNull('c.expires_at')->orWhereColumn('c.expires_at', '>', 'v.executed_at'));
        foreach (['exchange' => 'a.exchange_class', 'symbol' => 'a.symbol', 'instance_id' => 'v.instance_id'] as $field => $target) {
            $blocked->where(fn ($q) => $q->whereNull('c.'.$field)->orWhereColumn('c.'.$field, $target));
        }
        foreach ($blocked->select('t.id', 'c.action')->orderBy('t.id')->lazy(200) as $t) {
            $issue('C7', $t->id, 'permitted renewal', $t->action, 'Inspect suspension timeline.');
        }
    }

    private function ownership(User $user, callable $issue): void
    {
        $id = $user->getKey();
        $seen = [];
        $priorities = [];
        $instances = DB::table('commercial_client_instances')->where('user_id', $id)->get()->keyBy('instance_id');
        $fallback = DB::table('commercial_accounts')->where('user_id', $id)->value('fallback_market_id');
        $target = DB::table('market_subscriptions as s')->join('markets as m', 'm.market_id', '=', 's.market_id')->join('exchanges as e', 'e.exchange_id', '=', 'm.exchange_id')
            ->where('s.user_id', $id)->where('s.active', true)->where('s.market_id', $fallback)->first(['e.class', 'm.symbol']);
        if (($fallback || (CommercialSettings::creditsStarted() && DB::table('commercial_market_access')->where('user_id', $id)->where('state', 'active')->exists())) && ! $target && ! $user->commercial_closed_at) {
            $issue('D4', $id, 'active fallback', $fallback, 'Select an eligible fallback.');
        }
        foreach (app(MarketHours::class)->renewalOrder($user) as $index => $r) {
            $key = $r->exchange_class.' '.$r->symbol;
            if (isset($seen[$key])) {
                $issue('D1', $r->id, 'single owner', $key, 'Inspect ownership records.');
            }
            $seen[$key] = true;
            if ($r->state === 'active' && ! isset($instances[$r->instance_id])) {
                $issue('D2', $r->id, 'registered owner', $key, 'Require an explicit claim.');
            } elseif ($r->state === 'active' && ! app(ClientPresence::class)->online($instances[$r->instance_id], CarbonImmutable::now('UTC'))) {
                $issue('D3', $r->id, 'online owner', $key, 'Check outstanding orders before releasing ownership.');
            }
            if ($target && $target->class === $r->exchange_class && $target->symbol === $r->symbol && $index !== 0) {
                $issue('D5', $r->id, 'first position', $index, 'Reapply pinned order.');
            }
            if ($r->priority !== null && isset($priorities[$r->priority])) {
                $issue('D6', $r->id, 'unique priority', $r->priority, 'Reapply market order.');
            }
            if ($r->priority !== null) {
                $priorities[$r->priority] = true;
            }
        }
        foreach ($instances as $instance) {
            $snapshot = app(MarketHours::class)->snapshot($user, $instance->instance_id);
            foreach ($snapshot['markets'] as $row) {
                if (! $row['owned_by_this_instance']) {
                    continue;
                }
                $p = $row['permissions'];
                if ($user->suspended_at && in_array(true, $p, true)) {
                    $issue('D7', $row['id'], 'no permissions', 'suspended', 'Verify account restrictions.');
                }
                if (! $row['paid'] && $p['live_trading']) {
                    $issue('D8', $row['id'], 'paid live access', 'free', 'Block live access.');
                }
                if (! $row['subscription_id'] && $p['intelligence']) {
                    $issue('D9', $row['id'], 'active subscription', 'pending or missing', 'Block intelligence.');
                }
            }
        }
    }

    private function outages(User $user, ?CarbonImmutable $from, callable $issue): void
    {
        $unknown = 0;
        $terms = DB::table('commercial_market_terms as t')->join('commercial_market_access as a', 'a.id', '=', 't.access_id')
            ->leftJoin('exchanges as x', 'x.class', '=', 'a.exchange_class')
            ->leftJoin('markets as m', fn ($j) => $j->on('m.exchange_id', '=', 'x.exchange_id')->on('m.symbol', '=', 'a.symbol'))
            ->leftJoin('commercial_term_reviews as r', 'r.term_id', '=', 't.id')
            ->leftJoin('commercial_credit_entries as rev', 'rev.reverses_entry_id', '=', 't.entry_id')
            ->where('a.user_id', $user->getKey())->whereNull('rev.id')->where('t.ends_at', '<=', now('UTC')->subMinutes(2))
            ->when($from, fn ($q) => $q->where('t.ends_at', '>=', $from))
            ->select('t.*', 'r.result', 'm.market_id');
        foreach ($terms->lazyById(150, 't.id', 'id')->chunk(150) as $part) {
            $keys = $part->map(fn ($t) => 'outage:'.$t->id)->all();
            $issued = DB::table('commercial_credit_entries')->whereIn('operation_hash', array_map(fn ($key) => hash('sha256', $key), $keys))->get()->keyBy('operation_key');
            foreach ($part as $term) {
                $credit = $issued['outage:'.$term->id] ?? null;
                if ($credit && ($credit->user_id !== $user->getKey() || $credit->delta != 1 || $credit->kind !== 'issue' || $term->result === 'available')) {
                    $issue('E7', $term->id, 'one eligible credit', 'invalid compensation', 'Review the original issue.');
                }
                if ($term->result === 'available' || $credit) {
                    continue;
                }
                if ($term->result === 'compensated' || app(PaidAvailability::class)->eligible($term)) {
                    $issue('E6', $term->id, 'one compensation', 'missing', 'Recheck all 60 samples before compensating.');
                } elseif ($term->result === 'insufficient_evidence' || ! $term->result) {
                    $unknown++;
                }
            }
        }
        if ($unknown) {
            $issue('E8', $user->getKey(), 'complete availability evidence', $unknown.' terms without proof', 'Check sampler health. Never infer outage.', 'unverifiable');
        }
    }

    private function payments(User $user, callable $issue): void
    {
        $id = $user->getKey();
        $purchases = DB::table('commercial_credit_purchases as p')->leftJoin('commercial_credit_lots as l', 'p.credit_entry_id', '=', 'l.entry_id')
            ->leftJoin('commercial_money_states as m', 'p.id', '=', 'm.purchase_id')
            ->select('p.*', 'l.user_id as recipient', 'l.quantity', 'l.source_reference', 'l.amount_minor as amount', 'l.currency as unit', 'l.environment as mode', 'l.provider as gateway', 'm.status as observed', 'm.reference as remote', 'm.amount_minor as captured', 'm.currency as denomination')
            ->where('p.user_id', $id);
        foreach ($purchases->lazyById(100, 'p.id', 'id') as $p) {
            $receipt = json_decode($p->receipt ?? 'null', true);
            if ($p->status === 'confirmed') {
                if (! $receipt || $p->recipient !== $id || $p->quantity != $p->credits || $p->unit !== $p->currency || $p->amount != ($p->total_minor ?? $p->amount_minor)
                  || $p->source_reference !== ($receipt['reference'] ?? null) || $p->gateway !== ($receipt['provider'] ?? null) || $p->mode !== ($receipt['environment'] ?? null)
                  || $p->amount != ($receipt['amount_minor'] ?? null) || $p->unit !== ($receipt['currency'] ?? null)) {
                    $issue('B9', $p->id, 'matching receipt and lot', 'mismatch', 'Verify provider evidence.');
                }
                if ($p->observed && ($p->remote !== $p->source_reference || $p->captured != $p->amount || $p->denomination !== $p->unit)) {
                    $issue('E1', $p->id, 'matching provider money', 'mismatch', 'Reconcile capture.');
                }
                if (! $p->observed && CarbonImmutable::parse($p->updated_at, 'UTC')->addHours(6)->isPast()) {
                    $issue('E1', $p->id, 'provider verification', 'pending', 'Reconcile capture.', 'unverifiable');
                }
            } elseif ($p->credit_entry_id) {
                $issue('E2', $p->id, 'no credit issuance', $p->credit_entry_id, 'Verify original payment.');
            } elseif ($p->observed === 'captured') {
                $issue('E1', $p->id, 'confirmed purchase', $p->status, 'Recover verified capture.');
            }
        }
        foreach (['checkouts', 'attempts'] as $type) {
            $q = DB::table('commercial_payment_'.$type.' as a')->leftJoin('commercial_credit_purchases as p', 'a.purchase_id', '=', 'p.id')
                ->where('a.user_id', $id)->where(fn ($q) => $q->whereNull('p.id')->orWhere('p.status', '<>', 'confirmed'))
                ->where(function ($q) use ($type) {
                    $q->where('a.status', 'review');
                    if ($type === 'attempts') {
                        $q->orWhere(fn ($q) => $q->where('a.status', 'pending')->whereNotNull('a.remote_id')->where('a.updated_at', '<', now('UTC')->subHour()));
                    }
                    if ($type === 'checkouts') {
                        $q->orWhereIn('a.purchase_id', DB::table('commercial_provider_transactions')->whereNotNull('purchase_id')->select('purchase_id'));
                    }
                    if ($type === 'attempts') {
                        $q->orWhere(fn ($q) => $q->where('a.status', 'failed')->where('a.number', '>=', 3)->whereNull('a.next_attempt_at'));
                    }
                })->select('a.*');
            foreach ($q->lazyById(100, 'a.id', 'id') as $r) {
                $issue('E1', $r->purchase_id ?? $r->id, 'verified payment outcome', $r->status, 'Check provider records without creating a charge.', 'error');
            }
        }
        $recurring = DB::table('commercial_recurring_subscriptions')->where('user_id', $id)->where('status', 'active')->first();
        if ($recurring && (! $recurring->next_renewal_at || ! $recurring->anniversary_at || $recurring->next_renewal_at < $recurring->anniversary_at)) {
            $issue('E3', $recurring->id, 'valid renewal date', 'missing or invalid', 'Verify agreement.');
        }
        foreach (DB::table('commercial_disputes')->where('user_id', $id)->lazyById() as $d) {
            if ($d->status === 'active' && ! $user->commercial_closed_at && (! $user->suspended_at || Emergency::missingDisputeControls($id) || ! DB::table('commercial_dispute_holds')->where('user_id', $id)->whereNull('resolved_at')->exists())) {
                $issue('E4', $d->purchase_id, 'active dispute hold', 'incomplete', 'Refresh dispute evidence.');
            }
            if ($d->status === 'buyer_won' && ! $user->commercial_closed_at) {
                $issue('E5', $d->purchase_id, 'closed account', 'open', 'Verify provider decision.');
            }
        }
        foreach (DB::table('commercial_finance_reviews as r')->join('commercial_credit_purchases as p', 'p.id', '=', 'r.purchase_id')->where('p.user_id', $id)->whereNull('r.resolved_at')->select('r.*')->lazyById(100, 'r.id', 'id') as $r) {
            $issue('E9', $r->purchase_id, 'resolved review', $r->reason, 'Verify fresh evidence.');
        }
    }

    private function emergency(User $user, callable $issue): void
    {
        $id = $user->getKey();
        $version = Emergency::version();
        $rules = Emergency::rules($id, $version);
        $live = DB::table('emergency_controls')->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', $id))->whereNull('released_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now('UTC')))->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        if ($rules != $live) {
            $issue('F2', $id, 'current SQL rules', 'stale cache', 'Invalidate policy namespace.');
        }
        foreach (DB::table('emergency_receipts as r')->join('emergency_controls as c', 'c.id', '=', 'r.control_id')->where('r.user_id', $id)
            ->whereIn('c.action', Emergency::CANCEL)->where('r.state', '<>', 'COMPLETED')->select('r.*')->orderBy('r.control_id')->lazy(100) as $r) {
            $issue(in_array($r->state, ['PARTIAL', 'FAILED']) ? 'F4' : 'F3', $r->control_id.' '.$r->instance_id, 'COMPLETED', $r->state, 'Verify cancellations with the exchange.');
        }
        foreach (DB::table('client_api_keys')->where('user_id', $id)->whereNotNull('emergency_until')->get(['revoked_at', 'emergency_until']) as $key) {
            if (! $key->revoked_at || CarbonImmutable::parse($key->revoked_at, 'UTC')->addDays(7)->lt($key->emergency_until)) {
                $issue('F5', $id, 'bounded recovery access', 'invalid lease', 'Revoke invalid recovery grant.');
            }
        }
        foreach (DB::table('commercial_client_instances')->where('user_id', $id)->whereNull('stopped_at')->lazyById(100, 'instance_id') as $instance) {
            foreach (app(MarketHours::class)->snapshot($user, $instance->instance_id)['markets'] as $row) {
                if ($row['permissions']['intelligence'] && Emergency::blocked($live, $row['exchange'], $row['symbol'], $instance->instance_id)) {
                    $issue('F1', $row['id'], 'restricted', 'authorized', 'Refresh policy.');
                }
            }
        }
        $forecast = app(CreditCoverage::class)->forecast($user);
        $markets = app(MarketHours::class)->forecastMarkets($user, CarbonImmutable::now('UTC'));
        if ($markets && $forecast['renewing']) {
            $fresh = CreditCoverage::project($markets, $forecast['balance']);
            if (abs((int) $fresh['first_at'] - (int) $forecast['first_at']) > 2 || abs((int) $fresh['last_at'] - (int) $forecast['last_at']) > 2 || $fresh['affected'] !== $forecast['affected'] || count($markets) !== $forecast['renewing']) {
                $issue('F6', $id, 'current forecast', 'mismatch', 'Recompute coverage.');
            }
        }
        $state = json_decode(DB::table('commercial_coverage_states')->where('user_id', $id)->value('state') ?? '{}', true);
        $event = $state['event'] ?? null;
        if ($event && ! $user->notifications()->whereKey($event['id'])->exists()) {
            $issue('F8', $event['id'], 'stored notice', 'missing', 'Verify notification history.');
        }
        $previous = null;
        foreach ($user->notifications()->reorder('created_at')->orderBy('id')->lazy(100) as $notification) {
            $code = $notification->data['code'] ?? null;
            if (! $code) {
                continue;
            }
            if (($notification->data['mandatory_mail'] ?? false) && $notification->created_at->lt(now()->subMinutes(5)) && ! DB::table('commercial_monitor')->where('name', "mail:$id:".$notification->id)->exists()) {
                $issue('F8', $notification->id, 'mandatory mail queued', 'missing', 'Check notification dispatch.');
            }
            if ($previous && $previous[0] === $code && $notification->created_at->diffInSeconds($previous[1], true) < 60) {
                $issue('F7', $notification->id, 'one warning per transition', $code, 'Inspect duplicate delivery.');
            }
            $previous = [$code, $notification->created_at];
        }
        foreach (DB::table('commercial_monitor')->where('name', 'like', 'mail:'.$id.':%')->where('value', 'failed')->get() as $failure) {
            $issue('F9', $failure->name, 'delivered', 'failed', 'Check mail transport and failed jobs.');
        }
    }
}
