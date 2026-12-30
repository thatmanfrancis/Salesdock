<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Receipt {{ $order->paymentRef ?: $order->id }}</title>
    <style>
        body { margin: 0; color: #111; background: white; font: 12px/1.5 Arial, sans-serif; }
        main { max-width: 76mm; margin: auto; padding: 3mm; }
        h1 { font-size: 18px; margin: 0; }
        header, footer { text-align: center; }
        p { margin: 4px 0; overflow-wrap: anywhere; }
        table { width: 100%; border-collapse: collapse; margin: 12px 0; }
        th, td { text-align: left; padding: 4px 2px; vertical-align: top; overflow-wrap: anywhere; }
        th { border-bottom: 1px dashed #888; }
        .number { text-align: right; white-space: nowrap; }
        .total { font-weight: bold; border-top: 1px dashed #888; }
        @page { margin: 5mm; }
        @media print { main { margin: 0 auto; } tr { break-inside: avoid; } }
    </style>
</head>
<body>
    @php($money = fn ($amount) => '₦'.number_format((float) $amount, 2))
    <main data-sale-receipt>
        <header>
            <h1>{{ $tenant->name }}</h1>
            @if ($branchName)<p>{{ $branchName }}</p>@endif
            @if ($tenant->address)<p>{{ $tenant->address }}</p>@endif
            @if ($tenant->phone)<p>{{ $tenant->phone }}</p>@endif
            <p><strong>PAID RECEIPT</strong></p>
        </header>
        <p>Ref: {{ $order->paymentRef ?: $order->id }}</p>
        <p>{{ $order->createdAt->timezone('Africa/Lagos')->format('d M Y, H:i') }}</p>
        @if ($order->customerName)<p>Customer: {{ $order->customerName }}</p>@endif
        <table>
            <thead><tr><th>Item</th><th class="number">Qty</th><th class="number">Amount</th></tr></thead>
            <tbody>
                @foreach ($items as $item)
                    <tr><td>{{ $names[$item->productId] ?? 'Product' }}<br>{{ $money($item->unitPrice) }} each @if ((float) $item->discountAmount > 0)(was {{ $money($item->originalPrice) }})@endif</td><td class="number">{{ $item->quantity }}</td><td class="number">{{ $money($item->lineTotal) }}</td></tr>
                @endforeach
                <tr><td colspan="2">Items subtotal</td><td class="number">{{ $money($order->totalAmount) }}</td></tr>
                @if ((float) $order->discountAmount > 0)<tr><td colspan="2">Discount</td><td class="number">−{{ $money($order->discountAmount) }}</td></tr>@endif
                <tr><td colspan="2">VAT (included in total)</td><td class="number">{{ $money($order->taxAmount) }}</td></tr>
                @if ((float) $order->serviceCharge > 0)<tr><td colspan="2">Service charge</td><td class="number">{{ $money($order->serviceCharge) }}</td></tr>@endif
                @if ((float) $order->deliveryFee > 0)<tr><td colspan="2">Delivery</td><td class="number">{{ $money($order->deliveryFee) }}</td></tr>@endif
                <tr class="total"><td colspan="2">TOTAL PAID</td><td class="number">{{ $money($order->netAmount) }}</td></tr>
            </tbody>
        </table>
        @foreach ($transactions->where('status', 'SUCCESS') as $transaction)
            <p>Payment: {{ ucfirst(strtolower($transaction->method)) }}</p>
            @if ($transaction->gatewayRef)<p>Provider ref: {{ $transaction->gatewayRef }}</p>@endif
        @endforeach
        <footer><p>Thank you for shopping with us.</p></footer>
    </main>
</body>
</html>
