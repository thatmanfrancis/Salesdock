{{-- The short line and the full text below it describe the same charge: the owner's approval is recorded with the full text. --}}
@php
    $renewal = \App\Services\SubscriptionPricing::forInvoice($invoice);
    $every = ['MONTHLY' => 'every month', 'QUARTERLY' => 'every 3 months', 'ANNUALLY' => 'every year'][$invoice->billingCycle] ?? '';
    $from = $invoice->periodEnd?->timezone('Africa/Lagos')->format('d M Y');
@endphp
<div class="renew">
    <label>
        <input type="checkbox" {!! $attributes !!}>
        <span>Renew automatically
            <small>{{ $renewal['introRemaining'] > 0 ? 'Starts '.$from.' at the prices above.' : '₦'.number_format((float) $invoice->amount, 2).' '.$every.' from '.$from.'.' }} Cancel anytime.</small>
        </span>
    </label>
    <details>
        <summary>What you agree to</summary>
        <p>{{ \App\Services\RecurringBilling::consentText((float) $invoice->amount, $invoice->billingCycle, $renewal) }}</p>
        <p>Leave the box unticked for a one-time card payment. <a href="{{ route('recurring.terms') }}" target="_blank" rel="noopener">Read the authorisation</a></p>
    </details>
</div>
