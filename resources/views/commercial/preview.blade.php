@php
    [$month, $year, $included, $excluded, $notice, $back] = match ($language) {
        'fr' => ['Achat unique', 'Abonnement mensuel', 'Taxes comprises', 'Taxes en sus', 'Aperçu du forfait. Les achats ne sont pas encore disponibles.', 'Accueil'],
        'es' => ['Compra única', 'Suscripción mensual', 'Impuestos incluidos', 'Impuestos no incluidos', 'Vista previa del plan. Las compras aún no están disponibles.', 'Inicio'],
        default => ['One-time purchase', 'Monthly recurring purchase', 'Tax included', 'Tax excluded', 'Plan preview. Checkout is not available yet.', 'Home'],
    };
@endphp
<x-layouts.auth :title="$plan['name']">
    <main lang="{{ $language }}" class="commerce-checkout owner-page commerce space-y-6 text-gray-900 dark:text-gray-100">
        <x-auth-header :title="$plan['name']" :description="$plan['description']" />
        <ul class="space-y-2">
            @foreach($plan['feature_descriptions'] as $feature)
                <li>{{ $feature }}</li>
            @endforeach
        </ul>
        <p>{{ number_format($plan['credits']) }} {{ __('credits per purchase') }}</p>
        <dl>
            @foreach (['one_time' => $month, 'recurring' => $year] as $key => $label)
                <div class="flex flex-wrap items-center justify-between gap-4">
                    <dt>{{ $label }}</dt><dd class="font-semibold">{{ $currency }} {{ $plan['pricing'][$key] }}</dd>
                </div>
            @endforeach
        </dl>
        <p class="text-sm">{{ $plan['pricing']['tax_inclusive'] ? $included : $excluded }}</p>
        @if ($plan['purchasable'] && $paymentProviders)
            @auth
                <div class="commerce-pair">
                    @foreach ($paymentProviders as $paymentProvider)
                        @foreach (['one_time', 'initial'] as $paymentKind)
                            @if ($paymentKind === 'one_time' || $paymentProvider['recurring'])
                                @include('commercial.payment-form', ['paymentPackage' => $plan['slug'], 'paymentPriceId' => $creditPrice->id,
                                    'paymentAmount' => \App\Domain\Commercial\CreditPackages::minor($plan['pricing'][$paymentKind === 'one_time' ? 'one_time' : 'recurring']),
                                    'paymentCurrency' => $currency])
                            @endif
                        @endforeach
                    @endforeach
                </div>
            @else
                <a href="{{ route('login') }}">{{ __('Sign in to purchase credits') }}</a>
            @endauth
        @else
            <p>{{ $notice }}</p>
        @endif
        @unless ($plan['purchasable'])<p>{{ __('Reference prices. Purchases are not enabled.') }}</p>@endunless
        @if ($currency !== 'USD')<p>{{ __('Currency eligibility depends on your verified billing country.') }}</p>@endif
        <a class="underline" href="{{ route('home') }}">{{ $back }}</a>
    </main>
</x-layouts.auth>
