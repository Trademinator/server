<?php

declare(strict_types=1);

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class MarketRuleFallbackController extends Controller
{
    public function index(): View
    {
        $records = DB::table('exchange_market_rule_fallbacks')->orderByRaw('CASE WHEN value IS NULL THEN 0 ELSE 1 END')
            ->orderBy('exchange')->orderBy('symbol')->orderBy('rule')->paginate(100);

        return view('owner.market-rule-fallbacks', [
            'records' => $records,
            'pending' => DB::table('exchange_market_rule_fallbacks')->whereNull('value')->count(),
        ]);
    }

    public function update(Request $request, int $rule): RedirectResponse
    {
        $data = $request->validate([
            'value' => ['required', 'regex:/^(?:0|[1-9][0-9]{0,17})(?:\.[0-9]{1,18})?$/D/', 'regex:/[1-9]/'],
            'source_url' => ['required', 'url:https', 'max:2048'],
        ]);
        $updated = DB::table('exchange_market_rule_fallbacks')->where('id', $rule)->update([
            'value' => $data['value'], 'source_url' => $data['source_url'],
            'reviewed_at' => now(), 'updated_at' => now(),
        ]);
        abort_unless($updated, 404);

        return redirect()->route('owner.market-rule-fallbacks')->with('status', 'Market rule fallback updated.');
    }
}
