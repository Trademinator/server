<?php

namespace App\Http\Controllers\Owner;

use App\Domain\Commercial\CommercialSettings;
use App\Domain\Commercial\Payments\ProviderSettings;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;

final class PaymentProviderController extends Controller
{
    public function index(): View
    {
        $escalated = DB::table('commercial_diagnostics')->where('category', 'payments')->where('status', 'review')->select('reference');

        return view('owner.commercial.providers', [
            'revision' => app(CommercialSettings::class)->current()->revision,
            'providers' => DB::table('commercial_payment_providers')->get(['id', 'provider', 'environment', 'enabled', 'recurring_enabled', 'currencies'])->keyBy('id'),
            'currencies' => DB::table('commercial_currencies')->where('enabled', true)->orderBy('code')->pluck('code'),
            'reviews' => DB::table('commercial_payment_checkouts')->where('status', 'review')->whereIn(DB::raw('COALESCE(purchase_id, id)'), $escalated)
                ->get(['id', 'user_id', 'provider', 'environment', 'purchase_id', 'remote_id', 'review_reason'])
                ->concat(DB::table('commercial_payment_attempts')->where('status', 'review')->whereIn(DB::raw('COALESCE(purchase_id, id)'), $escalated)
                    ->get(['id', 'user_id', 'provider', 'environment', 'purchase_id', 'remote_id', 'review_reason'])),
        ]);
    }

    public function update(string $provider, string $environment, Request $request, ProviderSettings $settings): RedirectResponse
    {
        $data = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'enabled' => ['required', 'boolean'], 'recurring_enabled' => ['required', 'boolean'],
            'currencies' => ['required', 'array', 'min:1'], 'currencies.*' => ['required', 'string', 'size:3'],
            'secret_key' => ['nullable', 'string', 'max:1000'], 'webhook_secret' => ['nullable', 'string', 'max:1000'],
            'client_id' => ['nullable', 'string', 'max:1000'], 'client_secret' => ['nullable', 'string', 'max:1000'],
            'webhook_id' => ['nullable', 'string', 'max:180'], 'merchant_id' => ['nullable', 'string', 'max:180']]);
        try {
            $settings->update($provider, $environment, $data, $request->user()->getKey());
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['provider' => $exception->getMessage()]);
        }

        return to_route('owner.commercial.providers.index')->with('status', 'Payment provider saved.');
    }
}
