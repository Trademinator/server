<?php

namespace App\Http\Controllers;

use App\Domain\Commercial\Billing\InvoiceProvider;
use App\Domain\Commercial\Billing\Taxes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class CommercialBillingController extends Controller
{
    public function index(Request $request, Taxes $taxes): View
    {
        $documents = DB::table('commercial_documents')->where('user_id', $request->user()->getKey())
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(25);

        return view('commercial.billing', ['documents' => $documents, 'profile' => $taxes->profile($request->user())]);
    }

    public function update(Request $request, Taxes $taxes): RedirectResponse
    {
        $taxes->saveProfile($request->user(), $request->only(['name', 'country', 'province', 'postal_code', 'address', 'business_name', 'tax_id']));

        return to_route('billing.index')->with('status', __('Billing address saved. Review your purchase again to see the current tax and total.'));
    }

    public function download(string $document, Request $request, InvoiceProvider $provider): Response
    {
        $record = DB::table('commercial_documents')->where('id', $document)->where('user_id', $request->user()->getKey())->first();
        abort_unless($record, 404);

        return response($provider->pdf([$record]), 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$record->number.'.pdf"', 'Cache-Control' => 'private, no-store']);
    }

    public function bulk(Request $request, InvoiceProvider $provider): Response
    {
        $data = $request->validate(['documents' => ['required', 'array', 'min:1', 'max:100'], 'documents.*' => ['required', 'uuid', 'distinct']]);
        $records = DB::table('commercial_documents')->where('user_id', $request->user()->getKey())->whereIn('id', $data['documents'])
            ->orderBy('created_at')->orderBy('id')->get();
        abort_unless($records->count() === count($data['documents']), 404);

        return response($provider->pdf($records->all()), 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="billing-documents.pdf"', 'Cache-Control' => 'private, no-store']);
    }
}
