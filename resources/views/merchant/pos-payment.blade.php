@extends('layouts.app')

@section('title', 'Payment confirmation | SalesDock')

@section('content')
    <x-ui.receipt-print />
    <div class="page">
        <section class="card profile-narrow">
            <h1>{{ $order->status === 'COMPLETED' ? 'Payment confirmed' : 'Payment confirmation' }}</h1>
            <p>Sale {{ $order->paymentRef }} · ₦{{ number_format((float) $order->netAmount, 2) }}</p>
            <p>Order: <strong>{{ $order->status }}</strong> · Payment: <strong>{{ $transaction->status }}</strong></p>
            @if (($transaction->metadata['checkoutState'] ?? null) === 'FAILED')
                <p class="note">The provider confirmed that the last attempt failed. You can open checkout to try again.</p>
            @endif
            @if ($transaction->metadata['needsReview'] ?? false)
                <p class="note ended">{{ $transaction->metadata['reviewReason'] ?? 'This payment needs reconciliation. Ask your manager to review it before collecting another payment.' }}</p>
            @elseif ($order->status === 'PENDING')
                <p class="hint">Stock is set aside. The sale and revenue are recorded only after the payment provider confirms payment.</p>
                @if ($transaction->metadata['reservationExpiresAt'] ?? null)
                    <p class="note">Stock reserved until <time datetime="{{ $transaction->metadata['reservationExpiresAt'] }}" id="reservation-deadline"></time>. The 15-minute deadline cannot be extended. A payment received after expiry requires review.</p>
                    <script>document.getElementById('reservation-deadline').textContent = new Date(@json($transaction->metadata['reservationExpiresAt'])).toLocaleTimeString();</script>
                @endif
                @if ($account = ($transaction->metadata['transferAccount'] ?? null))
                    <dl>
                        <dt>Bank</dt><dd>{{ $account['bankName'] }}</dd>
                        <dt>Account number</dt><dd><strong>{{ $account['accountNumber'] }}</strong></dd>
                        <dt>Account details</dt><dd>{{ $account['accountName'] }}</dd>
                        <dt>Send exactly</dt><dd>₦{{ number_format((float) $order->netAmount, 2) }}</dd>
                    </dl>
                    <p class="hint">Use these details for this sale only. The bank account may remain open beyond the stock reservation deadline; late payments require review.</p>
                @else
                <form method="post" action="{{ route('pos.payments.start', $order) }}" target="_blank">
                    @csrf
                    <button type="submit">{{ $transaction->method === 'TRANSFER' ? 'Generate transfer account' : (empty($transaction->metadata['checkoutUrl']) ? 'Open secure checkout' : 'Reopen secure checkout') }}</button>
                </form>
                @endif
                <form method="post" action="{{ route('pos.payments.refresh', $order) }}">
                    @csrf
                    <button type="submit" class="tool">Check payment status</button>
                </form>
                <p class="hint">If the customer was charged, wait for confirmation before asking them to pay again.</p>
            @endif
            @if ($transaction->gatewayRef)
                <p>Provider reference: {{ $transaction->gatewayRef }}</p>
            @endif
            @if ($order->status === 'COMPLETED')
                @if ($transaction->metadata['collectedAt'] ?? null)
                    <p class="note">Goods collected.</p>
                @elseif (! ($transaction->metadata['needsReview'] ?? false))
                    <p class="hint">Payment is confirmed. Hand over the goods, then record collection.</p>
                    <form method="post" action="{{ route('pos.payments.collect', $order) }}" data-busy>
                        @csrf
                        <button type="submit">Mark goods collected</button>
                    </form>
                @endif
                <p><a href="{{ route('orders.show', $order) }}" data-print-receipt>Print receipt</a> · <a href="{{ route('orders.show', $order) }}">View order</a></p>
            @endif
            <p><a href="{{ route('pos') }}">{{ $order->status === 'PENDING' ? 'Park payment and serve next customer' : 'Back to register' }}</a></p>
        </section>
    </div>
    @if ($order->status === 'PENDING')
        <script>
            (() => {
                let running = false;
                const poll = async () => {
                    if (document.hidden || !navigator.onLine || running) return;
                    running = true;
                    try {
                        const response = await fetch(@json(route('pos.payments.status', $order)), {headers: {Accept: 'application/json'}, cache: 'no-store'});
                        if (!response.ok) return;
                        const state = await response.json();
                        if (state.status !== 'PENDING' || state.needsReview) location.reload();
                    } catch {} finally { running = false; }
                };
                setInterval(poll, 5000);
            })();
        </script>
    @endif
@endsection
