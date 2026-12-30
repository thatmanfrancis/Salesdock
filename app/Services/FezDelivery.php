<?php

namespace App\Services;

use App\Models\Delivery;
use App\Models\DeliveryAccount;
use App\Models\OrderItem;
use App\Models\PlatformSetting;
use App\Models\Product;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class FezDelivery
{
    /**
     * Nigerian states + FCT accepted as Fez destination/pickup states.
     *
     * @return list<string>
     */
    public static function states(): array
    {
        return [
            'Abia', 'Adamawa', 'Akwa Ibom', 'Anambra', 'Bauchi', 'Bayelsa', 'Benue', 'Borno',
            'Cross River', 'Delta', 'Ebonyi', 'Edo', 'Ekiti', 'Enugu', 'FCT - Abuja', 'Gombe',
            'Imo', 'Jigawa', 'Kaduna', 'Kano', 'Katsina', 'Kebbi', 'Kogi', 'Kwara', 'Lagos',
            'Nasarawa', 'Niger', 'Ogun', 'Ondo', 'Osun', 'Oyo', 'Plateau', 'Rivers', 'Sokoto',
            'Taraba', 'Yobe', 'Zamfara',
        ];
    }

    /** Fez lists the capital territory as "FCT"; SalesDock shows customers "FCT - Abuja". */
    public static function providerState(?string $state): string
    {
        return $state === 'FCT - Abuja' ? 'FCT' : (string) $state;
    }

    /** Fez documents order weight as a whole number, so part kilograms round up for both quote and booking. */
    public static function providerWeight(float $weightKg): int
    {
        return max(1, (int) ceil(round($weightKg, 2)));
    }

    public function enabled(): bool
    {
        return (bool) PlatformSetting::delivery()['enabled'];
    }

    /** Whether new deliveries are booked on SalesDock's own account instead of each shop's. */
    public function shared(): bool
    {
        return (bool) PlatformSetting::delivery()['shared'];
    }

    /** Why SalesDock's own account cannot be used right now, or null when it can. */
    public function sharedProblem(): ?string
    {
        $platform = DeliveryAccount::platform();
        if (! $platform?->connected() || $platform->status !== 'CONNECTED') {
            return 'The SalesDock Fez account is not connected. Save its login and test it first.';
        }
        if (($platform->environment === 'production') !== PlatformSetting::takesRealPayments()) {
            return $platform->environment === 'production'
                ? 'The SalesDock Fez account is live, but the payment keys are test keys. Real parcels would be sent for test payments, so doorstep delivery is off until both are live or both are test.'
                : 'The payment keys are live, but the SalesDock Fez account is a test account. Customers would pay for parcels that never go out, so doorstep delivery is off until both are live or both are test.';
        }

        return null;
    }

    /** The account whose login and money are used. The shop's own row still says where to collect from. */
    public function login(DeliveryAccount $account): DeliveryAccount
    {
        if ($account->tenantId === null || ! $this->shared()) {
            return $account;
        }

        return DeliveryAccount::platform() ?? throw new RuntimeException('The SalesDock delivery account is not set up.');
    }

    /** The shop's delivery settings when customers may choose delivery, whichever account pays. */
    public function accountFor(string $tenantId): ?DeliveryAccount
    {
        if (! $this->enabled()) {
            return null;
        }

        $account = DeliveryAccount::query()->where('tenantId', $tenantId)->first();
        if ($this->shared()) {
            return $account?->enabled && filled($account->pickupPhone) && filled($account->pickupAddress) && filled($account->pickupState)
                && $this->sharedProblem() === null ? $account : null;
        }

        return $account?->readyForCheckout() ? $account : null;
    }

    public function baseUrl(DeliveryAccount $account): string
    {
        return PlatformSetting::delivery()[$account->environment === 'production' ? 'production_base_url' : 'sandbox_base_url'];
    }

    /**
     * @return array<string, mixed>
     */
    public function authenticate(DeliveryAccount $account, bool $force = false): array
    {
        if (! $force && filled($account->authToken) && $account->tokenExpiresAt && $account->tokenExpiresAt->isAfter(now()->addMinute())) {
            return ['authToken' => $account->authToken];
        }

        try {
            $response = Http::connectTimeout(5)->timeout(25)->acceptJson()->asJson()->post($this->baseUrl($account).'/user/authenticate', [
                'user_id' => $account->userId,
                'password' => $account->password,
            ]);
        } catch (ConnectionException $e) {
            $message = 'SalesDock could not reach Fez from its server. Try again shortly.';
            $account->forceFill(['lastError' => $message, 'lastTestedAt' => now()])->save();
            Log::warning('Fez connection failed', ['tenantId' => $account->tenantId, 'environment' => $account->environment, 'error' => $e->getMessage()]);
            throw new RuntimeException($message, 503, $e);
        }

        if (! $response->successful()) {
            $message = $this->message($response->json(), 'Fez authentication failed. Check the Fez user ID and password.');
            // A Fez outage is not a bad login, so it must not take the shop's delivery option offline.
            $rejected = $response->clientError() && ! in_array($response->status(), [408, 429], true);
            if ($rejected) {
                $message = $this->loginHelp($account, $message);
            }
            $account->forceFill([
                'status' => $rejected ? 'ERROR' : $account->status,
                'lastError' => $message,
                'lastTestedAt' => now(),
            ])->save();
            throw new RuntimeException($message, $response->status());
        }

        $data = (array) $response->json();
        $auth = (array) ($data['authDetails'] ?? []);
        $org = (array) ($data['orgDetails'] ?? $data['organizationDetails'] ?? []);
        $user = (array) ($data['userDetails'] ?? []);
        $token = (string) ($auth['authToken'] ?? $auth['token'] ?? '');

        if ($token === '') {
            throw new RuntimeException('Fez authenticated but did not return an access token.', 422);
        }

        $secret = (string) ($org['secret-key'] ?? $org['secretKey'] ?? $org['secret_key'] ?? $account->secretKey ?? '');
        $account->forceFill([
            'authToken' => $token,
            'tokenExpiresAt' => $this->expiry($auth['expireToken'] ?? $auth['expiresAt'] ?? null),
            'secretKey' => $secret !== '' ? $secret : $account->secretKey,
            'orgId' => (string) ($org['id'] ?? $org['org_id'] ?? $org['orgId'] ?? $account->orgId ?? '') ?: $account->orgId,
            'orgName' => (string) ($org['orgName'] ?? $org['name'] ?? $org['Org Full Name'] ?? $account->orgName ?? '') ?: $account->orgName,
            'status' => 'CONNECTED',
            'lastTestedAt' => now(),
            'lastError' => null,
        ])->save();

        Log::info('Fez account authenticated', ['tenantId' => $account->tenantId, 'environment' => $account->environment, 'org' => $account->orgName]);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function quote(DeliveryAccount $account, string $destinationState, ?string $pickupState, float $weightKg): array
    {
        $data = $this->request($this->login($account), 'POST', '/order/cost', [
            'state' => self::providerState($destinationState),
            'pickUpState' => self::providerState($pickupState ?: $account->pickupState),
            'weight' => self::providerWeight($weightKg),
        ]);
        $body = (array) ($data['data'] ?? $data);
        $cost = $this->money($body['cost'] ?? null);
        $vat = $this->money($body['vat'] ?? $body['VAT'] ?? null);
        $total = $this->money($body['totalCost'] ?? $body['total_cost'] ?? $body['total'] ?? null);
        $total ??= ($cost !== null || $vat !== null) ? round(($cost ?? 0) + ($vat ?? 0), 2) : null;

        if ($total === null) {
            throw new RuntimeException('Fez returned a delivery quote without a total cost.');
        }

        return ['cost' => $cost, 'vat' => $vat, 'totalCost' => $total, 'raw' => $data];
    }

    /**
     * @return array{orderNo: ?string, raw: array<string, mixed>}
     */
    public function createOrder(DeliveryAccount $account, Delivery $delivery): array
    {
        $recipient = (array) $delivery->recipient;
        $pickup = (array) $delivery->pickup;
        $order = $delivery->order;
        $items = OrderItem::query()->where('orderId', $delivery->orderId)->get();
        $names = Product::query()->whereIn('id', $items->pluck('productId'))->pluck('name', 'id');
        $description = $items->map(fn (OrderItem $item): string => $item->quantity.' × '.($names[$item->productId] ?? 'item'))->implode(', ');
        if ($description === '') {
            $description = 'SalesDock order '.$delivery->reference;
        }

        $payload = [[
            'recipientAddress' => (string) ($recipient['address'] ?? ''),
            'recipientState' => self::providerState($recipient['state'] ?? ''),
            'recipientName' => (string) ($recipient['name'] ?? ''),
            'recipientPhone' => (string) ($recipient['phone'] ?? ''),
            'recipientEmail' => (string) ($recipient['email'] ?? ''),
            'recipientAlternatePhone' => (string) ($recipient['alternatePhone'] ?? ''),
            'uniqueID' => $delivery->reference,
            'BatchID' => $delivery->reference,
            // Fez looks orders up by waybill number, which is how an interrupted booking is recovered.
            'waybillNumber' => $delivery->reference,
            'valueOfItem' => (float) ($order?->totalAmount ?? $delivery->quotedFee),
            'weight' => self::providerWeight((float) $delivery->weightKg),
            'pickUpState' => self::providerState($pickup['state'] ?? $account->pickupState ?? ''),
            'pickUpAddress' => (string) ($pickup['address'] ?? $account->pickupAddress ?? ''),
            'itemDescription' => $description,
            'additionalDetails' => (string) ($recipient['notes'] ?? ''),
            'fragile' => false,
        ]];

        $senderName = (string) ($pickup['name'] ?? $account->pickupName ?? '');
        $senderAddress = (string) ($pickup['address'] ?? $account->pickupAddress ?? '');
        $senderPhone = (string) ($pickup['phone'] ?? $account->pickupPhone ?? '');
        if ($senderName !== '' && $senderAddress !== '' && $senderPhone !== '') {
            $payload[0] += [
                'thirdparty' => 'true',
                'senderName' => $senderName,
                'senderAddress' => $senderAddress,
                'senderPhone' => $senderPhone,
            ];
        } elseif ($account->tenantId === null) {
            throw new RuntimeException('Add the shop\'s pickup name, phone and address before booking this delivery.', 422);
        }

        $data = $this->request($account, 'POST', '/order', $payload);
        $orderNos = (array) ($data['orderNos'] ?? $data['data']['orderNos'] ?? []);
        $orderNo = $orderNos[$delivery->reference] ?? $orderNos[0] ?? null;

        return ['orderNo' => $orderNo ? (string) $orderNo : null, 'raw' => $data];
    }

    /**
     * @return array<string, mixed>
     */
    public function getOrder(DeliveryAccount $account, string $providerOrderNo): array
    {
        return $this->request($account, 'GET', '/orders/'.rawurlencode($providerOrderNo));
    }

    /** @return array<string, mixed> */
    public function findOrderByReference(DeliveryAccount $account, string $reference): array
    {
        return $this->request($account, 'GET', '/orders/search/'.rawurlencode($reference));
    }

    public function registerWebhook(DeliveryAccount $account, string $url): void
    {
        if (! filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https') {
            throw new RuntimeException('Webhook registration requires a public HTTPS SalesDock address.');
        }
        $result = $this->request($account, 'POST', '/webhooks/store', ['webhook' => $url]);
        $body = (array) ($result['data'] ?? []);
        $registered = ($body['webhook'] ?? null) === $url && ! array_key_exists('webhooks', $body);
        foreach ($body['webhooks'] ?? [] as $webhook) {
            $registered = $registered || (($webhook['url'] ?? null) === $url && (bool) ($webhook['is_active'] ?? false));
        }
        if (! $registered) {
            throw new RuntimeException('Fez did not confirm registration of this callback. Check the Fez developer settings before retrying.');
        }
    }

    /** @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    public function orderDetails(array $response, string $providerOrderNo): array
    {
        if (array_key_exists('orderDetails', $response)) {
            foreach ((array) $response['orderDetails'] as $row) {
                if (is_array($row) && ($row['orderNo'] ?? null) === $providerOrderNo) {
                    return $row;
                }
            }
            throw new RuntimeException('Fez returned details for a different delivery.');
        }
        $body = (array) ($response['data'] ?? $response);
        if (isset($body['orderNo']) && $body['orderNo'] !== $providerOrderNo) {
            throw new RuntimeException('Fez returned details for a different delivery.');
        }
        if (! isset($body['orderStatus']) && ! isset($body['paymentStatus'])) {
            throw new RuntimeException('Fez did not return delivery status details.');
        }

        return $body;
    }

    /**
     * @return array<string, mixed>
     */
    public function track(DeliveryAccount $account, string $providerOrderNo): array
    {
        return $this->request($account, 'GET', '/order/track/'.rawurlencode($providerOrderNo));
    }

    /**
     * @return array<string, mixed>
     */
    public function cancel(DeliveryAccount $account, string $providerOrderNo, string $reason): array
    {
        return $this->request($account, 'POST', '/order/cancel', [
            'orderNo' => $providerOrderNo,
            'reason' => $reason,
        ]);
    }

    public function normalizeStatus(?string $providerStatus, ?string $paymentStatus = null): string
    {
        $status = strtolower(trim((string) $providerStatus));
        $payment = strtolower(trim((string) $paymentStatus));

        if ($status === 'pending payment' || ($payment === 'unpaid' && in_array($status, ['', 'booked', 'pending', 'pending pick-up', 'pending pickup'], true))) {
            return 'AWAITING_FEZ_PAYMENT';
        }

        return match (true) {
            $status === '' => 'BOOKED',
            $status === 'delivered' => 'DELIVERED',
            str_contains($status, 'cancel') => 'CANCELLED',
            str_contains($status, 'return') => 'RETURNED',
            str_contains($status, 'fail') || str_contains($status, 'reject') || str_contains($status, 'not delivered') || str_contains($status, 'undelivered') => 'NEEDS_ATTENTION',
            str_contains($status, 'picked') => 'PICKED_UP',
            str_contains($status, 'dispatch') || str_contains($status, 'transit') || str_contains($status, 'out for delivery') => 'IN_TRANSIT',
            str_contains($status, 'drop') || str_contains($status, 'pick-up') || str_contains($status, 'pickup') || str_contains($status, 'pending') => 'PENDING_PICKUP',
            default => strtoupper(str_replace([' ', '-'], '_', trim((string) $providerStatus))),
        };
    }

    public function webhookSignatureValid(DeliveryAccount $account, string $orderNumber, string $status, string $timestamp, string $signature): bool
    {
        $secret = trim((string) $account->secretKey);
        if ($secret === '' || ! preg_match('/^[a-f0-9]{64}$/i', $signature) || ! ctype_digit($timestamp)
            || strlen($timestamp) > 11 || abs(now()->timestamp - (int) $timestamp) > 300) {
            return false;
        }

        $message = $orderNumber.$status.$timestamp;

        return hash_equals(hash_hmac('sha256', $message, $secret), strtolower($signature));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function request(DeliveryAccount $account, string $method, string $path, array $payload = [], bool $retry = true): array
    {
        $this->authenticate($account);
        $account->refresh();

        $request = Http::connectTimeout(5)->timeout(30)->acceptJson()->withHeaders([
            'Authorization' => 'Bearer '.$account->authToken,
            'secret-key' => (string) $account->secretKey,
        ]);

        $response = match (strtoupper($method)) {
            'GET' => $request->get($this->baseUrl($account).$path),
            default => $request->asJson()->post($this->baseUrl($account).$path, $payload),
        };

        if ($response->status() === 401 && $retry) {
            $this->authenticate($account, true);

            return $this->request($account, $method, $path, $payload, false);
        }

        if (! $response->successful()) {
            throw new RuntimeException($this->message($response->json(), 'Fez request failed ('.$response->status().').'), $response->status());
        }

        if (strtolower((string) ($response->json('status') ?? '')) === 'error') {
            throw new RuntimeException($this->message($response->json(), 'Fez rejected the request.'), 422);
        }

        return (array) $response->json();
    }

    /** Fez keeps test and live accounts apart, and rejects a mix-up with the same words as a wrong password. */
    private function loginHelp(DeliveryAccount $account, string $reason): string
    {
        [$chosen, $site, $other] = $account->environment === 'production'
            ? ['Production (live)', 'businessportal.fezdelivery.co', 'Sandbox']
            : ['Sandbox (test)', 'b2b-dev.fezdelivery.co', 'Production'];

        return 'Fez said "'.rtrim($reason, '.').'". Environment is set to '.$chosen.', which only accepts accounts opened at '.$site.'. If yours was opened on the other Fez site, change Environment to '.$other.'. Otherwise retype the Fez login and password.';
    }

    private function expiry(mixed $value): Carbon
    {
        if (is_numeric($value)) {
            return Carbon::createFromTimestamp((int) $value);
        }

        if (is_string($value) && $value !== '') {
            try {
                return Carbon::parse($value);
            } catch (\Throwable) {
                // Fall through to a conservative one-hour token cache.
            }
        }

        return now()->addHour();
    }

    /**
     * @param  array<string, mixed>|null  $body
     */
    private function message(?array $body, string $fallback): string
    {
        if (! $body) {
            return $fallback;
        }

        // A failed booking gives the useful reason per order, such as an empty wallet.
        $reasons = array_filter((array) ($body['orderNos'] ?? []), fn (mixed $reason): bool => is_string($reason) && $reason !== '');
        if ($reasons !== []) {
            return implode(' ', $reasons);
        }

        foreach (['message', 'error', 'description'] as $key) {
            if (! empty($body[$key]) && is_scalar($body[$key])) {
                return (string) $body[$key];
            }
        }

        if (! empty($body['errors']) && is_array($body['errors'])) {
            $first = collect($body['errors'])->flatten()->first();

            return $first ? (string) $first : $fallback;
        }

        return $fallback;
    }

    private function money(mixed $value): ?float
    {
        return is_numeric($value) ? round((float) $value, 2) : null;
    }
}
