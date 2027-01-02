<?php

declare(strict_types=1);

namespace App\Http\Controllers\Owner;

use App\Domain\MarketData\ExchangeMarketRules;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class MarketRuleFallbackController extends Controller
{
    public function index(): View
    {
        $records = DB::table('exchange_market_rule_fallbacks')->orderByRaw('CASE WHEN value IS NULL AND quantity_only = false THEN 0 ELSE 1 END')
            ->orderBy('exchange')->orderBy('symbol')->orderBy('rule')->paginate(100);

        return view('owner.market-rule-fallbacks', [
            'records' => $records,
            'pending' => DB::table('exchange_market_rule_fallbacks')->whereNull('value')->where('quantity_only', false)->count(),
        ]);
    }

    public function update(Request $request, int $rule): RedirectResponse
    {
        $table = DB::table('exchange_market_rule_fallbacks')->where('id', $rule);
        $record = (clone $table)->firstOrFail();
        $cost = $record->rule === 'cost_min';
        $data = $request->validate([
            'condition' => ['sometimes', 'required', $cost ? 'in:fixed,quantity_only,unknown' : 'in:fixed'],
            'value' => ['nullable', 'string', 'regex:/^(?:0|[1-9][0-9]{0,17})(?:\.[0-9]{1,18})?$/D', 'regex:/[1-9]/'],
            'source_url' => ['nullable', 'string', 'url:https', 'max:2048'],
        ]);
        $condition = $data['condition'] ?? 'fixed';
        $value = $data['value'] ?? null;
        $url = $data['source_url'] ?? null;
        if (($condition === 'fixed') !== ($value !== null)) {
            throw ValidationException::withMessages(['value' => 'Enter a positive value for a fixed minimum. Leave it blank for other conditions.']);
        }
        if (($condition !== 'unknown' && ! $url)
            || ($condition === 'quantity_only' && ! ExchangeMarketRules::validQuantitySource($record->exchange, $url))) {
            throw ValidationException::withMessages(['source_url' => 'Provide an official HTTPS source confirming this rule. Crypto.com always requires its USD floor.']);
        }
        $table->update([
            'value' => $value, 'source_url' => $url,
            'quantity_only' => $condition === 'quantity_only',
            'reviewed_at' => $condition === 'unknown' ? null : now(), 'updated_at' => now(),
        ]);

        return redirect()->route('owner.market-rule-fallbacks')->with('status', 'Market rule fallback updated.');
    }
}
