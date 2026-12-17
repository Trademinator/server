<?php

namespace App\Console\Commands;

use App\Domain\Commercial\CommercialAccounts;
use App\Domain\Commercial\CommercialSettings;
use App\Domain\Commercial\CreditLedger;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class CommercialCutover extends Command
{
    protected $signature = 'trademinator:commercial-cutover
        {--sandbox= : reset or preserve, separate from initial activation}
        {--user=* : Limit sandbox settlement to these user UUIDs}
        {--owner= : Configured owner UUID for audit}
        {--apply : Commit the displayed operation}';

    protected $description = 'Preview or activate credit billing, or settle sandbox lots';

    public function handle(CommercialSettings $settings, CommercialAccounts $accounts, CreditLedger $ledger): int
    {
        $mode = $this->option('sandbox');
        $ids = array_unique($this->option('user'));
        $owner = $this->option('owner');
        $current = $settings->current();
        if (! in_array($mode, [null, 'reset', 'preserve'], true) || ($ids && (! $mode || User::whereIn('user_id', $ids)->count() !== count($ids)))) {
            $this->error('Check sandbox operation and user IDs.');

            return self::INVALID;
        }
        $lots = DB::table('commercial_credit_lots as l')->join('commercial_credit_lot_balances as b', 'b.lot_id', '=', 'l.id')
            ->where('l.environment', 'sandbox')->where('b.remaining', '>', 0)
            ->when($ids, fn ($q) => $q->whereIn('l.user_id', $ids));
        $providers = DB::table('commercial_payment_providers')->where('enabled', true)->pluck('environment', 'provider');
        $legacy = DB::table('commercial_accounts')->where('type', 'paid')->count();
        $this->line(json_encode([
            'operation' => $mode ?? 'activate', 'started' => $current->credits_started_at,
            'mode' => $current->mode, 'providers' => $providers, 'legacy_paid' => $legacy,
            'missing_wallets' => User::whereNotIn('user_id', DB::table('commercial_credit_wallets')->select('user_id'))->count(),
            'missing_fallbacks' => User::whereNotIn('user_id', DB::table('commercial_accounts')->whereNotNull('fallback_market_id')->select('user_id'))->count(),
            'sandbox_units' => (clone $lots)->sum('b.remaining'),
            'sandbox_agreements' => DB::table('commercial_payment_agreements')->where('environment', 'sandbox')->where('status', 'active')->count(),
        ], JSON_THROW_ON_ERROR));
        if (! $this->option('apply')) {
            return self::SUCCESS;
        }
        if (! $owner || ! User::find($owner)?->isOwner()) {
            $this->error('Supply a configured owner UUID.');

            return self::FAILURE;
        }
        if ($mode) {
            if (! $current->credits_started_at || $providers->contains('sandbox')) {
                $this->error('Activate credits and disable sandbox providers before settling.');

                return self::FAILURE;
            }
            $total = 0;
            foreach (User::whereIn('user_id', $lots->select('l.user_id'))->lazyById(100, 'user_id') as $user) {
                $total += $ledger->settleSandbox($user, $mode === 'preserve', $owner);
            }
            $this->info("Settled {$total} sandbox credits.");

            return self::SUCCESS;
        }
        foreach (User::query()->lazyById(100, 'user_id') as $user) {
            $accounts->current($user);
            $ledger->wallet($user);
        }
        if (! $current->credits_started_at) {
            $settings->change((int) $current->revision, 'credits.started', $owner, function () use ($accounts): array {
                $free = $accounts->plan('free');
                DB::table('commercial_accounts')->update([
                    'plan_version_id' => $free->id, 'type' => 'free', 'status' => 'active',
                    'interval' => null, 'ends_at' => null, 'scheduled_change' => null,
                    'retention' => null, 'recovery' => null, 'last_payment_at' => null,
                    'last_payment_reference' => null, 'updated_at' => now('UTC'),
                ]);
                DB::table('commercial_grants')->delete();
                DB::table('commercial_payments')->delete();
                DB::table('commercial_plan_versions')->where('id', '<>', $free->id)->delete();
                $removed = DB::table('commercial_plans')->where('id', '<>', $free->plan_id)->delete();
                DB::table('commercial_settings')->where('id', 1)->update(['credits_started_at' => now('UTC')]);

                return ['removed_plans' => $removed, 'wallets' => DB::table('commercial_credit_wallets')->count()];
            });
        }

        return self::SUCCESS;
    }
}
