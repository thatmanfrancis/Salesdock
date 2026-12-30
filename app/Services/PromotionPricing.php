<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Promotion;
use App\Models\Subscription;
use App\Support\PlanFeatures;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * What a product sells for right now. Promotions never stack: the one that gives the lowest price wins.
 *
 * @phpstan-type SellingPrice array{price: float, regular: float, promotion: ?string}
 */
class PromotionPricing
{
    /** How far back an offline sale can still claim the price its register was showing. */
    public const OFFLINE_DAYS = 7;

    /**
     * @param  iterable<Product>  $products
     * @return array<string, SellingPrice> Keyed by product id.
     */
    public function prices(string $tenantId, iterable $products): array
    {
        $promotions = $this->running($tenantId);
        $prices = [];
        foreach ($products as $product) {
            $prices[$product->id] = $this->best($product, $promotions);
        }

        return $prices;
    }

    /** @return SellingPrice */
    public function price(Product $product): array
    {
        return $this->best($product, $this->running($product->tenantId));
    }

    /** @return Collection<int, Promotion> */
    public function running(string $tenantId): Collection
    {
        if (! $this->available($tenantId)) {
            return new Collection;
        }

        return Promotion::query()->with('products:id')->where('tenantId', $tenantId)->where('isActive', true)
            ->where('startDatetime', '<=', now())->where('endDatetime', '>=', now())->get();
    }

    /**
     * Promotions a register that went offline may still have been showing when it made a sale.
     *
     * @return Collection<int, Promotion>
     */
    public function shownOffline(string $tenantId, CarbonInterface $soldAt): Collection
    {
        if (! $this->available($tenantId)) {
            return new Collection;
        }
        $since = $soldAt->copy()->subDays(self::OFFLINE_DAYS);

        return Promotion::query()->with('products:id')->where('tenantId', $tenantId)
            ->where('startDatetime', '<=', $soldAt)->where('endDatetime', '>=', $since)
            ->where(fn ($query) => $query->where('isActive', true)->orWhere('updatedAt', '>=', $since))->get();
    }

    /**
     * @param  iterable<Promotion>  $promotions
     * @return SellingPrice
     */
    public function best(Product $product, iterable $promotions): array
    {
        $regular = (float) $product->price;
        $best = ['price' => $regular, 'regular' => $regular, 'promotion' => null];
        foreach ($promotions as $promotion) {
            $price = $promotion->priceFor($product);
            if ($price !== null && $price < $best['price']) {
                $best = ['price' => $price, 'regular' => $regular, 'promotion' => $promotion->name];
            }
        }

        return $best;
    }

    /**
     * The price a customer already paid at an offline register. The register's own figure only counts when it
     * matches the regular price or a promotion that was really running, so it cannot be used to undercharge.
     *
     * @param  iterable<Promotion>  $shownOffline
     * @param  iterable<Promotion>  $running
     * @return SellingPrice
     */
    public function paidOffline(Product $product, ?float $shown, iterable $shownOffline, iterable $running): array
    {
        $regular = $this->best($product, []);
        // Registers that have not reloaded since promotions started changing prices only knew the regular price.
        if ($shown === null || abs($shown - $regular['price']) < 0.01) {
            return $regular;
        }
        foreach ($shownOffline as $promotion) {
            $price = $promotion->priceFor($product);
            if ($price !== null && abs($shown - $price) < 0.01) {
                return ['price' => $price, 'regular' => $regular['regular'], 'promotion' => $promotion->name];
            }
        }

        return $this->best($product, $running);
    }

    /** A shop whose plan closes the Promotions page could not turn a promotion off, so none apply. */
    private function available(string $tenantId): bool
    {
        $subscription = Subscription::query()->with('plan')->where('tenantId', $tenantId)->first();

        return ! $subscription || PlanFeatures::includes($subscription->features(), ['Promotions & Discounts']);
    }
}
