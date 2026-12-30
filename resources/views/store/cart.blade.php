@extends('layouts.store')
@use('App\Support\Naira')

@section('title', 'Cart | '.$config->storeName)

@section('content')
    <header class="sf-page-head">
        <h1>Your cart</h1>
        <a href="{{ route('store.show', $tenant->slug) }}">Keep shopping</a>
    </header>

    @if ($lines->isEmpty())
        <div class="sf-empty">
            <p>Your cart is empty.</p>
            <a class="sf-btn" href="{{ route('store.show', $tenant->slug) }}">Browse products</a>
        </div>
    @else
        <div class="sf-split" data-sf-cart-page>
            <section class="sf-panel" aria-label="Items in your cart">
                <ul class="sf-cart-list">
                    @foreach ($lines as $line)
                        @php
                            $product = $line['product'];
                            $available = max(0, (int) $product->currentStock - (int) $product->reservedQty);
                        @endphp
                        <li class="sf-cart-row" data-line="{{ $product->id }}">
                            <a class="sf-cart-thumb" href="{{ route('store.product', [$tenant->slug, $product]) }}" tabindex="-1" aria-hidden="true">
                                @include('store.partials.thumb')
                            </a>
                            <div class="sf-cart-meta">
                                <a href="{{ route('store.product', [$tenant->slug, $product]) }}">{{ $product->name }}</a>
                                <span>{{ Naira::format($line['unitPrice']) }} each @if ($line['regularPrice'] > $line['unitPrice'])<s>{{ Naira::format($line['regularPrice']) }}</s>@endif</span>
                                @if ($line['qty'] > $available)
                                    <span class="sf-stock out">{{ $available > 0 ? 'Only '.$available.' left. Please lower the quantity.' : 'Sold out. Please remove it.' }}</span>
                                @endif
                            </div>
                            <strong class="sf-cart-line" data-line-total>{{ Naira::format($line['lineTotal']) }}</strong>
                            <div class="sf-cart-controls">
                                @include('store.partials.stepper', ['qty' => $line['qty']])
                                <form method="post" action="{{ route('store.cart.remove', $tenant->slug) }}">
                                    @csrf
                                    @method('DELETE')
                                    <input type="hidden" name="productId" value="{{ $product->id }}">
                                    <button type="submit" class="sf-link-btn" aria-label="Remove {{ $product->name }}">Remove</button>
                                </form>
                            </div>
                        </li>
                    @endforeach
                </ul>
            </section>

            <aside class="sf-panel sf-summary">
                <p class="sf-total"><span>Subtotal</span> <strong data-sf-subtotal>{{ Naira::format($totals['subtotal']) }}</strong></p>
                <p class="sf-note">
                    {{ $totals['vatIncluded'] || $totals['vat'] <= 0 ? 'Any delivery or card charge is' : 'VAT and any delivery or card charge are' }} shown at checkout, before you pay.
                </p>
                <a class="sf-btn big" href="{{ route('store.checkout', $tenant->slug) }}">Go to checkout</a>
            </aside>
        </div>
    @endif
@endsection
