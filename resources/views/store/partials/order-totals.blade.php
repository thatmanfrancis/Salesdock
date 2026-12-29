@use('App\Support\Naira')
@use('App\Support\OrderTotals')
<dl class="sf-totals">
    @foreach (OrderTotals::lines($order) as $label => $amount)
        <div><dt>{{ $label }}</dt><dd>{{ $amount < 0 ? '−' : '' }}{{ Naira::format(abs($amount)) }}</dd></div>
    @endforeach
</dl>
<p class="sf-total"><span>Total</span> <strong>{{ Naira::format($order->netAmount) }}</strong></p>
@if (OrderTotals::includedVat($order) > 0)
    <p class="sf-note">Includes {{ Naira::format(OrderTotals::includedVat($order)) }} VAT.</p>
@endif
