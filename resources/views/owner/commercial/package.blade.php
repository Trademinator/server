<x-owner.layout :title="ucfirst($package).' credit package'">
    <div class="commerce">
        @php
            $value = static function (string $key, string $default) use ($errors): string {
                $input = $errors->has('revision') ? $default : old($key, $default);
                return is_string($input) ? $input : $default;
            };
        @endphp
        <nav class="owner-nav"><a href="{{ route('owner.commercial.index') }}">← Commercial settings</a></nav>
        <form class="owner-panel commerce-fields" method="POST" action="{{ route('owner.commercial.packages.update', $package) }}">
            @csrf @method('PUT')
            <input type="hidden" name="revision" value="{{ $settings->revision }}">
            <h2>{{ number_format($price->credits) }} credits per purchase</h2>
            <p>Credit quantities are fixed. Each currency has independent prices; no exchange-rate conversion is applied.</p>
            @foreach ($currencies as $currency)
                <div class="owner-filters">
                    @foreach (['one_time' => 'One-time', 'recurring' => 'Monthly recurring'] as $type => $label)
                        <label>{{ $currency }} {{ $label }}
                            <input name="prices[{{ $currency }}][{{ $type }}]" inputmode="decimal" pattern="(0|[1-9][0-9]{0,8})\.[0-9]{2}" placeholder="0.00"
                                value="{{ $value('prices.'.$currency.'.'.$type, $prices[$currency][$type] ?? '') }}">
                        </label>
                    @endforeach
                </div>
            @endforeach
            <p class="owner-muted">Leave recurring blank to prefill {{ $settings->recurring_discount_bps / 100 }}% off the one-time price. Leave both fields blank to omit an optional currency. USD prices are required.</p>
            <label>Enable purchases<select name="purchasable"><option value="0" @selected(! $price->purchasable)>No</option><option value="1" @selected($price->purchasable)>Yes</option></select></label>
            <label>Keep existing subscribers on their current price<select name="grandfather_existing"><option value="1" selected>Yes</option><option value="0">No — use the new price at their next purchase</option></select></label>
            <button type="submit">Save package</button>
        </form>
        <section class="owner-panel"><h2>Price history</h2>
            <div class="owner-scroll"><table class="owner-table"><thead><tr><th>Version</th><th>Saved</th><th>One-time / Recurring</th><th>Keep existing prices</th></tr></thead><tbody>
            @foreach ($versions as $version)
                <tr><td>{{ $version->version }}</td><td><x-display-time :value="$version->created_at" /></td><td>
                    @foreach (json_decode($version->prices, true) as $code => $row)<div>{{ $code }} {{ $row['one_time'] }} / {{ $row['recurring'] }}</div>@endforeach
                </td><td>{{ $version->grandfather_existing ? 'Yes' : 'No' }}</td></tr>
            @endforeach
            </tbody></table></div>
        </section>
    </div>
</x-owner.layout>
