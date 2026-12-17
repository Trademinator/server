<?php

namespace App\Http\Controllers\Owner;

use App\Domain\Commercial\CommercialSettings;
use App\Http\Controllers\Controller;
use App\Http\Requests\Owner\CommercialSettingsRequest;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class CommercialController extends Controller
{
    public function index(CommercialSettings $commercial): View
    {
        $settings = $commercial->current();
        $plans = DB::table('commercial_plans as p')->join('commercial_plan_versions as v', function (JoinClause $join): void {
            $join->on('p.id', '=', 'v.plan_id')->on('p.current_version', '=', 'v.version');
        })->orderBy('p.sort_order')->orderBy('p.slug')
            ->get(['p.*', 'v.market_slots', 'v.monthly_onboardings', 'v.prices'])
            ->map(function (object $plan) use ($settings): object {
                $plan->name = json_decode($plan->translations, true, flags: JSON_THROW_ON_ERROR)['en']['name'];
                $plan->price = json_decode($plan->prices, true, flags: JSON_THROW_ON_ERROR)[$settings->default_currency] ?? null;

                return $plan;
            });

        return view('owner.commercial.index', [
            'paymentCheckoutEnabled' => DB::table('commercial_payment_providers')->where('enabled', true)->exists(),
            'packages' => DB::table('commercial_credit_packages')->orderBy('sort_order')->get(),
            'countryMappings' => DB::table('commercial_currencies')->where('enabled', true)->orderBy('code')->get(),
            'settings' => $settings, 'plans' => $plans, 'modes' => CommercialSettings::MODES,
            'currencies' => DB::table('commercial_currencies')->where('enabled', true)->orderBy('code')->pluck('code')->implode(', '),
            'audit' => DB::table('commercial_audit')->orderByDesc('revision')->paginate(10),
        ]);
    }

    public function update(CommercialSettingsRequest $request, CommercialSettings $commercial): RedirectResponse
    {
        $commercial->configure((string) $request->user()->getAuthIdentifier(), $request->validated());

        return to_route('owner.commercial.index')->with('status', 'Commercial settings saved.');
    }
}
