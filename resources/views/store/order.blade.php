@extends('layouts.store')
@use('App\Support\Naira')

@section('title', 'Order | '.$config->storeName)

@php
    $isFez = $order->deliveryMethod === 'FEZ';
    $isPending = in_array($order->status, ['PENDING', 'RESERVED'], true);
    $firstName = Str::before(trim((string) $order->customerName), ' ');
    [$tone, $headline, $message] = match ($order->status) {
        'COMPLETED' => ['ok', $firstName !== '' ? "Thank you, {$firstName}" : 'Thank you', 'Your payment is confirmed and the shop has your order.'],
        'CANCELLED' => ['bad', 'This order was cancelled', 'Please contact the shop if you did not expect this.'],
        'RETURNED' => ['bad', 'This order was returned', 'Please contact the shop if you have any questions.'],
        default => ['wait', $paidByCard ? 'Waiting for your payment' : 'Your order is placed', $paidByCard ? 'If you have just paid, this page will update shortly.' : 'Make the transfer below so the shop can confirm your order.'],
    };
    if ($releasedUnpaid) {
        $message = 'We did not receive confirmation of your payment in time. If you have paid, contact the shop with your order number and do not pay again.';
    }
    $showTransfer = $isPending && filled($config->bankAccount) && (! $paidByCard || ! $takesCard);
    if ($isPending && ! $paidByCard && ! $showTransfer) {
        $message = 'Please contact the shop to arrange payment.';
    }

    $steps = $isFez ? ['Paid', 'Booked', 'On its way', 'Delivered'] : [];
    $reached = match (true) {
        $order->status !== 'COMPLETED' => 0,
        $delivery?->status === 'DELIVERED' => 4,
        in_array($delivery?->status, ['PICKED_UP', 'DISPATCHED', 'IN_TRANSIT'], true) => 3,
        in_array($delivery?->status, ['BOOKED', 'PENDING_PICKUP'], true) => 2,
        default => 1,
    };
    $deliveryStopped = in_array($delivery?->status, ['NEEDS_ATTENTION', 'RETURNED', 'CANCELLED'], true);
    $deliveryMessage = ! $delivery || $delivery->status === 'NOT_BOOKED'
        ? ($isPending ? 'The shop will arrange delivery once your payment is confirmed.' : 'The shop is getting your order ready for Fez.')
        : $delivery->customerStatus();
    $shopWhatsApp = \App\Support\PhoneNumber::waMe($tenant->phone);
@endphp

@section('content')
    <section class="sf-hero {{ $tone }}">
        <span class="sf-hero-mark" aria-hidden="true">{{ ['ok' => '✓', 'bad' => '!', 'wait' => '…'][$tone] }}</span>
        <h1>{{ $headline }}</h1>
        <p>{{ $message }}</p>
        <p class="sf-eyebrow">Order {{ $order->paymentRef }}</p>
        @if ($isPending && $paidByCard && $takesCard)
            <a class="sf-btn big" href="{{ route('store.pay', [$tenant->slug, $order->paymentRef]) }}">Pay {{ Naira::format($order->netAmount) }}</a>
        @endif
    </section>

    <div class="sf-split">
        <div class="sf-stack">
            @if ($showTransfer)
                <section class="sf-panel">
                    <h2>Pay by bank transfer</h2>
                    <dl class="sf-bank">
                        <div><dt>Amount</dt><dd>{{ Naira::format($order->netAmount) }}</dd></div>
                        <div><dt>Bank</dt><dd>{{ $config->bankName }}</dd></div>
                        <div><dt>Account name</dt><dd>{{ $config->accountName }}</dd></div>
                        <div><dt>Account number</dt><dd>{{ $config->bankAccount }} <button type="button" class="sf-link-btn" data-copy="{{ $config->bankAccount }}" aria-label="Copy account number">Copy</button></dd></div>
                        <div><dt>Reference</dt><dd>{{ $order->paymentRef }} <button type="button" class="sf-link-btn" data-copy="{{ $order->paymentRef }}" aria-label="Copy reference">Copy</button></dd></div>
                    </dl>
                    <p class="sf-note">Put the reference in the transfer description so the shop can match your payment. Items are held for {{ \App\Services\OnlineReservations::HOURS }} hours.</p>
                </section>
            @endif

            @if (! in_array($order->status, ['CANCELLED', 'RETURNED'], true))
                <section class="sf-panel">
                    @if ($isFez)
                        <h2>Delivery to {{ $order->deliveryState }}</h2>
                        @unless ($deliveryStopped)
                            <ol class="sf-steps" aria-label="Delivery progress">
                                @foreach ($steps as $index => $step)
                                    <li class="{{ $index < $reached ? 'done' : '' }}" @if ($index === $reached - 1) aria-current="step" @endif>{{ $step }}</li>
                                @endforeach
                            </ol>
                        @endunless
                        <p>{{ $deliveryMessage }}</p>
                        <p class="sf-note">{{ $order->customerAddress }}</p>
                        @if ($delivery?->providerOrderNo)
                            <p class="sf-note">Fez order number: <strong>{{ $delivery->providerOrderNo }}</strong></p>
                        @endif
                        @if ($delivery?->proofOfDelivery)
                            <p class="sf-note">Proof of delivery: {{ $delivery->proofOfDelivery }}</p>
                        @endif
                    @else
                        <h2>Pick up from the shop</h2>
                        @if ($tenant->address)
                            <p>{{ $tenant->address }}</p>
                        @endif
                        <p class="sf-note">{{ $isPending ? 'Your order can be collected once the shop confirms your payment.' : 'Show your order number when you collect it.' }}</p>
                    @endif
                </section>
            @endif

            @if ($tenant->phone)
                <section class="sf-panel sf-help">
                    <div>
                        <h2>Need help?</h2>
                        <p class="sf-note">Contact {{ $config->storeName }} and give your order number.</p>
                    </div>
                    <div class="sf-help-links">
                        <a class="sf-btn ghost" href="tel:{{ preg_replace('/[^0-9+]/', '', $tenant->phone) }}">Call</a>
                        @if ($shopWhatsApp)
                            <a class="sf-btn ghost" href="https://wa.me/{{ $shopWhatsApp }}?text={{ rawurlencode('Hello, I have a question about order '.$order->paymentRef) }}" target="_blank" rel="noopener">WhatsApp</a>
                        @endif
                    </div>
                </section>
            @endif
        </div>

        <aside class="sf-panel sf-summary">
            <h2>Your order</h2>
            <ul class="sf-summary-list">
                @foreach ($items as $item)
                    <li>
                        <span><b>{{ $item->quantity }} ×</b> {{ $products[$item->productId]->name ?? 'Product' }}</span>
                        <span>{{ Naira::format($item->lineTotal) }}</span>
                    </li>
                @endforeach
            </ul>
            @include('store.partials.order-totals')
            <a class="sf-btn ghost" href="{{ route('store.show', $tenant->slug) }}">Back to the shop</a>
        </aside>
    </div>

    <script>
        (function () {
            document.querySelectorAll('[data-copy]').forEach(function (button) {
                button.addEventListener('click', function () {
                    if (!navigator.clipboard) return;
                    navigator.clipboard.writeText(button.dataset.copy).then(function () {
                        button.textContent = 'Copied';
                        setTimeout(function () { button.textContent = 'Copy'; }, 2000);
                    });
                });
            });
            @if ($isPending && $paidByCard)
                var key = 'sf-order-checks-{{ $order->paymentRef }}';
                var checks = Number(sessionStorage.getItem(key) || 0);
                if (checks < 8) {
                    setTimeout(function () {
                        sessionStorage.setItem(key, String(checks + 1));
                        location.reload();
                    }, 10000 + checks * 5000);
                }
            @endif
        })();
    </script>
@endsection
