<?php

namespace App\Http\Controllers\Owner;

use App\Domain\Commercial\Billing\InvoiceProvider;
use App\Domain\Commercial\Billing\Invoices;
use App\Domain\Commercial\Billing\Reconciliation;
use App\Domain\Commercial\Billing\Refunds;
use App\Domain\Commercial\Billing\Taxes;
use App\Domain\Commercial\CommercialAccounts;
use App\Http\Controllers\Controller;
use App\Jobs\ReconcileCommercialFinance;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;

final class BillingController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate(['environment' => ['nullable', 'in:live,sandbox'], 'currency' => ['nullable', 'regex:/^[A-Z]{3}$/D']]);
        $environment = $filters['environment'] ?? 'live';
        $documents = DB::table('commercial_documents')->where('environment', $environment)
            ->when($filters['currency'] ?? null, fn ($query, $currency) => $query->where('currency', $currency))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(25)->withQueryString();
        $settings = DB::table('commercial_invoice_settings')->where('id', 1)->firstOrFail();

        return view('owner.commercial.billing', ['documents' => $documents, 'environment' => $environment,
            'settings' => $settings, 'issuer' => json_decode($settings->issuer, true),
            'rules' => DB::table('commercial_tax_rules')->orderByDesc('effective_at')->limit(100)->get(),
            'reviews' => DB::table('commercial_finance_reviews')->whereNull('resolved_at')
                ->where(fn ($q) => $q->whereNull('purchase_id')->orWhereExists(fn ($d) => $d->selectRaw('1')->from('commercial_diagnostics')
                    ->whereColumn('reference', 'commercial_finance_reviews.purchase_id')->where('category', 'payments')->where('status', 'review'))
                    ->orWhereNotExists(fn ($p) => $p->selectRaw('1')->from('commercial_credit_purchases')->whereColumn('id', 'commercial_finance_reviews.purchase_id')))
                ->orderBy('created_at')->limit(100)->get(),
            'refunds' => DB::table('commercial_refund_requests')->orderByDesc('created_at')->limit(100)->get(),
            'disputes' => DB::table('commercial_disputes')->where('environment', $environment)->orderByDesc('updated_at')->limit(100)->get()]);
    }

    public function settings(Request $request, Taxes $taxes): RedirectResponse
    {
        try {
            $taxes->settings($request->only(['revision', 'name', 'address', 'tax_registration', 'live_ready']), $request->user()->getKey());
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['billing' => $exception->getMessage()]);
        }

        return back()->with('status', __('Billing settings saved.'));
    }

    public function taxRule(Request $request, Taxes $taxes): RedirectResponse
    {
        $taxes->addRule($request->only(['name', 'country', 'province', 'rate_ppm', 'effective_at', 'ends_at']), $request->user()->getKey());

        return back()->with('status', __('Tax rule scheduled. Existing documents are unchanged.'));
    }

    public function exemption(Request $request, Taxes $taxes): RedirectResponse
    {
        $data = $request->validate(['user_id' => ['required', 'uuid', 'exists:users,user_id'], 'until' => ['required', 'date', 'after:now'],
            'reason' => ['required', 'string', 'max:1000']]);
        try {
            $taxes->exemption(User::findOrFail($data['user_id']), $data['until'], $data['reason'], $request->user()->getKey());
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['exemption' => $exception->getMessage()]);
        }

        return back()->with('status', __('Tax exemption recorded.'));
    }

    public function reconcile(Request $request): RedirectResponse
    {
        $data = $request->validate(['purchase_id' => ['required', 'uuid', 'exists:commercial_credit_purchases,id']]);
        ReconcileCommercialFinance::dispatch('purchase', $data['purchase_id']);

        return back()->with('status', __('Payment reconciliation queued.'));
    }

    public function refund(Request $request, Reconciliation $reconciliation, Refunds $refunds): RedirectResponse
    {
        $data = $request->validate(['purchase_id' => ['required', 'uuid', 'exists:commercial_credit_purchases,id'],
            'request_id' => ['required', 'uuid'], 'reason' => ['required', 'string', 'in:confirmed_fraud'], 'details' => ['required', 'string', 'max:1000'],
            'fraud_confirmed' => ['required', 'accepted'], 'confirm' => ['accepted']]);
        $reconciliation->purchase($data['purchase_id']);
        try {
            $result = $refunds->request($data['purchase_id'], $data['reason'], $data['details'], $request->user()->getKey(), 'owner:'.$data['request_id']);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['refund' => $exception->getMessage()]);
        }

        return back()->with('status', $result ? __('Refund queued for the remaining refundable amount.') : __('No refundable amount, or a refund/dispute is already pending.'));
    }

    public function resolve(string $review, Request $request, CommercialAccounts $accounts): RedirectResponse
    {
        $data = $request->validate(['resolution' => ['required', 'string', 'max:1000']]);
        DB::transaction(function () use ($review, $data, $request, $accounts): void {
            $row = DB::table('commercial_finance_reviews')->where('id', $review)->lockForUpdate()->firstOrFail();
            if ($row->resolved_at) {
                return;
            }
            DB::table('commercial_finance_reviews')->where('id', $review)->update(['actor_id' => $request->user()->getKey(),
                'resolution' => $data['resolution'], 'resolved_at' => now('UTC'), 'updated_at' => now('UTC')]);
            $accounts->event($request->user(), 'finance.review_resolved', ['review_id' => $review, 'resolution' => $data['resolution']], $request->user()->getKey());
        });

        return back()->with('status', __('Review recorded. Monetary and credit records were not changed by this acknowledgment.'));
    }

    public function download(string $document, InvoiceProvider $provider): Response
    {
        $record = DB::table('commercial_documents')->where('id', $document)->firstOrFail();

        return response($provider->pdf([$record]), 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$record->number.'.pdf"', 'Cache-Control' => 'private, no-store']);
    }

    public function correct(string $document, Request $request, Invoices $invoices, Taxes $taxes): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000'], 'confirm' => ['accepted']]);
        $record = DB::table('commercial_documents')->where('id', $document)->firstOrFail();
        $profile = $taxes->profile(User::findOrFail($record->user_id));
        try {
            if (! $profile) {
                throw new InvalidArgumentException('Save the corrected customer billing address first.');
            }
            $invoices->correct($document, $profile, $data['reason'], $request->user()->getKey());
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['invoice' => $exception->getMessage()]);
        }

        return back()->with('status', __('Credit note and replacement invoice created.'));
    }
}
