<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One line of a shop's delivery statement with SalesDock. */
class DeliveryCharge extends Model
{
    /** What the shop owes, what SalesDock took from an online payment, and what an admin cleared. */
    public const KINDS = ['CHARGE' => 'Charged to the shop', 'RECOVERED' => 'Taken from an online payment', 'CLEARED' => 'Cleared by SalesDock'];

    protected $table = 'delivery_charges';

    public static $snakeAttributes = false;

    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = null;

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

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'createdAt' => 'datetime'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'orderId');
    }
}
