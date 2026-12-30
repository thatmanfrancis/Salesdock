{{-- A delivery that SalesDock books and pays for. The shop cannot fix wallet or login problems, so it is not shown them. --}}
<section class="card">
    <p class="kicker band">Doorstep delivery</p>
    @if ($errors->has('delivery'))
        <p class="note ended">{{ $errors->first('delivery') }}</p>
    @endif
    <div class="totals">
        <div><span>Status</span><span>{{ $delivery->status === 'AWAITING_FEZ_PAYMENT' ? 'Being arranged' : ucfirst(strtolower(str_replace('_', ' ', $delivery->status))) }}</span></div>
        <div><span>Tracking no.</span><span>{{ $delivery->providerOrderNo ?: 'Not booked yet' }}</span></div>
        <div><span>Delivery fee, kept by SalesDock</span><span>{{ $money($delivery->feeCollected ?? $delivery->quotedFee) }}{{ $delivery->feeCollectedAt ? '' : ' (not confirmed)' }}</span></div>
        <div><span>Weight</span><span>{{ number_format((float) $delivery->weightKg, 2) }} kg</span></div>
        <div><span>To</span><span>{{ $delivery->recipient['name'] ?? $order->customerName }} · {{ $delivery->recipient['state'] ?? $order->deliveryState }}</span></div>
        <div><span>Address</span><span>{{ $delivery->recipient['address'] ?? $order->customerAddress }}</span></div>
    </div>
    @if (! $delivery->mayBeBooked() && $delivery->status === 'NOT_BOOKED')
        <p class="note soon">{{ $order->status === 'COMPLETED' ? 'This order was marked as paid by hand, so SalesDock cannot book its delivery. Arrange delivery yourself, or contact SalesDock support if the customer paid online.' : 'The delivery can be booked once the customer\'s online payment is confirmed. Marking the order as paid by hand does not book it.' }}</p>
    @elseif (in_array($delivery->status, ['AWAITING_FEZ_PAYMENT', 'BOOKING_UNCERTAIN', 'BOOKING_FAILED'], true))
        <p class="note soon">This delivery is delayed and SalesDock has been told. If you have packed the parcel, keep it ready.</p>
    @elseif ($delivery->status === 'NEEDS_ATTENTION')
        <p class="note ended">The rider reported a problem{{ $delivery->providerStatus ? ': '.$delivery->providerStatus : '' }}. They may try again. Contact SalesDock support if it is not resolved.</p>
    @endif
    @if ($delivery->proofOfDelivery)
        <p class="hint">Proof of delivery: {{ $delivery->proofOfDelivery }}</p>
    @endif
    <div class="ui-modal-actions">
        @if ($shop && $order->status === 'COMPLETED' && $delivery->mayBeBooked() && in_array($delivery->status, ['NOT_BOOKED', 'BOOKING_FAILED'], true))
            <form method="post" action="{{ route('orders.delivery.book', $order) }}">@csrf<button type="submit">{{ $delivery->status === 'BOOKING_FAILED' ? 'Try booking again' : 'Book pickup' }}</button></form>
        @endif
        @if ($delivery->providerOrderNo || $delivery->status === 'BOOKING_UNCERTAIN')
            <form method="post" action="{{ route('deliveries.refresh', $delivery) }}">@csrf<button class="tool" type="submit">Refresh status</button></form>
        @endif
        @if ($delivery->providerOrderNo && in_array($delivery->status, \App\Models\Delivery::CANCELLABLE_STATUSES, true))
            <form method="post" action="{{ route('deliveries.cancel', $delivery) }}" onsubmit="return confirm('Cancel this delivery?');">@csrf<input type="hidden" name="reason" value="Cancelled from SalesDock"><button class="quiet" type="submit">Cancel delivery</button></form>
        @endif
    </div>
</section>
