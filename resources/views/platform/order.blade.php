@extends('layouts.app')

@php
    $money = fn ($amount) => '₦'.number_format((float) $amount, 2);
    $words = fn ($value) => ucfirst(strtolower(str_replace('_', ' ', (string) $value)));
    $ref = $order->paymentRef ?: strtoupper(substr($order->id, -8));
    $gap = $order->status === 'COMPLETED' && $paid > 0 ? round($paid - (float) $order->netAmount, 2) : 0;
    $actionLabels = [
        'complete' => 'Mark as paid and complete',
        'cancel' => 'Cancel the order',
        'return' => 'Mark as returned',
        'reopen' => 'Reopen the order',
    ];
@endphp

@section('title', 'Order '.$ref.' | SalesDock')

@section('content')
    <div class="page">
        <div class="order-head">
            <a class="back" href="{{ route('admin.orders') }}">Back</a>
            <strong>Order {{ $ref }}</strong>
            <span class="badge {{ strtolower($order->status) }}">{{ $statuses[$order->status] ?? $order->status }}</span>
        </div>

        <div class="order-grid">
            <div class="order-main">
                @if ($gap > 0)
                    <p class="note soon">The customer paid {{ $money($paid) }}, which is {{ $money($gap) }} more than this order now costs. The shop needs to give that back.</p>
                @elseif ($gap < 0)
                    <p class="note soon">The customer paid {{ $money($paid) }}, which is {{ $money(-$gap) }} less than this order now costs. The shop needs to collect the rest.</p>
                @endif

                <section class="card orders order-edit-card">
                    <p class="kicker band">Items and prices</p>
                    @if ($itemsLocked)
                        <p class="note soon order-edit-lock">{{ $itemsLocked }}</p>
                    @endif
                    <form class="order-edit" method="post" action="{{ route('admin.orders.items', $order) }}" data-busy>
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="version" value="{{ $version }}">
                        <fieldset @disabled($itemsLocked)>
                            <div class="order-edit-table"><table>
                                <thead>
                                    <tr>
                                        <th>Product</th>
                                        <th class="num">Quantity</th>
                                        <th class="num">Unit price (₦)</th>
                                        <th class="num">Total</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse ($items as $item)
                                        <tr>
                                            <td>{{ $names[$item->productId] ?? 'Deleted product' }}</td>
                                            <td class="num"><input type="number" name="items[{{ $item->id }}][quantity]" value="{{ old('items.'.$item->id.'.quantity', $item->quantity) }}" min="0" step="1" required aria-label="Quantity of {{ $names[$item->productId] ?? 'deleted product' }}"></td>
                                            <td class="num"><input type="number" name="items[{{ $item->id }}][unitPrice]" value="{{ old('items.'.$item->id.'.unitPrice', $item->unitPrice) }}" min="0" step="0.01" required aria-label="Unit price of {{ $names[$item->productId] ?? 'deleted product' }}"></td>
                                            <td class="num">{{ $money($item->lineTotal) }}</td>
                                        </tr>
                                    @empty
                                        <tr><td class="empty" colspan="4">No items on this order.</td></tr>
                                    @endforelse
                                </tbody>
                            </table></div>
                            <div class="totals">
                                @foreach ($totals as $label => $amount)
                                    <div @class(['off' => $amount < 0])><span>{{ $label }}</span><span>{{ $amount < 0 ? '−' : '' }}{{ $money(abs($amount)) }}</span></div>
                                @endforeach
                                <div class="grand"><span>Total</span><span>{{ $money($order->netAmount) }}</span></div>
                                @if ($includedVat > 0)
                                    <div><span>Includes {{ $money($includedVat) }} VAT</span></div>
                                @endif
                            </div>
                            @unless ($itemsLocked)
                                <div class="order-edit-fields">
                                    <p class="hint wide">Set a quantity to 0 to remove an item. VAT and the total are worked out when you save.@if ($order->status === 'COMPLETED') This sale is complete, so saving also updates the shop's stock and sales records. It does not move any money.@endif</p>
                                    <x-ui.select name="productId" label="Product to add" :value="old('productId', '')" :options="['' => 'None'] + $products" :searchable="true" />
                                    <label>Quantity to add <input type="number" name="addQuantity" value="{{ old('addQuantity', 1) }}" min="1" step="1"></label>
                                    <label>Discount (₦) <input type="number" name="discount" value="{{ old('discount', $order->discountAmount) }}" min="0" step="0.01"></label>
                                    @if ($order->deliveryMethod === 'FEZ')
                                        <label>Delivery fee (₦) <input type="number" name="deliveryFee" value="{{ old('deliveryFee', $order->deliveryFee) }}" min="0" step="0.01"></label>
                                    @endif
                                    <label class="wide">Reason, which the shop will see <input name="reason" value="{{ old('reason') }}" maxlength="255" required></label>
                                    <button type="submit" data-loading="Saving…"><span data-label>Save items and prices</span></button>
                                </div>
                            @endunless
                        </fieldset>
                    </form>
                </section>

                <section class="card orders order-edit-card">
                    <p class="kicker band">Customer and delivery details</p>
                    @if ($withFez)
                        <p class="note soon order-edit-lock">Fez already has this delivery, so the name, phone and address are fixed until it is cancelled. You can change the email and notes.</p>
                    @endif
                    <form class="order-edit" method="post" action="{{ route('admin.orders.details', $order) }}" data-busy>
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="version" value="{{ $version }}">
                        <div class="order-edit-fields">
                            <label>Name <input name="customerName" value="{{ old('customerName', $order->customerName) }}" maxlength="255" @readonly($withFez)></label>
                            <label>Phone <input name="customerPhone" value="{{ old('customerPhone', $order->customerPhone) }}" maxlength="50" @readonly($withFez)></label>
                            <label>Email <input type="email" name="customerEmail" value="{{ old('customerEmail', $order->customerEmail) }}" maxlength="255"></label>
                            @if ($order->deliveryMethod === 'FEZ')
                                @if ($withFez)
                                    <label>Delivery state <input name="deliveryState" value="{{ $order->deliveryState }}" readonly></label>
                                @else
                                    <x-ui.select name="deliveryState" label="Delivery state" :value="old('deliveryState', $order->deliveryState)" :options="array_combine($states, $states)" :searchable="true" />
                                @endif
                            @endif
                            <label class="wide">Address <textarea name="customerAddress" rows="2" maxlength="500" @readonly($withFez)>{{ old('customerAddress', $order->customerAddress) }}</textarea></label>
                            <label class="wide">Notes <textarea name="notes" rows="2" maxlength="255">{{ old('notes', $order->notes) }}</textarea></label>
                            @if ($order->deliveryMethod === 'FEZ' && ! $withFez)
                                <p class="hint wide">A new state can change what Fez charges. The delivery fee stays as it is unless you change it above.</p>
                            @endif
                            <button type="submit" data-loading="Saving…"><span data-label>Save details</span></button>
                        </div>
                    </form>
                </section>

                @if ($actions !== [])
                    <section class="card orders order-edit-card">
                        <p class="kicker band">Status</p>
                        <form class="order-edit" method="post" action="{{ route('admin.orders.status', $order) }}" data-busy>
                            @csrf
                            <input type="hidden" name="version" value="{{ $version }}">
                            <div class="order-edit-fields">
                                @if (in_array('complete', $actions, true))
                                    <p class="hint wide">Only mark an order as paid once the shop has the money.@if ($booksDelivery) <strong>This shop books Fez automatically, so marking it as paid also books the delivery and charges the shop's Fez wallet.</strong>@endif</p>
                                @elseif (in_array('return', $actions, true))
                                    <p class="hint wide">Returning puts the items back in stock. It does not refund the customer or cancel a Fez delivery.</p>
                                @elseif (in_array('reopen', $actions, true))
                                    <p class="hint wide">This order was cancelled because payment was not confirmed in time. Reopening holds its items again.</p>
                                @endif
                                <x-ui.select name="action" label="Change to" :value="old('action', '')" :options="['' => 'Choose…'] + array_intersect_key($actionLabels, array_flip($actions))" />
                                <label>Reason, which the shop will see <input name="statusReason" value="{{ old('statusReason') }}" maxlength="255" required></label>
                                <button type="submit" data-loading="Saving…"><span data-label>Change status</span></button>
                            </div>
                        </form>
                    </section>
                @endif
            </div>

            <aside class="order-side">
                <section class="card">
                    <p class="kicker">Order info</p>
                    <div class="info-row"><span>Shop</span><strong>@if ($shop)<a href="{{ route('admin.tenants.show', $shop) }}">{{ $shop->name }}</a>@else — @endif</strong></div>
                    <div class="info-row"><span>Branch</span><strong>{{ $branch ?: '—' }}</strong></div>
                    <div class="info-row"><span>Channel</span><strong>{{ $channels[$order->channel] ?? $order->channel }}</strong></div>
                    <div class="info-row"><span>Date</span><strong>{{ $order->createdAt?->timezone('Africa/Lagos')->format('d M Y, H:i') }}</strong></div>
                    <div class="info-row"><span>Cashier</span><strong>{{ $cashier ?: '—' }}</strong></div>
                    @if ($order->cancelReason)
                        <div class="info-row"><span>Cancel reason</span><strong>{{ $order->cancelReason }}</strong></div>
                    @endif
                    @if ($order->returnReason)
                        <div class="info-row"><span>Return reason</span><strong>{{ $order->returnReason }}</strong></div>
                    @endif
                </section>

                @if ($shop)
                    <section class="card">
                        <p class="kicker">Refunds, voids and Fez</p>
                        <p class="hint">Open this order in the shop to refund or void a paid sale, or to book or cancel its Fez delivery.</p>
                        @include('partials.open-shop', ['shop' => $shop->id, 'to' => '/orders/'.$order->id, 'label' => 'Open in the shop'])
                    </section>
                @endif

                <section class="card">
                    <p class="kicker">Payment</p>
                    @forelse ($transactions as $transaction)
                        <div class="info-row"><span>{{ $words($transaction->method) }}</span><strong>{{ $money($transaction->amount) }}</strong></div>
                        <div class="info-row"><span>Status</span><strong>{{ $words($transaction->status) }}</strong></div>
                        @if ($transaction->metadata['needsReview'] ?? false)
                            <p class="hint">{{ $transaction->metadata['reviewReason'] ?? 'This payment needs review.' }}</p>
                        @endif
                    @empty
                        <p class="empty">No payment recorded.</p>
                    @endforelse
                    @if ($proof)
                        <p class="hint">The customer sent a payment screenshot on {{ \Illuminate\Support\Carbon::parse($proof['uploadedAt'])->timezone('Africa/Lagos')->format('d M Y, H:i') }}. <a href="{{ route('admin.orders.payment-proof', $order) }}" target="_blank" rel="noopener">Open it</a></p>
                    @endif
                </section>

                @if ($delivery)
                    <section class="card">
                        <p class="kicker">Fez delivery</p>
                        <div class="info-row"><span>Status</span><strong>{{ $words($delivery->status) }}</strong></div>
                        <div class="info-row"><span>Fez order no.</span><strong>{{ $delivery->providerOrderNo ?: 'Not booked' }}</strong></div>
                        <div class="info-row"><span>Weight</span><strong>{{ number_format((float) $delivery->weightKg, 2) }} kg</strong></div>
                        <div class="info-row"><span>Paid by</span><strong>{{ $delivery->paidBySalesDock() ? 'SalesDock' : 'The shop' }}</strong></div>
                        @unless ($delivery->mayBeBooked())
                            <p class="hint">Cannot be booked until the payment company confirms the customer's payment. Marking the order as paid does not change this.</p>
                        @endunless
                        @if ($delivery->paidBySalesDock() && $delivery->lastError)
                            <p class="note ended">{{ $delivery->lastError }}</p>
                        @endif
                    </section>
                @endif
            </aside>
        </div>
    </div>
    <script>
        document.querySelectorAll('form[data-busy]').forEach((form) => {
            form.addEventListener('submit', (event) => {
                const button = form.querySelector('[type="submit"]');
                if (!button || button.disabled) return event.preventDefault();
                button.disabled = true;
                button.classList.add('is-busy');
                button.querySelector('[data-label]').textContent = button.dataset.loading;
            });
        });
    </script>
@endsection
