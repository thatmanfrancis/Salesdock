<?php

namespace App\Support;

use App\Models\Order;

class OrderTotals
{
    /**
     * The amounts that add up to what the customer pays, by label.
     *
     * @return array<string, float>
     */
    public static function lines(Order $order): array
    {
        return array_filter([
            'Items' => (float) $order->totalAmount,
            'Discount' => -(float) $order->discountAmount,
            'VAT' => self::vatAdded($order) ? (float) $order->taxAmount : 0.0,
            'Doorstep delivery' => (float) ($order->deliveryFee ?? 0),
            'Card service charge' => (float) ($order->serviceCharge ?? 0),
        ], fn (float $amount): bool => abs($amount) > 0);
    }

    /** VAT that is already inside the item prices, so it is mentioned but not added. */
    public static function includedVat(Order $order): float
    {
        return self::vatAdded($order) ? 0.0 : (float) $order->taxAmount;
    }

    private static function vatAdded(Order $order): bool
    {
        $withoutVat = (float) $order->totalAmount - (float) $order->discountAmount
            + (float) ($order->serviceCharge ?? 0) + (float) ($order->deliveryFee ?? 0);

        return abs((float) $order->netAmount - $withoutVat - (float) $order->taxAmount) < 0.05;
    }
}
