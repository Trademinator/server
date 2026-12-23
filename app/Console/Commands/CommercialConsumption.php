<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\OutputInterface;

final class CommercialConsumption extends Command
{
    protected $signature = 'trademinator:commercial-consumption {--user= : Account UUID or email} {--hours=24} {--json}';

    protected $description = 'Reconcile market-hour debits and all credit movements for an account in UTC';

    public function handle(): int
    {
        $key = $this->option('user');
        $hours = $this->option('hours');
        if (! $key || ! ctype_digit($hours) || $hours < 1 || $hours > 8760 || ! ($user = User::where(Str::isUuid($key) ? 'user_id' : 'email', $key)->first())) {
            $this->error('Supply a valid account and 1 to 8760 hours.');

            return self::INVALID;
        }
        $id = $user->getKey();
        $from = now('UTC')->subHours((int) $hours)->startOfSecond();
        $entries = DB::table('commercial_credit_entries')->where('user_id', $id);
        $wallet = DB::table('commercial_credit_wallets')->where('user_id', $id)->first();
        $high = (int) (clone $entries)->max('sequence');
        $entries->where('sequence', '<=', $high);
        $opening = (int) (clone $entries)->where('created_at', '<', $from)->orderByDesc('sequence')->value('balance_after');
        $rows = DB::table('commercial_credit_entries as e')->leftJoin('commercial_market_terms as t', 'e.id', '=', 't.entry_id')
            ->leftJoin('commercial_market_access as a', 't.access_id', '=', 'a.id')->leftJoin('commercial_renewal_evidence as v', 't.id', '=', 'v.term_id')
            ->leftJoin('commercial_credit_lots as l', 'l.entry_id', '=', 'e.id')->where('e.user_id', $id)->where('e.sequence', '<=', $high)->where('e.created_at', '>=', $from)
            ->select('e.sequence', 'e.created_at', 'e.id', 'e.kind', 'l.origin', 'e.delta', 'e.balance_after', 'e.operation_key', 't.id as term', 't.starts_at', 't.paid_hour_starts_at', 't.ends_at', 't.activation_bonus', 'v.executed_at', 'v.position', 'v.fallback', 'a.exchange_class', 'a.symbol');
        $closing = $opening;
        $movements = $hourly = $markets = [];
        $debits = 0;
        $errors = (int) ($high !== (int) ($wallet->revision ?? 0));
        $first = true;
        $json = $this->option('json');
        if ($json) {
            $this->output->write('{"entries":[');
        }
        foreach ($rows->lazyById(200, 'e.sequence', 'sequence') as $r) {
            $kind = $r->origin ?? $r->kind;
            $movements[$kind] = ($movements[$kind] ?? 0) + $r->delta;
            $closing += $r->delta;
            if ($closing != $r->balance_after || (bool) $r->term !== str_starts_with($r->operation_key, 'market-hour:')) {
                $errors++;
            }
            unset($r->operation_key);
            if ($r->term) {
                $debits++;
                $hour = substr($r->paid_hour_starts_at, 0, 13);
                $market = $r->exchange_class.' '.$r->symbol;
                $markets[$market] = ($markets[$market] ?? 0) + 1;
                $hourly[$hour] = ($hourly[$hour] ?? 0) + 1;
                if ($r->delta != -1) {
                    $errors++;
                }
            }
            $this->output->write(($json && ! $first ? ',' : '').json_encode($r, JSON_THROW_ON_ERROR), ! $json, OutputInterface::OUTPUT_RAW);
            $first = false;
        }
        $balance = (int) ($wallet->balance ?? 0);
        $ok = $errors === 0 && $balance === $closing;
        $summary = compact('ok', 'id', 'from', 'high', 'opening', 'movements', 'debits', 'hourly', 'markets', 'closing', 'balance', 'errors');
        $this->line(($json ? '],"summary":' : '').json_encode($summary, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).($json ? '}' : ''));

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
