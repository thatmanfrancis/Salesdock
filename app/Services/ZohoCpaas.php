<?php

namespace App\Services;

use App\Models\PlatformSetting;
use App\Support\PhoneNumber;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Outbound WhatsApp templates via Zoho CPaaS (the successor to ZeptoMail).
 */
class ZohoCpaas
{
    public function enabled(): bool
    {
        return PlatformSetting::zohoCpaas()['enabled'];
    }

    /**
     * Zoho only queues the message, so true means accepted, not delivered.
     *
     * @param  array<string, string>  $placeholders  Keys must match the variable names in the approved template.
     */
    public function sendTemplate(string $phone, string $templateAlias, array $placeholders, ?string $reference = null): bool
    {
        $settings = PlatformSetting::zohoCpaas();
        $sender = PhoneNumber::e164($settings['from_number']);
        $recipient = PhoneNumber::e164($phone);
        if (! $settings['enabled'] || $settings['api_key'] === '' || $sender === null || $recipient === null || $templateAlias === '') {
            Log::warning('Zoho CPaaS WhatsApp send skipped due to missing or invalid configuration or phone number.');

            return false;
        }

        $key = $settings['api_key'];
        if (! str_starts_with($key, 'Zoho-enczapikey')) {
            $key = 'Zoho-enczapikey '.$key;
        }

        $payload = [
            'from' => $sender,
            'to' => $recipient,
            'template_alias' => $templateAlias,
            'merge_info' => array_map(self::cleanValue(...), $placeholders),
        ];
        if (filled($reference)) {
            $payload['client_reference'] = Str::limit($reference, 100, '');
        }

        try {
            $response = Http::withHeaders(['Authorization' => $key])
                ->acceptJson()->asJson()->connectTimeout(5)->timeout(15)
                ->post(rtrim((string) config('services.zoho_cpaas.api_base'), '/').'/v1.1/whatsapp', $payload);
        } catch (ConnectionException) {
            Log::warning('Zoho CPaaS WhatsApp request timed out or could not connect.');

            return false;
        }

        if (! $response->successful() || $response->json('status') !== 'success') {
            Log::warning('Zoho CPaaS rejected a WhatsApp message.', [
                'status' => $response->status(),
                'code' => $response->json('error.code'),
                'details' => $response->json('error.details'),
            ]);

            return false;
        }

        return true;
    }

    /**
     * WhatsApp rejects line breaks, and Zoho fails a message whose variables are blank.
     */
    private static function cleanValue(string $value): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        return $value !== '' ? Str::limit($value, 500) : '—';
    }
}
