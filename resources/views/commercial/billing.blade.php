<x-layouts.app :title="__('Billing and invoices')">
    <div class="commerce owner-page commerce-billing">
        <section class="owner-panel">
                <p><a href="{{ route('credits.statement') }}">Credit statement and promotion codes</a></p>
                <h1>{{ __('Billing and invoices') }}</h1>
                @if(session('status'))<p role="status">{{ session('status') }}</p>@endif
                @foreach($errors->all() as $error)<p role="alert">{{ $error }}</p>@endforeach
                <p>{{ __('Package prices exclude tax. Your billing address determines the applicable configured taxes. A business tax ID does not automatically grant an exemption.') }}</p>
                <x-form method="put" :action="route('billing.update')">
                    @foreach(['name' => 'Billing name', 'country' => 'Country (two-letter code)', 'province' => 'Province / state', 'postal_code' => 'Postal code', 'address' => 'Street address and city', 'business_name' => 'Business name (optional)', 'tax_id' => 'Tax ID (optional)'] as $field => $label)
                        <p><label>{{ __($label) }} <input name="{{ $field }}" value="{{ old($field, $profile[$field] ?? '') }}" @required(! in_array($field, ['business_name', 'tax_id']))></label></p>
                    @endforeach
                    <button>{{ __('Save billing address') }}</button>
                </x-form>
        </section>
        <section class="owner-panel">
            <h2>{{ __('Invoices and credit notes') }}</h2>
                <x-form method="post" :action="route('billing.bulk')">
                    <div class="owner-scroll" tabindex="0"><table class="owner-table"><thead><tr><th>{{ __('Select') }}</th><th>{{ __('Document') }}</th><th>{{ __('Date') }}</th><th>{{ __('Total') }}</th></tr></thead><tbody>
                    @foreach($documents as $document)
                        <tr><td><input type="checkbox" name="documents[]" value="{{ $document->id }}" aria-label="{{ $document->number }}"></td>
                            <td><a href="{{ route('billing.download', $document->id) }}">{{ $document->number }}.pdf</a></td><td>{{ $document->created_at }} UTC</td>
                            <td>{{ $document->currency }} {{ \App\Domain\Commercial\CreditPackages::money($document->total_minor) }}</td></tr>
                    @endforeach
                    </tbody></table></div>
                    <button>{{ __('Download selected documents as PDF') }}</button>
                </x-form>
                {{ $documents->links() }}
                <a href="{{ route('subscription.index') }}">{{ __('Back to subscription') }}</a>
        </section>
    </div>
</x-layouts.app>
