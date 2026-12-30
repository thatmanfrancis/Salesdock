<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\DeliveryAccount;
use App\Models\Hold;
use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Refund;
use App\Models\SalesLedger;
use App\Models\SalesLedgerItem;
use App\Models\Transaction;
use App\Models\User;
use App\Models\VatSettings;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Lets a SalesDock admin change any shop's order, keeping its stock, totals, books and Fez delivery in step.
 */
class OrderEditor
{
    /** Delivery statuses where Fez holds nothing for the order, so its details may still change. */
    private const UNBOOKED = ['NOT_BOOKED', 'BOOKING_FAILED'];

    private const FINISHED = ['DELIVERED', 'CANCELLED', 'RETURNED'];

    public function __construct(
        private BranchInventory $stock,
        private DeliveryBooking $booking,
        private SaleRecorder $sales,
        private PromotionPricing $promotions,
        private OnlineReservations $reservations,
    ) {}

    /** Why the items and prices cannot change right now, or null when they can. */
    public function itemsLocked(Order $order, ?Delivery $delivery, ?Transaction $transaction): ?string
    {
        if (in_array($order->status, ['CANCELLED', 'RETURNED'], true)) {
            return 'This order is '.strtolower($order->status).', so its items are already back in stock. You can still change the customer details and notes.';
        }
        if ($this->withFez($delivery)) {
            return 'Fez already has this delivery. Open the order in the shop and cancel the delivery before changing items or prices.';
        }
        if ($order->status !== 'COMPLETED' && $this->paymentOpen($transaction)) {
            return 'The customer has a payment page open for the current total. Try again in an hour, or once the payment is settled.';
        }

        return null;
    }

    public function withFez(?Delivery $delivery): bool
    {
        return $delivery !== null && ! in_array($delivery->status, [...self::UNBOOKED, ...self::FINISHED], true);
    }

    /** @param array<string, ?string> $data */
    public function updateDetails(Order $order, array $data, string $version, User $admin): void
    {
        $this->change($order, $version, function (Order $order, ?Delivery $delivery) use ($data, $admin): void {
            $old = $order->only(['customerName', 'customerEmail', 'customerPhone', 'customerAddress', 'deliveryState', 'notes']);
            $new = array_merge($old, array_intersect_key($data, $old));
            if ($order->deliveryMethod !== 'FEZ') {
                $new['deliveryState'] = $old['deliveryState'];
            }
            $changed = array_keys(array_filter($new, fn ($value, $key): bool => (string) $value !== (string) $old[$key], ARRAY_FILTER_USE_BOTH));
            if ($changed === []) {
                return;
            }
            $forDelivery = array_intersect($changed, ['customerName', 'customerPhone', 'customerAddress', 'deliveryState']);
            if ($forDelivery !== [] && $this->withFez($delivery)) {
                throw ValidationException::withMessages(['customerAddress' => 'Fez already has this delivery with the old name, phone and address. Open the order in the shop and cancel the delivery before changing these.']);
            }
            if ($order->deliveryMethod === 'FEZ' && $delivery && in_array($delivery->status, self::UNBOOKED, true)) {
                if (blank($new['customerAddress']) || blank($new['deliveryState']) || blank($new['customerPhone'])) {
                    throw ValidationException::withMessages(['customerAddress' => 'Fez delivery needs a phone number, address and state.']);
                }
                if (mb_strlen((string) $new['customerName']) < 5) {
                    throw ValidationException::withMessages(['customerName' => 'Fez needs the customer\'s first and last name.']);
                }
                $delivery->forceFill(['recipient' => array_merge($delivery->recipient ?? [], [
                    'name' => $new['customerName'], 'email' => $new['customerEmail'], 'phone' => $new['customerPhone'],
                    'address' => $new['customerAddress'], 'state' => $new['deliveryState'],
                ])])->save();
            }
            if ($order->whatsAppUpdates && in_array('customerPhone', $changed, true)) {
                // The customer agreed to WhatsApp messages on the number they typed, not on this one.
                $order->whatsAppUpdates = false;
            }
            $order->forceFill($new)->save();
            if (in_array('customerName', $changed, true)) {
                SalesLedger::query()->where('orderId', $order->id)->update(['customerName' => $new['customerName']]);
            }
            $labels = ['customerName' => 'name', 'customerEmail' => 'email', 'customerPhone' => 'phone', 'customerAddress' => 'address', 'deliveryState' => 'delivery state', 'notes' => 'notes'];
            $this->record($order, $admin, 'Changed the '.implode(', ', array_map(fn (string $key): string => $labels[$key], $changed)).'.', [
                'before' => array_intersect_key($old, array_flip($changed)),
                'after' => array_intersect_key($new, array_flip($changed)),
            ]);
        });
    }

    /**
     * @param  array<string, array{quantity: int, unitPrice: float}>  $lines  Keyed by order item id. A quantity of 0 removes the item.
     * @param  array{productId: string, quantity: int}|null  $added
     */
    public function updateItems(Order $order, array $lines, ?array $added, float $discount, float $deliveryFee, string $reason, string $version, User $admin): void
    {
        $this->change($order, $version, function (Order $order, ?Delivery $delivery) use ($lines, $added, $discount, $deliveryFee, $reason, $admin): void {
            $transaction = Transaction::query()->where('orderId', $order->id)->lockForUpdate()->first();
            if ($locked = $this->itemsLocked($order, $delivery, $transaction)) {
                throw ValidationException::withMessages(['items' => $locked]);
            }

            $items = OrderItem::query()->where('orderId', $order->id)->orderBy('id')->get();
            $before = $this->quantities($items);
            $productIds = array_unique([...array_keys($before), ...($added ? [$added['productId']] : [])]);
            sort($productIds);
            // Locked in a fixed order so two edits cannot wait on each other.
            $products = collect($productIds)->mapWithKeys(fn (string $id): array => [
                $id => Product::query()->where('tenantId', $order->tenantId)->lockForUpdate()->find($id),
            ]);
            $wasGross = $this->gross($items);
            $wasDescription = $this->describe($items, $products);

            foreach ($items as $item) {
                $line = $lines[$item->id] ?? null;
                if ($line === null) {
                    continue;
                }
                if ($line['quantity'] < 1) {
                    $item->delete();

                    continue;
                }
                $this->price($item, $line['quantity'], $line['unitPrice'])->save();
            }
            if ($added) {
                $product = $products[$added['productId']];
                if (! $product) {
                    throw ValidationException::withMessages(['productId' => 'Choose a product from this shop.']);
                }
                $item = new OrderItem;
                $selling = $this->promotions->price($product);
                $item->forceFill(['orderId' => $order->id, 'productId' => $product->id, 'unitPrice' => $selling['price'], 'originalPrice' => $selling['regular'], 'isPriceOverridden' => false, 'overrideReason' => $selling['promotion'], 'createdAt' => now()]);
                $this->price($item, $added['quantity'], $selling['price'])->save();
            }

            $items = OrderItem::query()->where('orderId', $order->id)->orderBy('id')->get();
            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'An order needs at least one item. Cancel the order instead.']);
            }
            $after = $this->quantities($items);
            foreach ($products as $productId => $product) {
                $this->moveStock($order, $product, $before[$productId] ?? 0, $after[$productId] ?? 0);
            }

            $gross = $this->gross($items);
            if ($discount > $gross) {
                throw ValidationException::withMessages(['discount' => 'The discount is more than the items cost.']);
            }
            $old = $order->only(['totalAmount', 'discountAmount', 'taxAmount', 'netAmount', 'serviceCharge', 'deliveryFee']);
            $itemsSame = abs($gross - $wasGross) < 0.005 && $wasDescription === $this->describe($items, $products);
            // The recorded VAT may use an older rate, so it only changes when the items do.
            $tax = $itemsSame ? (float) $order->taxAmount : $this->tax($order, $items, $products);
            $addedVat = $this->vatIncluded($order) ? 0 : $tax;
            $oldBase = (float) $order->netAmount - (float) $order->serviceCharge - (float) $order->deliveryFee;
            $base = max(0, $gross - $discount + $addedVat);
            $serviceCharge = $oldBase > 0 ? round($base * (float) $order->serviceCharge / $oldBase, 2) : 0;
            $deliveryFee = $order->deliveryMethod === 'FEZ' ? round($deliveryFee, 2) : (float) $order->deliveryFee;
            $net = round($base + $serviceCharge + $deliveryFee, 2);

            $refunded = (float) Refund::query()->where('orderId', $order->id)->whereIn('status', ['PENDING', 'APPROVED', 'PROCESSED'])->sum('amount');
            if ($net + 0.001 < $refunded) {
                throw ValidationException::withMessages(['items' => 'Refunds of ₦'.number_format($refunded, 2).' are already recorded on this order, so its total cannot go below that.']);
            }

            $order->forceFill([
                'totalAmount' => $gross, 'discountAmount' => $discount, 'taxAmount' => $tax, 'netAmount' => $net,
                'serviceCharge' => $serviceCharge, 'deliveryFee' => $deliveryFee,
            ]);
            if (! $order->isDirty() && $itemsSame) {
                return;
            }
            $order->touch();

            if ($order->status === 'COMPLETED') {
                $this->rewriteLedger($order, $items, $products);
                $this->adjustCustomer($order, (float) $old['netAmount'], $net);
            } else {
                // Nothing has been paid yet, so the amount due follows the order. Money already taken is never rewritten.
                $transaction?->forceFill(['amount' => $net])->save();
            }
            if ($delivery && in_array($delivery->status, self::UNBOOKED, true)) {
                $account = $delivery->deliveryAccountId ? DeliveryAccount::query()->find($delivery->deliveryAccountId) : null;
                $delivery->forceFill([
                    'quotedFee' => $deliveryFee,
                    'weightKg' => $account ? $this->booking->cartWeightKg($order->tenantId, $items->map(fn (OrderItem $item): array => [
                        'product' => $products[$item->productId], 'qty' => $item->quantity,
                    ]), $account) : $delivery->weightKg,
                ])->save();
            }

            $this->record($order, $admin, 'Changed the items or prices: ₦'.number_format((float) $old['netAmount'], 2).' is now ₦'.number_format($net, 2).'. '.$reason, [
                'reason' => $reason,
                'itemsBefore' => $wasDescription,
                'itemsAfter' => $this->describe($items, $products),
                'totalBefore' => (float) $old['netAmount'],
                'totalAfter' => $net,
                'discountBefore' => (float) $old['discountAmount'],
                'discountAfter' => $discount,
                'deliveryFeeBefore' => (float) $old['deliveryFee'],
                'deliveryFeeAfter' => $deliveryFee,
            ]);
        });
    }

    /** @param 'complete'|'cancel'|'return'|'reopen' $action */
    public function changeStatus(Order $order, string $action, string $reason, string $version, User $admin): void
    {
        $this->change($order, $version, function (Order $order) use ($action, $reason, $admin): void {
            if (! in_array($action, $this->actions($order), true)) {
                throw ValidationException::withMessages(['status' => 'That change is not possible while the order is '.strtolower($order->status).'.']);
            }
            $from = $order->status;
            if ($action === 'complete') {
                $this->sales->completePending($order, 'ADMIN-'.$order->id);
            } elseif ($action === 'reopen') {
                $this->reservations->reopen($order);
            } else {
                $this->giveBack($order);
                $order->forceFill($action === 'cancel'
                    ? ['status' => 'CANCELLED', 'cancelReason' => $reason, 'cancelledAt' => now(), 'cancelRequested' => false]
                    : ['status' => 'RETURNED', 'returnReason' => $reason, 'returnedAt' => now()])->save();
                if ($action === 'cancel') {
                    Hold::query()->where('orderId', $order->id)->where('status', 'ACTIVE')->update(['status' => 'CANCELLED', 'expiredAt' => now()]);
                    Transaction::query()->where('orderId', $order->id)->where('status', 'PENDING')->update(['status' => 'FAILED']);
                }
            }
            $to = Order::query()->whereKey($order->id)->value('status');
            $this->record($order, $admin, 'Changed the status from '.strtolower($from).' to '.strtolower($to).'. '.$reason, [
                'reason' => $reason, 'statusBefore' => $from, 'statusAfter' => $to,
            ], match ($action) {
                'cancel' => 'ORDER_CANCELLED',
                'return' => 'ORDER_RETURNED',
                default => 'SETTINGS_UPDATED',
            });
        });
    }

    /** @return list<string> */
    public function actions(Order $order): array
    {
        return match ($order->status) {
            'PENDING', 'RESERVED' => $order->paymentVerificationRequired ? ['cancel'] : ['complete', 'cancel'],
            'COMPLETED' => ['return'],
            'CANCELLED' => OnlineReservations::wasReleased($order, Transaction::query()->where('orderId', $order->id)->first()) ? ['reopen'] : [],
            default => [],
        };
    }

    public static function version(Order $order): string
    {
        return hash('sha256', json_encode([
            $order->only(['status', 'netAmount', 'discountAmount', 'deliveryFee', 'customerName', 'customerEmail', 'customerPhone', 'customerAddress', 'deliveryState', 'notes']),
            OrderItem::query()->where('orderId', $order->id)->orderBy('id')->get(['id', 'quantity', 'unitPrice'])->toArray(),
        ]));
    }

    /** @param Closure(Order, ?Delivery): void $work */
    private function change(Order $order, string $version, Closure $work): void
    {
        DB::transaction(function () use ($order, $version, $work): void {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            if (! hash_equals(self::version($order), $version)) {
                throw ValidationException::withMessages(['order' => 'This order changed while you had it open. Check it again, then make your change.']);
            }
            // Booking a delivery takes the same lock, so Fez cannot be sent details that are being edited.
            $work($order, Delivery::query()->where('orderId', $order->id)->lockForUpdate()->first());
        });
    }

    private function paymentOpen(?Transaction $transaction): bool
    {
        $metadata = $transaction?->metadata ?? [];
        if (! empty($metadata['providerReference']) || ! empty($metadata['checkoutUrl'])) {
            return true;
        }
        $attempts = $metadata['onlineAttempts'] ?? [];
        $last = end($attempts);

        return $last && now()->subHour()->lt(now()->parse($last['at']));
    }

    private function price(OrderItem $item, int $quantity, float $unitPrice): OrderItem
    {
        // A promotion's price stays the promotion's until someone types a different one.
        $promotion = ! $item->isPriceOverridden && abs($unitPrice - (float) $item->unitPrice) < 0.005 ? $item->overrideReason : null;

        return $item->forceFill([
            'quantity' => $quantity,
            'unitPrice' => $unitPrice,
            'lineTotal' => round($unitPrice * $quantity, 2),
            'isPriceOverridden' => $promotion === null && abs($unitPrice - (float) ($item->originalPrice ?? $unitPrice)) > 0.009,
            'overrideReason' => $promotion,
            'discountAmount' => $promotion === null ? 0 : round(((float) $item->originalPrice - $unitPrice) * $quantity, 2),
        ]);
    }

    private function moveStock(Order $order, ?Product $product, int $before, int $after): void
    {
        $extra = $after - $before;
        if ($extra === 0 || (! $product && $extra < 0)) {
            return;
        }
        if (! $product) {
            throw ValidationException::withMessages(['items' => 'A product on this order no longer exists, so its quantity cannot go up.']);
        }
        if ($extra > 0) {
            // A reserved order's stock has already left the shelf but is still counted as held.
            $free = (int) $product->currentStock - (int) $product->reservedQty + ($order->status === 'RESERVED' ? $before : 0);
            if ($order->branchId) {
                $free = min($free, $this->stock->availableQuantitiesAt($order->tenantId, $order->branchId, [$product->id])[$product->id]);
            }
            if ($free < $extra) {
                throw ValidationException::withMessages(['items' => $product->name.' only has '.max(0, $free).' more available.']);
            }
        }
        if ($order->status !== 'COMPLETED') {
            $product->forceFill(['reservedQty' => max(0, (int) $product->reservedQty + $extra)])->save();
        }
        if ($order->status !== 'PENDING') {
            $log = ['reference' => $order->id, 'notes' => 'Order edited by SalesDock'];
            // Reserved orders log their sale once, when they are completed.
            $extra > 0
                ? $this->stock->take($product, $extra, $order->branchId, $order->status === 'COMPLETED' ? 'SALE' : null, $log)
                : $this->stock->add($product, -$extra, $order->branchId, $order->status === 'COMPLETED' ? 'RETURN' : null, $log);
        }
    }

    private function giveBack(Order $order): void
    {
        foreach ($this->quantities(OrderItem::query()->where('orderId', $order->id)->orderBy('productId')->get()) as $productId => $quantity) {
            $product = Product::query()->where('tenantId', $order->tenantId)->lockForUpdate()->find($productId);
            if (! $product) {
                continue;
            }
            if ($order->status !== 'COMPLETED') {
                $product->forceFill(['reservedQty' => max(0, (int) $product->reservedQty - $quantity)])->save();
            }
            if ($order->status !== 'PENDING') {
                $this->stock->add($product, $quantity, $order->branchId, 'RETURN', ['reference' => $order->id]);
            }
        }
    }

    /**
     * @param  Collection<int, OrderItem>  $items
     * @return array<string, int>
     */
    private function quantities(Collection $items): array
    {
        return $items->groupBy('productId')->map(fn (Collection $rows): int => (int) $rows->sum('quantity'))->all();
    }

    /** @param Collection<int, OrderItem> $items */
    private function gross(Collection $items): float
    {
        return round((float) $items->sum(fn (OrderItem $item): float => (float) $item->lineTotal), 2);
    }

    /** Whether the shop's prices contained VAT when this order was made, whatever its settings say today. */
    private function vatIncluded(Order $order): bool
    {
        $tax = (float) $order->getOriginal('taxAmount');
        if ($tax < 0.01) {
            return $this->vatSettings($order)['inclusive'];
        }
        $onTop = (float) $order->getOriginal('netAmount') - (float) $order->getOriginal('serviceCharge') - (float) $order->getOriginal('deliveryFee')
            - (float) $order->getOriginal('totalAmount') + (float) $order->getOriginal('discountAmount');

        return abs($onTop) < abs($onTop - $tax);
    }

    /**
     * @param  Collection<int, OrderItem>  $items
     * @param  Collection<string, ?Product>  $products
     */
    private function tax(Order $order, Collection $items, Collection $products): float
    {
        return round((float) $items->sum(fn (OrderItem $item): float => $this->lineVat($order, $item, $products[$item->productId] ?? null)['amount']), 2);
    }

    /** @return array{rate: float, amount: float} */
    private function lineVat(Order $order, OrderItem $item, ?Product $product): array
    {
        $rate = (float) ($product->vatRateOverride ?? $this->vatSettings($order)['rate']);
        $total = (float) $item->lineTotal;

        return ['rate' => $rate, 'amount' => $this->vatIncluded($order) ? $total - $total / (1 + $rate / 100) : $total * $rate / 100];
    }

    /** @return array{rate: float, inclusive: bool} */
    private function vatSettings(Order $order): array
    {
        return once(function () use ($order): array {
            $vat = VatSettings::query()->where('tenantId', $order->tenantId)->first();

            return ['rate' => (float) ($vat->globalVatRate ?? 7.5), 'inclusive' => (bool) ($vat->isInclusive ?? false)];
        });
    }

    /**
     * @param  Collection<int, OrderItem>  $items
     * @param  Collection<string, ?Product>  $products
     */
    private function rewriteLedger(Order $order, Collection $items, Collection $products): void
    {
        $ledger = SalesLedger::query()->where('orderId', $order->id)->first();
        if (! $ledger) {
            return;
        }
        $old = SalesLedgerItem::query()->where('ledgerId', $ledger->id)->get()->keyBy('productId');
        SalesLedgerItem::query()->where('ledgerId', $ledger->id)->delete();
        $cogs = 0;
        foreach ($items as $item) {
            $product = $products[$item->productId] ?? null;
            $known = $old->get($item->productId);
            // Keep what the item cost on the day it was sold.
            $unitCost = (float) ($known->costPrice ?? $product?->costPrice ?? 0);
            $cost = $unitCost * $item->quantity;
            $cogs += $cost;
            $vat = $this->lineVat($order, $item, $product);
            SalesLedgerItem::query()->create([
                'ledgerId' => $ledger->id, 'productId' => $item->productId,
                'sku' => $known->sku ?? $product?->sku ?? '', 'productName' => $known->productName ?? $product?->name ?? 'Deleted product',
                'quantity' => $item->quantity, 'costPrice' => $unitCost, 'sellingPrice' => $item->unitPrice, 'lineTotal' => $item->lineTotal,
                'vatPercentage' => $vat['rate'], 'vatAmount' => round($vat['amount'], 2),
                'grossLineTotal' => round((float) $item->lineTotal + $vat['amount'], 2), 'netLineTotal' => $item->lineTotal,
                'grossProfit' => (float) $item->lineTotal - $cost,
            ]);
        }
        $ledger->forceFill([
            'grossRevenue' => $order->totalAmount, 'netRevenue' => $order->netAmount, 'totalVat' => $order->taxAmount,
            'totalCogs' => $cogs, 'grossProfit' => (float) $order->netAmount - $cogs,
        ])->save();
    }

    private function adjustCustomer(Order $order, float $before, float $after): void
    {
        $customer = $order->customerId ? Customer::query()->lockForUpdate()->find($order->customerId) : null;
        $customer?->forceFill([
            'totalSpend' => max(0, (float) $customer->totalSpend + $after - $before),
            'loyaltyPoints' => max(0, $customer->loyaltyPoints + (int) floor($after / 100) - (int) floor($before / 100)),
        ])->save();
    }

    /**
     * @param  Collection<int, OrderItem>  $items
     * @param  Collection<string, ?Product>  $products
     */
    private function describe(Collection $items, Collection $products): string
    {
        return $items->map(fn (OrderItem $item): string => $item->quantity.' × '.($products[$item->productId]->name ?? 'Deleted product').' at ₦'.number_format((float) $item->unitPrice, 2))->implode(', ');
    }

    /** @param array<string, mixed> $details */
    private function record(Order $order, User $admin, string $summary, array $details, string $action = 'SETTINGS_UPDATED'): void
    {
        $reference = $order->paymentRef ?: strtoupper(substr($order->id, -8));
        $note = Str::limit('Order '.$reference.': '.trim($summary), 230);
        AuditLog::query()->create([
            'tenantId' => $order->tenantId, 'userId' => $admin->id, 'action' => $action,
            'details' => ['type' => 'ORDER_EDITED_BY_SALESDOCK', 'orderId' => $order->id, 'order' => $reference, 'adminName' => $admin->name] + $details,
            'ipAddress' => request()->ip(), 'userAgent' => substr((string) request()->userAgent(), 0, 255), 'timestamp' => now(),
        ]);
        ActivityLog::query()->create([
            'tenantId' => $order->tenantId, 'userId' => $admin->id, 'actionType' => 'ORDER_EDITED', 'module' => 'ORDERS',
            'description' => 'SalesDock: '.$note, 'affectedEntityId' => $order->id, 'timestamp' => now(),
        ]);
        Notification::query()->create([
            'tenantId' => $order->tenantId, 'type' => 'AUDIT_ALERT', 'title' => 'SalesDock changed an order',
            'message' => $note, 'entityId' => $order->id, 'createdAt' => now(),
        ]);
    }
}
