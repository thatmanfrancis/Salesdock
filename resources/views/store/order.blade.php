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
    $showTransfer = $isPending && $canSendProof;
    if ($isPending && ! $paidByCard && ! $showTransfer) {
        $message = 'Please contact the shop to arrange payment.';
    } elseif ($showTransfer) {
        [$headline, $message] = ['Your order is placed', 'Pay by bank transfer, then send a screenshot of your payment.'];
    }
    if ($canSendProof && $proofSent) {
        [$tone, $headline, $message] = ['wait', 'Your screenshot was sent', 'The shop will check your payment and confirm your order. You will get an email when it does.'];
    } elseif ($canSendProof && $releasedUnpaid) {
        $message = 'We did not receive your payment in time. If you have paid, send a screenshot below and do not pay again.';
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
        ? ($isPending ? 'The shop will arrange delivery once your payment is confirmed.' : 'The shop is getting your order ready for delivery.')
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
            @if ($showTransfer && ! $proofSent)
                <section class="sf-panel">
                    <h2>Pay by bank transfer</h2>
                    <dl class="sf-bank">
                        <div><dt>Amount</dt><dd>{{ Naira::format($order->netAmount) }}</dd></div>
                        <div><dt>Bank</dt><dd>{{ $config->bankName }}</dd></div>
                        <div><dt>Account name</dt><dd>{{ $config->accountName }}</dd></div>
                        <div><dt>Account number</dt><dd>{{ $config->bankAccount }} <button type="button" class="sf-link-btn" data-copy="{{ $config->bankAccount }}" aria-label="Copy account number">Copy</button></dd></div>
                    </dl>
                    <p class="sf-note">Your items are held for {{ \App\Services\OnlineReservations::HOURS }} hours. Send your screenshot before then to keep them.</p>
                </section>
            @endif

            @if ($canSendProof)
                <section class="sf-panel" id="payment-proof">
                    <h2>{{ $proofSent ? 'Sent the wrong screenshot?' : 'Send your payment screenshot' }}</h2>
                    <p class="sf-note">{{ $proofSent ? 'Choose another one and it will replace the first.' : 'After you make the transfer, choose the screenshot or receipt from your bank app.' }}</p>
                    <form method="post" action="{{ route('store.order.proof', [$tenant->slug, $order->paymentRef]) }}" enctype="multipart/form-data" class="sf-proof" data-proof-form>
                        @csrf
                        <label class="sf-upload">
                            <input type="file" name="proof" accept="image/*,application/pdf" required>
                            <img alt="Your chosen screenshot" data-proof-preview hidden>
                            <span data-proof-name>Choose screenshot</span>
                        </label>
                        <button type="submit" class="sf-btn big {{ $proofSent ? 'ghost' : '' }}">Send to the shop</button>
                    </form>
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
                            <p class="sf-note">Tracking number: <strong>{{ $delivery->providerOrderNo }}</strong></p>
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
            var proofForm = document.querySelector('[data-proof-form]');
            if (proofForm) {
                var file = proofForm.querySelector('input[type="file"]');
                var send = proofForm.querySelector('button');
                var preview = proofForm.querySelector('[data-proof-preview]');

                /* Phone photos can be several megabytes, so shrink them before they use the customer's data. */
                var shrink = async function (original) {
                    if (!original.type.startsWith('image/') || (original.size < 1000000 && /jpeg|png|webp/.test(original.type))) return original;
                    var bitmap = await createImageBitmap(original);
                    var scale = Math.min(1, 1800 / Math.max(bitmap.width, bitmap.height));
                    var canvas = document.createElement('canvas');
                    canvas.width = Math.round(bitmap.width * scale);
                    canvas.height = Math.round(bitmap.height * scale);
                    canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
                    var blob = await new Promise(function (resolve) { canvas.toBlob(resolve, 'image/jpeg', 0.85); });
                    return new File([blob], 'payment.jpg', { type: 'image/jpeg' });
                };

                file.addEventListener('change', async function () {
                    var chosen = file.files[0];
                    preview.hidden = true;
                    proofForm.querySelector('[data-proof-name]').textContent = chosen ? chosen.name : 'Choose screenshot';
                    if (!chosen) return;
                    send.disabled = true;
                    try {
                        var ready = await shrink(chosen);
                        if (ready !== chosen) {
                            var files = new DataTransfer();
                            files.items.add(ready);
                            file.files = files.files;
                        }
                        if (ready.type.startsWith('image/')) {
                            preview.src = URL.createObjectURL(ready);
                            preview.hidden = false;
                        }
                    } catch (error) {
                        /* The original still goes up, and the server says so if it cannot use it. */
                    }
                    send.disabled = false;
                });
                proofForm.addEventListener('submit', function () {
                    send.disabled = true;
                    send.textContent = 'Sending…';
                });
            }
            @if ($isPending && $paidByCard && ! $canSendProof)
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
