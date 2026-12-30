@extends('layouts.app')
@use('App\Http\Controllers\Platform\DeliveryController')

@section('title', 'Deliveries | SalesDock')

@php
    $money = fn ($amount) => $amount === null ? '—' : '₦'.number_format((float) $amount, 2);
    $words = fn ($value) => ucfirst(strtolower(str_replace('_', ' ', (string) $value)));
@endphp

@section('content')
    <div class="page">
        <div class="page-head">
            <div class="heading">
                <h1>Deliveries</h1>
                <span class="tally">{{ number_format($total) }} total</span>
            </div>
            <x-ui.filter :action="route('admin.deliveries')" :active="$shop !== '' || $attention" label="Filter deliveries">
                <x-ui.select name="shop" label="Business" :value="$shop" :options="['' => 'All'] + $shops->all()" />
                <x-ui.select name="attention" label="Show" :value="$attention ? '1' : ''" :options="['' => 'All deliveries', '1' => 'Needs attention']" />
            </x-ui.filter>
        </div>

        <p class="muted">Deliveries booked on the SalesDock Fez account.{{ $shared ? '' : ' That account is switched off, so shops use their own and nothing new appears here.' }}</p>

        <div class="ledger-line">
            @foreach ($cards as $card)
                <article><span>{{ $card['label'] }}</span><strong @class([$card['class'] ?? ''])>{{ $card['value'] }}</strong></article>
            @endforeach
        </div>
        <p class="hint">These totals count only deliveries where both amounts are known. "Fez charged" is the cost Fez reports for each order. Check it against your Fez wallet, because Fez may report it before VAT.</p>

        @if ($owed !== [])
            <section class="card">
                <p class="kicker band">What shops owe</p>
                @foreach ($owed as $tenantId => $amount)
                    <div class="info-row">
                        <span><a href="{{ route('admin.deliveries', ['shop' => $tenantId]) }}">{{ $shops[$tenantId] ?? 'Deleted business' }}</a></span>
                        <strong>{{ $amount > 0 ? $money($amount) : 'SalesDock owes '.$money(-$amount) }}</strong>
                    </div>
                    @if ($shop !== '' && $amount > 0)
                        <details>
                            <summary>Clear some or all of this</summary>
                            <form method="post" action="{{ route('admin.deliveries.clear', $tenantId) }}" data-busy class="contact-form">
                                @csrf
                                <label class="ui-field"><span>Amount (₦)</span><input type="number" name="amount" min="0.01" max="{{ $amount }}" step="0.01" value="{{ $amount }}" required></label>
                                <label class="ui-field"><span>Reason, which the shop sees</span><input name="reason" minlength="5" maxlength="300" placeholder="For example, paid by transfer" required></label>
                                <div class="wide"><button type="submit" data-loading="Saving…"><span data-label>Clear this amount</span></button></div>
                            </form>
                        </details>
                    @endif
                @endforeach
            </section>
        @endif

        <section class="card orders">
            <table>
                <thead>
                    <tr>
                        <th>Order</th>
                        <th>Business</th>
                        <th>Status</th>
                        <th>Customer paid</th>
                        <th>Fez charged</th>
                        <th>Difference</th>
                        <th>Charge the shop</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($deliveries as $delivery)
                        @php
                            $known = $delivery->feeCollected !== null && $delivery->actualFee !== null;
                            $difference = $known ? round((float) $delivery->feeCollected - (float) $delivery->actualFee, 2) : null;
                            $already = $charged[$delivery->id] ?? 0;
                        @endphp
                        <tr>
                            <td><a href="{{ route('admin.orders.show', $delivery->orderId) }}">{{ $orders[$delivery->orderId]->paymentRef ?? $delivery->reference }}</a><br><span class="muted">{{ $delivery->createdAt?->timezone('Africa/Lagos')->format('d M Y, H:i') }}</span></td>
                            <td>{{ $shops[$delivery->tenantId] ?? '—' }}</td>
                            <td>{{ $words($delivery->status) }}@if ($delivery->lastError)<br><span class="muted">{{ $delivery->lastError }}</span>@endif</td>
                            <td>{{ $delivery->feeCollectedAt ? $money($delivery->feeCollected) : 'Not paid yet' }}</td>
                            <td>{{ $money($delivery->actualFee) }}</td>
                            <td>{{ $difference === null ? '—' : DeliveryController::signed($difference) }}</td>
                            <td>
                                @if ($already > 0)<span class="muted">{{ $money($already) }} charged</span>@endif
                                @if ($delivery->feeCollectedAt)
                                    <details>
                                        <summary>{{ $already > 0 ? 'Charge more' : 'Charge' }}</summary>
                                        <form method="post" action="{{ route('admin.deliveries.charge', $delivery) }}" data-busy>
                                            @csrf
                                            <label class="ui-field"><span>Amount (₦)</span><input type="number" name="amount" min="0.01" step="0.01" value="{{ $difference !== null && $difference + $already < 0 ? -round($difference + $already, 2) : '' }}" required></label>
                                            <label class="ui-field"><span>Reason, which the shop sees</span><input name="reason" minlength="5" maxlength="300" placeholder="For example, parcel was heavier than entered" required></label>
                                            <button type="submit" data-loading="Saving…"><span data-label>Add charge</span></button>
                                        </form>
                                    </details>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td class="empty" colspan="7">No deliveries on the SalesDock account yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
            <nav class="pager" aria-label="Pages">
                @if ($page > 1)
                    <a href="{{ request()->fullUrlWithQuery(['page' => $page - 1]) }}">Previous</a>
                @else
                    <span class="off">Previous</span>
                @endif
                <span>Page {{ $page }} of {{ $pages }}</span>
                @if ($page < $pages)
                    <a href="{{ request()->fullUrlWithQuery(['page' => $page + 1]) }}">Next</a>
                @else
                    <span class="off">Next</span>
                @endif
            </nav>
        </section>

        @if ($history->isNotEmpty())
            <section class="card">
                <p class="kicker band">Statement for {{ $shops[$shop] }}</p>
                @include('merchant.partials.delivery-charges', ['charges' => $history])
            </section>
        @endif
    </div>
@endsection
