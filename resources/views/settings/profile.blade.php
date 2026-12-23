<x-layouts.app :title="__('Profile | Settings')">
<section class="w-full">
    @include('partials.settings-heading')

    <x-settings.layout :heading="__('Profile')" :subheading="__('Update your name, email address and timezone')">
        @php($preferences = \Illuminate\Support\Facades\DB::table('commercial_notice_preferences')->where('user_id', $user->getKey())->first())
        <x-form method="post" :action="route('settings.notices')">
            <h3>Optional email notifications</h3>
            @foreach (['grants' => 'Credit grants', 'compensation' => 'Outage compensation', 'monthly' => 'Monthly balance', 'marketing' => 'Offers from OKay Inc.'] as $key => $label)
                <label><input type="checkbox" name="{{ $key }}" value="1" @checked($preferences?->{$key} ?? false)> {{ $label }}</label>
            @endforeach
            <input type="hidden" name="coverage_preferences" value="1">
            @foreach (['credit_advisory'=>'Three days of paid coverage remaining','credit_warning'=>'One day of paid coverage remaining','credit_restored'=>'Full paid coverage restored'] as $key=>$label)
                <label><input type="checkbox" name="{{ $key }}" value="1" @checked($preferences?->{$key} ?? true)> {{ __($label) }}</label>
            @endforeach
            <p>{{ __('One-hour warnings, partial loss and exhaustion emails are always sent.') }}</p>
            <button>Save preferences</button>
        </x-form>
        @unless (\App\Domain\Commercial\DocumentAcceptance::current($user, \App\Domain\Commercial\DocumentAcceptance::LIVE))
            <x-form method="post" :action="route('settings.disclosures')">
                <h3>Live trading disclosures</h3>
                @include('commercial.accept', ['documents' => \App\Domain\Commercial\DocumentAcceptance::LIVE])
                <button>Accept disclosures</button>
            </x-form>
        @endunless
        <x-form method="put" action="{{ route('settings.profile.update') }}" class="my-6 w-full space-y-6">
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
