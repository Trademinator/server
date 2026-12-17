<?php

namespace App\Http\Controllers;

use App\Domain\Commercial\CreditLedger;
use App\Domain\Commercial\DocumentAcceptance;
use App\Domain\Commercial\Payments\PaymentProcessing;
use App\Jobs\ProcessCommercialPayment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;
use JsonException;
use Throwable;

final class CommercialPaymentController extends Controller
{
    public function store(Request $request, PaymentProcessing $payments): RedirectResponse
    {
        $data = $request->validate([
            'request_id' => ['required', 'uuid'], 'package' => ['required', 'string', 'max:32'],
            'kind' => ['required', 'in:one_time,initial,resume,switch'], 'provider' => ['required', 'in:stripe,paypal'],
            'environment' => ['required', 'in:sandbox,live'], 'currency' => ['required', 'string', 'size:3'],
            'tax_quote_hash' => ['nullable', 'string', 'size:64'],
            'price_id' => ['required', 'uuid'], 'amount_minor' => ['required', 'integer', 'min:1'], 'confirm' => ['accepted'],
        ]);
        $data['amount_minor'] = (int) $data['amount_minor'];
        try {
            $checkout = DB::transaction(function () use ($payments, $data, $request) {
                DocumentAcceptance::record($request, $request->user(), $data['kind'] === 'one_time' ? ['terms', 'privacy', 'purchase'] : ['terms', 'privacy', 'purchase', 'recurring']);

                return $payments->prepare($request->user(), $data, ['ip' => $request->ip(),
                    'user_agent' => mb_substr((string) $request->userAgent(), 0, 1000), 'channel' => 'web', 'language' => app()->getLocale()]);
            }, 3);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['purchase' => $exception->getMessage()]);
        }
        try {
            $payments->processCheckout($checkout->id);
        } catch (Throwable $exception) {
            report($exception);

            return to_route('payments.show', $checkout->id)->with('status', __('The provider has not responded yet. Your purchase remains pending.'));
        }
        $checkout = $payments->checkout($checkout->id);
        if ($checkout->status === 'pending' && $checkout->approval_url) {
            return redirect()->away($checkout->approval_url);
        }

        return to_route('payments.show', $checkout->id);
    }

    /** Provider return URLs are read-only. They never confirm, capture or issue anything. */
    public function show(string $checkout, Request $request, CreditLedger $ledger): View
    {
        $record = DB::table('commercial_payment_checkouts')->where('id', $checkout)->where('user_id', $request->user()->getKey())->first();
        abort_unless($record, 404);
        $purchase = $record->purchase_id ? DB::table('commercial_credit_purchases')->where('id', $record->purchase_id)->first() : null;

        return view('commercial.payment', ['checkout' => $record, 'purchase' => $purchase,
            'attempt' => $record->purchase_id ? DB::table('commercial_payment_attempts')->where('purchase_id', $record->purchase_id)->orderByDesc('number')->first() : null,
            'balance' => $ledger->balance($request->user()), 'receipt' => json_decode($purchase?->receipt ?? 'null', true)]);
    }

    public function refresh(string $checkout, Request $request): RedirectResponse
    {
        $record = DB::table('commercial_payment_checkouts')->where('id', $checkout)->where('user_id', $request->user()->getKey())->first();
        abort_unless($record, 404);
        ProcessCommercialPayment::dispatch('checkout', $checkout);
        DB::table('commercial_payment_attempts')->where('purchase_id', $record->purchase_id)->whereIn('status', ['prepared', 'pending'])
            ->pluck('id')->each(fn (string $id) => ProcessCommercialPayment::dispatch('attempt', $id));

        return to_route('payments.show', $checkout)->with('status', __('Payment status check requested.'));
    }

    public function webhook(string $provider, string $environment, Request $request, PaymentProcessing $payments): JsonResponse
    {
        abort_if(strlen($request->getContent()) > 262144, 413);
        $headers = [];
        foreach ($request->headers->all() as $key => $values) {
            $headers[strtolower($key)] = $values[0] ?? '';
        }
        try {
            $payments->webhook($provider, $environment, $request->getContent(), $headers);
        } catch (InvalidArgumentException|JsonException) {
            return response()->json(['error' => 'Invalid webhook.'], 400);
        }

        return response()->json(['received' => true]);
    }
}
