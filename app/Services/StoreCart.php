<?php

namespace App\Services;

use App\Models\Product;
use App\Models\VatSettings;
use Illuminate\Support\Collection;

class StoreCart
{
    public function items(string $tenantId): array
    {
        /** @var array<string, int> $cart */
        $cart = session($this->key($tenantId), []);

        return array_map('intval', $cart);
    }

    public function count(string $tenantId): int
    {
        return (int) array_sum($this->items($tenantId));
    }

    public function add(string $tenantId, string $productId, int $qty = 1): void
    {
        $qty = max(1, $qty);
        $cart = $this->items($tenantId);
        $cart[$productId] = ($cart[$productId] ?? 0) + $qty;
        $this->put($tenantId, $cart);
    }

    public function set(string $tenantId, string $productId, int $qty): void
    {
        $cart = $this->items($tenantId);

        if ($qty < 1) {
            unset($cart[$productId]);
        } else {
            $cart[$productId] = $qty;
        }

        $this->put($tenantId, $cart);
    }

    public function remove(string $tenantId, string $productId): void
    {
        $cart = $this->items($tenantId);
        unset($cart[$productId]);
        $this->put($tenantId, $cart);
    }

    public function clear(string $tenantId): void
    {
        session()->forget($this->key($tenantId));
    }

    /**
     * @return Collection<int, array{product: Product, qty: int, unitPrice: float, regularPrice: float, lineTotal: float}>
     */
    public function lines(string $tenantId): Collection
    {
        $cart = $this->items($tenantId);

        if ($cart === []) {
            return collect();
        }

        $products = app(BranchInventory::class)->forOnline(Product::query()
            ->where('tenantId', $tenantId)
            ->where('isActive', true)
            ->whereIn('availabilityMode', ['BOTH', 'ONLINE_ONLY'])
            ->whereIn('id', array_keys($cart))
            ->get(), $tenantId)
            ->keyBy('id');

        $prices = app(PromotionPricing::class)->prices($tenantId, $products);
        $lines = collect();

        foreach ($cart as $productId => $qty) {
            $product = $products->get($productId);

            if (! $product || $qty < 1) {
                continue;
            }

            $lines->push([
                'product' => $product,
                'qty' => $qty,
                'unitPrice' => $prices[$productId]['price'],
                'regularPrice' => $prices[$productId]['regular'],
                'lineTotal' => $prices[$productId]['price'] * $qty,
            ]);
        }

        return $lines;
    }

    public function subtotal(string $tenantId): float
    {
        return (float) $this->lines($tenantId)->sum('lineTotal');
    }

    /**
     * What the customer will be charged, worked out the way SaleRecorder records the order.
     *
     * @return array{subtotal: float, vat: float, vatIncluded: bool, serviceCharge: float}
     */
    public function totals(string $tenantId, float $serviceRate): array
    {
        $settings = VatSettings::query()->where('tenantId', $tenantId)->first();
        $defaultRate = (float) ($settings->globalVatRate ?? 7.5);
        $vatIncluded = (bool) ($settings->isInclusive ?? false);
        $subtotal = 0.0;
        $vat = 0.0;

        foreach ($this->lines($tenantId) as $line) {
            $rate = (float) ($line['product']->vatRateOverride ?? $defaultRate) / 100;
            $subtotal += $line['lineTotal'];
            $vat += $vatIncluded ? $line['lineTotal'] - $line['lineTotal'] / (1 + $rate) : $line['lineTotal'] * $rate;
        }

        return [
            'subtotal' => $subtotal,
            'vat' => $vat,
            'vatIncluded' => $vatIncluded,
            'serviceCharge' => round(($subtotal + ($vatIncluded ? 0 : $vat)) * $serviceRate, 2),
        ];
    }

    /**
     * @return list<array{productId: string, qty: int}>
     */
    public function checkoutLines(string $tenantId): array
    {
        return $this->lines($tenantId)
            ->map(fn (array $line): array => [
                'productId' => $line['product']->id,
                'qty' => $line['qty'],
            ])
            ->values()
            ->all();
    }

    private function key(string $tenantId): string
    {
        return "store_cart.{$tenantId}";
    }

    /**
     * @param  array<string, int>  $cart
     */
    private function put(string $tenantId, array $cart): void
    {
        session([$this->key($tenantId) => $cart]);
    }
}
