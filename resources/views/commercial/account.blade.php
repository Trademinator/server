<x-layouts.app :title="__('Subscription')">
    <p><a href="{{ route('billing.index') }}">{{ __('Billing address and invoices') }}</a></p>
    @include('markets.guide-styles')
    <div class="dashboard-page commerce-account">
        <header class="dashboard-hero">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <p class="dashboard-eyebrow">{{ __('Subscription') }}</p>
                    <h1>{{ $planName }}</h1>
                    @if ($access['unrestricted'])
                        <p>{{ $mode === 'development' ? __('Development mode · No market limits') : __('Unrestricted access') }}</p>
                    @elseif ($access['grant_id'])
                        <p>{{ __('Complimentary access') }} · <x-display-time :value="$access['grant_end']" :fallback="__('Lifetime')" /></p>
                    @else
                        <p>{{ $paidCurrent ? ucfirst($account->interval).' · '.ucfirst($account->status) : __('Free membership') }}</p>
                    @endif
                    <p>{{ __('Your Client controls live trading. Changing a plan or market never enables it.') }}</p>
                </div>
                <a class="dashboard-button dashboard-button-light" href="{{ route('markets.index') }}">{{ __('Manage markets') }}</a>
            </div>
            @if ($paidCurrent)
                <p class="dashboard-contract">
                    {{ ucfirst($base->slug) }} · {{ $account->status === 'cancelling' || $scheduledGrant ? __('Paid access ends') : __('Next renewal') }}
                    <x-display-time :value="$account->ends_at" />
                </p>
            @elseif ($recoverUntil && now()->lte($recoverUntil))
                <p class="dashboard-contract">{{ __('Automatic market recovery available through') }} <x-display-time :value="$recoverUntil" /></p>
            @endif
        </header>
        <div class="pair-guide">
            @if ($coverage['renewing'])
                <section class="guide-notice" aria-label="{{ __('Paid market coverage') }}">
                    <h2>{{ __('Estimated paid market coverage') }}</h2>
                    <p>{{ __(':credits credits available for :count renewing markets.', ['credits'=>number_format($coverage['balance']), 'count'=>$coverage['renewing']]) }}</p>
                    @foreach (['first_at'=>'First loss of paid access','last_at'=>'End of all paid access'] as $field=>$label)
                        <p>{{ __($label) }} ·
                        @if ($coverage[$field] === null) {{ __('Beyond forecast range') }}
                        @elseif ($coverage[$field] <= time()) {{ __('Already reached') }}
                        @else <x-display-time :value="\Carbon\CarbonImmutable::createFromTimestampUTC($coverage[$field])" />
                        @endif
                        </p>
                    @endforeach
                    @if ($coverage['affected'])
                        <p>{{ __('Markets affected at first loss') }} · {{ $coverage['affected'] }} · {{ $coverage['first_market'] }}</p>
                    @endif
                    <small>{{ __('Assumes unchanged market activity and excludes future purchases.') }}</small>
                </section>
            @else
                <p>{{ __('No paid coverage forecast available.') }}</p>
            @endif
            @if (session('status'))
                <p role="status" class="guide-notice">{{ session('status') }}</p>
            @endif
            @if ($errors->any())
                <div role="alert" class="guide-notice guide-error">
                    @foreach ($errors->all() as $message)
                        <p>{{ $message }}</p>
                    @endforeach
                </div>
            @endif
            @if ($access['slug'] === 'credits')
                <div class="dashboard-stat">
                    <span>{{ __('Active markets') }}</span>
                    <strong>{{ count($active) }}</strong>
                </div>
                @if ($pending->isNotEmpty())
                    <section class="guide-panel">
                        <h2>{{ __('Preparing intelligence') }}</h2>
                        <p>{{ __('These markets use no hourly credits during preparation. We will notify you when each market is ready.') }}</p>
                        <ul>
                            @foreach ($pending as $item)
                                <li>{{ $item->class }} · {{ $item->symbol }}</li>
                            @endforeach
                        </ul>
                    </section>
                @endif
            @else
            <div class="guide-grid">
                <div class="dashboard-stat">
                    <span>{{ __('Markets in use') }}</span>
                    <strong>{{ $occupied }} / {{ $access['slots'] ?? __('Unlimited') }}</strong>
                    <small>{{ __(':count active markets', ['count' => count($active)]) }} · {{ __(':count pending', ['count' => $pending->count()]) }}</small>
                </div>
                <div class="dashboard-stat">
                    <span>{{ __('New market onboardings left') }}</span>
                    <strong>{{ $allowance['remaining'] ?? __('Unlimited') }}</strong>
                    @if ($allowance['remaining'] !== null && ($access['onboarding'] || $allowance['adjustment']))
                        <small>{{ __('Resets') }} <x-display-time :value="$allowance['reset_at']" /></small>
                    @else
                        <small>{{ __('Switching to a ready market uses no onboarding allowance.') }}</small>
                    @endif
                </div>
            </div>
            @endif

            <section class="guide-panel">
                <h2>{{ __('Account permissions') }}</h2>
                <ul>
                    <li>{{ $permissions['paper_trading'] ? __('Paper trading is available.') : __('Paper trading is unavailable.') }}</li>
                    <li>{{ $permissions['live_trading'] ? __('Eligible for live trading. The Client still requires separate authorization.') : __('Live trading is unavailable under your current access.') }}</li>
                    <li>{{ $permissions['human_training'] ? __('Human training is enabled for your account.') : __('Human training requires separate approval.') }}</li>
                </ul>
            </section>

            @if ($access['slug'] !== 'credits')
            @if ($pending->isNotEmpty())
                <section class="guide-panel">
                    <h2>{{ __('Pending markets') }}</h2>
                    @foreach ($pending as $item)
                        <article class="dashboard-attention-row">
                            <h3>{{ $item->class }} · {{ $item->symbol }}</h3>
                            @if ($item->current_market_id)
                                <p>{{ __('Current market') }} · {{ $active[$item->current_market_id] ?? __('Unavailable') }}</p>
                            @endif
                            @if ($item->ready_at && $item->deadline_at && now()->lt($item->deadline_at))
                                <p>{{ __('Ready. Confirm before') }} <x-display-time :value="$item->deadline_at" /></p>
                                <p class="guide-help">{{ __('Confirming replaces the current market. It does not authorize the Client to trade.') }}</p>
                            @elseif ($item->deadline_at && now()->gte($item->deadline_at))
                                <p>{{ __('Confirmation expired. The current market stays active.') }}</p>
                            @else
                                <p>{{ $item->kind === 'recovery' ? __('Waiting for market intelligence to recover.') : __('Preparing intelligence. We will notify you when it is ready. This market uses no hourly credits during preparation.') }}</p>
                                @if (! $item->current_market_id && $alternatives)
                                    <x-form method="post" :action="route('subscription.temporary')" class="guide-inline">
                                        <input type="hidden" name="reservation_id" value="{{ $item->id }}">
                                        <label>{{ __('Temporary market') }}
                                            <select name="ready_market_id" required>
                                                <option value="">{{ __('Choose a ready market') }}</option>
                                                @foreach ($alternatives as $id => $label)
                                                    <option value="{{ $id }}">{{ $label }}</option>
                                                @endforeach
                                            </select>
                                        </label>
                                        <button class="guide-button">{{ __('Use temporarily') }}</button>
                                    </x-form>
                                @endif
                            @endif
                            <div class="guide-inline">
                                @if ($item->ready_at && $item->deadline_at && now()->lt($item->deadline_at))
                                    <x-form method="post" :action="route('subscription.confirm')">
                                        <input type="hidden" name="reservation_id" value="{{ $item->id }}">
                                        <button class="guide-button">{{ __('Confirm switch') }}</button>
                                    </x-form>
                                @endif
                                <x-form method="post" :action="route('subscription.dismiss')">
                                    <input type="hidden" name="reservation_id" value="{{ $item->id }}">
                                    <button class="guide-delete">{{ __('Cancel reservation') }}</button>
                                </x-form>
                            </div>
                        </article>
                    @endforeach
                    <p class="guide-help">{{ __('Once preparation starts, cancelling uses the onboarding allowance already reserved.') }}</p>
                </section>
            @endif

            @if ($unavailable && $alternatives)
                <section class="guide-panel">
                    <h2>{{ __('Use a temporary market') }}</h2>
                    <p class="guide-help">{{ __('While intelligence is unavailable, temporarily follow a ready market. We will notify you when the original market recovers.') }}</p>
                    <x-form method="post" :action="route('subscription.temporary')">
                        <div class="guide-grid">
                            <label>{{ __('Unavailable market') }}
                                <select name="unavailable_market_id" required>
                                    @foreach ($unavailable as $id => $label)
                                        <option value="{{ $id }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label>{{ __('Temporary market') }}
                                <select name="ready_market_id" required>
                                    <option value="">{{ __('Select a market') }}</option>
                                    @foreach ($alternatives as $id => $label)
                                        <option value="{{ $id }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                        </div>
                        <button class="guide-button">{{ __('Use temporarily') }}</button>
                    </x-form>
                </section>
            @endif

            @if ($available)
                <section class="guide-panel">
                    <h2>{{ __('Replace a market') }}</h2>
                    @if ($alternatives)
                        <x-form method="post" :action="route('subscription.replace')">
                            <p class="guide-help">{{ __('This switch takes effect immediately. Check any open orders and positions in your Client before switching.') }}</p>
                            <div class="guide-grid">
                                <label>{{ __('Current market') }}
                                    <select name="current_market_id" required>
                                        <option value="">{{ __('Select a market') }}</option>
                                        @foreach ($available as $id => $label)
                                            <option value="{{ $id }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <label>{{ __('Ready market') }}
                                    <select name="target_market_id" required>
                                        <option value="">{{ __('Select a replacement') }}</option>
                                        @foreach ($alternatives as $id => $label)
                                            <option value="{{ $id }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </label>
                            </div>
                            <button class="guide-button">{{ __('Switch now') }}</button>
                        </x-form>
                    @else
                        <p class="guide-help">{{ __('No other markets are ready to use right now.') }}</p>
                    @endif
                    @if ($access['onboarding'] !== 0 && $exchanges->isNotEmpty())
                        <details>
                            <summary>{{ __('Request a different exchange and pair') }}</summary>
                            <p class="guide-help">{{ __('Ready markets switch immediately. If preparation is needed, your current market stays active until you confirm the switch.') }}</p>
                            <x-form method="post" :action="route('subscription.replace')">
                                <label>{{ __('Market to replace') }}
                                    <select name="current_market_id" required>
                                        <option value="">{{ __('Select a market') }}</option>
                                        @foreach ($available as $id => $label)
                                            <option value="{{ $id }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <div class="guide-grid">
                                    <label>{{ __('Exchange') }}
                                        <select name="exchange" required>
                                            <option value="">{{ __('Choose an exchange') }}</option>
                                            @foreach ($exchanges as $exchange)
                                                <option value="{{ $exchange }}">{{ $exchange }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    <label>{{ __('Spot pair') }}<input name="symbol" placeholder="BTC/USD" maxlength="32" required></label>
                                </div>
                                <button class="guide-button">{{ __('Request replacement') }}</button>
                            </x-form>
                        </details>
                    @endif
                </section>
            @endif
            @endif
            @include('commercial.market-preferences')

            @if ($access['grant_id'] && $access['grant_end'] && count($active) > $base->market_slots && ! $access['unrestricted'])
                <section class="guide-panel">
                    <h2>{{ __('After complimentary access ends') }}</h2>
                    <p>{{ __('Choose :count markets to keep from', ['count' => $base->market_slots]) }} <x-display-time :value="$access['grant_end']" /></p>
                    <x-form method="post" :action="route('subscription.retain')">
                        @foreach ($active as $id => $label)
                            <label class="guide-check"><input type="checkbox" name="keep[]" value="{{ $id }}" @checked(in_array($id, $retention, true))>{{ $label }}</label>
                        @endforeach
                        <button class="guide-button">{{ __('Save selection') }}</button>
                    </x-form>
                </section>
            @endif
            @if ($upcoming->isNotEmpty())
                <section class="guide-panel">
                    <h2>{{ __('Upcoming complimentary access') }}</h2>
                    @foreach ($upcoming as $grant)
                        <p><x-display-time :value="$grant->starts_at" /> – <x-display-time :value="$grant->ends_at" :fallback="__('Lifetime')" /></p>
                    @endforeach
                </section>
            @endif

            @include('commercial.recurring')

            @if ($notices->isNotEmpty())
                <section class="guide-panel">
                    <h2>{{ __('Recent notifications') }}</h2>
                    @foreach ($notices as $notice)
                        <article class="dashboard-attention-row">
                            <h3>@isset($notice->data['severity']){{ ucfirst($notice->data['severity']) }} · @endisset{{ $notice->data['title'] }}</h3>
                            <p>{{ $notice->data['message'] }}</p>
                            <div class="guide-inline">
                                <x-display-time :value="$notice->created_at" class="guide-help" />
                                @if (! $notice->read_at)
                                    <x-form method="post" :action="route('subscription.read')">
                                        <input type="hidden" name="notification_id" value="{{ $notice->id }}">
                                        <button class="dashboard-link">{{ __('Mark as read') }}</button>
                                    </x-form>
                                @endif
                            </div>
                        </article>
                    @endforeach
                    {{ $notices->links() }}
                </section>
            @endif
        </div>
    </div>
</x-layouts.app>
