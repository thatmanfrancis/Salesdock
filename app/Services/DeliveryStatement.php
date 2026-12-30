<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Delivery;
use App\Models\DeliveryAccount;
use App\Models\DeliveryCharge;
use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Money for deliveries that SalesDock books and pays for: what SalesDock keeps from each online payment,
 * whether the customer's delivery fee arrived, and what each shop owes.
 */
class DeliveryStatement
{
    /**
     * SalesDock's part of an online payment. Call it inside a transaction, with the attempt saved in the same one.
     *
     * @return array{platformFee: float, shopPaysGatewayFee: bool, deliveryFee: float, recovery: float}
     */
    public function split(Order $order): array
    {
        $delivery = Delivery::query()->where('orderId', $order->id)->where('billedTo', 'PLATFORM')->first();
        $deliveryFee = (float) ($delivery?->quotedFee ?? 0);
        $net = (float) $order->netAmount;
        $shopPart = max(0, round($net - (float) $order->serviceCharge - $deliveryFee, 2));
        $recovery = $this->recovery($order, $shopPart);
        $left = $shopPart - $recovery;

        return [
            'platformFee' => round((float) $order->serviceCharge + $deliveryFee + $recovery, 2),
            // The shop cannot carry a fee larger than its own part. 1.5% + ₦100, at most ₦2,000, is Paystack's published local rate.
            'shopPaysGatewayFee' => $delivery !== null && $left > min(2000, $net * 0.015 + 100),
            'deliveryFee' => $deliveryFee,
            'recovery' => $recovery,
        ];
    }

    /**
     * Record the delivery money in a payment the payment company has confirmed. Booking depends on this record,
     * so nothing a shop or admin does by hand may create it.
     */
    public function collected(Order $order, string $gateway, string $attemptReference): void
    {
        $attempts = Transaction::query()->where('orderId', $order->id)->first()?->metadata['onlineAttempts'] ?? [];
        $attempt = collect($attempts)->first(fn (array $attempt): bool => $attempt['gateway'] === $gateway && $attempt['reference'] === $attemptReference);
        if (! $attempt) {
            return;
        }

        if (($attempt['deliveryFee'] ?? 0) > 0) {
            Delivery::query()->where('orderId', $order->id)->where('billedTo', 'PLATFORM')->whereNull('feeCollectedAt')
                ->update(['feeCollected' => $attempt['deliveryFee'], 'feeCollectedAt' => now()]);
        }
        if (($attempt['recovery'] ?? 0) > 0) {
            DeliveryCharge::query()->firstOrCreate(['reference' => $gateway.':'.$attemptReference], [
                'tenantId' => $order->tenantId, 'orderId' => $order->id, 'kind' => 'RECOVERED',
                'amount' => $attempt['recovery'], 'reason' => 'Taken from the payment for order '.$order->paymentRef.'.',
            ]);
        }
    }

    /** What the shop still owes SalesDock. Below zero means SalesDock owes the shop. */
    public function owed(string $tenantId): float
    {
        return $this->balances([$tenantId])[$tenantId] ?? 0.0;
    }

    /**
     * @param  ?list<string>  $tenantIds
     * @return array<string, float>
     */
    public function balances(?array $tenantIds = null): array
    {
        return DeliveryCharge::query()->toBase()
            ->when($tenantIds !== null, fn ($query) => $query->whereIn('tenantId', $tenantIds))
            ->groupBy('tenantId')
            ->selectRaw("\"tenantId\" as shop, sum(case when kind = 'CHARGE' then amount else -amount end) as owed")
            ->get()->mapWithKeys(fn (object $row): array => [$row->shop => round((float) $row->owed, 2)])->all();
    }

    public function charge(Delivery $delivery, float $amount, string $reason, User $admin): void
    {
        abort_unless($delivery->billedTo === 'PLATFORM', 404);
        $this->write($delivery->tenantId, 'CHARGE', $amount, $reason, $admin, $delivery);
    }

    public function clear(string $tenantId, float $amount, string $reason, User $admin): void
    {
        DB::transaction(function () use ($tenantId, $amount, $reason, $admin): void {
            $this->lock($tenantId);
            if ($amount > $this->owed($tenantId)) {
                throw ValidationException::withMessages(['amount' => 'That is more than this shop owes.']);
            }
            $this->write($tenantId, 'CLEARED', $amount, $reason, $admin);
        });
    }

    private function write(string $tenantId, string $kind, float $amount, string $reason, User $admin, ?Delivery $delivery = null): void
    {
        DB::transaction(function () use ($tenantId, $kind, $amount, $reason, $admin, $delivery): void {
            $charge = DeliveryCharge::query()->create([
                'tenantId' => $tenantId, 'deliveryId' => $delivery?->id, 'orderId' => $delivery?->orderId,
                'kind' => $kind, 'amount' => round($amount, 2), 'reason' => $reason, 'createdBy' => $admin->id,
            ]);
            AuditLog::query()->create([
                'tenantId' => $tenantId, 'userId' => $admin->id, 'action' => 'DELIVERY_'.$kind,
                'details' => ['chargeId' => $charge->id, 'orderId' => $delivery?->orderId, 'amount' => round($amount, 2), 'reason' => $reason],
                'timestamp' => now(),
            ]);
        });
    }

    /** How much of the shop's debt to take from this payment. Zero unless an admin has set a limit. */
    private function recovery(Order $order, float $shopPart): float
    {
        $settings = PlatformSetting::delivery();
        if (! $settings['shared'] || $settings['recovery_percent'] <= 0) {
            return 0.0;
        }
        $this->lock($order->tenantId);
        $owed = $this->owed($order->tenantId);
        if ($owed <= 0) {
            return 0.0;
        }
        // Other customers may be paying right now, and the same debt must not be taken twice.
        $waiting = Order::query()->where('tenantId', $order->tenantId)->where('channel', 'ONLINE')
            ->where('status', 'PENDING')->whereKeyNot($order->id)->pluck('id');
        $inFlight = Transaction::query()->whereIn('orderId', $waiting)->get()
            ->sum(fn (Transaction $transaction): float => (float) (collect($transaction->metadata['onlineAttempts'] ?? [])->max('recovery') ?? 0));

        return round(max(0, min($owed - $inFlight, $shopPart * $settings['recovery_percent'] / 100)), 2);
    }

    private function lock(string $tenantId): void
    {
        DeliveryAccount::query()->where('tenantId', $tenantId)->lockForUpdate()->first();
    }
}
