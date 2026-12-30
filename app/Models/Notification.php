<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Notification extends Model
{
    protected $table = 'notifications';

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
            // News about an order belongs to the order's branch, so other branches do not see it.
            if (! array_key_exists('branchId', $model->getAttributes()) && $model->entityId) {
                $model->branchId = Order::query()->whereKey($model->entityId)->where('tenantId', $model->tenantId)->value('branchId');
            }
        });
    }

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'isRead' => 'boolean',
            'readAt' => 'datetime',
            'createdAt' => 'datetime',
        ];
    }
}
