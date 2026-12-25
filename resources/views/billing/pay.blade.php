@extends(auth()->check() ? 'layouts.app' : 'layouts.guest')

@section('title', 'Pay invoice | SalesDock')

@php
    $pricing = \App\Services\SubscriptionPricing::forInvoice($invoice);
    $money = fn (float $amount): string => '₦'.number_format($amount, fmod($amount, 1.0) === 0.0 ? 0 : 2);
    $cycleName = ['MONTHLY' => 'Monthly', 'QUARTERLY' => 'Quarterly', 'ANNUALLY' => 'Yearly'][$invoice->billingCycle] ?? $invoice->billingCycle;
@endphp

@section('content')
    @include('billing.pay-styles')
    <div @class(['page', 'pay-guest' => ! auth()->check()])>
        @guest
            <div class="pay-logo"><x-auth.logo /></div>
        @endguest
        <section id="paybox">
            <header>
                <h1>{{ $planName ?? 'SalesDock' }} <span>{{ $cycleName }}</span></h1>
                <p class="amount">{{ $money((float) $invoice->amount) }}</p>
                @if ($pricing['introRemaining'] > 0)
                    <p class="note">{{ \App\Services\SubscriptionPricing::description($pricing) }}</p>
                @endif
                @if ($replacesPlan ?? false)
                    <p class="note">Starts once you pay. Unused time isn't credited.</p>
                @endif
            </header>

            @if (! auth()->check() && $errors->any())
                <p class="problem" role="alert">{{ $errors->first() }}</p>
            @endif

            @if (($cardForm ?? false) || $ready)
                @if ($transfer ?? false)
                    <div class="tabs" role="tablist" aria-label="Payment method" data-pay-tabs>
                        <button type="button" role="tab" id="tab-card" aria-controls="pane-card" aria-selected="{{ $transferAccount ? 'false' : 'true' }}">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/></svg>Card
                        </button>
                        <button type="button" role="tab" id="tab-transfer" aria-controls="pane-transfer" aria-selected="{{ $transferAccount ? 'true' : 'false' }}">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 10l9-6 9 6M5 10v8m4.7-8v8m4.6-8v8M19 10v8M3 20h18"/></svg>Bank transfer
                        </button>
                    </div>
                @endif

                <div id="pane-card" @if ($transfer ?? false) role="tabpanel" aria-labelledby="tab-card" @endif @if (($transfer ?? false) && $transferAccount) hidden @endif>
                    @if ($cardForm ?? false)
                        @include('billing.card-form')
                    @else
                        <form method="post" action="{{ route('billing.start', ['invoice' => $invoice->invoiceNumber]) }}" data-pay-form>
                            @csrf
                            @if (($invoice->billingMetadata['checkoutState'] ?? '') === 'READY')
                                <p class="note">{{ ($invoice->billingMetadata['autoRenewRequested'] ?? false) ? 'Continue your open checkout. Automatic renewal was requested; you can withdraw it in Billing.' : 'Continue your open checkout. This is a one-time card payment.' }}</p>
                            @elseif ($canAutoRenew ?? false)
                                <input type="hidden" name="authorizationVersion" value="{{ \App\Services\RecurringBilling::TERMS_VERSION }}">
                                @include('billing.renew-choice', ['attributes' => 'name="autoRenew" value="1"'])
                            @else
                                <p class="note">This is a one-time card payment.</p>
                            @endif
                            <button type="submit" class="go" data-loading="Opening {{ $gatewayLabel }}…">Pay with {{ $gatewayLabel }}</button>
                        </form>
                        <script>
                            document.querySelector('[data-pay-form]').addEventListener('submit', function (event) {
                                var button = event.target.querySelector('.go');
                                button.disabled = true;
                                button.textContent = button.dataset.loading;
                            });
                        </script>
                    @endif
                </div>

                @if ($transfer ?? false)
                    <div id="pane-transfer" role="tabpanel" aria-labelledby="tab-transfer" @unless ($transferAccount) hidden @endunless>
                        @include('billing.transfer')
                    </div>
                    <script>
                        (function () {
                            const tabs = [...document.querySelectorAll('[data-pay-tabs] [role=tab]')];
                            const choose = (chosen) => tabs.forEach((tab) => {
                                tab.setAttribute('aria-selected', tab === chosen);
                                tab.tabIndex = tab === chosen ? 0 : -1;
                                document.getElementById(tab.getAttribute('aria-controls')).hidden = tab !== chosen;
                            });
                            tabs.forEach((tab, index) => {
                                tab.addEventListener('click', () => choose(tab));
                                tab.addEventListener('keydown', (event) => {
                                    if (!['ArrowLeft', 'ArrowRight'].includes(event.key)) return;
                                    const next = tabs[(index + 1) % tabs.length];
                                    choose(next);
                                    next.focus();
                                });
                            });
                        })();
                    </script>
                @endif
                <p class="foot">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg>
                    Secured by {{ $gatewayLabel }} · <a href="{{ route('terms') }}">Terms</a> · <a href="{{ route('privacy') }}">Privacy</a>
                </p>
            @else
                <p class="problem">Payment is not configured yet. Please contact support.</p>
            @endif
        </section>
        <a id="payback" href="{{ auth()->check() ? route('billing') : route('login') }}">← Go back</a>
    </div>
@endsection
