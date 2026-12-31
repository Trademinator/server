<x-layouts.app :title="__('Profile | Settings')">
<section class="w-full">
    @include('partials.settings-heading')

    <x-settings.layout :full-width="true" :heading="__('Profile')" :subheading="__('Update your name, email address and timezone')">
        @if (session('status'))
            <p role="status" class="mb-6 rounded-lg bg-green-100 p-4 text-green-900 dark:bg-green-950 dark:text-green-100">{{ session('status') === 'profile-updated' ? __('Profile saved.') : session('status') }}</p>
        @endif
        <x-form method="post" :action="route('settings.notices')" class="mb-8 space-y-4 rounded-xl border border-gray-300 p-6 dark:border-gray-600">
            <h3 class="text-lg font-semibold">Optional email notifications</h3>
            @foreach (['grants' => 'Credit grants', 'compensation' => 'Outage compensation', 'monthly' => 'Monthly balance', 'marketing' => 'Offers from OKay Inc.'] as $key => $label)
                <label class="flex items-start gap-3 leading-relaxed"><input class="mt-1 size-5 shrink-0" type="checkbox" name="{{ $key }}" value="1" @checked($preferences?->{$key} ?? false)> {{ $label }}</label>
            @endforeach
            <input type="hidden" name="coverage_preferences" value="1">
            @foreach (['credit_advisory'=>'Three days of paid coverage remaining','credit_warning'=>'One day of paid coverage remaining','credit_restored'=>'Full paid coverage restored'] as $key=>$label)
                <label class="flex items-start gap-3 leading-relaxed"><input class="mt-1 size-5 shrink-0" type="checkbox" name="{{ $key }}" value="1" @checked($preferences?->{$key} ?? true)> {{ __($label) }}</label>
            @endforeach
            <p>{{ __('One-hour warnings, partial loss and exhaustion emails are always sent.') }}</p>
            <x-button>Save notification preferences</x-button>
        </x-form>
        <x-form method="put" action="{{ route('settings.profile.update') }}" class="my-6 w-full space-y-6">
            <section id="disclosures" class="space-y-4 rounded-xl border border-gray-300 p-6 dark:border-gray-600">
                <h3 class="text-xl font-semibold">{{ __('Trading terms, privacy and risk disclosures') }}</h3>
                @if ($disclosuresCurrent)
                    <p role="status" class="font-semibold text-green-700 dark:text-green-300">{{ __('All current disclosures have been accepted.') }}</p>
                @else
                    <p>{{ __('Read and check all three disclosures, then click Save below to record your acceptance.') }}</p>
                @endif
                <div class="grid gap-6 xl:grid-cols-3">
                    @include('commercial.accept', ['documents' => \App\Domain\Commercial\DocumentAcceptance::LIVE, 'accepted' => $disclosuresCurrent, 'required' => false])
                </div>
            </section>
            <h3 class="text-lg font-semibold">{{ __('Profile details') }}</h3>
            <x-input type="text" :label="__('Name')" :value="$user->name" name="name" required autofocus autocomplete="name" />

            <div>
                <x-input type="email" :label="__('Email')" :value="$user->email" name="email" required autocomplete="email" />

                @if (auth()->user() instanceof \Illuminate\Contracts\Auth\MustVerifyEmail &&! auth()->user()->hasVerifiedEmail())
                    <div>
                        <x-text class="mt-4">
                            {{ __('Your email address is unverified.') }}

                            <x-button variant="link" :formaction="route('verification.store')" name="_method" value="post">
                                {{ __('Click here to re-send the verification email.') }}
                            </x-button>
                        </x-text>

                        @if (session('status') === 'verification-link-sent')
                            <x-text class="mt-2 font-medium !dark:text-green-400 !text-green-600">
                                {{ __('A new verification link has been sent to your email address.') }}
                            </x-text>
                        @endif
                    </div>
                @endif
            </div>

            <x-field>
                <x-label for="timezone">{{ __('Timezone') }}</x-label>
                <x-select name="timezone" :value="$user->timezone" aria-describedby="timezone-help" class="dark:bg-gray-900 dark:text-gray-100">
                    <option value="" @selected(old('timezone', $user->timezone) === null || old('timezone', $user->timezone) === '')>{{ __('Automatic (browser timezone)') }}</option>
                    @foreach ($timezones as $timezone)
                        <option value="{{ $timezone }}" @selected(old('timezone', $user->timezone) === $timezone)>{{ str_replace('_', ' ', $timezone) }}</option>
                    @endforeach
                </x-select>
                <x-error for="timezone" />
                <p id="timezone-help" class="text-sm text-gray-500 dark:text-gray-400">{{ __('Local time uses this timezone, including daylight-saving changes. Automatic uses the timezone of your browser. The Local / UTC switch changes how times are displayed across pages.') }}</p>
            </x-field>

            <div class="flex items-center gap-4">
                <div class="flex items-center justify-end">
                    <x-button class="w-full">{{ __('Save') }}</x-button>
                </div>

                <x-action-message class="me-3" on="profile-updated">
                    {{ __('Saved.') }}
                </x-action-message>
            </div>
        </x-form>

        <p class="mt-6 text-sm">
            <a class="underline" href="{{ route('settings.exchange-keys.index') }}">{{ __('Manage exchange keys for market-data collection') }}</a>
        </p>

        <section class="mt-10 space-y-6">
            <div class="relative mb-5">
                <x-heading>{{ __('Delete account') }}</x-heading>
                <x-subheading>{{ __('End service and schedule removal of your profile') }}</x-subheading>
            </div>

            <x-button type="button" variant="danger" x-init="" x-on:click="$dispatch('modal:open', 'confirm_user_deletion')">
                {{ __('Delete account') }}
            </x-button>

            <x-modal id="confirm_user_deletion" :open="$errors->hasAny(['password', 'orders_acknowledged'])">
                <x-form method="delete" action="{{ route('settings.profile.destroy') }}" class="space-y-6">
                    <div>
                        <x-heading size="lg">{{ __('Are you sure you want to delete your account?') }}</x-heading>
                        <x-subheading>
                            {{ __('Deletion ends service, cancels recurring billing and forfeits unused credits. Profile removal is scheduled. Financial records and backups may remain. Local Client data is unchanged.') }}
                        </x-subheading>
                    </div>

                    <label><input type="checkbox" required name="orders_acknowledged" value="1"> I understand that outstanding exchange orders may remain open and execute. Trademinator will lose control of them and I remain responsible for them.</label>
                    <x-input type="password" :label="__('Password')" name="password" />

                    <div class="flex justify-end space-x-2">
                        <x-button variant="secondary" form="confirm_user_deletion_close">{{ __('Cancel') }}</x-button>
                        <x-button variant="danger">{{ __('Delete account') }}</x-button>
                    </div>
                </x-form>
            </x-modal>
        </section>
    </x-settings.layout>
</section>
</x-layouts.app>
