@extends('layouts.store')
@use('App\Support\Naira')

@section('title', 'Checkout | '.$config->storeName)
@section('checkout', '1')

@php
    $method = old('method', $takesCard ? 'CARD' : 'TRANSFER');
    $deliveryMethod = $deliveryAccount ? old('deliveryMethod', 'PICKUP') : 'PICKUP';
    $onlineOnly = $deliveryAccount && $deliveryPaidOnline;
    if ($onlineOnly && $deliveryMethod === 'FEZ') {
        $method = 'CARD';
    }
    $itemsTotal = $totals['subtotal'] + ($totals['vatIncluded'] ? 0 : $totals['vat']);
    $total = $itemsTotal + ($method === 'CARD' ? $totals['serviceCharge'] : 0);
    $itemCount = $lines->sum('qty');
@endphp

@section('content')
    <header class="sf-page-head">
        <h1>Checkout</h1>
        <a href="{{ route('store.cart', $tenant->slug) }}">Edit cart</a>
    </header>

    <form method="post" action="{{ route('store.checkout.store', $tenant->slug) }}" class="sf-split sf-form" id="checkout-form">
        @csrf
        <input type="hidden" name="shownSubtotal" value="{{ $totals['subtotal'] }}">
        <div class="sf-stack">
            <fieldset class="sf-panel">
                <legend>Your details</legend>
                <label class="sf-field">
                    <span>Full name</span>
                    <input name="customerName" value="{{ old('customerName') }}" required maxlength="255" autocomplete="name" placeholder="First and last name">
                </label>
                <div class="sf-pair">
                    <label class="sf-field">
                        <span>Phone</span>
                        <input type="tel" name="customerPhone" value="{{ old('customerPhone') }}" required maxlength="50" autocomplete="tel" placeholder="0803 123 4567">
                    </label>
                    <label class="sf-field">
                        <span>Email</span>
                        <input type="email" name="customerEmail" value="{{ old('customerEmail') }}" required autocomplete="email" placeholder="you@example.com">
                    </label>
                </div>
                @if ($offersWhatsApp)
                    <label class="sf-option">
                        <input type="checkbox" name="whatsAppUpdates" value="1" @checked(old('whatsAppUpdates'))>
                        <span><strong>Also send updates about this order on WhatsApp</strong><small>We'll use the phone number above. You'll still get emails.</small></span>
                    </label>
                @endif
            </fieldset>

            <fieldset class="sf-panel">
                <legend>How do you want to get it?</legend>
                <div class="sf-options">
                    <label class="sf-option">
                        <input type="radio" name="deliveryMethod" value="PICKUP" @checked($deliveryMethod === 'PICKUP')>
                        <span><strong>Pick up from the shop</strong><small>{{ $tenant->address ?: 'The shop will tell you where to collect it.' }}</small></span>
                        <em>Free</em>
                    </label>
                    @if ($deliveryAccount)
                        <label class="sf-option">
                            <input type="radio" name="deliveryMethod" value="FEZ" @checked($deliveryMethod === 'FEZ')>
                            <span><strong>Doorstep delivery</strong><small>Brought to your address, anywhere in Nigeria</small></span>
                            <em id="delivery-option-price">Priced by state</em>
                        </label>
                    @endif
                </div>

                @if ($deliveryAccount)
                    <div id="delivery-fields" class="sf-stack" @if ($deliveryMethod !== 'FEZ') hidden @endif>
                        <label class="sf-field">
                            <span>State</span>
                            <select name="deliveryState" id="delivery-state" autocomplete="address-level1" @required($deliveryMethod === 'FEZ')>
                                <option value="">Choose your state</option>
                                @foreach ($deliveryStates as $state)
                                    <option value="{{ $state }}" @selected(old('deliveryState') === $state)>{{ $state }}</option>
                                @endforeach
                            </select>
                        </label>
                        <p class="sf-note" id="delivery-quote-note" role="status">Choose your state to see the delivery price.</p>
                        <label class="sf-field">
                            <span>Delivery address</span>
                            <textarea name="customerAddress" id="delivery-address" rows="2" maxlength="500" autocomplete="street-address" placeholder="House number, street, area, city" @required($deliveryMethod === 'FEZ')>{{ old('customerAddress') }}</textarea>
                        </label>
                        <label class="sf-field">
                            <span>Landmark or note for the rider <i>(optional)</i></span>
                            <input name="deliveryNotes" value="{{ old('deliveryNotes') }}" maxlength="500" placeholder="Nearest landmark, gate colour, estate">
                        </label>
                        <label class="sf-field">
                            <span>Second phone number <i>(optional)</i></span>
                            <input type="tel" name="recipientAlternatePhone" value="{{ old('recipientAlternatePhone') }}" maxlength="50">
                        </label>
                    </div>
                @endif
            </fieldset>

            <fieldset class="sf-panel">
                <legend>How do you want to pay?</legend>
                <div class="sf-options">
                    @if ($takesCard)
                        <label class="sf-option">
                            <input type="radio" name="method" value="CARD" @checked($method === 'CARD')>
                            <span><strong>Pay online</strong><small>On {{ $gatewayLabel }}'s secure page</small></span>
                            @if ($totals['serviceCharge'] > 0)
                                <em>+{{ Naira::format($totals['serviceCharge']) }}</em>
                            @endif
                        </label>
                    @endif
                    @if ($takesTransfer)
                        <label class="sf-option" id="transfer-option" @if ($onlineOnly && $deliveryMethod === 'FEZ') hidden @endif>
                            <input type="radio" name="method" value="TRANSFER" @checked($method === 'TRANSFER')>
                            <span><strong>Bank transfer</strong><small>You'll see the shop's account details after you place the order</small></span>
                        </label>
                    @endif
                </div>
                @if ($onlineOnly && $takesTransfer)
                    <p class="sf-note" id="online-only-note" @if ($deliveryMethod !== 'FEZ') hidden @endif>Doorstep delivery is paid online. Choose pickup if you want to pay the shop by bank transfer.</p>
                @endif
            </fieldset>
        </div>

        <aside class="sf-panel sf-summary">
            <h2>Your order <small>{{ $itemCount }} {{ Str::plural('item', $itemCount) }}</small></h2>
            <ul class="sf-summary-list">
                @foreach ($lines as $line)
                    <li>
                        <span><b>{{ $line['qty'] }} ×</b> {{ $line['product']->name }}</span>
                        <span>{{ Naira::format($line['lineTotal']) }}</span>
                    </li>
                @endforeach
            </ul>
            <dl class="sf-totals">
                <div><dt>Items</dt><dd>{{ Naira::format($totals['subtotal']) }}</dd></div>
                @if (! $totals['vatIncluded'] && $totals['vat'] > 0)
                    <div><dt>VAT</dt><dd>{{ Naira::format($totals['vat']) }}</dd></div>
                @endif
                <div id="delivery-fee-row" @if ($deliveryMethod !== 'FEZ') hidden @endif><dt>Doorstep delivery</dt><dd id="delivery-fee-amount">Choose state</dd></div>
                <div id="fee-row" @if ($method !== 'CARD' || $totals['serviceCharge'] <= 0) hidden @endif><dt>Card service charge ({{ rtrim(rtrim(number_format($serviceRate * 100, 2), '0'), '.') }}%)</dt><dd>{{ Naira::format($totals['serviceCharge']) }}</dd></div>
            </dl>
            <p class="sf-total"><span>Total</span> <strong id="summary-total" aria-live="polite">{{ Naira::format($total) }}</strong></p>
            @if ($totals['vatIncluded'] && $totals['vat'] > 0)
                <p class="sf-note">Includes {{ Naira::format($totals['vat']) }} VAT.</p>
            @endif
            <x-turnstile action="checkout" />
            <p class="sf-flash error" id="checkout-problem" role="alert" hidden></p>
            <button type="submit" class="sf-btn big" id="place-btn" data-captcha-submit @disabled(\App\Support\Turnstile::needsChallenge())>
                <span>Place order · <span id="btn-amount">{{ Naira::format($total) }}</span></span>
            </button>
        </aside>
    </form>

    <script>
        (function () {
            var itemsTotal = {{ json_encode(round($itemsTotal, 4)) }};
            var serviceCharge = {{ json_encode($totals['serviceCharge']) }};
            var form = document.getElementById('checkout-form');
            var button = document.getElementById('place-btn');
            var problem = document.getElementById('checkout-problem');
            var state = document.getElementById('delivery-state');
            var address = document.getElementById('delivery-address');
            var deliveryFields = document.getElementById('delivery-fields');
            var note = document.getElementById('delivery-quote-note');
            var optionPrice = document.getElementById('delivery-option-price');
            var feeRow = document.getElementById('fee-row');
            var deliveryRow = document.getElementById('delivery-fee-row');
            var deliveryAmount = document.getElementById('delivery-fee-amount');
            var onlineOnly = {{ json_encode((bool) $onlineOnly) }};
            var transferOption = document.getElementById('transfer-option');
            var onlineOnlyNote = document.getElementById('online-only-note');
            var deliveryFee = null;
            var quoteError = '';
            var quoteSeq = 0;
            var sending = false;
            var fmt = window.sfNaira;

            function chosen(name) {
                var input = form.querySelector('[name="' + name + '"]:checked');
                return input ? input.value : '';
            }

            function wantsDelivery() { return chosen('deliveryMethod') === 'FEZ'; }

            function update() {
                var delivering = wantsDelivery();
                if (onlineOnly && transferOption) {
                    transferOption.hidden = delivering;
                    transferOption.querySelector('input').disabled = delivering;
                    onlineOnlyNote.hidden = !delivering;
                    if (delivering) form.querySelector('[name="method"][value="CARD"]').checked = true;
                }
                var card = chosen('method') === 'CARD';
                var amount = fmt(itemsTotal + (card ? serviceCharge : 0) + (delivering ? deliveryFee || 0 : 0));
                var priced = !delivering || deliveryFee !== null;

                feeRow.hidden = !card || serviceCharge <= 0;
                deliveryRow.hidden = !delivering;
                deliveryAmount.textContent = deliveryFee !== null ? fmt(deliveryFee) : (state && state.value ? (quoteError ? 'Not available' : 'Checking…') : 'Choose state');
                document.getElementById('summary-total').textContent = priced ? amount : amount + ' + delivery';
                document.getElementById('btn-amount').textContent = priced ? amount : amount + ' + delivery';
                if (optionPrice) optionPrice.textContent = deliveryFee !== null ? fmt(deliveryFee) : 'Priced by state';
                if (deliveryFields) {
                    deliveryFields.hidden = !delivering;
                    state.required = delivering;
                    address.required = delivering;
                }
            }

            function setQuote(fee, message, failed) {
                deliveryFee = fee;
                quoteError = failed ? message : '';
                if (note) {
                    note.textContent = message;
                    note.classList.toggle('bad', !!failed);
                }
                problem.hidden = true;
                update();
            }

            function refreshQuote() {
                var seq = ++quoteSeq;
                if (!wantsDelivery()) { update(); return; }
                if (!state.value) { setQuote(null, 'Choose your state to see the delivery price.'); return; }
                var name = state.value;
                setQuote(null, 'Checking the delivery price to ' + name + '…');
                fetch('{{ route('store.delivery-quote', $tenant->slug) }}?state=' + encodeURIComponent(name), { headers: { 'Accept': 'application/json' } })
                    .then(function (response) { return response.json().then(function (body) { return { ok: response.ok, body: body }; }); })
                    .then(function (result) {
                        if (seq !== quoteSeq) return;
                        if (!result.ok || !result.body.ok) {
                            setQuote(null, result.body.message || 'We could not get a delivery price. Try again or choose pickup.', true);
                            return;
                        }
                        setQuote(Number(result.body.fee || 0), 'Delivery to ' + name + ' costs ' + fmt(Number(result.body.fee || 0)) + '.');
                    })
                    .catch(function () {
                        if (seq === quoteSeq) setQuote(null, 'We could not get a delivery price. Check your connection and try again, or choose pickup.', true);
                    });
            }

            form.addEventListener('change', function (event) {
                if (event.target.name === 'deliveryMethod' || event.target === state) refreshQuote();
                else if (event.target.name === 'method') update();
            });

            form.addEventListener('submit', function (event) {
                if (sending) { event.preventDefault(); return; }
                if (wantsDelivery() && deliveryFee === null) {
                    event.preventDefault();
                    problem.textContent = quoteError || 'Wait a moment while we get your delivery price.';
                    problem.hidden = false;
                    if (quoteError) refreshQuoteKeepingProblem();
                    return;
                }
                sending = true;
                button.classList.add('busy');
                button.setAttribute('aria-busy', 'true');
            });

            /* A failed price is retried when the customer presses the button again. */
            function refreshQuoteKeepingProblem() {
                var text = problem.textContent;
                refreshQuote();
                problem.textContent = text + ' Trying again now.';
                problem.hidden = false;
            }

            window.addEventListener('pageshow', function () {
                sending = false;
                button.classList.remove('busy');
                button.removeAttribute('aria-busy');
                refreshQuote();
            });
        })();
    </script>
@endsection
