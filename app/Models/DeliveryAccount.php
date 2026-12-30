<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DeliveryAccount extends Model
{
    /** SalesDock's own account. It belongs to no shop. */
    public const PLATFORM_ID = 'salesdock';

    protected $table = 'delivery_accounts';

    public static $snakeAttributes = false;

    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = 'updatedAt';

    protected $guarded = [];

    protected $hidden = ['userId', 'password', 'secretKey', 'authToken'];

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
        return [
            'userId' => 'encrypted',
            'password' => 'encrypted',
            'secretKey' => 'encrypted',
            'authToken' => 'encrypted',
            'tokenExpiresAt' => 'datetime',
            'enabled' => 'boolean',
            'autoBook' => 'boolean',
            'defaultWeightKg' => 'decimal:2',
            'packagingWeightKg' => 'decimal:2',
            'lastTestedAt' => 'datetime',
            'createdAt' => 'datetime',
            'updatedAt' => 'datetime',
        ];
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class, 'deliveryAccountId');
    }

    public static function platform(): ?self
    {
        return static::query()->whereKey(self::PLATFORM_ID)->whereNull('tenantId')->first();
    }

    public function connected(): bool
    {
        return $this->enabled && filled($this->userId) && filled($this->password);
    }

    /** Enough of the saved login to recognise it, without showing it in full. */
    public function maskedUserId(): string
    {
        [$name, $domain] = array_pad(explode('@', (string) $this->userId, 2), 2, null);

        return mb_substr($name, 0, 2).'•••'.($domain !== null ? '@'.$domain : '');
    }

    /** Customers only see Fez once the login has worked and Fez knows where to collect from. */
    public function readyForCheckout(): bool
    {
        return $this->connected() && $this->status === 'CONNECTED' && filled($this->pickupAddress) && filled($this->pickupState);
    }
}
