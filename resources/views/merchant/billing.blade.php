@extends('layouts.app')

@section('title', 'Billing | SalesDock')

@php
    $money = function ($amount) {
        $amount = (float) $amount;
        $digits = abs($amount - round($amount)) < 0.001 ? 0 : 2;

        return '₦'.number_format($amount, $digits);
    };
    $price = function ($plan) use ($cycle, $money) {
        $amount = (float) match ($cycle) {
            'QUARTERLY' => $plan->quarterlyPrice,
            'ANNUALLY' => $plan->annualPrice,
            default => $plan->monthlyPrice,
        };

        return $amount <= 0 ? 'Free' : $money($amount);
    };
    $slot = fn ($count) => (int) $count >= 999 ? 'Unlimited' : number_format((int) $count);
    $features = function ($plan) {
        $raw = $plan->features;
        if (! is_array($raw)) {
            return [];
        }
        if (array_is_list($raw)) {
            return array_values(array_filter($raw, fn ($item) => is_string($item) && trim($item) !== ''));
        }
        $lines = [];
        foreach ($raw as $key => $value) {
            if ($value) {
                $lines[] = \Illuminate\Support\Str::headline((string) $key);
            }
        }

        return $lines;
    };
    $currentPrice = null;
    if ($subscription?->plan) {
        $amount = (float) match ($subscription->billingCycle) {
            'QUARTERLY' => $subscription->plan->quarterlyPrice,
            'ANNUALLY' => $subscription->plan->annualPrice,
            default => $subscription->plan->monthlyPrice,
        };
        $currentPrice = $amount <= 0 ? 'Free' : $money($amount);
    }
@endphp

@section('content')
    <div class="page">
        <section class="bill-now">
            @if ($subscription?->onTrial())
                @php
                    $trialDays = $subscription->trialEndsAt ? max(0, (int) ceil(now()->diffInSeconds($subscription->trialEndsAt, false) / 86400)) : 0;
                @endphp
                <div>
                    <span>Current plan</span>
                    <strong>Free trial — every feature unlocked</strong>
                    <p>
                        <span class="badge pending">{{ $statuses['TRIALING'] }}</span>
                        Ends {{ $subscription->trialEndsAt?->timezone('Africa/Lagos')->format('d M Y') ?: '—' }}.
                    </p>
                    <p class="bill-trial">{{ $trialDays }} {{ $trialDays === 1 ? 'day' : 'days' }} left. Pick a plan before the trial ends to keep selling without interruption.</p>
                </div>
            @elseif ($subscription && ! $subscription->hasPlanAccess())
                <div>
                    <span>Current access</span>
                    <strong>{{ $subscription->usesBasicAccess() ? 'Basic — free access' : 'No active paid plan' }}</strong>
                    @if ($subscription->usesBasicAccess())
                        <p>Keep selling with POS, basic inventory, customers, sales history and refunds. Your paid subscription has ended; automatic renewal is off.</p>
                        <p>Upgrade for advanced analytics, staff management, promotions, purchase orders and the online storefront. Your existing data and invoices are retained.</p>
                    @else
                        <p><span class="badge cancelled">{{ $statuses[$subscription->status] ?? $subscription->status }}</span> This account is suspended. Contact support for help.</p>
                    @endif
                </div>
            @elseif ($subscription?->plan)
                <div>
                    <span>Current plan</span>
                    <strong>{{ $subscription->plan->name }}</strong>
                    <p>
                        <span class="badge {{ $subscription->status === 'ACTIVE' ? 'active' : ($subscription->status === 'PAST_DUE' ? 'pending' : 'cancelled') }}">{{ $statuses[$subscription->status] ?? $subscription->status }}</span>
                        {{ $cycles[$subscription->billingCycle] ?? $subscription->billingCycle }} at {{ $currentPrice }}.
                        Period ends {{ $subscription->currentPeriodEnd?->timezone('Africa/Lagos')->format('d M Y') ?: '—' }}.
                    </p>
                </div>
            @else
                <div>
                    <span>Current plan</span>
                    <strong>No subscription on this shop.</strong>
                </div>
            @endif
        </section>

        @if ($subscription)
            <section class="card">
                <h2>Automatic renewal</h2>
                @if ($renewalApprovalUrl ?? null)
                    <p><strong>Your bank needs you to approve this renewal.</strong> <a href="{{ $renewalApprovalUrl }}" rel="noopener">Approve renewal</a></p>
                @endif
                @if ($subscription->autoRenew)
                    <p>Enabled: ₦{{ number_format((float) $subscription->recurringAmount, 2) }} {{ strtolower($cycles[$subscription->billingCycle] ?? $subscription->billingCycle) }} through {{ ucfirst($subscription->recurringProvider) }}. Next payment: {{ $subscription->currentPeriodEnd?->timezone('Africa/Lagos')->format('d M Y') }}.</p>
                    <p>{{ $subscription->recurringConsent['card']['brand'] ?? 'Card' }} ending {{ $subscription->recurringConsent['card']['last4'] ?? '—' }}. Only a discount expiry disclosed in your authorisation can change the amount automatically.</p>
                    @if ($subscription->billingPricing)
                        <p>Upcoming schedule: {{ \App\Services\SubscriptionPricing::description($subscription->billingPricing, false) }}</p>
                    @endif
                @else
                    <p>Automatic renewal is off. No future automatic charge is authorised.</p>
                    @if ($subscription->status === 'ACTIVE' && $subscription->currentPeriodEnd?->isFuture())
                        <p>Your paid subscription stays active until {{ $subscription->currentPeriodEnd->timezone('Africa/Lagos')->format('d M Y') }}.</p>
                    @endif
                @endif
                @if (auth()->user()?->role?->name === 'Owner')
                    @if ($subscription->autoRenew)
                        <form method="post" action="{{ route('billing.auto-renew.destroy') }}" data-busy>
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="bill-renew-switch" role="switch" aria-checked="true" aria-label="Automatic renewal. Turn off">
                                <span class="bill-renew-track" aria-hidden="true"></span> On — turn off
                            </button>
                        </form>
                        <p>Turning this off keeps your paid access until the period ends. A charge already submitted may still complete.</p>
                    @else
                        <button type="button" class="bill-renew-switch" role="switch" aria-checked="false" aria-label="Automatic renewal. Turn on" aria-haspopup="dialog" aria-controls="renewal-enable-dialog" id="renewal-enable-button" @disabled(! ($renewalSetup['available'] ?? false))>
                            <span class="bill-renew-track" aria-hidden="true"></span> Off — turn on
                        </button>
                        @if ($renewalSetup['available'] ?? false)
                            <p>Check whether your previous subscription payment has a reusable card. Review and approve the amount and date first. Nothing is charged when you enable it. If you paid by bank transfer, keep your current paid access and opt in when you next renew by card.</p>
                            <dialog id="renewal-enable-dialog" class="bill-renew-dialog" aria-labelledby="renewal-enable-title">
                                <form method="post" action="{{ route('billing.auto-renew.store') }}" data-busy>
                                    @csrf
                                    <h2 id="renewal-enable-title">Enable automatic renewal</h2>
                                    <p>{{ $subscription->plan?->name }} · {{ $cycles[$subscription->billingCycle] ?? $subscription->billingCycle }}</p>
                                    <p><strong>Next charge: ₦{{ number_format($renewalSetup['amount'], 2) }} on {{ $subscription->currentPeriodEnd->timezone('Africa/Lagos')->format('d M Y') }}.</strong></p>
                                    <p>{{ \App\Services\SubscriptionPricing::description($renewalSetup['pricing'], false) }}</p>
                                    <p>We will verify your previous subscription payment with the payment provider. No payment is taken today. Bank transfers cannot supply a reusable card; if you previously paid by transfer, renewal stays off until you renew by card and opt in. Your existing paid period is preserved.</p>
                                    <input type="hidden" name="authorizationVersion" value="{{ \App\Services\RecurringBilling::TERMS_VERSION }}">
                                    <input type="hidden" name="setupToken" value="{{ $renewalSetup['token'] }}">
                                    <label class="bill-renew-consent">
                                        <input type="checkbox" name="acceptRenewal" value="1" required>
                                        <span>{{ \App\Services\RecurringBilling::consentText($renewalSetup['amount'], $subscription->billingCycle, $renewalSetup['pricing'], false) }}</span>
                                    </label>
                                    <p><a href="{{ route('recurring.terms') }}" target="_blank" rel="noopener">Read the recurring card authorisation</a></p>
                                    <div class="ui-modal-actions">
                                        <button type="button" id="renewal-enable-cancel">Cancel</button>
                                        <button type="submit" data-loading="Verifying card…">Confirm and enable</button>
                                    </div>
                                </form>
                            </dialog>
                            <script>
                                const renewalDialog = document.getElementById('renewal-enable-dialog');
                                document.getElementById('renewal-enable-button').addEventListener('click', () => renewalDialog.showModal());
                                document.getElementById('renewal-enable-cancel').addEventListener('click', () => renewalDialog.close());
                            </script>
                        @else
                            <p>{{ $renewalSetup['reason'] ?? 'Automatic renewal is unavailable. You can renew manually by card.' }}</p>
                        @endif
                        @if ($pendingRenewalConsent ?? false)
                            <p>A checkout has a pending renewal request. You can withdraw that request before it completes.</p>
                            <form method="post" action="{{ route('billing.auto-renew.destroy') }}">
                                @csrf
                                @method('DELETE')
                                <button type="submit">Withdraw pending renewal request</button>
                            </form>
                        @endif
                    @endif
                    @if (! empty($subscription->recurringConsent['invoiceId']))
                        <p><a href="{{ route('billing.authorization', $subscription->recurringConsent['invoiceId']) }}">View or print your card authorisation record</a></p>
                    @endif
                @endif
                <p>Only card payments can renew automatically. If you pay by bank transfer, you pay again when each period ends.</p>
                <p><a href="{{ route('recurring.terms') }}">Recurring card payment terms</a></p>
            </section>
        @endif

        <div class="cycle-pick">
            @foreach ($cycles as $key => $label)
                <a href="{{ route('billing', ['cycle' => $key]) }}" @class(['on' => $cycle === $key])>{{ $label }}</a>
            @endforeach
            <span>{{ $hints[$cycle] }}</span>
        </div>

        @unless ($canChange)
            <p class="bill-note">Ask the owner or a manager to change the plan.</p>
        @endunless

        <div class="plan-grid">
            @foreach ($plans as $plan)
                @php
                    $same = $subscription && in_array($subscription->status, ['ACTIVE', 'PAST_DUE'], true) && $subscription->planId === $plan->id;
                    $current = $same && $subscription->billingCycle === $cycle;
                    $amount = (float) match ($cycle) {
                        'QUARTERLY' => $plan->quarterlyPrice,
                        'ANNUALLY' => $plan->annualPrice,
                        default => $plan->monthlyPrice,
                    };
                @endphp
                <article @class(['plan-card', 'current' => $current])>
                    <div>
                        <p class="tier">{{ ucfirst(strtolower($plan->tier)) }}</p>
                        <h2>{{ $plan->name }}</h2>
                        @if ($plan->description)
                            <p>{{ $plan->description }}</p>
                        @endif
                    </div>
                    <p class="price">{{ $price($plan) }} <span>{{ $suffix[$cycle] }}</span></p>
                    @if (($introductoryEligible ?? false) && isset($plan->introductoryPricing[$cycle]))
                        <p>Introductory offer: {{ $money($plan->introductoryPricing[$cycle]['amount']) }} per billing period for {{ $plan->introductoryPricing[$cycle]['periods'] }} paid period(s), then {{ $price($plan) }} {{ $suffix[$cycle] }}.</p>
                    @endif
                    <p class="limits">{{ $slot($plan->maxUsers) }} users, {{ $slot($plan->maxBranches) }} {{ (int) $plan->maxBranches === 1 ? 'branch' : 'branches' }}, {{ $slot($plan->maxProducts) }} products</p>
                    @if ($features($plan) !== [])
                        <ul>
                            @foreach ($features($plan) as $feature)
                                <li>{{ $feature }}</li>
                            @endforeach
                        </ul>
                    @endif
                    @if ($current && $subscription->status === 'ACTIVE')
                        <p class="current-label">Current plan</p>
                    @elseif ($canChange)
                        <form method="post" action="{{ route('billing.choose') }}">
                            @csrf
                            <input type="hidden" name="plan" value="{{ $plan->id }}">
                            <input type="hidden" name="cycle" value="{{ $cycle }}">
                            @if ($amount > 0 && ! $ready)
                                <button type="button" disabled>Payment key missing</button>
                            @elseif ($subscription && ! $subscription->hasPlanAccess())
                                <button type="submit">Subscribe to this plan</button>
                            @elseif ($same)
                                <button type="submit">Switch to {{ strtolower($cycles[$cycle]) }}</button>
                            @elseif ($subscription && $subscription->status !== 'TRIALING')
                                <button type="submit">Switch to this plan</button>
                            @else
                                <button type="submit">Get started</button>
                            @endif
                        </form>
                    @endif
                </article>
            @endforeach
        </div>

        <section class="card orders">
            <div class="invoice-head">
                <h2>Invoices</h2>
                <p>Every bill for this shop.</p>
            </div>
            <table>
                <thead>
                    <tr>
                        <th>Invoice</th>
                        <th>Cycle</th>
                        <th>Period</th>
                        <th class="num">Amount</th>
                        <th>Status</th>
                        <th>Date</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($invoices as $invoice)
                        <tr>
                            <td><a href="{{ route('billing.invoice', $invoice) }}">{{ $invoice->invoiceNumber }}</a></td>
                            <td>{{ $cycles[$invoice->billingCycle] ?? $invoice->billingCycle }}</td>
                            <td>{{ $invoice->periodStart?->timezone('Africa/Lagos')->format('d M Y') ?: '—' }} – {{ $invoice->periodEnd?->timezone('Africa/Lagos')->format('d M Y') ?: '—' }}</td>
                            <td class="num">{{ $money($invoice->amount) }}</td>
                            <td><span class="badge {{ $invoice->status === 'PAID' ? 'active' : ($invoice->status === 'PENDING' ? 'pending' : 'cancelled') }}">{{ $invoiceStatuses[$invoice->status] ?? $invoice->status }}</span></td>
                            <td>{{ $invoice->createdAt?->timezone('Africa/Lagos')->format('d M Y') ?: '—' }}</td>
                            <td>
                                @if ($invoice->status === 'PENDING' && (float) $invoice->amount > 0 && $canChange)
                                    <a href="{{ route('billing.pay', $invoice) }}">Pay now</a>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td class="empty" colspan="7">No invoices yet.</td>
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
