<?php

namespace App\Domain\Commercial;

use App\Domain\Commercial\Billing\Reconciliation;
use App\Jobs\AuditCommercialAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

final class CommercialMonitor
{
    public function __construct(private CommercialAudit $audit) {}

    public static function record(string $user, string $action, string $reference, array $details): void
    {
        DB::table('commercial_repairs')->insert(['user_id' => $user, 'action' => $action, 'reference' => $reference, 'details' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now('UTC')]);
    }

    public function schedule(): void
    {
        $now = now('UTC');
        CommercialHealth::beat('scheduler');
        AuditCommercialAccount::dispatch(null, 'worker');
        $this->publish(null, 'health', app(CommercialHealth::class)->inspect());
        $full = $now->isSunday() && $now->format('H:i') === '03:00';
        if ($now->minute % 5 !== 0) {
            return;
        }
        $groups = ['emergency'];
        if ($now->minute % 15 === 0) {
            $groups = array_merge($groups, ['billing', 'payments']);
        }
        if ($now->minute === 0) {
            $groups = array_merge($groups, ['ownership', 'financial']);
        }
        foreach ($groups as $group) {
            $query = DB::table('users')->select('user_id')->where(function ($query) use ($group, $now, $full) {
                if ($full) {
                    $query->whereRaw('1=1');

                    return;
                }
                if ($group === 'payments' && $now->minute !== 0) {
                    $query->whereIn('user_id', DB::table('commercial_diagnostics')->where('category', 'payments')->where('status', 'retrying')->where('retry_at', '<=', $now)->select('user_id'))
                        ->orWhereIn('user_id', DB::table('commercial_credit_purchases')->whereIn('id', DB::table('commercial_finance_reviews')->whereNull('resolved_at')->where('updated_at', '>=', $now->copy()->subMinutes(15))->select('purchase_id'))->select('user_id'));

                    return;
                }
                if (in_array($group, ['billing', 'ownership', 'payments'])) {
                    $query->whereIn('user_id', DB::table('commercial_market_access')->select('user_id'));
                }
                if ($group === 'payments') {
                    $query->orWhereIn('user_id', DB::table('commercial_credit_purchases')->select('user_id'))
                        ->orWhereIn('user_id', DB::table('commercial_payment_checkouts')->where('status', 'review')->select('user_id'));
                }
                if (! $full && $group === 'financial') {
                    $query->whereIn('user_id', DB::table('commercial_credit_wallets')->where('updated_at', '>=', $now->copy()->subHours(2))->select('user_id'));
                }
                if (! $full && $group === 'emergency') {
                    $query->whereIn('user_id', DB::table('commercial_client_instances')->whereNull('stopped_at')->select('user_id'))
                        ->orWhereIn('user_id', DB::table('emergency_controls')->whereNull('released_at')->select('user_id'))
                        ->orWhereIn('user_id', DB::table('emergency_receipts')->where('state', '<>', 'COMPLETED')->select('user_id'));
                }
                $query->orWhereIn('user_id', DB::table('commercial_diagnostics')->where('category', $group)->whereIn('status', ['retrying', 'review'])->select('user_id'));
            });
            foreach ($query->lazyById(200, 'user_id') as $row) {
                AuditCommercialAccount::dispatch($row->user_id, $group, $full);
            }
        }
    }

    public function run(User $user, string $category, bool $full = false): void
    {
        $id = $user->getKey();
        if (! $full && $category === 'payments' && DB::table('commercial_diagnostics')->where('user_id', $id)->where('code', 'E6')->where('status', 'retrying')->exists()) {
            $full = true;
        }
        $from = $full ? null : CarbonImmutable::now('UTC')->subHours(24);
        $issues = $this->audit->inspect($user, $category, $from);
        if ($category === 'financial' && $issues && count($issues) <= 500) {
            DB::transaction(function () use ($user, $id) {
                User::whereKey($id)->lockForUpdate()->firstOrFail();
                $this->audit->inspect($user, 'financial', null, true);
            }, 3);
        }
        if ($category === 'emergency' && in_array('F2', array_column($issues, 'code'), true)) {
            DB::transaction(function () use ($id) {
                Emergency::change($id);
                self::record($id, 'invalidate_policy', $id, []);
            });
        }
        $tried = [];
        foreach ($issues as $finding) {
            $code = $finding['code'];
            $ref = $finding['ref'];
            if (! in_array($code, ['B9', 'E1', 'E2', 'E3', 'E4', 'E5', 'E6', 'E9'], true) || isset($tried[$ref])) {
                continue;
            }
            $previous = DB::table('commercial_diagnostics')->where('user_id', $id)->where('category', $category)->where('reference', $ref)->whereIn('status', ['retrying', 'review'])->orderByDesc('attempts')->first();
            if ($previous && ($previous->attempts >= 3 || $previous->retry_at > now('UTC')->toDateTimeString())) {
                continue;
            }
            $tried[$ref] = ($previous->attempts ?? 0) + 1;
            try {
                if ($code === 'E3') {
                    $fixed = app(RecurringSubscriptions::class)->recoverSchedule($user, $ref);
                    self::record($id, 'verify_recurring_schedule', $ref, ['restored' => $fixed]);
                } elseif ($code === 'E6') {
                    app(PaidAvailability::class)->recover($user, $ref);
                } elseif (DB::table('commercial_credit_purchases')->where('id', $ref)->where('user_id', $id)->exists()) {
                    // Only inspect provider evidence. Never create a second checkout or charge.
                    app(Reconciliation::class)->purchase($ref);
                    self::record($id, 'verify_provider', $ref, ['finding' => $code]);
                } else {
                    self::record($id, 'missing_provider_reference', $ref, ['finding' => $code]);
                }
            } catch (Throwable $error) {
                self::record($id, 'recovery_failed', $ref, ['exception' => $error::class]);
                report($error);
            }
        }
        if ($issues) {
            $issues = $this->audit->inspect($user->fresh(), $category, $from);
        }
        $this->publish($id, $category, $issues, $tried, $full);
    }

    public function publish(?string $user, string $category, array $issues, array $tried = [], bool $full = true): void
    {
        $now = now('UTC');
        $current = [];
        DB::transaction(function () use ($user, $category, $issues, $tried, $now, $full, &$current) {
            foreach ($issues as $item) {
                $ref = $item['ref'];
                $key = hash('sha256', json_encode([$user, $category, $item['code'], $ref]));
                if (isset($current[$key])) {
                    continue;
                }
                $current[$key] = $key;
                $row = DB::table('commercial_diagnostics')->where('id', $key)->lockForUpdate()->first();
                $attempts = isset($tried[$ref]) ? (int) $tried[$ref] : (! $row || $row->status === 'resolved' ? 0 : $row->attempts);
                $status = match (true) {
                    $attempts >= 3 => 'review',$attempts > 0 => 'retrying',
                    $item['severity'] === 'unverifiable' => 'unverifiable',
                    $item['severity'] === 'warning' => 'warning',default => 'review'
                };
                DB::table('commercial_diagnostics')->updateOrInsert(['id' => $key], ['user_id' => $user, 'category' => $category, 'code' => $item['code'], 'reference' => $ref,
                    'severity' => $item['severity'], 'details' => json_encode($item, JSON_THROW_ON_ERROR), 'occurrences' => ($row->occurrences ?? 0) + 1, 'attempts' => $attempts,
                    'status' => $status, 'retry_at' => $status === 'retrying' ? (isset($tried[$ref]) ? $now->copy()->addMinutes(15) : ($row->retry_at ?? null)) : null, 'created_at' => $row->created_at ?? $now, 'updated_at' => $now]);
            }
            $old = DB::table('commercial_diagnostics')->where('user_id', $user)->where('category', $category)->whereNotIn('id', $current)->where('status', '<>', 'resolved');
            if (! $full && in_array($category, ['billing', 'payments'])) {
                $old->whereNotIn('code', ['C1', 'C2', 'C3', 'C4', 'C5', 'C6', 'C7', 'C8', 'C9', 'C10', 'C11', 'C12', 'E8'])
                    ->where(fn ($q) => $q->whereNotIn('code', ['E6', 'E7'])->orWhereIn('reference', DB::table('commercial_market_terms')->where('ends_at', '>=', $now->copy()->subDay())->select('id')));
            }
            if (! in_array('LIMIT', array_column($issues, 'code'), true)) {
                $old->update(['status' => 'resolved', 'updated_at' => $now, 'retry_at' => null]);
            }
            CommercialHealth::beat('audit:'.$category.':'.($user ?? 'global'), (string) count($issues));
        });
        try {
            Emergency::store()->forget('commercial:diagnostic-summary');
        } catch (Throwable) {
        }
    }
}
