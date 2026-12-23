<?php

namespace App\Console\Commands;

use App\Domain\Commercial\CommercialAudit;
use App\Domain\Commercial\CommercialHealth;
use App\Domain\Commercial\CommercialSettings;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDOException;

final class CommercialDoctor extends Command
{
    protected $signature = 'trademinator:commercial-doctor {--user= : Email or UUID} {--hours= : Recent market hours} {--category= : financial, billing, ownership, payments, emergency or health} {--json : Print the result as JSON}';

    protected $description = 'Check commercial schema, catalogue, accounts and reservations without changing data';

    private const SCHEMA = [
        'commercial_credit_wallets' => ['balance', 'revision'], 'commercial_credit_entries' => ['sequence', 'delta', 'balance_after'], 'commercial_credit_allocations' => ['entry_id', 'lot_id'], 'commercial_credit_lots' => ['source_hash'], 'commercial_credit_lot_balances' => ['remaining'],
        'commercial_market_access' => ['identity_hash', 'paid_until'], 'commercial_market_terms' => ['entry_id', 'starts_at', 'ends_at'], 'commercial_client_instances' => ['instance_id', 'last_seen_at'], 'commercial_coverage_states' => ['state'], 'emergency_controls' => ['action'], 'emergency_receipts' => ['state'], 'commercial_credit_purchases' => ['receipt'], 'commercial_money_states' => ['purchase_id'],
        'commercial_renewal_evidence' => ['term_id', 'executed_at'], 'commercial_diagnostics' => ['code', 'status'], 'commercial_repairs' => ['action'], 'commercial_monitor' => ['name', 'seen_at'],
        'commercial_settings' => ['id', 'mode', 'revision', 'default_currency', 'confirmation_days', 'grace_days', 'recovery_days', 'transition_days'],
        'commercial_currencies' => ['code', 'enabled'],
        'commercial_audit' => ['revision'],
        'commercial_plans' => ['id', 'slug', 'current_version', 'status', 'is_public', 'purchasable'],
        'commercial_plan_versions' => ['id', 'plan_id', 'version', 'prices', 'market_slots', 'monthly_onboardings', 'paper_trading', 'live_trading'],
        'commercial_accounts' => ['user_id', 'plan_version_id', 'type', 'status', 'interval', 'allowance_anchor', 'starts_at', 'ends_at'],
        'commercial_acceptances' => ['user_id', 'digest', 'accepted_at'],
        'commercial_closures' => ['user_id', 'purge_after'],
        'commercial_notice_preferences' => ['user_id', 'marketing'],
        'commercial_availability' => ['market_id', 'minute', 'period', 'available'],
        'commercial_term_reviews' => ['term_id', 'result'],
        'commercial_events' => ['id', 'user_id', 'action'],
        'commercial_payments' => ['reference', 'user_id'],
        'commercial_grants' => ['id', 'user_id', 'plan_version_id', 'starts_at', 'ends_at', 'finished_at', 'revoked_at'],
        'commercial_onboarding' => ['user_id', 'period_start', 'state', 'adjustment', 'pending_market_id'],
        'commercial_reservations' => ['user_id', 'target_market_id', 'current_market_id', 'ready_at', 'deadline_at'],
        'users' => ['user_id', 'suspended_at'],
        'market_subscriptions' => ['user_id', 'market_id', 'active'],
        'markets' => ['market_id'],
    ];

    public function handle(): int
    {
        $findings = [];
        $summary = [];
        $filter = $this->option('user');
        $hours = $this->option('hours');
        $category = $this->option('category');
        $record = function ($item, $id = null) use (&$findings, &$summary, &$checks) {
            $s = $item['severity'];
            $summary[$s] = ($summary[$s] ?? 0) + 1;
            if (count($findings) < 500) {
                $findings[] = ['user' => $id] + $item;
            }
            if (in_array($s, ['critical', 'error'])) {
                $checks[$item['code']] = false;
            }
        };
        try {
            $checks = [];
            foreach (self::SCHEMA as $table => $columns) {
                $checks['schema.'.$table] = Schema::hasColumns($table, $columns);
            }
            if (! in_array(false, $checks, true)) {
                if (! $filter && ! $category) {
                    $checks += $this->catalogueChecks() + $this->accountChecks() + $this->reservationChecks();
                }
                $users = User::query();
                if ($filter !== null) {
                    $checks['user'] = $filter !== '' && $users->where(Str::isUuid($filter) ? 'user_id' : 'email', $filter)->exists();
                }
                $checks['options'] = ($hours === null || (ctype_digit($hours) && $hours > 0 && $hours <= 87600)) && ($category === null || isset(CommercialAudit::GROUPS[$category]));
                if (($checks['user'] ?? true) && $checks['options']) {
                    $from = $hours ? CarbonImmutable::now('UTC')->subHours((int) $hours) : null;
                    $groups = $category ? [$category] : array_keys(CommercialAudit::GROUPS);
                    if (in_array('health', $groups)) {
                        foreach (app(CommercialHealth::class)->inspect() as $item) {
                            $record($item);
                        }
                    }
                    $groups = array_diff($groups, ['health']);
                    if ($groups) {
                        foreach ($users->lazyById(100, 'user_id') as $user) {
                            foreach ($groups as $group) {
                                foreach (app(CommercialAudit::class)->inspect($user, $group, $from) as $item) {
                                    $record($item, $user->getKey());
                                }
                            }
                        }
                    }
                }
            }
        } catch (PDOException) {
            $checks['database'] = false;
        }

        $ok = ! in_array(false, $checks, true);
        if ($this->option('json')) {
            $this->line(json_encode(compact('ok', 'checks', 'summary', 'findings'), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        } else {
            foreach ($findings as $item) {
                $this->line(json_encode($item, JSON_THROW_ON_ERROR));
            }
            $this->line('Totals '.json_encode($summary).' (up to 500 details)');
            foreach ($checks as $name => $passed) {
                if (! $passed) {
                    $this->error("FAIL {$name}");
                }
            }
            if ($ok) {
                $this->info('Commercial checks passed.');
            }
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    /** @return array<string,bool> */
    private function catalogueChecks(): array
    {
        $settings = DB::table('commercial_settings')->where('id', 1)->first();
        if (! $settings || DB::table('commercial_settings')->count() !== 1) {
            return ['settings' => false];
        }

        $currency = $settings->default_currency;
        $checks = [
            'settings' => isset(CommercialSettings::MODES[$settings->mode])
                && $settings->confirmation_days >= 1 && $settings->confirmation_days <= 365
                && min($settings->grace_days, $settings->transition_days, $settings->recovery_days) >= 0
                && max($settings->grace_days, $settings->transition_days, $settings->recovery_days) <= 365,
            'audit_revision' => DB::table('commercial_audit')->where('revision', $settings->revision)->exists(),
            'default_currency' => DB::table('commercial_currencies')->where('code', $currency)->where('enabled', true)->exists(),
            'current_versions' => true,
            'default_prices' => true,
            'free_plan' => false,
        ];

        $plans = DB::table('commercial_plans as p')
            ->leftJoin('commercial_plan_versions as v', fn (JoinClause $join) => $join
                ->on('p.id', '=', 'v.plan_id')->on('p.current_version', '=', 'v.version'))
            ->get(['p.slug', 'p.status', 'p.is_public', 'p.purchasable', 'v.id', 'v.prices', 'v.market_slots', 'v.monthly_onboardings', 'v.live_trading']);

        foreach ($plans as $plan) {
            if (! $plan->id) {
                $checks['current_versions'] = false;
            }
            $prices = json_decode($plan->prices ?? 'null', true);
            if ($plan->status === 'active') {
                foreach (['monthly', 'annual'] as $period) {
                    $amount = $prices[$currency][$period] ?? null;
                    if (! is_string($amount) || ! preg_match('/^(0|[1-9][0-9]{0,8})\.[0-9]{2}$/D', $amount)
                        || ($amount === '0.00') !== ($plan->slug === 'free')) {
                        $checks['default_prices'] = false;
                    }
                }
            }
            if ($plan->slug === 'free') {
                $checks['free_plan'] = $plan->status === 'active' && $plan->is_public && ! $plan->purchasable
                    && ! $plan->live_trading && (int) $plan->market_slots === 1 && (int) $plan->monthly_onboardings === 0
                    && is_array($prices) && $prices !== [] && collect($prices)->every(fn (mixed $pair): bool => ($pair['monthly'] ?? null) === '0.00'
                        && ($pair['annual'] ?? null) === '0.00');
            }
        }

        return $checks;
    }

    /** @return array<string,bool> */
    private function accountChecks(): array
    {
        $accounts = DB::table('commercial_accounts as a')
            ->leftJoin('users as u', 'a.user_id', 'u.user_id')
            ->leftJoin('commercial_plan_versions as v', 'a.plan_version_id', 'v.id')
            ->leftJoin('commercial_plans as p', 'v.plan_id', 'p.id');

        return [
            'account_coverage' => ! DB::table('users as u')->leftJoin('commercial_accounts as a', 'u.user_id', 'a.user_id')
                ->whereNull('a.user_id')->exists(),
            'unique_accounts' => ! DB::table('commercial_accounts')->select('user_id')->groupBy('user_id')->havingRaw('COUNT(*) > 1')->exists(),
            'account_references' => ! (clone $accounts)->whereNull('u.user_id')->orWhereNull('p.id')->exists(),
            'account_terms' => ! $accounts->whereNotIn('a.type', ['free', 'paid'])
                ->orWhere(fn (Builder $q) => $q->where('a.type', 'free')->where(fn (Builder $q) => $q
                    ->where('p.slug', '!=', 'free')->orWhere('a.status', '!=', 'active')
                    ->orWhereNotNull('a.interval')->orWhereNotNull('a.ends_at')))
                ->orWhere(fn (Builder $q) => $q->where('a.type', 'paid')->where(fn (Builder $q) => $q
                    ->where('p.slug', 'free')->orWhereNotIn('a.status', ['active', 'cancelling'])
                    ->orWhereNull('a.interval')->orWhereNotIn('a.interval', ['monthly', 'annual'])
                    ->orWhereNull('a.ends_at')->orWhereColumn('a.ends_at', '<=', 'a.starts_at')))->exists(),
            'grant_references' => ! DB::table('commercial_grants as g')
                ->leftJoin('commercial_accounts as a', 'g.user_id', 'a.user_id')
                ->leftJoin('commercial_plan_versions as v', 'g.plan_version_id', 'v.id')
                ->whereNull('a.user_id')->orWhereColumn('g.ends_at', '<=', 'g.starts_at')
                ->orWhere(fn (Builder $q) => $q->whereNotNull('g.plan_version_id')->whereNull('v.id'))->exists(),
            'grant_periods' => ! DB::table('commercial_grants as g')->join('commercial_grants as other', 'g.user_id', 'other.user_id')
                ->whereColumn('g.id', '<', 'other.id')->whereNull('g.finished_at')->whereNull('other.finished_at')
                ->whereNull('g.revoked_at')->whereNull('other.revoked_at')
                ->where(fn (Builder $q) => $q->whereNull('g.ends_at')->orWhereColumn('g.ends_at', '>', 'other.starts_at'))
                ->where(fn (Builder $q) => $q->whereNull('other.ends_at')->orWhereColumn('other.ends_at', '>', 'g.starts_at'))->exists(),
        ];
    }

    /** @return array<string,bool> */
    private function reservationChecks(): array
    {
        $targets = DB::table('commercial_reservations as r')
            ->leftJoin('market_subscriptions as s', fn (JoinClause $join) => $join
                ->on('r.user_id', '=', 's.user_id')->on('r.target_market_id', '=', 's.market_id'));

        return [
            'pending_targets_inactive' => ! (clone $targets)->where('s.active', true)->exists(),
            'reservation_references' => ! $targets->leftJoin('commercial_accounts as a', 'r.user_id', 'a.user_id')
                ->leftJoin('markets as m', 'r.target_market_id', 'm.market_id')
                ->whereNull('s.market_id')->orWhereNull('a.user_id')->orWhereNull('m.market_id')->exists(),
            'active_replacements' => ! DB::table('commercial_reservations as r')
                ->leftJoin('market_subscriptions as s', fn (JoinClause $join) => $join
                    ->on('r.user_id', '=', 's.user_id')->on('r.current_market_id', '=', 's.market_id')->where('s.active', true))
                ->whereNotNull('r.current_market_id')->whereNull('s.market_id')->exists(),
            'reservation_dates' => ! DB::table('commercial_reservations')
                ->whereNull('ready_at')->whereNotNull('deadline_at')
                ->orWhere(fn (Builder $q) => $q->whereNotNull('ready_at')->whereNull('deadline_at'))
                ->orWhereColumn('deadline_at', '<=', 'ready_at')->exists(),
        ];
    }
}
