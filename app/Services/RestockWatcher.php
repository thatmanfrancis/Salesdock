<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Notification;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Subscription;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Support\AuthMail;
use App\Support\BranchAccess;
use App\Support\PhoneNumber;
use App\Support\PlanFeatures;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

use function Illuminate\Support\defer;

class RestockWatcher
{
    public const URGENCY_ORDER = ['LOW', 'MEDIUM', 'HIGH', 'CRITICAL', 'OUT_OF_STOCK'];

    /**
     * Drafts (or tops up) an automatic purchase order when a product drops to its low-stock threshold,
     * and clears the product's drafted mark once it is back above the threshold.
     */
    public function check(string $productId): void
    {
        try {
            DB::transaction(fn () => $this->evaluate($productId));
        } catch (\Throwable $e) {
            Log::error('restock check failed', ['productId' => $productId, 'error' => $e->getMessage()]);
        }
    }

    public static function suggestedQuantity(Product $product): int
    {
        if ((int) $product->reorderQty > 0) {
            return (int) $product->reorderQty;
        }

        return max(1, ((int) $product->minThreshold * 2) - max(0, (int) $product->currentStock));
    }

    public static function urgencyFor(Product $product): string
    {
        $stock = (int) $product->currentStock;
        $threshold = (int) $product->minThreshold;
        if ($stock <= 0) {
            return 'OUT_OF_STOCK';
        }
        if ($stock * 2 <= $threshold) {
            return 'HIGH';
        }

        return 'MEDIUM';
    }

    private function evaluate(string $productId): void
    {
        $product = Product::query()->whereKey($productId)->lockForUpdate()->first();
        if (! $product) {
            return;
        }

        if (! BranchAccess::multi($product->tenantId)) {
            $this->evaluateLevel($product, null, $product->restockDraftedAt !== null,
                fn ($at) => $product->forceFill(['restockDraftedAt' => $at])->saveQuietly());

            return;
        }

        // With several branches, each one is watched on its own, so a full store cannot hide an empty one.
        $quantities = app(BranchInventory::class)->quantities($product);
        foreach (BranchAccess::all($product->tenantId)->where('isActive', true) as $branch) {
            if (! array_key_exists($branch->id, $quantities)) {
                continue;
            }
            $row = BranchStock::query()->firstOrCreate(['branchId' => $branch->id, 'productId' => $product->id],
                ['tenantId' => $product->tenantId, 'quantity' => $quantities[$branch->id]]);
            $here = (clone $product)->forceFill(['currentStock' => $quantities[$branch->id]]);
            $this->evaluateLevel($here, $branch, $row->restockDraftedAt !== null,
                fn ($at) => $row->forceFill(['restockDraftedAt' => $at])->saveQuietly());
        }
    }

    /**
     * @param  Product  $product  Carries the count being judged: the shop's total, or one branch's. Never saved here.
     * @param  callable(?Carbon): mixed  $mark  Remembers that this shortage already has a draft.
     */
    private function evaluateLevel(Product $product, ?Branch $branch, bool $drafted, callable $mark): void
    {
        $low = $product->isActive && (int) $product->currentStock <= (int) $product->minThreshold;
        if (! $low) {
            if ($drafted) {
                $mark(null);
            }

            return;
        }
        if ($drafted || ! $product->supplierId) {
            return;
        }

        $tenant = Tenant::query()->find($product->tenantId);
        if (! $tenant?->restockDrafts || ! $this->planAllows($tenant)) {
            return;
        }

        $supplier = Supplier::query()
            ->where('tenantId', $tenant->id)
            ->whereKey($product->supplierId)
            ->lockForUpdate()
            ->first();
        if (! $supplier?->isActive || ! $supplier->restockDrafts) {
            return;
        }

        $order = PurchaseOrder::query()
            ->where('tenantId', $tenant->id)
            ->where('supplierId', $supplier->id)
            ->where('status', 'DRAFT')
            ->where('isAutomatic', true)
            ->when($branch, fn ($query) => $query->where('branchId', $branch->id))
            ->latest('createdAt')
            ->first();
        $isNew = ! $order;
        $urgency = self::urgencyFor($product);

        if ($isNew) {
            $order = PurchaseOrder::query()->create([
                'tenantId' => $tenant->id,
                'supplierId' => $supplier->id,
                'branchId' => $branch?->id,
                'status' => 'DRAFT',
                'urgency' => $urgency,
                'totalCost' => 0,
                'notes' => null,
                'isAutomatic' => true,
            ]);
        }

        $hasLine = PurchaseOrderItem::query()
            ->where('purchaseOrderId', $order->id)
            ->where('productId', $product->id)
            ->exists();
        if (! $hasLine) {
            $quantity = self::suggestedQuantity($product);
            $cost = round((float) $product->costPrice, 2);
            PurchaseOrderItem::query()->create([
                'purchaseOrderId' => $order->id,
                'productId' => $product->id,
                'quantityOrdered' => $quantity,
                'quantityReceived' => 0,
                'unitCost' => $cost,
                'lineTotal' => round($cost * $quantity, 2),
                'createdAt' => now(),
            ]);
        }

        $order->forceFill([
            'totalCost' => round((float) PurchaseOrderItem::query()->where('purchaseOrderId', $order->id)->sum('lineTotal'), 2),
            'urgency' => $this->higherUrgency((string) $order->urgency, $urgency),
        ])->save();

        $mark(now());

        $ref = strtoupper(substr($order->id, -8));
        $stockText = ((int) $product->currentStock <= 0 ? 'is out of stock' : 'is down to '.(int) $product->currentStock)
            .($branch ? ' at '.$branch->name : '');
        Notification::query()->create([
            'tenantId' => $tenant->id,
            'type' => (int) $product->currentStock <= 0 ? 'OUT_OF_STOCK' : 'LOW_STOCK',
            'title' => 'Restock draft for '.$supplier->name,
            'message' => $product->name.' '.$stockText.'. Review PO #'.$ref.' and send it to '.$supplier->name.'.',
            'entityId' => $order->id,
            'branchId' => $branch?->id,
            'createdAt' => now(),
        ]);

        if ($isNew) {
            if ($tenant->email && ($tenant->restockAlertEmail ?? true)) {
                $this->emailOwner($tenant, $supplier, $order, $product, $stockText);
            }
            if ($tenant->restockAlertWhatsApp ?? true) {
                $this->notifyWhatsApp($tenant, $supplier, $order, $product, $stockText);
            }
        }
    }

    private function planAllows(Tenant $tenant): bool
    {
        $features = Subscription::query()->with('plan')->where('tenantId', $tenant->id)->first()?->features() ?? [];

        return PlanFeatures::includes($features, ['Supplier Management']);
    }

    private function higherUrgency(string $current, string $candidate): string
    {
        $currentRank = array_search($current, self::URGENCY_ORDER, true);
        $candidateRank = array_search($candidate, self::URGENCY_ORDER, true);

        return ($candidateRank !== false && ($currentRank === false || $candidateRank > $currentRank)) ? $candidate : $current;
    }

    private function emailOwner(Tenant $tenant, Supplier $supplier, PurchaseOrder $order, Product $product, string $stockText): void
    {
        $ref = strtoupper(substr($order->id, -8));
        $email = (string) $tenant->email;
        $name = (string) $tenant->name;
        $url = route('inventory.orders.show', $order);
        $supplierName = (string) $supplier->name;
        $productName = (string) $product->name;

        defer(fn () => AuthMail::send($email, $name, 'Restock draft ready for '.$supplierName, [
            'heading' => 'Time to restock',
            'kicker' => 'PO #'.$ref.' for '.$supplierName,
            'paragraphs' => [
                e($productName).' '.e($stockText).', so we drafted a purchase order to '.e($supplierName).'.',
                'Nothing has been sent yet. Review the quantities, make any changes, then send it to the supplier.',
            ],
            'url' => $url,
            'label' => 'Review purchase order',
            'note' => 'Other products from '.$supplierName.' that run low will be added to this same draft until you send it.',
        ]));
    }

    /**
     * Alerts the shop owner only. The supplier hears nothing until the owner sends the purchase order.
     */
    private function notifyWhatsApp(Tenant $tenant, Supplier $supplier, PurchaseOrder $order, Product $product, string $stockText): void
    {
        $ref = strtoupper(substr($order->id, -8));
        $placeholders = [
            'shop' => (string) $tenant->name,
            'supplier' => (string) $supplier->name,
            'product' => (string) $product->name,
            'stock' => (string) max(0, (int) $product->currentStock),
            'threshold' => (string) (int) $product->minThreshold,
            'order_ref' => $ref,
            'status' => $stockText,
        ];

        $ownerPhone = PhoneNumber::e164((string) $tenant->phone);
        if ($ownerPhone) {
            defer(fn () => app(ZohoWhatsApp::class)->sendRestockAlert($ownerPhone, $placeholders, (string) $tenant->name));
        }
    }
}
