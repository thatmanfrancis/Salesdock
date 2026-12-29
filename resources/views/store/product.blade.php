@extends('layouts.store')
@use('App\Support\Naira')

@section('title', $product->name.' | '.$config->storeName)

@section('content')
    @php
        $inCart = (int) ($cartItems[$product->id] ?? 0);
        $wasPrice = $product->isDiscounted && (float) $product->originalPrice > (float) $product->price ? (float) $product->originalPrice : null;
    @endphp

    <a class="sf-back" href="{{ route('store.show', $tenant->slug) }}">← All products</a>

    <section class="sf-product">
        <div class="sf-product-media">
            @include('store.partials.thumb', ['alt' => $product->name, 'loading' => 'eager'])
        </div>
        <div class="sf-product-info">
            @if ($product->category)
                <p class="sf-tag">{{ $product->category }}</p>
            @endif
            <h1>{{ $product->name }}</h1>
            <p class="sf-price">
                <strong>{{ Naira::format($product->price) }}</strong>
                @if ($wasPrice)
                    <s>{{ Naira::format($wasPrice) }}</s>
                @endif
            </p>
            <p class="sf-stock {{ $available < 1 ? 'out' : ($available <= 5 ? 'low' : 'ok') }}">
                {{ $available < 1 ? 'Sold out' : ($available <= 5 ? 'Only '.$available.' left' : 'In stock') }}
            </p>

            @if ($available > 0)
                <div class="sf-buy">
                    <form method="post" action="{{ route('store.cart.add', $tenant->slug) }}" data-sf-cart-add @if ($inCart > 0) hidden @endif>
                        @csrf
                        <input type="hidden" name="productId" value="{{ $product->id }}">
                        <button type="submit" class="sf-btn big">Add to cart</button>
                    </form>
                    @include('store.partials.stepper', ['qty' => $inCart])
                    <a class="sf-btn big" href="{{ route('store.cart', $tenant->slug) }}" data-sf-view-cart @if ($inCart < 1) hidden @endif>View cart</a>
                </div>
            @endif

            @if ($product->description)
                <div class="sf-desc">
                    <h2>About this item</h2>
                    <p>{!! nl2br(e($product->description)) !!}</p>
                </div>
            @endif
        </div>
    </section>
@endsection
