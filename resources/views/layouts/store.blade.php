<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Store')</title>
    @if ($config->metaDescription)
        <meta name="description" content="{{ $config->metaDescription }}">
    @endif
    @include('partials.favicon')
    @include('partials.google-analytics')
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=space-grotesk:400,500,600,700" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/salesdock.css') }}?v={{ filemtime(public_path('css/salesdock.css')) }}">
    <script>
        window.sfNaira = function (amount) {
            var rounded = Math.round(amount * 100) / 100;
            var digits = rounded % 1 === 0 ? 0 : 2;
            return '₦' + rounded.toLocaleString('en-NG', { minimumFractionDigits: digits, maximumFractionDigits: digits });
        };
    </script>
</head>
@php
    $accent = \App\Support\AccentColor::palette($config->accentColor);
    $isCheckout = trim($__env->yieldContent('checkout')) !== '';
    $itemsInCart = (int) ($cartCount ?? 0);
@endphp
<body class="storefront" style="--sf-fill: {{ $accent['fill'] }}; --sf-ink: {{ $accent['ink'] }}; --sf-text: {{ $accent['text'] }}">
    <header class="sf-header">
        <div class="sf-header-inner">
            <a class="sf-store-brand" href="{{ route('store.show', $tenant->slug) }}">
                <strong>{{ $config->storeName }}</strong>
                @if ($config->tagline)
                    <span>{{ $config->tagline }}</span>
                @endif
            </a>

            @if ($isCheckout)
                <span class="sf-secure">
                    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="5" y="11" width="14" height="9" rx="2"/>
                        <path d="M8 11V8a4 4 0 0 1 8 0v3"/>
                    </svg>
                    Secure checkout
                </span>
            @else
                <button type="button" class="sf-search-open" aria-label="Search products" aria-haspopup="dialog" data-search-open>
                    <svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                        <circle cx="11" cy="11" r="7"/>
                        <path d="m20 20-3.5-3.5"/>
                    </svg>
                </button>

                <a class="sf-cart-link" href="{{ route('store.cart', $tenant->slug) }}" aria-label="Cart, {{ $itemsInCart }} {{ Str::plural('item', $itemsInCart) }}" data-sf-cart-link>
                    <svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M2 3h3l2.2 11.2a1.5 1.5 0 0 0 1.5 1.3h8.6a1.5 1.5 0 0 0 1.5-1.2L20.5 7H6"/>
                        <circle cx="9.5" cy="20" r="1.25"/>
                        <circle cx="17" cy="20" r="1.25"/>
                    </svg>
                    <span>Cart</span>
                    <i data-sf-cart-count @if ($itemsInCart < 1) hidden @endif>{{ $itemsInCart }}</i>
                </a>
            @endif
        </div>
    </header>

    <main class="sf-main">
        @if (session('status'))
            <p class="sf-flash ok" role="status">{{ session('status') }}</p>
        @endif
        @if ($errors->any())
            <p class="sf-flash error" role="alert">{{ $errors->first() }}</p>
        @endif
        @yield('content')
    </main>

    <footer class="sf-footer">
        <p>{{ $config->storeName }}</p>
        <a href="{{ url('/') }}" class="sf-powered">
            <span>Powered by</span>
            <img src="{{ asset('salesdock-logo.svg') }}" alt="SalesDock">
        </a>
    </footer>

    @unless ($isCheckout)
        @include('store.partials.search')
    @endunless

    <div class="sf-toast" data-sf-toast role="status" hidden>
        <span></span>
        <a href="{{ route('store.cart', $tenant->slug) }}">View cart</a>
    </div>

    <script>
        (function () {
            const token = document.querySelector('meta[name="csrf-token"]')?.content;
            const toast = document.querySelector('[data-sf-toast]');
            const cartPage = document.querySelector('[data-sf-cart-page]');
            let toastTimer;

            function showToast(message, isError) {
                toast.querySelector('span').textContent = message;
                toast.querySelector('a').hidden = !!isError;
                toast.classList.toggle('error', !!isError);
                toast.hidden = false;
                clearTimeout(toastTimer);
                toastTimer = setTimeout(function () { toast.hidden = true; }, isError ? 5000 : 3000);
            }

            function updateCartBadge(count) {
                const badge = document.querySelector('[data-sf-cart-count]');
                if (!badge) return;
                badge.textContent = String(count);
                badge.hidden = count < 1;
                badge.closest('a').setAttribute('aria-label', 'Cart, ' + count + (count === 1 ? ' item' : ' items'));
            }

            function setQty(stepper, qty) {
                const minus = stepper.querySelector('[data-step="-1"]');
                const plus = stepper.querySelector('[data-step="1"]');
                stepper.querySelector('output').textContent = String(qty);
                minus.value = String(Math.max(0, qty - 1));
                plus.value = String(qty + 1);
                plus.disabled = qty >= Number(plus.dataset.max);
                if (cartPage) return;
                const hadFocus = document.activeElement;
                const add = stepper.parentElement.querySelector('[data-sf-cart-add]');
                const viewCart = stepper.parentElement.querySelector('[data-sf-view-cart]');
                stepper.hidden = qty < 1;
                if (add) add.hidden = qty > 0;
                if (viewCart) viewCart.hidden = qty < 1;
                if (hadFocus && add?.contains(hadFocus) && qty > 0) plus.focus();
                if (hadFocus && stepper.contains(hadFocus) && qty < 1) add?.querySelector('button').focus();
            }

            async function send(url, body) {
                const response = await fetch(url, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': token || '' },
                    body: body,
                    credentials: 'same-origin',
                });
                const data = await response.json().catch(function () { return {}; });
                if (!response.ok) {
                    if (response.status === 419) throw new Error('This page has been open a while. Refresh it and try again.');
                    throw new Error(Object.values(data.errors || {})[0]?.[0] || data.message || 'Your cart could not be updated.');
                }
                return data;
            }

            document.addEventListener('submit', async function (event) {
                const add = event.target.closest('[data-sf-cart-add]');
                const stepper = event.target.closest('[data-sf-stepper]');
                if (!add && !stepper) return;

                event.preventDefault();
                const form = add || stepper;
                if (form.dataset.busy) return;
                form.dataset.busy = '1';

                try {
                    const body = new FormData(form);
                    if (add) {
                        const data = await send(form.action, body);
                        updateCartBadge(data.cartCount || 0);
                        const partner = form.parentElement.querySelector('[data-sf-stepper]');
                        if (partner) setQty(partner, data.productQty || 0);
                        showToast(data.message || 'Added to cart.');
                    } else {
                        const id = form.dataset.product;
                        body.set(event.submitter.name, event.submitter.value);
                        const data = await send(form.action, body);
                        const qty = Number(data.items[id] || 0);
                        updateCartBadge(data.cartCount || 0);
                        if (cartPage && qty < 1) {
                            location.reload();
                            return;
                        }
                        setQty(form, qty);
                        if (cartPage) {
                            form.closest('[data-line]').querySelector('[data-line-total]').textContent = window.sfNaira(data.lineTotals[id] || 0);
                            cartPage.querySelector('[data-sf-subtotal]').textContent = window.sfNaira(data.subtotal);
                        }
                    }
                } catch (error) {
                    showToast(error instanceof TypeError ? 'No connection. Please try again.' : error.message, true);
                } finally {
                    delete form.dataset.busy;
                }
            });

            // Going back from the cart shows a saved copy of the page, so refresh its quantities.
            window.addEventListener('pageshow', function (event) {
                if (event.persisted && document.querySelector('[data-sf-stepper]')) location.reload();
            });
        })();
    </script>
    @include('partials.support-widgets')
</body>
</html>
