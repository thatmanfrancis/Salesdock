<?php

namespace App\Services;

use App\Models\Delivery;
use App\Models\DeliveryAccount;
use App\Models\DeliveryEvent;
use App\Models\Notification;
use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\Product;
use App\Models\Refund;
use App\Models\Tenant;
use App\Support\AuthMail;
use App\Support\BranchAccess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class DeliveryBooking
{
    public function __construct(private FezDelivery $fez) {}

    /**
     * @param  array<string, mixed>  $recipient
     * @param  array<string, mixed>  $pickup
     */
    public function createForOrder(Order $order, DeliveryAccount $account, array $recipient, array $pickup, float $quotedFee, float $weightKg): Delivery
    {
        if ($account->tenantId !== $order->tenantId) {
            throw new RuntimeException('The Fez account does not belong to this business.');
        }

        return Delivery::query()->firstOrCreate(
            ['orderId' => $order->id],
            [
                'tenantId' => $order->tenantId,
                'deliveryAccountId' => $account->id,
                'branchId' => $order->branchId,
                'provider' => 'FEZ',
                'billedTo' => $this->fez->shared() ? 'PLATFORM' : 'SHOP',
                'reference' => 'SD-FEZ-'.strtoupper(substr($order->paymentRef ?: $order->id, -10)),
                'status' => 'NOT_BOOKED',
                'quotedFee' => $quotedFee,
                'weightKg' => max(0.1, $weightKg),
                'pickup' => $pickup,
                'recipient' => $recipient,
            ]
        );
    }

    /**
     * SalesDock carries the cost of a wrong weight on its own account, so it does not guess one.
     *
     * @return ?string The first product in the cart that needs a weight before SalesDock can deliver it.
     */
    public function missingWeight(iterable $lines): ?string
    {
        if (! $this->fez->shared()) {
            return null;
        }
        foreach ($lines as $line) {
            if ((float) ($line['product']->weightKg ?? 0) <= 0) {
                return $line['product']->name;
            }
        }

        return null;
    }

    public function cartWeightKg(string $tenantId, iterable $lines, DeliveryAccount $account): float
    {
        $weight = (float) $account->packagingWeightKg;
        $hasWeight = $weight > 0;

        foreach ($lines as $line) {
            $product = $line['product'] ?? null;
            $qty = (int) ($line['qty'] ?? 1);
            if ($product instanceof Product && $product->weightKg !== null) {
                $weight += (float) $product->weightKg * $qty;
                $hasWeight = true;
            }
        }

        return $hasWeight && $weight > 0 ? round(max(0.1, $weight), 2) : round(max(0.1, (float) $account->defaultWeightKg), 2);
    }

    public function book(Delivery $delivery): Delivery
    {
        $create = false;
        $delivery = DB::transaction(function () use ($delivery, &$create): Delivery {
            $delivery = Delivery::query()->whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            if ($delivery->providerOrderNo || in_array($delivery->status, ['DELIVERED', 'RETURNED', 'CANCELLED'], true)) {
                return $delivery;
            }
            if ($delivery->order?->status !== 'COMPLETED') {
                throw new RuntimeException('Confirm customer payment before booking delivery.');
            }
            if (! in_array($delivery->status, ['BOOKING', 'BOOKING_UNCERTAIN'], true)) {
                if (! $delivery->mayBeBooked()) {
                    throw new RuntimeException('SalesDock books this delivery only after the payment company confirms the customer\'s payment. Marking the order as paid is not enough.');
                }
                if ($delivery->paidBySalesDock() && (float) Refund::query()->where('orderId', $delivery->orderId)->whereIn('status', ['APPROVED', 'PROCESSED'])->sum('amount') >= (float) $delivery->order->netAmount) {
                    throw new RuntimeException('This order has been refunded, so its delivery cannot be booked.');
                }
                $create = true;
                $delivery->forceFill(['status' => 'BOOKING_UNCERTAIN', 'lastError' => 'Awaiting confirmation from Fez.'])->save();
            }

            return $delivery;
        });
        if (in_array($delivery->status, ['DELIVERED', 'RETURNED', 'CANCELLED'], true)) {
            return $delivery;
        }
        if ($delivery->providerOrderNo) {
            return $this->refresh($delivery);
        }

        try {
            $account = $this->account($delivery);
            if ($create) {
                $created = $this->fez->createOrder($account, $delivery);
                if (! $created['orderNo']) {
                    throw new RuntimeException('Fez accepted the request but did not return an order number. SalesDock marked it uncertain so it is not booked twice.');
                }
            } else {
                $result = $this->fez->findOrderByReference($account, $delivery->reference);
                $body = (array) ($result['data'] ?? []);
                if (($body['waybillNumber'] ?? null) !== $delivery->reference || empty($body['orderNumber'])) {
                    throw new RuntimeException('Fez has not confirmed the previous booking. Check Fez before creating another delivery.');
                }
                $created = ['orderNo' => (string) $body['orderNumber'], 'raw' => $result];
            }

            DB::transaction(function () use ($delivery, $created): void {
                $delivery = Delivery::query()->lockForUpdate()->findOrFail($delivery->id);
                if ($delivery->providerOrderNo && $delivery->providerOrderNo !== $created['orderNo']) {
                    throw new RuntimeException('Conflicting Fez booking references require review.');
                }
                $delivery->forceFill([
                    'providerOrderNo' => $created['orderNo'],
                    'status' => $delivery->providerOrderNo ? $delivery->status : 'BOOKED',
                    'bookedAt' => $delivery->bookedAt ?? now(),
                    'providerPayload' => $created['raw'],
                ])->save();
                $this->event($delivery, 'BOOKED', 'Fez delivery created.', $created['raw']);
            });

            return $this->refresh($delivery->refresh());
        } catch (\Throwable $e) {
            $uncertain = ! $create || ! in_array($e->getCode(), [400, 401, 403, 404, 422], true);
            $status = $uncertain ? 'BOOKING_UNCERTAIN' : 'BOOKING_FAILED';
            $delivery->refresh();
            if ($delivery->providerOrderNo || in_array($delivery->status, ['CANCELLED', 'DELIVERED', 'RETURNED'], true)) {
                return $delivery;
            }
            $delivery->forceFill(['status' => $status, 'lastError' => $e->getMessage()])->save();
            $this->event($delivery, $status, $e->getMessage());
            $this->notify($delivery, $status === 'BOOKING_UNCERTAIN'
                ? 'Fez booking needs confirmation'
                : 'Fez delivery booking failed', $status === 'BOOKING_UNCERTAIN'
                ? 'SalesDock could not confirm the Fez booking for order '.$delivery->reference.'. Check Fez before retrying so the delivery is not duplicated.'
                : 'Fez could not book delivery for order '.$delivery->reference.': '.$e->getMessage().' If Fez says the wallet needs funds, top up in the Fez app/portal, then retry here.');
            Log::warning('Fez booking failed', ['delivery' => $delivery->id, 'status' => $status, 'error' => $e->getMessage()]);

            return $delivery->refresh();
        }
    }

    public function refresh(Delivery $delivery): Delivery
    {
        if (! $delivery->providerOrderNo) {
            if (in_array($delivery->status, ['BOOKING', 'BOOKING_UNCERTAIN'], true)) {
                return $this->book($delivery);
            }

            return $delivery;
        }

        $account = $this->account($delivery);

        try {
            $previousStatus = $delivery->status;
            $detail = $this->fez->getOrder($account, $delivery->providerOrderNo);
            $body = $this->fez->orderDetails($detail, $delivery->providerOrderNo);
            $delivery = DB::transaction(function () use ($delivery, $body, $detail, &$previousStatus): Delivery {
                $delivery = Delivery::query()->lockForUpdate()->findOrFail($delivery->id);
                $previousStatus = $delivery->status;
                $providerStatus = (string) ($body['orderStatus'] ?? $body['status'] ?? $delivery->providerStatus ?? '');
                $paymentStatus = (string) ($body['paymentStatus'] ?? $delivery->paymentStatus ?? '');
                $status = $this->fez->normalizeStatus($providerStatus, $paymentStatus);
                $status = $this->progressStatus($delivery->status, $status);
                $history = $body['history'] ?? $body['trackingHistory'] ?? $delivery->trackingHistory;

                $delivery->forceFill([
                    'providerStatus' => $status === $this->fez->normalizeStatus($providerStatus, $paymentStatus) ? ($providerStatus ?: $delivery->providerStatus) : $delivery->providerStatus,
                    'paymentStatus' => $paymentStatus ?: $delivery->paymentStatus,
                    'status' => $status,
                    'actualFee' => is_numeric($body['cost'] ?? null) ? (float) $body['cost'] : $delivery->actualFee,
                    'providerPayload' => $detail,
                    'trackingHistory' => is_array($history) ? $history : $delivery->trackingHistory,
                    'proofOfDelivery' => (string) ($body['proofOfDelivery'] ?? $body['recievedBySignature'] ?? $delivery->proofOfDelivery ?? '') ?: $delivery->proofOfDelivery,
                    'deliveredAt' => $status === 'DELIVERED' ? ($delivery->deliveredAt ?? now()) : $delivery->deliveredAt,
                    'lastError' => $status === 'AWAITING_FEZ_PAYMENT' ? ($delivery->paidBySalesDock() ? 'Fez is waiting for payment from the SalesDock wallet.' : 'Fez is waiting for payment from the merchant Fez wallet. Top up in Fez, then refresh/retry here.') : null,
                ])->save();

                $this->event($delivery, $status, $providerStatus ?: 'Fez status refreshed.', $detail);

                return $delivery;
            });

            if ($delivery->status === 'AWAITING_FEZ_PAYMENT') {
                $this->notify($delivery, 'Fez wallet needs funds', 'Fez created delivery '.$delivery->providerOrderNo.' but it is waiting for wallet payment. Top up in the Fez app or Business Portal, then use Refresh on this order.');
            }

            $this->notifyIfNewProblem($delivery, $previousStatus);

            // Also pull the public tracking timeline when available; order detail is authoritative for payment state.
            try {
                $track = $this->fez->track($account, $delivery->providerOrderNo);
                $trackBody = (array) ($track['data'] ?? $track);
                if (isset($trackBody['order']['orderNo']) && $trackBody['order']['orderNo'] !== $delivery->providerOrderNo) {
                    throw new RuntimeException('Fez returned tracking for another delivery.');
                }
                if (! empty($trackBody['history']) && is_array($trackBody['history'])) {
                    $delivery->forceFill(['trackingHistory' => $trackBody['history']])->save();
                }
                $proof = $trackBody['order']['proofOfDelivery'] ?? $trackBody['proofOfDelivery'] ?? null;
                if (is_string($proof) && $proof !== '') {
                    $delivery->forceFill(['proofOfDelivery' => $proof])->save();
                }
            } catch (\Throwable) {
                // Tracking endpoint variations should not hide the order-detail result.
            }
        } catch (\Throwable $e) {
            $delivery->forceFill(['lastError' => $e->getMessage()])->save();
            Log::warning('Fez delivery refresh failed', ['delivery' => $delivery->id, 'error' => $e->getMessage()]);
        }

        return $delivery->refresh();
    }

    public function cancel(Delivery $delivery, string $reason): Delivery
    {
        if (! $delivery->providerOrderNo) {
            if (in_array($delivery->status, ['BOOKING', 'BOOKING_UNCERTAIN'], true)) {
                throw new RuntimeException('Confirm the existing Fez booking before cancelling it. Use Refresh status or check the Fez portal.');
            }
            $delivery->forceFill(['status' => 'CANCELLED', 'lastError' => null])->save();
            $this->event($delivery, 'CANCELLED', $reason ?: 'Cancelled before booking.');

            return $delivery;
        }

        if (! in_array($delivery->status, Delivery::CANCELLABLE_STATUSES, true)) {
            throw new RuntimeException('This delivery can no longer be cancelled from SalesDock. Check the current Fez status first.');
        }

        $account = $this->account($delivery);
        $result = $this->fez->cancel($account, $delivery->providerOrderNo, $reason);
        $delivery->forceFill(['status' => 'CANCELLED', 'providerStatus' => 'Cancelled', 'lastError' => null])->save();
        $this->event($delivery, 'CANCELLED', $reason, $result);

        return $delivery;
    }

    public function applyWebhook(Delivery $delivery, string $providerStatus, array $payload): Delivery
    {
        return DB::transaction(function () use ($delivery, $providerStatus, $payload): Delivery {
            $delivery = Delivery::query()->lockForUpdate()->findOrFail($delivery->id);
            $previousStatus = $delivery->status;
            $incoming = $this->fez->normalizeStatus($providerStatus);
            $status = $this->progressStatus($delivery->status, $incoming);
            if ($status !== $incoming) {
                $this->event($delivery, $status, 'Ignored older Fez update: '.$providerStatus, $payload);

                return $delivery;
            }
            $delivery->forceFill([
                'providerStatus' => $providerStatus,
                'status' => $status,
                'deliveredAt' => $status === 'DELIVERED' ? ($delivery->deliveredAt ?? now()) : $delivery->deliveredAt,
            ])->save();
            $this->event($delivery, $status, 'Fez webhook: '.$providerStatus, $payload);
            $this->notifyIfNewProblem($delivery, $previousStatus);

            return $delivery;
        });
    }

    private function progressStatus(string $current, string $incoming): string
    {
        if (in_array($current, ['CANCELLED', 'RETURNED'], true) || ($current === 'DELIVERED' && $incoming !== 'RETURNED')) {
            return $current;
        }
        if ($incoming === 'NEEDS_ATTENTION') {
            return $incoming;
        }
        $progress = ['NOT_BOOKED' => 0, 'BOOKING' => 0, 'BOOKING_FAILED' => 0, 'BOOKING_UNCERTAIN' => 0,
            'AWAITING_FEZ_PAYMENT' => 1, 'BOOKED' => 1, 'PENDING_PICKUP' => 2, 'PICKED_UP' => 3,
            'IN_TRANSIT' => 4, 'DELIVERED' => 5, 'RETURNED' => 6, 'CANCELLED' => 6];
        // Fez can retry a failed pickup or delivery, so any known status may follow a problem.
        if ($current === 'NEEDS_ATTENTION') {
            return isset($progress[$incoming]) ? $incoming : $current;
        }
        if ($incoming === 'AWAITING_FEZ_PAYMENT' && ($progress[$current] ?? 0) <= 2) {
            return $incoming;
        }

        return ($progress[$incoming] ?? -1) < ($progress[$current] ?? -1) ? $current : $incoming;
    }

    /**
     * @return array{name: string, phone: ?string, address: ?string, state: ?string}
     */
    public function pickupSnapshot(DeliveryAccount $account, Tenant $tenant): array
    {
        // The rider collects from the branch that packs online orders, once that branch has a full address.
        $branch = BranchAccess::multi($tenant->id)
            ? BranchAccess::all($tenant->id)->firstWhere('id', BranchAccess::online($tenant->id)) : null;
        if ($branch?->address && $branch->state) {
            return [
                'name' => $tenant->name.' '.$branch->name,
                'phone' => $branch->phone ?: $account->pickupPhone ?: $tenant->phone,
                'address' => $branch->address,
                'state' => $branch->state,
            ];
        }

        return [
            'name' => $account->pickupName ?: $tenant->name,
            'phone' => $account->pickupPhone ?: $tenant->phone,
            'address' => $account->pickupAddress ?: $tenant->address,
            'state' => $account->pickupState,
        ];
    }

    /** The account that booked this delivery, or will. It stays the same if the shared account is switched on or off later. */
    public function account(Delivery $delivery): DeliveryAccount
    {
        if ($delivery->paidBySalesDock()) {
            return DeliveryAccount::platform() ?? throw new RuntimeException('The SalesDock delivery account is not set up.');
        }

        $account = $delivery->deliveryAccountId
            ? DeliveryAccount::query()->whereKey($delivery->deliveryAccountId)->first()
            : $this->fez->accountFor($delivery->tenantId);

        if (! $account || $account->tenantId !== $delivery->tenantId) {
            throw new RuntimeException('This shop has not connected a Fez Business account.');
        }

        return $account;
    }

    private function event(Delivery $delivery, string $status, ?string $description = null, ?array $payload = null): void
    {
        DeliveryEvent::query()->firstOrCreate(
            ['deliveryId' => $delivery->id, 'status' => $status, 'description' => $description],
            ['payload' => $payload, 'occurredAt' => now(), 'createdAt' => now()]
        );
    }

    private function notifyIfNewProblem(Delivery $delivery, string $previousStatus): void
    {
        if ($delivery->status !== 'NEEDS_ATTENTION' || $previousStatus === 'NEEDS_ATTENTION') {
            return;
        }

        $this->notify($delivery, 'Fez delivery needs attention', 'Fez reported "'.$delivery->providerStatus.'" for delivery '.$delivery->providerOrderNo.'. Open the order for details and contact Fez if it is not resolved.');
    }

    /** Problems on SalesDock's account go to SalesDock's admins, because the shop cannot fix them. */
    private function notify(Delivery $delivery, string $title, string $message): void
    {
        if (! $delivery->paidBySalesDock()) {
            $this->notifyMerchant($delivery, $title, $message);

            return;
        }

        $this->notifyMerchant($delivery, 'Delivery needs attention', $delivery->status === 'NEEDS_ATTENTION'
            ? 'The rider reported a problem with delivery '.$delivery->providerOrderNo.'. Open the order for details.'
            : 'The delivery for order '.$delivery->reference.' is delayed. SalesDock has been told. Open the order for details.');

        // An empty wallet stops every shop, so one email an hour for each kind of problem is enough.
        if (! Cache::add('delivery-alert:'.$title, true, now()->addHour())) {
            return;
        }
        foreach (PlatformSetting::adminNotifyEmails() as $email) {
            try {
                AuthMail::send($email, 'SalesDock admin', $title, [
                    'paragraphs' => [str_replace(['then retry here', 'then use Refresh on this order'], ['then retry from the order', 'then refresh the order'], $message), 'This is the SalesDock account, so it can affect every shop that offers doorstep delivery.'],
                    'url' => route('admin.deliveries'),
                    'label' => 'Open deliveries',
                ]);
            } catch (\Throwable $exception) {
                report($exception);
            }
        }
    }

    private function notifyMerchant(Delivery $delivery, string $title, string $message): void
    {
        $exists = Notification::query()
            ->where('tenantId', $delivery->tenantId)
            ->where('entityId', $delivery->orderId)
            ->where('title', $title)
            ->where('createdAt', '>=', now()->subHour())
            ->exists();

        if ($exists) {
            return;
        }

        Notification::query()->create([
            'tenantId' => $delivery->tenantId,
            'type' => 'DELIVERY_ATTENTION',
            'title' => $title,
            'message' => $message,
            'entityId' => $delivery->orderId,
            'createdAt' => now(),
        ]);
    }
}
