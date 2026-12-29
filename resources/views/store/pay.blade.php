@extends('layouts.store')
@use('App\Support\Naira')

@section('title', 'Pay | '.$config->storeName)
@section('checkout', '1')

@section('content')
    <section class="sf-panel sf-narrow">
        @if ($order->status === 'COMPLETED')
            <h1>This order is already paid</h1>
            <a class="sf-btn big" href="{{ route('store.order', [$tenant->slug, $order->paymentRef]) }}">View your order</a>
        @else
            <p class="sf-eyebrow">Order {{ $order->paymentRef }}</p>
            <h1>Pay {{ Naira::format($order->netAmount) }}</h1>
            @include('store.partials.order-totals')
            @if ($ready)
                <form method="post" action="{{ route('store.pay.start', [$tenant->slug, $order->paymentRef]) }}" data-pay-form>
                    @csrf
                    <button type="submit" class="sf-btn big" data-loading="Opening {{ $gatewayLabel }}…">Pay with {{ $gatewayLabel }}</button>
                </form>
                <p class="sf-note">You'll pay on {{ $gatewayLabel }}'s secure page, then come straight back to your order.</p>
                <script>
                    (function () {
                        var form = document.querySelector('[data-pay-form]');
                        var button = form.querySelector('button');
                        var label = button.textContent;
                        form.addEventListener('submit', function () {
                            button.disabled = true;
                            button.textContent = button.dataset.loading;
                        });
                        window.addEventListener('pageshow', function () {
                            button.disabled = false;
                            button.textContent = label;
                        });
                    })();
                </script>
            @else
                <p class="sf-note">Card payment isn't available for this order right now.</p>
                <a class="sf-btn big ghost" href="{{ route('store.order', [$tenant->slug, $order->paymentRef]) }}">View your order</a>
            @endif
        @endif
    </section>
@endsection
