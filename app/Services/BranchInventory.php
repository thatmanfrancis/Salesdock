<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\StockMovement;
use App\Support\BranchAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Every stock change goes through here so each branch keeps its own count
 * while products.currentStock stays the total across branches.
 */
class BranchInventory
{
    /** @var array<string, ?string> */
    private array $mainBranches = [];

    public function mainBranchId(string $tenantId): ?string
    {
        if (! array_key_exists($tenantId, $this->mainBranches)) {
            $this->mainBranches[$tenantId] = Branch::query()
                ->where('tenantId', $tenantId)
                ->orderByDesc('isMain')
                ->orderBy('createdAt')
                ->value('id');
        }

        return $this->mainBranches[$tenantId];
    }

    /**
     * @return Collection<int, Branch>
     */
    public function branches(string $tenantId): Collection
    {
        return Branch::query()
            ->where('tenantId', $tenantId)
            ->where('isActive', true)
            ->orderByDesc('isMain')
            ->orderBy('name')
            ->get(['id', 'name', 'isMain']);
    }

    /**
     * Resolves a requested branch to one that belongs to the tenant, falling back to the main branch.
     */
    public function resolveBranch(string $tenantId, ?string $branchId): ?string
    {
        if ($branchId && Branch::query()->where('tenantId', $tenantId)->whereKey($branchId)->exists()) {
            return $branchId;
        }

        return $this->mainBranchId($tenantId);
    }

    /**
     * @return array<string, int> branchId => quantity
     */
    public function quantities(Product $product): array
    {
        $rows = BranchStock::query()->where('productId', $product->id)->pluck('quantity', 'branchId')->map(fn ($qty) => (int) $qty)->all();

        $tracked = array_sum($rows);
        $untracked = (int) Product::query()->whereKey($product->id)->value('currentStock') - $tracked;
        if ($untracked !== 0 && $main = $this->mainBranchId($product->tenantId)) {
            $rows[$main] = ($rows[$main] ?? 0) + $untracked;
        }

        return $rows;
    }

    public function quantityAt(Product $product, ?string $branchId): int
    {
        $branchId = $branchId ?: $this->mainBranchId($product->tenantId);
        if (! $branchId) {
            return (int) Product::query()->whereKey($product->id)->value('currentStock');
        }

        return (int) ($this->quantities($product)[$branchId] ?? 0);
    }

    /**
     * @param  array<int, string>  $productIds
     * @return array<string, int> productId => quantity at the branch
     */
    public function quantitiesAt(string $tenantId, string $branchId, array $productIds): array
    {
        $main = $this->mainBranchId($tenantId);
        $rows = BranchStock::query()->whereIn('productId', $productIds)->get(['productId', 'branchId', 'quantity'])->groupBy('productId');
        $totals = Product::query()->whereIn('id', $productIds)->pluck('currentStock', 'id');

        $out = [];
        foreach ($productIds as $id) {
            $byBranch = ($rows[$id] ?? collect())->pluck('quantity', 'branchId')->map(fn ($qty) => (int) $qty);
            $qty = (int) ($byBranch[$branchId] ?? 0);
            if ($branchId === $main) {
                $qty += (int) ($totals[$id] ?? 0) - $byBranch->sum();
            }
            $out[$id] = $qty;
        }

        return $out;
    }

    /**
     * @param  array<int, string>  $productIds
     * @return array<string, int>
     */
    public function availableQuantitiesAt(string $tenantId, string $branchId, array $productIds): array
    {
        $quantities = $this->quantitiesAt($tenantId, $branchId, $productIds);
        $reserved = OrderItem::query()->join('orders', 'orders.id', '=', 'order_items.orderId')
            ->where('orders.tenantId', $tenantId)->where('orders.branchId', $branchId)
            ->where('orders.status', 'PENDING')->whereIn('order_items.productId', $productIds)
            ->groupBy('order_items.productId')->selectRaw('"order_items"."productId", SUM("order_items"."quantity") AS reserved')
            ->pluck('reserved', 'productId');
        foreach ($quantities as $productId => $quantity) {
            $quantities[$productId] = max(0, $quantity - (int) ($reserved[$productId] ?? 0));
        }

        return $quantities;
    }

    /**
     * Shows products to online shoppers with only what the online branch can send. For reading, never for saving.
     *
     * @template TProducts of Collection<int, Product>
     *
     * @param  TProducts  $products
     * @return TProducts
     */
    public function forOnline(Collection $products, string $tenantId): Collection
    {
        if ($products->isEmpty() || ! BranchAccess::multi($tenantId) || ! $branchId = BranchAccess::online($tenantId)) {
            return $products;
        }
        $atBranch = $this->availableQuantitiesAt($tenantId, $branchId, $products->pluck('id')->all());

        return $products->each(function (Product $product) use ($atBranch): void {
            $free = max(0, min((int) $product->currentStock - (int) $product->reservedQty, $atBranch[$product->id] ?? 0));
            $product->forceFill(['currentStock' => $free, 'reservedQty' => 0])->syncOriginal();
        });
    }

    /**
     * SQL for a product's count at one branch, for filtering lists. Stock never given to a branch counts at the main one.
     *
     * @return array{0: string, 1: list<string>}
     */
    public function levelSql(string $tenantId, string $branchId): array
    {
        $sum = '(select sum(bs."quantity") from branch_stocks bs where bs."productId" = products.id and bs."branchId" ';

        return $branchId === $this->mainBranchId($tenantId)
            ? ['(products."currentStock" - coalesce('.$sum.'<> ?), 0))', [$branchId]]
            : ['coalesce('.$sum.'= ?), 0)', [$branchId]];
    }

    /**
     * Products running low at a branch, or in the whole shop. A branch that never stocked a product is not short of it.
     *
     * @param  Builder<Product>  $products
     * @return Builder<Product>
     */
    public function low(Builder $products, string $tenantId, ?string $branchId): Builder
    {
        if (! $branchId) {
            return $products->whereColumn('currentStock', '<=', 'minThreshold');
        }
        [$level, $bindings] = $this->levelSql($tenantId, $branchId);
        if ($branchId !== $this->mainBranchId($tenantId)) {
            $products->whereRaw('exists (select 1 from branch_stocks bs where bs."productId" = products.id and bs."branchId" = ?)', [$branchId]);
        }

        return $products->whereRaw($level.' <= products."minThreshold"', $bindings);
    }

    /**
     * Adds stock to a branch (main when none given) and logs the movement.
     */
    public function add(Product $product, int $qty, ?string $branchId, ?string $type, array $log = []): void
    {
        if ($qty === 0) {
            return;
        }

        $this->apply($product, [$branchId ?: $this->mainBranchId($product->tenantId) => $qty], $type, $log);
    }

    /**
     * Takes stock from one branch, or when no branch is given from the main branch first then the fullest branches.
     */
    public function take(Product $product, int $qty, ?string $branchId, ?string $type, array $log = []): void
    {
        if ($qty <= 0) {
            return;
        }

        if ($branchId) {
            $this->apply($product, [$branchId => -$qty], $type, $log);

            return;
        }

        $main = $this->mainBranchId($product->tenantId);
        if (! $main) {
            $this->apply($product, ['' => -$qty], $type, $log);

            return;
        }

        $quantities = $this->quantities($product);
        uksort($quantities, fn ($a, $b) => ($b === $main) <=> ($a === $main) ?: $quantities[$b] <=> $quantities[$a]);

        $changes = [];
        $left = $qty;
        foreach ($quantities as $id => $available) {
            if ($left <= 0) {
                break;
            }
            $part = min($left, max(0, $available));
            if ($part > 0) {
                $changes[$id] = -$part;
                $left -= $part;
            }
        }
        if ($left > 0 && $main) {
            $changes[$main] = ($changes[$main] ?? 0) - $left;
        }

        $this->apply($product, $changes, $type, $log);
    }

    /**
     * Sets a branch's count to an exact figure (stock takes).
     */
    public function set(Product $product, int $qty, ?string $branchId, string $type, array $log = []): int
    {
        $branchId = $branchId ?: $this->mainBranchId($product->tenantId);
        $delta = $qty - $this->quantityAt($product, $branchId);
        if ($delta !== 0) {
            $this->apply($product, [$branchId => $delta], $type, $log);
        }

        return $delta;
    }

    public function transfer(Product $product, string $fromBranchId, string $toBranchId, int $qty, ?string $notes = null): void
    {
        if ($fromBranchId === $toBranchId) {
            throw ValidationException::withMessages(['toBranchId' => 'Pick a different branch to move stock to.']);
        }

        $available = $this->quantityAt($product, $fromBranchId);
        if ($qty < 1 || $qty > $available) {
            throw ValidationException::withMessages(['quantity' => "Only {$available} available at that branch."]);
        }

        $reference = 'TRF-'.strtoupper(substr((string) str()->ulid(), -8));
        $this->apply($product, [$fromBranchId => -$qty], 'TRANSFER_OUT', ['reference' => $reference, 'notes' => $notes]);
        $this->apply($product, [$toBranchId => $qty], 'TRANSFER_IN', ['reference' => $reference, 'notes' => $notes]);
        // The shop's total has not changed, so nothing else would notice that the sending branch is now low.
        $productId = $product->id;
        DB::afterCommit(fn () => app(RestockWatcher::class)->check($productId));
    }

    /**
     * @param  array<string, int>  $changes  branchId => signed quantity
     * @param  array{reference?: ?string, notes?: ?string}  $log
     */
    private function apply(Product $product, array $changes, ?string $type, array $log): void
    {
        $run = function () use ($product, $changes, $type, $log) {
            $product->forceFill(['currentStock' => (int) Product::query()->whereKey($product->id)->value('currentStock')])
                ->syncOriginalAttribute('currentStock');

            if (! $this->mainBranchId($product->tenantId)) {
                $before = (int) $product->currentStock;
                $delta = array_sum($changes);
                $product->forceFill(['currentStock' => $before + $delta])->save();
                $this->logMovement($product, null, $type, $delta, $before, $before + $delta, $log);

                return;
            }

            $before = $this->quantities($product);
            $after = $before;
            foreach ($changes as $branchId => $delta) {
                if ($branchId !== '' && $delta !== 0) {
                    $after[$branchId] = ($after[$branchId] ?? 0) + $delta;
                }
            }

            $stored = BranchStock::query()->where('productId', $product->id)->pluck('quantity', 'branchId');
            foreach ($after as $branchId => $qty) {
                if (! $stored->has($branchId) || (int) $stored[$branchId] !== $qty) {
                    BranchStock::query()->updateOrCreate(
                        ['branchId' => $branchId, 'productId' => $product->id],
                        ['tenantId' => $product->tenantId, 'quantity' => $qty],
                    );
                }
            }

            foreach ($changes as $branchId => $delta) {
                if ($branchId !== '' && $delta !== 0) {
                    $this->logMovement($product, $branchId, $type, $delta, (int) ($before[$branchId] ?? 0), $after[$branchId], $log);
                }
            }

            $product->forceFill(['currentStock' => array_sum($after)])->save();
        };

        DB::transactionLevel() > 0 ? $run() : DB::transaction($run);
    }

    private function logMovement(Product $product, ?string $branchId, ?string $type, int $delta, int $before, int $after, array $log): void
    {
        if (! $type || $delta === 0) {
            return;
        }

        StockMovement::query()->create([
            'productId' => $product->id,
            'tenantId' => $product->tenantId,
            'branchId' => $branchId,
            'type' => $type,
            'quantity' => $delta,
            'beforeQty' => $before,
            'afterQty' => $after,
            'reference' => $log['reference'] ?? null,
            'notes' => $log['notes'] ?? null,
            'createdAt' => now(),
        ]);
    }
}
