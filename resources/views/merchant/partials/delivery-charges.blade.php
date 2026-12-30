<div class="txn-list">
    @foreach ($charges as $charge)
        <div class="txn">
            <span>{{ \App\Models\DeliveryCharge::KINDS[$charge->kind] ?? $charge->kind }}{{ $charge->order?->paymentRef ? ' · order '.$charge->order->paymentRef : '' }}<br><small>{{ $charge->reason }} · {{ $charge->createdAt?->timezone('Africa/Lagos')->format('d M Y') }}</small></span>
            <span>{{ $charge->kind === 'CHARGE' ? '+' : '−' }}₦{{ number_format((float) $charge->amount, 2) }}</span>
        </div>
    @endforeach
</div>
