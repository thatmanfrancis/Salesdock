<section class="card profile-narrow">
    <form method="post" action="{{ route('settings.delivery') }}" data-busy>
        @csrf
        <p class="kicker">Doorstep delivery</p>
        <p class="hint">SalesDock arranges delivery for you. The customer pays for it online with their order, a rider collects the parcel from your pickup address, and the money for your goods goes to your payout account as usual. You do not need a delivery account or wallet. The payment company's fee on these orders comes out of your part.</p>
        @if (! $deliveryShared['available'])
            <p class="note ended">SalesDock has paused doorstep delivery for all shops. You can still save your details.</p>
        @endif
        @if (! $deliveryShared['paidOnline'])
            <p class="note soon">Customers cannot choose delivery yet, because your shop has no payout account for online payments. <a href="{{ route('settings', ['section' => 'storefront']) }}">Add it in storefront settings</a>.</p>
        @endif
        @if ($deliveryShared['noWeight'] > 0)
            <p class="note soon">{{ $deliveryShared['noWeight'] }} online {{ $deliveryShared['noWeight'] === 1 ? 'product has' : 'products have' }} no weight and cannot be delivered. Add the packed weight on each product page. If a parcel turns out heavier than you entered, your shop pays the difference.</p>
        @endif
        @if ($deliveryAttention > 0)
            <p class="note soon">{{ $deliveryAttention }} deliver{{ $deliveryAttention === 1 ? 'y needs' : 'ies need' }} attention. Open the affected orders for details.</p>
        @endif
        <div class="settings-grid">
            <label><span>Pickup contact name</span><input name="pickupName" maxlength="255" value="{{ old('pickupName', $deliveryAccount->pickupName ?: $tenant->name) }}"></label>
            <label><span>Pickup phone, for the rider to call</span><input type="tel" name="pickupPhone" maxlength="50" value="{{ old('pickupPhone', $deliveryAccount->pickupPhone ?: $tenant->phone) }}"></label>
            <label class="wide"><span>Pickup address</span><textarea name="pickupAddress" rows="2" maxlength="1000">{{ old('pickupAddress', $deliveryAccount->pickupAddress ?: $tenant->address) }}</textarea></label>
            <label><span>Pickup state</span>
                <select name="pickupState">
                    <option value="">Choose state…</option>
                    @foreach ($deliveryStates as $state)
                        <option value="{{ $state }}" @selected(old('pickupState', $deliveryAccount->pickupState) === $state)>{{ $state }}</option>
                    @endforeach
                </select>
            </label>
            <label><span>Packaging weight added to each order (kg)</span><input type="number" step="0.01" min="0" max="100" name="packagingWeightKg" value="{{ old('packagingWeightKg', $deliveryAccount->packagingWeightKg ?? 0) }}"></label>
        </div>
        <label class="switch"><span>Offer doorstep delivery at checkout</span><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $deliveryAccount->enabled ?? false))></label>
        <label class="switch"><span>Book the rider automatically when the customer's payment is confirmed</span><input type="checkbox" name="autoBook" value="1" @checked(old('autoBook', $deliveryAccount->autoBook ?? false))></label>
        <p class="hint">When this is off, open the paid order and book the pickup when the parcel is packed.</p>
        <div class="ui-modal-actions">
            <button type="submit" data-loading="Saving…"><span data-label>Save delivery settings</span></button>
        </div>
    </form>
</section>
@if ($deliveryShared['charges']->isNotEmpty())
    <section class="card profile-narrow">
        <p class="kicker">Delivery statement</p>
        <p class="hint">{{ $deliveryShared['owed'] > 0 ? 'You owe SalesDock ₦'.number_format($deliveryShared['owed'], 2).' for deliveries.' : ($deliveryShared['owed'] < 0 ? 'SalesDock owes you ₦'.number_format(-$deliveryShared['owed'], 2).'.' : 'You owe nothing.') }}
            @if ($deliveryShared['owed'] > 0 && $deliveryConfig['recovery_percent'] > 0)
                SalesDock takes up to {{ rtrim(rtrim(number_format($deliveryConfig['recovery_percent'], 2), '0'), '.') }}% of your part of each online payment until it is cleared.
            @endif
        </p>
        @include('merchant.partials.delivery-charges', ['charges' => $deliveryShared['charges']])
    </section>
@endif
