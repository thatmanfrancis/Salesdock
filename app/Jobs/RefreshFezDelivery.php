<?php

namespace App\Jobs;

use App\Models\Delivery;
use App\Services\DeliveryBooking;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

class RefreshFezDelivery implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 80;

    public int $uniqueFor = 300;

    public function __construct(public string $deliveryId) {}

    public function uniqueId(): string
    {
        return $this->deliveryId;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 300];
    }

    public function handle(DeliveryBooking $booking): void
    {
        $delivery = Delivery::query()->find($this->deliveryId);
        if (! $delivery || ! $delivery->providerOrderNo) {
            return;
        }
        $delivery = $booking->refresh($delivery);
        if ($delivery->lastError && $delivery->status !== 'AWAITING_FEZ_PAYMENT') {
            throw new RuntimeException('Fez delivery details could not be refreshed yet.');
        }
    }
}
