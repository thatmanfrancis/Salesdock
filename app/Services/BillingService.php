<?php

namespace App\Services;

use App\Contracts\PaymentGateway;
use App\Models\AuditLog;
use App\Models\BillingInvoice;
use App\Models\Notification;
use App\Models\Order;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantRegistration;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class BillingService
{
    public function activatePaid(BillingInvoice $invoice, array $payment): Subscription
    {
        return DB::transaction(function () use ($invoice, $payment): Subscription {
            $invoice = BillingInvoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $existing = Subscription::query()->where('tenantId', $invoice->tenantId)->lockForUpdate()->first();
            if ($invoice->status === 'PAID') {
                return $existing ?? Subscription::query()->findOrFail($invoice->subscriptionId);
            }
            $tenant = Tenant::query()->findOrFail($invoice->tenantId);
            $paidAt = isset($payment['created_at']) ? now()->parse($payment['created_at']) : now();
            $start = $invoice->periodStart ?? $paidAt;
            $end = $invoice->periodEnd ?? RecurringBilling::periodEnd($start, $invoice->billingCycle);
            $planId = $invoice->billingMetadata['planId'] ?? $invoice->gatewayRef;
            if (! $planId || str_starts_with((string) $planId, 'chg_')) {
                $planId = $existing?->planId;
            }
            $base = $invoice->billingMetadata['baseSubscription'] ?? null;
            $stale = $existing && ($base
                ? $base !== [$existing->planId, $existing->currentPeriodStart?->toISOString(), $existing->currentPeriodEnd?->toISOString()]
                : $existing->currentPeriodEnd?->gt($end));
            $adminCancellationVersion = $existing?->recurringConsent['adminCancellationVersion'] ?? null;
            if ($adminCancellationVersion && ($invoice->billingMetadata['adminCancellationVersion'] ?? null) !== $adminCancellationVersion) {
                $stale = true;
            }
            $subscription = $stale ? $existing : Subscription::query()->updateOrCreate(
                ['tenantId' => $tenant->id],
                ['planId' => $planId, 'status' => 'ACTIVE', 'billingCycle' => $invoice->billingCycle,
                    'currentPeriodStart' => $start, 'currentPeriodEnd' => $end, 'gracePeriodDays' => 7,
                    'gracePeriodEndsAt' => $end->copy()->addDays(7), 'lastRenewedAt' => $paidAt,
                    'nextBillingDate' => $end, 'cancelAtPeriodEnd' => false, 'cancelledAt' => null, 'cancellationReason' => null]
            );
            $invoice->forceFill(['subscriptionId' => $subscription->id, 'status' => 'PAID',
                'billingMetadata' => array_merge($invoice->billingMetadata ?? [], ['paymentMethod' => $payment['method'] ?? 'UNKNOWN']),
                'gateway' => strtoupper((string) ($payment['gateway'] ?? 'CARD')),
                'gatewayRef' => (string) ($payment['id'] ?? $payment['tx_ref'] ?? $invoice->invoiceNumber), 'paidAt' => $paidAt])->save();
            $this->markShopPaid($tenant);
            if (! $stale) {
                app(RecurringBilling::class)->recordPayment($invoice, $subscription, $payment);
            }
            Notification::query()->create(['tenantId' => $tenant->id, 'type' => 'SUBSCRIPTION_RENEWED',
                'title' => $stale ? 'Subscription payment received for review' : 'Subscription Activated',
                'message' => $stale ? 'A payment arrived for a superseded or cancelled subscription checkout. Your current subscription is unchanged; contact support to review it.'
                    : 'Your SalesDock subscription is active. Next billing date: '.$end->copy()->timezone('Africa/Lagos')->format('d M Y').'.', 'createdAt' => now()]);

            return $subscription;
        });
    }

    private function markShopPaid(Tenant $tenant): void
    {
        TenantRegistration::query()
            ->where('email', $tenant->email)
            ->update([
                'planSelected' => true,
                'planToken' => null,
                'planTokenExp' => null,
            ]);
    }

    /** Money arrived that cannot be applied to the invoice: tell the shop once, and leave the subscription as it is. */
    private function reviewTransfer(BillingInvoice $invoice, array $payment, bool $exact): string
    {
        $metadata = $invoice->billingMetadata ?? [];
        $paymentId = (string) ($payment['id'] ?? $payment['tx_ref']);
        if (! isset($metadata['reviewPayments'][$paymentId])) {
            $metadata['reviewPayments'][$paymentId] = ['amount' => $payment['amount'], 'reference' => $payment['tx_ref'], 'receivedAt' => now()->toISOString()];
            $invoice->forceFill(['billingMetadata' => $metadata])->save();
            Log::warning('Subscription transfer needs review', ['invoice' => $invoice->invoiceNumber, 'payment' => $paymentId, 'amountMatches' => $exact]);
            Notification::query()->create(['tenantId' => $invoice->tenantId, 'type' => 'SYSTEM', 'title' => 'Transfer needs review',
                'message' => $exact ? 'We received a second payment for '.$invoice->invoiceNumber.'. Contact support to have it returned.'
                    : 'Your transfer for '.$invoice->invoiceNumber.' did not match the amount due, so it was not applied. Contact support before paying again.',
                'entityId' => $invoice->id, 'createdAt' => now()]);
        }

        return 'review';
    }

    /**
     * Applies a gateway-verified payment to the invoice or storefront order it belongs to.
     * Returns what was settled, or null when the payment does not match (wrong reference, amount, currency or status).
     */
    public function settlePayment(array $payment, PaymentGateway $gateway, SaleRecorder $sales): ?string
    {
        $reference = $gateway->baseReference((string) ($payment['tx_ref'] ?? ''));
        if ($reference === '') {
            return null;
        }

        $invoice = BillingInvoice::query()->where('invoiceNumber', $reference)->first();
        if ($invoice) {
            $metadata = $invoice->billingMetadata ?? [];
            $exact = abs((float) ($payment['amount'] ?? 0) - (float) $invoice->amount) <= 0.009;
            // Transfers count only for account numbers SalesDock issued for this invoice.
            $issuedTransfer = ($payment['method'] ?? null) === 'TRANSFER'
                && in_array($payment['tx_ref'] ?? null, $metadata['transferReferences'] ?? [], true);
            if (! $gateway->confirms($payment, $reference, $exact ? (float) $invoice->amount : 0.0)
                || (($metadata['provider'] ?? $gateway->name()) !== $gateway->name())
                || (($payment['method'] ?? null) !== 'CARD' && ! $issuedTransfer)) {
                return null;
            }
            if ($invoice->status === 'PAID' && $invoice->gatewayRef === (string) ($payment['id'] ?? '')) {
                return 'invoice';
            }
            if ($issuedTransfer && ($invoice->status === 'PAID' || ! $exact)) {
                return $this->reviewTransfer($invoice, $payment, $exact);
            }
            if ($invoice->status === 'PAID' || ! $exact) {
                return null;
            }
            $this->activatePaid($invoice, $payment);

            return 'invoice';
        }

        $order = Order::query()->where('paymentRef', $reference)->first();
        if ($order) {
            return DB::transaction(function () use ($order, $payment, $gateway, $sales, $reference): ?string {
                $order = Order::query()->lockForUpdate()->findOrFail($order->id);
                $sales->expirePosReservation($order);
                $order->refresh();
                $transaction = Transaction::query()->where('orderId', $order->id)->first();
                $metadata = $transaction?->metadata ?? [];
                if (! $gateway->confirms($payment, $reference, (float) $order->netAmount)
                    || ($order->paymentVerificationRequired && (
                        strtoupper($gateway->name()) !== $transaction?->gateway
                        || ! in_array($payment['tx_ref'] ?? null, array_filter(array_merge(
                            [$metadata['providerReference'] ?? null], $metadata['previousReferences'] ?? []
                        )), true)
                        || abs((float) $payment['amount'] - (float) $order->netAmount) > 0.009
                    ))) {
                    if ($order->paymentVerificationRequired && $transaction
                        && strtoupper($gateway->name()) === $transaction->gateway
                        && $gateway->successful($payment['status'] ?? null)
                        && ($payment['currency'] ?? null) === 'NGN'
                        && in_array($payment['tx_ref'] ?? null, array_filter(array_merge([$metadata['providerReference'] ?? null], $metadata['previousReferences'] ?? [])), true)
                        && abs((float) ($payment['amount'] ?? 0) - (float) $order->netAmount) > 0.009) {
                        $metadata['needsReview'] = true;
                        $metadata['reviewReason'] = 'Transfer amount differs from the bill. Reconcile before refunding, taking another payment or fulfilling.';
                        $metadata['amountMismatches'][(string) $payment['id']] = ['amount' => $payment['amount'], 'currency' => $payment['currency']];
                        $transaction->forceFill(['metadata' => $metadata])->save();
                    }
                    Log::warning('Payment did not match order', ['order' => $reference, 'gateway' => $gateway->name()]);

                    return null;
                }
                $gatewayRef = (string) ($payment['id'] ?? $reference);
                if ($order->status === 'COMPLETED' && $transaction?->gatewayRef === $gatewayRef) {
                    return 'order';
                }
                if (OnlineReservations::wasReleased($order, $transaction)) {
                    try {
                        app(OnlineReservations::class)->reopen($order);
                        $order->refresh();
                        $transaction->refresh();
                        $metadata = $transaction->metadata ?? [];
                    } catch (ValidationException) {
                        // The stock has gone to someone else, so the shop has to restock or refund.
                    }
                }
                app(DeliveryStatement::class)->collected($order, $gateway->name(), (string) ($payment['tx_ref'] ?? ''));
                if (! in_array($order->status, ['PENDING', 'RESERVED'], true)) {
                    if (! in_array($gatewayRef, $metadata['reviewPaymentIds'] ?? [], true)) {
                        $metadata['needsReview'] = true;
                        $metadata['reviewPaymentIds'][] = $gatewayRef;
                        $metadata['reviewReason'] = 'Payment received for a '.$order->status.' sale. Reconcile before refunding or fulfilling.';
                        $transaction?->forceFill(['metadata' => $metadata])->save();
                        AuditLog::query()->create([
                            'tenantId' => $order->tenantId, 'userId' => $order->cashierId,
                            'action' => 'PAYMENT_RECONCILIATION_REQUIRED',
                            'details' => ['orderId' => $order->id, 'branchId' => $order->branchId,
                                'gateway' => $gateway->name(), 'gatewayRef' => $gatewayRef,
                                'amount' => $payment['amount'], 'reason' => $metadata['reviewReason']],
                            'timestamp' => now(),
                        ]);
                        Notification::query()->create([
                            'tenantId' => $order->tenantId, 'type' => 'AUDIT_ALERT',
                            'title' => 'Payment needs reconciliation', 'message' => $metadata['reviewReason'],
                            'entityId' => $order->id, 'createdAt' => now(),
                        ]);
                    }

                    return 'review';
                }
                if ($order->paymentVerificationRequired && in_array($payment['method'] ?? null, ['CARD', 'TRANSFER'], true)) {
                    $transaction?->forceFill(['method' => $payment['method']])->save();
                }
                if ($metadata['needsReview'] ?? false) {
                    return 'review';
                }
                $sales->completePending($order, $gatewayRef, verified: true);

                return 'order';
            });
        }

        return null;
    }
}
