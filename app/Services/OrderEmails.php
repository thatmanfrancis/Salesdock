<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\StorefrontConfig;
use App\Models\Tenant;
use App\Support\AuthMail;
use App\Support\Naira;
use App\Support\OrderTotals;
use Illuminate\Support\Str;

/**
 * Emails storefront customers about their order. Each one goes out after the response, so checkout never waits for it.
 */
class OrderEmails
{
    /** The order is in and waits for a bank transfer. Card customers hear from us once they have paid. */
    public static function placed(Order $order): void
    {
        self::send($order, function (Tenant $tenant, StorefrontConfig $store) use ($order): array {
            $canTransfer = filled($store->bankAccount);

            return [
                'subject' => "Your order from {$store->storeName}: how to pay",
                'heading' => 'We have your order',
                'paragraphs' => array_filter([
                    self::greeting($order).'Thank you for ordering from '.e($store->storeName).'.',
                    $canTransfer
                        ? 'Please transfer <strong>'.e(Naira::format($order->netAmount)).'</strong> to the account below. Then open your order and send a screenshot of the payment, so the shop can confirm it.'
                        : 'Please contact the shop to arrange payment.',
                    $canTransfer ? self::bankDetails($store) : null,
                ]),
                'label' => $canTransfer ? 'Send payment screenshot' : 'View your order',
                'note' => 'Your items are held for '.OnlineReservations::HOURS.' hours while the shop waits for your payment.',
            ];
        });
    }

    public static function paid(Order $order): void
    {
        self::send($order, fn (Tenant $tenant, StorefrontConfig $store): array => [
            'subject' => "Payment confirmed: your order from {$store->storeName}",
            'heading' => 'Your payment is confirmed',
            'paragraphs' => [
                self::greeting($order).e($store->storeName).' has your payment of <strong>'.e(Naira::format($order->netAmount)).'</strong>.',
                $order->deliveryMethod === 'FEZ'
                    ? 'The shop is getting your order ready for doorstep delivery. You can follow it from your order page.'
                    : 'You can collect your order from the shop'.($tenant->address ? ' at '.e($tenant->address) : '').'. Show your order number when you get there.',
            ],
            'label' => 'View your order',
            'note' => null,
        ]);
    }

    /** @param  callable(Tenant, StorefrontConfig): array<string, mixed>  $content */
    private static function send(Order $order, callable $content): void
    {
        $email = trim((string) $order->customerEmail);
        if ($order->channel !== 'ONLINE' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        defer(function () use ($order, $email, $content): void {
            $tenant = Tenant::query()->find($order->tenantId);
            $store = StorefrontConfig::query()->where('tenantId', $order->tenantId)->first();
            if (! $tenant || ! $store) {
                return;
            }
            $mail = $content($tenant, $store);
            $contact = collect([$tenant->phone ? 'call '.$tenant->phone : null, $tenant->email ? 'reply to this email' : null])->filter()->implode(' or ');

            AuthMail::send($email, (string) $order->customerName, $mail['subject'], [
                'heading' => $mail['heading'],
                'kicker' => 'Order '.$order->paymentRef,
                'paragraphs' => $mail['paragraphs'],
                'summary' => self::summary($order),
                'summaryTitle' => 'Order details',
                'url' => route('store.order', [$tenant->slug, $order->paymentRef]),
                'label' => $mail['label'],
                'note' => trim($mail['note'].($contact !== '' ? ' For help with this order, '.$contact.'.' : '')) ?: null,
                'signoff' => $store->storeName,
            ], replyTo: ['address' => (string) $tenant->email, 'name' => (string) $store->storeName]);
        }, always: true);
    }

    private static function bankDetails(StorefrontConfig $store): string
    {
        return collect(['Bank' => $store->bankName, 'Account name' => $store->accountName, 'Account number' => $store->bankAccount])
            ->filter(fn (?string $value): bool => filled($value))
            ->map(fn (string $value, string $label): string => $label.': <strong>'.e($value).'</strong>')
            ->implode('<br>');
    }

    /** @return array<string, string> */
    private static function summary(Order $order): array
    {
        $items = OrderItem::query()->where('orderId', $order->id)->get();
        $names = Product::query()->whereIn('id', $items->pluck('productId'))->pluck('name', 'id');
        $summary = [];
        foreach ($items as $index => $item) {
            $label = $item->quantity.' × '.($names[$item->productId] ?? 'Item');
            $summary[isset($summary[$label]) ? $label.' ('.($index + 1).')' : $label] = Naira::format($item->lineTotal);
        }
        foreach (array_diff_key(OrderTotals::lines($order), ['Items' => true]) as $label => $amount) {
            $summary[$label] = ($amount < 0 ? '−' : '').Naira::format(abs($amount));
        }
        $summary['Total'] = Naira::format($order->netAmount);
        $summary[$order->deliveryMethod === 'FEZ' ? 'Deliver to' : 'Collection'] = $order->deliveryMethod === 'FEZ'
            ? trim($order->customerAddress.', '.$order->deliveryState, ', ')
            : 'Pick up from the shop';

        return $summary;
    }

    /** Anyone can type any name at checkout, so only a plain first name is repeated in an email. */
    private static function greeting(Order $order): string
    {
        $firstName = Str::before(trim((string) $order->customerName), ' ');

        return preg_match("/^[\pL'’-]{2,30}$/u", $firstName) ? 'Hi '.e($firstName).'. ' : '';
    }
}
