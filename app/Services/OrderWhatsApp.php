<?php

namespace App\Services;

use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\StorefrontConfig;
use App\Models\Tenant;
use App\Support\Naira;

/**
 * WhatsApp messages to storefront customers who asked for them at checkout. They go out alongside the OrderEmails, after the response.
 */
class OrderWhatsApp
{
    public static function placed(Order $order): void
    {
        self::send($order, 'order_placed_template');
    }

    public static function paid(Order $order): void
    {
        self::send($order, 'order_paid_template');
    }

    private static function send(Order $order, string $template): void
    {
        if ($order->channel !== 'ONLINE' || ! $order->whatsAppUpdates) {
            return;
        }

        defer(function () use ($order, $template): void {
            $whatsapp = app(MetaWhatsApp::class);
            $name = PlatformSetting::metaWhatsApp()[$template];
            $tenant = Tenant::query()->find($order->tenantId);
            $store = StorefrontConfig::query()->where('tenantId', $order->tenantId)->first();
            if ($name === '' || ! $whatsapp->enabled() || ! $tenant || ! $store) {
                return;
            }

            // The customer's name is left out because anyone can type any name and number at checkout.
            $whatsapp->sendOrderUpdate((string) $order->customerPhone, $name, [
                'shop' => (string) $store->storeName,
                'order_ref' => (string) $order->paymentRef,
                'amount' => Naira::format($order->netAmount),
                'order_link' => route('store.order', [$tenant->slug, $order->paymentRef]),
            ]);
        }, always: true);
    }
}
