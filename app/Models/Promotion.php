<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Promotion extends Model
{
    protected $table = 'promotions';

    public static $snakeAttributes = false;

    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = 'updatedAt';

    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (! $model->getKey()) {
                $model->{$model->getKeyName()} = (string) str()->ulid();
            }
        });
    }

    /** @return BelongsToMany<Product, $this> */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'promotion_products', 'promotionId', 'productId');
    }

    public function covers(Product $product): bool
    {
        return $this->coversAllProducts || $this->products->contains('id', $product->id);
    }

    /** The product's price under this promotion, or null when it does not lower it. */
    public function priceFor(Product $product): ?float
    {
        $regular = (float) $product->price;
        $value = (float) $this->discountValue;
        // A fixed amount never gives an item away: ₦500 off a ₦300 item is left out.
        if (! $this->covers($product) || ($this->discountType === 'FIXED' && $value >= $regular)) {
            return null;
        }
        $price = $this->discountType === 'PERCENTAGE' ? $regular * (1 - min(100, $value) / 100) : $regular - $value;

        return round($price, 2);
    }

    /** @return 'Off'|'Scheduled'|'Ended'|'Active' */
    public function status(): string
    {
        return match (true) {
            ! $this->isActive => 'Off',
            $this->endDatetime->isPast() => 'Ended',
            $this->startDatetime->isFuture() => 'Scheduled',
            default => 'Active',
        };
    }

    protected function casts(): array
    {
        return [
            'discountValue' => 'decimal:2',
            'startDatetime' => 'datetime',
            'endDatetime' => 'datetime',
            'isActive' => 'boolean',
            'coversAllProducts' => 'boolean',
            'createdAt' => 'datetime',
            'updatedAt' => 'datetime',
        ];
    }
}
