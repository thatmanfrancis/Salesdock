<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Delivery extends Model
{
    protected $table = 'deliveries';

    public static $snakeAttributes = false;

    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = 'updatedAt';

    /** Statuses a shop has to act on. */
    public const ATTENTION_STATUSES = ['AWAITING_FEZ_PAYMENT', 'BOOKING_FAILED', 'BOOKING_UNCERTAIN', 'NEEDS_ATTENTION'];

    /** Fez makes the final decision, because a problem can happen before or after pickup. */
    public const CANCELLABLE_STATUSES = ['NOT_BOOKED', 'BOOKED', 'PENDING_PICKUP', 'AWAITING_FEZ_PAYMENT', 'BOOKING_FAILED', 'NEEDS_ATTENTION'];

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
        return [
            'quotedFee' => 'decimal:2',
            'actualFee' => 'decimal:2',
            'feeCollected' => 'decimal:2',
            'feeCollectedAt' => 'datetime',
            'weightKg' => 'decimal:2',
            'pickup' => 'array',
            'recipient' => 'array',
            'providerPayload' => 'array',
            'trackingHistory' => 'array',
            'bookedAt' => 'datetime',
            'deliveredAt' => 'datetime',
            'createdAt' => 'datetime',
            'updatedAt' => 'datetime',
        ];
    }

    /** SalesDock pays for this delivery from its own account. Otherwise the shop's own Fez account pays. */
    public function paidBySalesDock(): bool
    {
        return $this->billedTo === 'PLATFORM';
    }

    /** SalesDock spends its own money only after the payment company has confirmed the customer's. */
    public function mayBeBooked(): bool
    {
        return ! $this->paidBySalesDock() || $this->feeCollectedAt !== null;
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'orderId');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(DeliveryAccount::class, 'deliveryAccountId');
    }

    public function events(): HasMany
    {
        return $this->hasMany(DeliveryEvent::class, 'deliveryId')->latest('occurredAt');
    }

    /** What staff should do about this delivery when the order is refunded. */
    public function refundReminder(): ?string
    {
        $reminder = match (true) {
            in_array($this->status, ['DELIVERED', 'CANCELLED', 'RETURNED'], true) => null,
            ! $this->providerOrderNo && in_array($this->status, ['NOT_BOOKED', 'BOOKING_FAILED'], true) => 'Its Fez delivery has not been booked, so do not book it if the parcel should stay with you.',
            ! $this->providerOrderNo => 'Its Fez booking is unconfirmed. Open the order and refresh the delivery status before deciding what to do.',
            in_array($this->status, self::CANCELLABLE_STATUSES, true) => 'Its Fez delivery is still active. Open the order and cancel it if the parcel should not go out.',
            default => $this->paidBySalesDock()
                ? 'The rider already has the parcel. Contact SalesDock support if it should come back.'
                : 'Fez already has the parcel. Contact Fez if it should come back.',
        };

        // Shops on SalesDock's account have no Fez account of their own to look for.
        return $reminder !== null && $this->paidBySalesDock() ? str_replace(' Fez ', ' ', $reminder) : $reminder;
    }

    public function customerStatus(): string
    {
        return match ($this->status) {
            'AWAITING_FEZ_PAYMENT', 'BOOKING_FAILED', 'BOOKING_UNCERTAIN' => 'The shop is arranging delivery.',
            'NEEDS_ATTENTION' => 'There is a delay with your delivery. Please contact the shop if you need help.',
            'NOT_BOOKED' => 'Delivery has not been booked yet.',
            'BOOKED', 'PENDING_PICKUP' => 'Delivery booked — waiting for pickup.',
            'PICKED_UP', 'DISPATCHED', 'IN_TRANSIT' => 'Your order is on its way.',
            'DELIVERED' => 'Delivered.',
            'RETURNED' => 'Delivery was returned — please contact the shop.',
            'CANCELLED' => 'Delivery was cancelled.',
            default => 'Delivery update: '.str_replace('_', ' ', strtolower((string) $this->status)),
        };
    }
}
