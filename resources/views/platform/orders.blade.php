@extends('layouts.app')

@section('title', 'Orders | SalesDock')

@section('content')
    <div class="page">
        <div class="page-head">
            <div class="heading">
                <h1>Orders</h1>
                <span class="tally">{{ number_format($total) }} total</span>
            </div>
            <x-ui.filter :action="route('admin.orders')" :active="$filtered" label="Filter orders">
                <div class="ui-field">
                    <span>Search</span>
                    <input type="search" name="q" value="{{ $q }}" placeholder="Order reference, name, phone, or email" maxlength="80">
                </div>
                <x-ui.select name="shop" label="Shop" :value="$shop" :options="['' => 'All shops'] + $shops->all()" :searchable="true" />
                <x-ui.select name="status" label="Status" :value="$status" :options="['' => 'All statuses'] + $statuses" />
                <x-ui.select name="channel" label="Channel" :value="$channel" :options="['' => 'All channels'] + $channels" />
                <div class="ui-filter-dates">
                    <x-ui.date name="from" label="From" :value="$from" />
                    <x-ui.date name="to" label="To" :value="$to" />
                </div>
            </x-ui.filter>
        </div>

        <section class="card orders">
            <table>
                <thead>
                    <tr>
                        <th>When</th>
                        <th>Order</th>
                        <th>Shop</th>
                        <th>Customer</th>
                        <th>Channel</th>
                        <th>Status</th>
                        <th class="num">Total</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($orders as $order)
                        <tr>
                            <td>{{ $order->createdAt?->timezone('Africa/Lagos')->format('d M Y, H:i') }}</td>
                            <td><a href="{{ route('admin.orders.show', $order) }}">{{ $order->paymentRef ?: strtoupper(substr($order->id, -8)) }}</a></td>
                            <td><a href="{{ route('admin.tenants.show', $order->tenantId) }}">{{ $shops[$order->tenantId] ?? '—' }}</a></td>
                            <td>{{ $order->customerName ?: 'Walk-in' }}@if ($order->customerPhone)<div class="muted">{{ $order->customerPhone }}</div>@endif</td>
                            <td>{{ $channels[$order->channel] ?? $order->channel }}</td>
                            <td><span class="badge {{ strtolower($order->status) }}">{{ $statuses[$order->status] ?? $order->status }}</span></td>
                            <td class="num">₦{{ number_format((float) $order->netAmount, 2) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td class="empty" colspan="7">No orders found.</td>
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
    </div>
@endsection
