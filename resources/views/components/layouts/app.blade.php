@props(['wide' => false])
<x-layouts.app.sidebar :title="$title ?? null" :wide="$wide">
    <x-container class="[grid-area:main] max-w-full py-6 lg:py-8">
        <x-time-display-switch />
        @if ($disclosuresRequired ?? false)
            <aside role="alert" class="mb-6 rounded-xl border-2 border-red-400 bg-red-800 p-6 text-white">
                <h2 class="text-2xl font-bold">{{ __('Action required: trading disclosures not accepted') }}</h2>
                <p class="mt-2 text-lg">{{ __('You must accept the current terms, privacy and risk disclosures before live trading.') }}</p>
                <a class="mt-4 inline-block rounded-lg border border-white bg-red-600 px-5 py-3 font-bold text-white no-underline hover:bg-red-700" href="{{ route('settings.profile.edit') }}#disclosures">{{ __('Review and accept on your profile page') }}</a>
            </aside>
        @endif
        {{ $slot }}
    </x-container>
</x-layouts.app.sidebar>
