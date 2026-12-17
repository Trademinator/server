<?php

namespace App\Http\Controllers;

use App\Domain\Commercial\Billing\InternalInvoiceProvider;
use App\Domain\Commercial\CreditLedger;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class CreditReportController
{
    private function dates(Request $request): array
    {
        $request->validate(['from' => 'sometimes|date_format:Y-m-d', 'to' => 'sometimes|date_format:Y-m-d']);
        $end = CarbonImmutable::parse($request->input('to', today('UTC')->toDateString()), 'UTC')->addDay();
        $start = CarbonImmutable::parse($request->input('from', $end->subDays(30)->toDateString()), 'UTC');
        abort_unless($start < $end && $end <= $start->addDays(366), 422, 'Choose between 1 and 366 days.');

        return [$start, $end];
    }

    private function csv(string $name, array $header, iterable $rows)
    {
        return response()->streamDownload(function () use ($header, $rows) {
            $stream = fopen('php://output', 'w');
            fputcsv($stream, $header, ',', '"', '');
            foreach ($rows as $row) {
                fputcsv($stream, array_values((array) $row), ',', '"', '');
            }
            fclose($stream);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    public function statement(Request $request, CreditLedger $ledger)
    {
        [$start,$end] = $this->dates($request);
        $request->validate(['kind' => 'sometimes|nullable|in:issue,debit,reversal,revocation', 'format' => 'sometimes|in:csv']);
        $query = DB::table('commercial_credit_entries as e')->join('commercial_credit_allocations as a', 'a.entry_id', '=', 'e.id')
            ->join('commercial_credit_lots as l', 'l.id', '=', 'a.lot_id')
            ->where('e.user_id', $request->user()->getKey())->where('e.created_at', '>=', $start)->where('e.created_at', '<', $end)
            ->when($request->filled('kind'), fn ($q) => $q->where('e.kind', $request->input('kind')))
            ->select('e.created_at', 'e.sequence', 'e.kind', 'l.origin', 'a.delta', 'a.loss_delta', 'e.balance_after', 'a.lot_id')
            ->orderByDesc('e.sequence')->orderBy('a.lot_id');
        if ($request->input('format') === 'csv') {
            $latest = DB::table('commercial_credit_wallets')->where('user_id', $request->user()->getKey())->value('revision') ?? 0;
            $query->where('e.sequence', '<=', $latest);
            return $this->csv('statement.csv', ['UTC', 'Sequence', 'Activity', 'Source', 'Credit change', 'Loss credits', 'Balance after entry', 'Lot'], $query->lazy(500));
        }
        $days = (clone $query)->reorder()->select(DB::raw('date(e.created_at) as day, sum(a.delta) as change_total'))
            ->groupByRaw('date(e.created_at)')->orderByDesc('day')->paginate(10)->withQueryString();
        $details = collect();
        if ($days->count()) {
            $details = $query->reorder()->select(DB::raw('substr(e.created_at,1,13) as hour_key, e.kind, l.origin, sum(a.delta) as delta'))->groupByRaw('substr(e.created_at,1,13), e.kind, l.origin')->orderByDesc('hour_key')->where('e.created_at', '>=', $days->getCollection()->last()->day)
                ->where('e.created_at', '<', CarbonImmutable::parse($days->getCollection()->first()->day, 'UTC')->addDay())
                ->get()->groupBy(fn ($row) => substr($row->hour_key, 0, 10));
        }
        $balance = $ledger->balance($request->user());

        return view('commercial.statement', compact('days', 'details', 'balance', 'start', 'end'));
    }

    public function owner(Request $request, InternalInvoiceProvider $pdf)
    {
        [$start,$end] = $this->dates($request);
        $request->validate(['environment' => 'sometimes|in:live,sandbox', 'currency' => 'nullable|in:CAD,USD', 'format' => 'sometimes|in:csv,pdf']);
        $env = $request->input('environment', 'live');
        $currency = $request->input('currency');
        $rows = [];
        $add = function ($period, $unit, $metric, $value) use (&$rows) {
            $rows[] = [$period, $unit, $metric, $value];
        };
        $prior = $start->subDays((int) $start->diffInDays($end));
        foreach ([[$start, $end], [$prior, $start]] as [$a,$b]) {
            $period = $a->toDateString().' to '.$b->subDay()->toDateString();
            $range = fn ($q, $column) => $q->where($column, '>=', $a)->where($column, '<', $b);
            $docs = $range(DB::table('commercial_documents')->where('environment', $env), 'created_at')->when($currency, fn ($q) => $q->where('currency', $currency));
            foreach ($docs->selectRaw("currency, count(distinct case when original_id is null then user_id end) buyers,
 sum(case when kind='invoice' then subtotal_minor else -cast(subtotal_minor as signed) end) revenue,
 sum(case when kind='invoice' then tax_minor else -cast(tax_minor as signed) end) taxes,
 sum(case when purpose_key like 'refund:%' then total_minor else 0 end) refunds")->groupBy('currency')->get() as $d) {
                $add($period, $d->currency, 'Paying customers', $d->buyers);
                $add($period, $d->currency, 'Net sales before fees', $d->revenue);
                $add($period, $d->currency, 'Net tax', $d->taxes);
                $add($period, $d->currency, 'Refunds and reversals', $d->refunds);
            }
            // Attribute the latest known fee to the original invoice only, even after corrections.
            $fees = $range(DB::table('commercial_money_states as m')->join('commercial_documents as d', 'd.purchase_id', '=', 'm.purchase_id')
                ->whereNull('d.original_id')->where('m.environment', $env)->whereNotNull('m.fee_currency')->whereNotNull('m.fee_minor'), 'd.created_at');
            foreach ($fees->when($currency, fn ($q) => $q->where('m.fee_currency', $currency))->groupBy('m.fee_currency')->selectRaw('m.fee_currency, sum(m.fee_minor) as fees')->get() as $f) {
                $add($period, $f->fee_currency, 'Known provider fees', $f->fees);
            }
            $credits = $range(DB::table('commercial_credit_allocations as a')->join('commercial_credit_lots as l', 'l.id', '=', 'a.lot_id')
                ->where('l.environment', $env), 'a.created_at')->when($currency, fn ($q) => $q->where('l.currency', $currency));
            foreach ($credits->groupBy('l.currency')->selectRaw('l.currency, sum(a.delta) as movement, sum(a.loss_delta) as losses')->get() as $c) {
                $add($period, $c->currency, 'Purchased credit change', $c->movement);
                $add($period, $c->currency, 'Commercial loss in credits', $c->losses);
            }
            foreach ($range(DB::table('commercial_credit_allocations as a')->join('commercial_credit_lots as l', 'l.id', '=', 'a.lot_id')->where('l.environment', 'internal'), 'a.created_at')
                ->groupBy('l.origin')->selectRaw('l.origin, sum(a.delta) as movement')->get() as $c) {
                $add($period, 'Internal', $c->origin.' net credits', $c->movement);
            }
            $add($period, 'All', 'New accounts', $range(DB::table('users'), 'created_at')->count());
        }
        $active = DB::table('commercial_recurring_subscriptions as s')->join('commercial_payment_agreements as p', 'p.subscription_id', '=', 's.id')
            ->whereColumn('s.user_id', 'p.user_id')->where('s.status', 'active')->where('p.status', 'active')->where('p.environment', $env)
            ->when($currency, fn ($q) => $q->where('s.currency', $currency))->groupBy('s.currency')->selectRaw('s.currency, count(*) as subscribers, sum(s.amount_minor) as mrr');
        foreach ($active->get() as $s) {
            $add('Current', $s->currency, 'Subscribers', $s->subscribers);
            $add('Current', $s->currency, 'MRR', $s->mrr);
            $add('Current', $s->currency, 'ARR', bcmul((string) $s->mrr, '12', 0));
        }
        if ($request->input('format') === 'csv') {
            return $this->csv('commercial-'.$env.'.csv', ['UTC period', 'Currency or scope', 'Metric (money in minor units)', 'Value'], $rows);
        }
        if ($request->input('format') === 'pdf') {
            $lines = ['Commercial report - '.$env.' - UTC - money in minor units', ''];
            foreach ($rows as $row) {
                $lines[] = implode('   ', $row);
            }

            return response($pdf->renderPages(array_chunk($lines, 46)), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="commercial-'.$env.'.pdf"']);
        }
        $campaigns = DB::table('commercial_campaigns as c')->select('c.*')->selectSub(DB::table('commercial_redemptions')->whereColumn('campaign_id','c.id')->selectRaw('count(*)'),'used')->latest()->paginate(20)->withQueryString();
        $grants = DB::table('commercial_credit_entries as e')->join('commercial_credit_lots as l','l.entry_id','=','e.id')->where('l.origin','owner_grant')->latest('e.created_at')->limit(20)->get(['e.*']);

        return view('owner.commercial.credits',compact('campaigns','grants','rows','start','end','env','currency'));
    }
}
