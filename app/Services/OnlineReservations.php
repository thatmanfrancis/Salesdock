<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Storefront orders hold stock while they wait for payment. Unpaid ones give it back after a day,
 * unless the customer has sent a payment screenshot. Then the shop decides.
 */
class OnlineReservations
{
    public const HOURS = 24;

    /** The longest an order waits when the payment company cannot say whether it was paid. */
    public const UNCERTAIN_HOURS = 72;

    private const UNFINISHED = ['pending', 'processing', 'ongoing', 'queued'];

    /** @var array<string, bool> Payment companies that failed to answer during this run. */
    private array $unreachable = [];

    public function __construct(private PaymentManager $payments, private BillingService $billing, private SaleRecorder $sales) {}

    /**
     * Remember each payment page opened for an order, so its payment can be looked up later.
     *
     * @param  array{deliveryFee?: float, recovery?: float}  $kept  What SalesDock keeps from the payment besides its service charge.
     */
    public function rememberAttempt(Order $order, string $gateway, string $reference, array $kept = []): void
    {
        DB::transaction(function () use ($order, $gateway, $reference, $kept): void {
            $transaction = Transaction::query()->where('orderId', $order->id)->lockForUpdate()->first();
            if (! $transaction) {
                return;
            }
            $metadata = $transaction->metadata ?? [];
            $metadata['onlineAttempts'][] = ['gateway' => $gateway, 'reference' => $reference, 'at' => now()->toIso8601String()] + array_filter($kept);
            $transaction->forceFill(['metadata' => $metadata])->save();
        });
    }

    /**
     * Keep the customer's payment screenshot with the order and tell the shop to check it.
     *
     * @return ?string The earlier screenshot this one replaces.
     */
    public function recordProof(Order $order, string $path): ?string
    {
        return DB::transaction(function () use ($order, $path): ?string {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $transaction = Transaction::query()->where('orderId', $order->id)->lockForUpdate()->first();
            if (! self::awaitsTransfer($order, $transaction)) {
                throw ValidationException::withMessages(['proof' => 'This order is no longer waiting for a payment.']);
            }
            $metadata = $transaction->metadata ?? [];
            $previous = $metadata['paymentProof']['path'] ?? null;
            $metadata['paymentProof'] = ['path' => $path, 'uploadedAt' => now()->toIso8601String()];
            $transaction->forceFill(['metadata' => $metadata])->save();
            Notification::query()->create([
                'tenantId' => $order->tenantId, 'type' => 'NEW_ORDER', 'title' => 'Payment screenshot to check',
                'message' => "{$order->customerName} sent a payment screenshot for order {$order->paymentRef}, ₦".number_format((float) $order->netAmount, 2).'. '
                    .($order->status === 'CANCELLED'
                        ? 'The order was already cancelled for late payment. If the money is in your account, reopen the order and complete it.'
                        : 'Check that the money is in your account, then confirm the order.'),
                'entityId' => $order->id, 'createdAt' => now(),
            ]);

            return $previous;
        });
    }

    /** Whether the shop still has to confirm this order's payment by hand. */
    public static function awaitsTransfer(Order $order, ?Transaction $transaction): bool
    {
        return $order->channel === 'ONLINE' && ! $order->paymentVerificationRequired && $transaction
            && $transaction->status !== 'SUCCESS'
            && (in_array($order->status, ['PENDING', 'RESERVED'], true) || self::wasReleased($order, $transaction));
    }

    /** @return 'paid'|'waiting'|'released'|'skipped' */
    public function review(Order $order): string
    {
        if (! $this->due($order)) {
            return 'skipped';
        }
        $transaction = Transaction::query()->where('orderId', $order->id)->first();
        $attempts = $transaction->metadata['onlineAttempts'] ?? [];
        $uncertain = false;
        foreach ($attempts as $attempt) {
            $uncertain = ! $this->settle($attempt) || $uncertain;
            if ($order->refresh()->status !== 'PENDING') {
                return 'paid';
            }
        }
        $lastAttempt = end($attempts);
        $justOpened = $lastAttempt && now()->subHour()->lt(now()->parse($lastAttempt['at']));
        if (($uncertain || $justOpened) && $order->createdAt->gt(now()->subHours(self::UNCERTAIN_HOURS))) {
            return 'waiting';
        }

        return $this->release($order) ? 'released' : 'skipped';
    }

    /**
     * Take the stock back for an order this class released, so a late payment can still be fulfilled.
     */
    public function reopen(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $transaction = Transaction::query()->where('orderId', $order->id)->lockForUpdate()->first();
            if (! self::wasReleased($order, $transaction)) {
                throw ValidationException::withMessages(['order' => 'Only an online order that was cancelled for late payment can be reopened.']);
            }
            foreach ($this->quantities($order) as $productId => $quantity) {
                $product = Product::query()->where('tenantId', $order->tenantId)->lockForUpdate()->find($productId);
                $free = $product ? (int) $product->currentStock - (int) $product->reservedQty : 0;
                if ($product && $order->branchId) {
                    $free = min($free, app(BranchInventory::class)->availableQuantitiesAt($order->tenantId, $order->branchId, [$product->id])[$product->id]);
                }
                if ($free < $quantity) {
                    throw ValidationException::withMessages(['order' => ($product->name ?? 'A product').' no longer has enough stock for this order. Restock it first, or refund the customer.']);
                }
                $product->forceFill(['reservedQty' => (int) $product->reservedQty + $quantity])->save();
            }
            $metadata = $transaction->metadata ?? [];
            unset($metadata['reservationExpiredAt'], $metadata['needsReview'], $metadata['reviewReason']);
            $metadata['reopenedAt'] = now()->toIso8601String();
            $transaction->forceFill(['status' => 'PENDING', 'metadata' => $metadata])->save();
            $order->forceFill(['status' => 'PENDING', 'cancelReason' => null, 'cancelledAt' => null])->save();
        });
    }

    public static function wasReleased(Order $order, ?Transaction $transaction): bool
    {
        return $order->channel === 'ONLINE' && $order->status === 'CANCELLED'
            && ! empty($transaction?->metadata['reservationExpiredAt']);
    }

    private function due(Order $order, ?Transaction $transaction = null): bool
    {
        $transaction ??= Transaction::query()->where('orderId', $order->id)->first();
        $since = $transaction?->metadata['reopenedAt'] ?? null;

        return $order->channel === 'ONLINE' && $order->status === 'PENDING' && ! $order->paymentVerificationRequired
            && $transaction?->status !== 'SUCCESS'
            && ! ($transaction?->metadata['needsReview'] ?? false)
            && ! isset($transaction?->metadata['paymentProof'])
            && ($since ? now()->parse($since) : $order->createdAt)->lte(now()->subHours(self::HOURS));
    }

    /**
     * @param  array{gateway: string, reference: string, at: string}  $attempt
     * @return bool Whether the payment company gave a final answer.
     */
    private function settle(array $attempt): bool
    {
        if ($this->unreachable[$attempt['gateway']] ?? false) {
            return false;
        }
        try {
            $gateway = $this->payments->driver($attempt['gateway']);
            $payment = $gateway->verifyByReference($attempt['reference']);
        } catch (Throwable $exception) {
            // The payment company answers 400 or 404 when the customer never paid on that page.
            if (in_array($exception->getCode(), [400, 404], true)) {
                return true;
            }
            $this->unreachable[$attempt['gateway']] = true;
            report($exception);

            return false;
        }
        if ($gateway->successful($payment['status'] ?? null)) {
            // A successful payment that does not settle, such as a wrong amount, is left for a person to look at.
            return $this->billing->settlePayment($payment, $gateway, $this->sales) !== null;
        }

        return ! in_array(strtolower((string) ($payment['status'] ?? '')), self::UNFINISHED, true);
    }

    private function release(Order $order): bool
    {
        return DB::transaction(function () use ($order): bool {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $transaction = Transaction::query()->where('orderId', $order->id)->lockForUpdate()->first();
            if (! $transaction || ! $this->due($order, $transaction)) {
                return false;
            }
            foreach ($this->quantities($order) as $productId => $quantity) {
                $product = Product::query()->where('tenantId', $order->tenantId)->lockForUpdate()->find($productId);
                $product?->forceFill(['reservedQty' => max(0, (int) $product->reservedQty - $quantity)])->save();
            }
            $order->forceFill(['status' => 'CANCELLED', 'cancelReason' => 'Payment was not confirmed within '.self::HOURS.' hours.', 'cancelledAt' => now()])->save();
            $metadata = $transaction->metadata ?? [];
            $metadata['reservationExpiredAt'] = now()->toIso8601String();
            $transaction->forceFill(['status' => 'FAILED', 'metadata' => $metadata])->save();
            Notification::query()->create([
                'tenantId' => $order->tenantId, 'type' => 'AUDIT_ALERT', 'title' => 'Unpaid online order cancelled',
                'message' => "Order {$order->paymentRef} was not confirmed as paid within ".self::HOURS.' hours, so its items are back in stock. If the customer has paid, open the order to bring it back.',
                'entityId' => $order->id, 'createdAt' => now(),
            ]);

            return true;
        });
    }

    /** @return array<string, int> Quantities by product, in a fixed order so concurrent runs cannot deadlock. */
    private function quantities(Order $order): array
    {
        return OrderItem::query()->where('orderId', $order->id)->orderBy('productId')->get()
            ->groupBy('productId')->map(fn ($items): int => (int) $items->sum('quantity'))->all();
    }
}
