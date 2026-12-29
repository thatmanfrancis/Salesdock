@use('App\Support\Naira')
@php
    $serviceCharge = (float) ($order->serviceCharge ?? 0);
    $deliveryFee = (float) ($order->deliveryFee ?? 0);
    $vat = (float) $order->taxAmount;
    $beforeVat = (float) $order->totalAmount - (float) $order->discountAmount;
    $vatAdded = abs((float) $order->netAmount - $serviceCharge - $deliveryFee - $beforeVat - $vat) < 0.05;
@endphp
<dl class="sf-totals">
    <div><dt>Items</dt><dd>{{ Naira::format($order->totalAmount) }}</dd></div>
    @if ((float) $order->discountAmount > 0)
        <div><dt>Discount</dt><dd>−{{ Naira::format($order->discountAmount) }}</dd></div>
    @endif
    @if ($vat > 0 && $vatAdded)
        <div><dt>VAT</dt><dd>{{ Naira::format($vat) }}</dd></div>
    @endif
    @if ($deliveryFee > 0)
        <div><dt>Fez delivery</dt><dd>{{ Naira::format($deliveryFee) }}</dd></div>
    @endif
    @if ($serviceCharge > 0)
        <div><dt>Card service charge</dt><dd>{{ Naira::format($serviceCharge) }}</dd></div>
    @endif
</dl>
<p class="sf-total"><span>Total</span> <strong>{{ Naira::format($order->netAmount) }}</strong></p>
@if ($vat > 0 && ! $vatAdded)
    <p class="sf-note">Includes {{ Naira::format($vat) }} VAT.</p>
@endif
