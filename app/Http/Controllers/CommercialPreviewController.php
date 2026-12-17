<?php

namespace App\Http\Controllers;

use App\Domain\Commercial\CommercialSettings;
use App\Domain\Commercial\CreditPackages;
use App\Domain\Commercial\Payments\ProviderSettings;
use App\Domain\Commercial\PublicCatalog;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class CommercialPreviewController extends Controller
{
    public function __invoke(string $slug, Request $request, CommercialSettings $commercial, PublicCatalog $catalog): View
    {
        $settings = $commercial->current();
        abort_unless($settings->public_api_enabled, 404);
        $language = $request->query('language', 'en');
        $currency = $request->query('currency', $settings->default_currency);
        abort_unless(in_array($language, ['en', 'fr', 'es'], true) && is_string($currency), 404);
        $plan = $catalog->plans($settings, $currency, $language)[$slug] ?? null;
        abort_unless($plan !== null, 404);

        return view('commercial.preview', [...compact('plan', 'language', 'currency'),
            'paymentProviders' => app(ProviderSettings::class)->choices($currency),
            'creditPrice' => app(CreditPackages::class)->current($slug, false),
        ]);
    }
}
