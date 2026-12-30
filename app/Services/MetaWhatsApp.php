<?php

namespace App\Services;

use App\Models\PlatformSetting;
use App\Support\PhoneNumber;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Outbound WhatsApp templates through Meta's Cloud API. Credentials live in Admin → Settings → WhatsApp.
 */
class MetaWhatsApp
{
    /**
     * Template variables in the order they appear in the approved wording ({{1}}, {{2}}, …).
     */
    public const RESTOCK_VARIABLES = ['shop', 'product', 'stock', 'threshold', 'order_ref', 'supplier'];

    public const PURCHASE_ORDER_VARIABLES = ['supplier', 'shop', 'order_ref', 'items', 'total', 'owner_phone'];

    /** Shared by the "order received" and "payment confirmed" templates. */
    public const ORDER_VARIABLES = ['shop', 'order_ref', 'amount', 'order_link'];

    public function enabled(): bool
    {
        $settings = PlatformSetting::metaWhatsApp();

        return $settings['enabled'] && ctype_digit($settings['phone_number_id']) && $settings['access_token'] !== '';
    }

    /**
     * Signup only offers WhatsApp while this is true.
     */
    public function canSendOtp(): bool
    {
        return $this->enabled() && PlatformSetting::metaWhatsApp()['otp_template'] !== '';
    }

    /**
     * Checkout only offers WhatsApp updates while this is true.
     */
    public function canSendOrderUpdates(): bool
    {
        $settings = PlatformSetting::metaWhatsApp();

        return $this->enabled() && ($settings['order_placed_template'] !== '' || $settings['order_paid_template'] !== '');
    }

    public function sendOtp(string $phone, string $code): bool
    {
        return $this->canSendOtp() && $this->deliver($phone, PlatformSetting::metaWhatsApp()['otp_template'], [$code], $code) === null;
    }

    /**
     * @param  array<string, string>  $placeholders
     */
    public function sendRestockAlert(string $phone, array $placeholders): bool
    {
        return $this->deliver($phone, PlatformSetting::metaWhatsApp()['restock_template'], self::ordered(self::RESTOCK_VARIABLES, $placeholders)) === null;
    }

    /**
     * @param  array<string, string>  $placeholders
     */
    public function sendPurchaseOrder(string $phone, array $placeholders): bool
    {
        return $this->deliver($phone, PlatformSetting::metaWhatsApp()['purchase_order_template'], self::ordered(self::PURCHASE_ORDER_VARIABLES, $placeholders)) === null;
    }

    /**
     * @param  array<string, string>  $placeholders
     */
    public function sendOrderUpdate(string $phone, string $template, array $placeholders): bool
    {
        return $this->deliver($phone, $template, self::ordered(self::ORDER_VARIABLES, $placeholders)) === null;
    }

    /**
     * Meta only accepts the message here, so null means accepted, not delivered.
     *
     * @param  list<string>  $values  Ordered to match the template's positional parameters.
     * @return string|null An error to show an admin, or null when Meta accepted the message.
     */
    public function deliver(string $phone, string $template, array $values, ?string $copyCode = null): ?string
    {
        $settings = PlatformSetting::metaWhatsApp();
        $recipient = PhoneNumber::waMe($phone);
        if (! $this->enabled() || $recipient === null || $template === '') {
            Log::warning('Meta WhatsApp template send skipped due to missing or invalid configuration.');

            return 'WhatsApp is not fully set up, or the phone number is not valid.';
        }

        $parameters = array_map(fn (string $value): array => ['type' => 'text', 'text' => self::cleanValue($value)], $values);
        $components = [['type' => 'body', 'parameters' => $parameters]];
        if ($copyCode !== null) {
            $components[] = [
                'type' => 'button', 'sub_type' => 'url', 'index' => '0',
                'parameters' => [['type' => 'text', 'text' => $copyCode]],
            ];
        }

        $version = (string) config('services.meta_whatsapp.api_version');
        try {
            $response = Http::withToken($settings['access_token'])
                ->acceptJson()->connectTimeout(5)->timeout(15)
                ->post("https://graph.facebook.com/{$version}/{$settings['phone_number_id']}/messages", [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => $recipient,
                    'type' => 'template',
                    'template' => [
                        'name' => $template,
                        'language' => ['code' => $settings['language']],
                        'components' => $components,
                    ],
                ]);
        } catch (ConnectionException) {
            Log::warning('Meta WhatsApp request timed out or could not connect.');

            return 'Could not reach Meta. Try again in a minute.';
        }

        if (! $response->successful() || blank($response->json('messages.0.id'))) {
            Log::warning('Meta WhatsApp rejected a template message.', [
                'status' => $response->status(),
                'code' => $response->json('error.code'),
            ]);

            return 'Meta did not accept the message'.($response->json('error.message') ? ': '.$response->json('error.message') : '.');
        }

        return null;
    }

    /**
     * @param  list<string>  $names
     * @param  array<string, string>  $placeholders
     * @return list<string>
     */
    private static function ordered(array $names, array $placeholders): array
    {
        return array_map(fn (string $name): string => (string) ($placeholders[$name] ?? ''), $names);
    }

    /**
     * WhatsApp rejects line breaks and blank variables.
     */
    private static function cleanValue(string $value): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        return $value !== '' ? str($value)->limit(500)->toString() : '—';
    }
}
