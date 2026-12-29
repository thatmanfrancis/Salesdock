@extends('layouts.store')
@use('App\Support\Naira')

@section('title', ($config->metaTitle ?: $config->storeName).' | SalesDock')

@section('content')
    @if ($config->bannerImageUrl && $search === '' && $category === '')
        <section class="sf-banner" aria-label="Store banner">
            <img src="{{ $config->bannerImageUrl }}" alt="{{ $config->storeName }}">
        </section>
    @endif

    @if ($categories->count() > 1)
        <nav class="sf-cats" aria-label="Categories">
            <a href="{{ route('store.show', ['slug' => $tenant->slug, 'q' => $search ?: null]) }}" class="{{ $category === '' ? 'on' : '' }}" @if ($category === '') aria-current="page" @endif>All</a>
            @foreach ($categories as $cat)
                <a
                    href="{{ route('store.show', ['slug' => $tenant->slug, 'category' => $cat, 'q' => $search ?: null]) }}"
                    class="{{ $category === $cat ? 'on' : '' }}"
                    @if ($category === $cat) aria-current="page" @endif
                >{{ $cat }}</a>
            @endforeach
        </nav>
    @endif

    <div class="sf-results">
        <h1>
            @if ($search !== '')
                Results for “{{ $search }}”
            @else
                {{ $category !== '' ? $category : 'All products' }}
            @endif
        </h1>
        @if ($search !== '')
            <a href="{{ route('store.show', ['slug' => $tenant->slug, 'category' => $category ?: null]) }}">Clear search</a>
        @else
            <span>{{ $products->count() }} {{ Str::plural('item', $products->count()) }}</span>
        @endif
    </div>

    <section class="sf-grid" aria-label="Products">
        @forelse ($products as $product)
            @php
                $available = max(0, (int) $product->currentStock - (int) $product->reservedQty);
                $inCart = (int) ($cartItems[$product->id] ?? 0);
                $wasPrice = $product->isDiscounted && (float) $product->originalPrice > (float) $product->price ? (float) $product->originalPrice : null;
            @endphp
            <article class="sf-card {{ $available < 1 ? 'is-out' : '' }}">
                <a class="sf-card-media" href="{{ route('store.product', [$tenant->slug, $product]) }}" tabindex="-1" aria-hidden="true">
                    @include('store.partials.thumb')
                    @if ($available < 1)
                        <span class="sf-badge out">Sold out</span>
                    @elseif ($wasPrice)
                        <span class="sf-badge">{{ max(1, (int) round((1 - $product->price / $wasPrice) * 100)) }}% off</span>
                    @endif
                </a>
                <div class="sf-card-body">
                    <a href="{{ route('store.product', [$tenant->slug, $product]) }}" title="{{ $product->name }}">{{ $product->name }}</a>
                    <p class="sf-card-price">
                        <strong>{{ Naira::format($product->price) }}</strong>
                        @if ($wasPrice)
                            <s>{{ Naira::format($wasPrice) }}</s>
                        @endif
                    </p>
                    @if ($available > 0 && $available <= 5)
                        <p class="sf-stock low">Only {{ $available }} left</p>
                    @endif
                </div>
                @if ($available > 0)
                    <div class="sf-card-action">
                        <form method="post" action="{{ route('store.cart.add', $tenant->slug) }}" data-sf-cart-add @if ($inCart > 0) hidden @endif>
                            @csrf
                            <input type="hidden" name="productId" value="{{ $product->id }}">
                            <button type="submit" class="sf-btn soft" aria-label="Add {{ $product->name }} to cart">Add to cart</button>
                        </form>
                        @include('store.partials.stepper', ['qty' => $inCart])
                    </div>
                @endif
            </article>
        @empty
            <div class="sf-empty">
                @if ($search !== '' || $category !== '')
                    <p>Nothing matches that yet.</p>
                    <a class="sf-btn" href="{{ route('store.show', $tenant->slug) }}">See all products</a>
                @else
                    <p>This shop hasn't added any products yet. Please check back soon.</p>
                @endif
            </div>
        @endforelse
    </section>
@endsection
