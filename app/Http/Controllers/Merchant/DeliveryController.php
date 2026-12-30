<?php

namespace App\Http\Controllers\Merchant;

use App\Jobs\RefreshFezDelivery;
use App\Models\AuditLog;
use App\Models\Delivery;
use App\Models\DeliveryAccount;
use App\Models\Order;
use App\Models\WebhookEvent;
use App\Services\DeliveryBooking;
use App\Services\FezDelivery;
use App\Support\BranchAccess;
use App\Support\Permissions;
use App\Support\PhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DeliveryController extends MerchantController
{
    public function updateAccount(Request $request, FezDelivery $fez): RedirectResponse
    {
        abort_unless($this->canManageDeliverySettings(), 403);
        if ($fez->shared()) {
            return $this->updatePickup($request);
        }

        $data = $request->validate([
            'environment' => ['required', 'in:sandbox,production'],
            'fezUserId' => ['nullable', 'string', 'max:255'],
            'fezPassword' => ['nullable', 'string', 'max:255'],
            'fezSecretKey' => ['nullable', 'string', 'max:255'],
            'enabled' => ['nullable', 'boolean'],
            'autoBook' => ['nullable', 'boolean'],
            'pickupName' => ['nullable', 'string', 'max:255'],
            'pickupPhone' => ['nullable', 'string', 'max:50'],
            'pickupAddress' => ['nullable', 'string', 'max:1000'],
            'pickupState' => ['nullable', 'string', 'in:'.implode(',', FezDelivery::states())],
            'defaultWeightKg' => ['nullable', 'numeric', 'min:0.1', 'max:1000'],
            'packagingWeightKg' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        $account = DeliveryAccount::query()->firstOrNew(['tenantId' => $this->tenantId()]);
        $isNew = ! $account->exists;
        $userId = trim((string) ($data['fezUserId'] ?? '')) ?: $account->userId;
        $password = trim((string) ($data['fezPassword'] ?? '')) ?: $account->password;
        $secret = trim((string) ($data['fezSecretKey'] ?? '')) ?: $account->secretKey;

        if (($isNew || $request->boolean('enabled')) && (! $userId || ! $password)) {
            return back()->withErrors(['fezUserId' => 'Enter the Fez Business user ID and password from your own Fez account before enabling delivery.'])->withInput($request->except(['fezUserId', 'fezPassword', 'fezSecretKey']));
        }

        if ($request->boolean('enabled') && (blank($data['pickupAddress'] ?? null) || blank($data['pickupState'] ?? null))) {
            return back()->withErrors(['pickupAddress' => 'Enter the pickup address and pickup state before enabling Fez at checkout.'])->withInput($request->except(['fezUserId', 'fezPassword', 'fezSecretKey']));
        }

        $credentialsChanged = $isNew
            || $userId !== $account->userId
            || $password !== $account->password
            || $secret !== $account->secretKey
            || ($data['environment'] !== $account->environment)
            || filled($account->baseUrl);

        $account->forceFill([
            'provider' => 'FEZ',
            'environment' => $data['environment'],
            'baseUrl' => null,
            'userId' => $userId,
            'password' => $password,
            'secretKey' => $secret,
            'enabled' => $request->boolean('enabled'),
            'autoBook' => $request->boolean('autoBook'),
            'pickupName' => $data['pickupName'] ?? null,
            'pickupPhone' => $data['pickupPhone'] ?? null,
            'pickupAddress' => $data['pickupAddress'] ?? null,
            'pickupState' => $data['pickupState'] ?? null,
            'defaultWeightKg' => $data['defaultWeightKg'] ?? 1,
            'packagingWeightKg' => $data['packagingWeightKg'] ?? 0,
            'status' => $credentialsChanged ? 'NOT_CONNECTED' : $account->status,
            'authToken' => $credentialsChanged ? null : $account->authToken,
            'tokenExpiresAt' => $credentialsChanged ? null : $account->tokenExpiresAt,
            'lastError' => $credentialsChanged ? null : $account->lastError,
        ])->save();

        if ($account->status !== 'CONNECTED') {
            $wanted = $account->enabled;
            try {
                $fez->authenticate($account, true);
            } catch (\Throwable $e) {
                $account->forceFill(['enabled' => false])->save();

                return redirect()->route('settings', ['section' => 'delivery'])->withErrors(['fezUserId' => 'Your settings were saved, but Fez is not connected. '.$e->getMessage()]);
            }

            return redirect()->route('settings', ['section' => 'delivery'])->with('status', $wanted
                ? 'Fez is connected and switched on at checkout. Keep your Fez wallet funded, because SalesDock does not collect delivery top-ups.'
                : 'Fez is connected. Tick "Enable Fez delivery at checkout" and save when you want customers to use it.');
        }

        return redirect()->route('settings', ['section' => 'delivery'])->with('status', 'Fez delivery settings saved. Funding stays in Fez — SalesDock does not collect delivery top-ups.');
    }

    /** Shops on SalesDock's account set where to collect from. A login saved earlier stays for deliveries it already booked. */
    private function updatePickup(Request $request): RedirectResponse
    {
        $enabled = $request->boolean('enabled');
        $needed = $enabled ? 'required' : 'nullable';
        $data = $request->validate([
            'pickupName' => [$needed, 'string', 'max:255'],
            'pickupPhone' => [$needed, 'string', 'max:50', function (string $attribute, mixed $value, \Closure $fail) use ($enabled): void {
                if ($enabled && ! PhoneNumber::e164((string) $value)) {
                    $fail('Enter a phone number the rider can call, such as 0803 123 4567.');
                }
            }],
            'pickupAddress' => [$needed, 'string', 'max:1000'],
            'pickupState' => [$needed, 'string', 'in:'.implode(',', FezDelivery::states())],
            'packagingWeightKg' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ], [
            'required' => 'The rider needs a pickup name, phone, address and state before you can offer delivery.',
        ]);

        $account = DeliveryAccount::query()->firstOrNew(['tenantId' => $this->tenantId()]);
        $account->forceFill([
            'provider' => 'FEZ',
            'enabled' => $enabled,
            'autoBook' => $request->boolean('autoBook'),
            'pickupName' => $data['pickupName'] ?? null,
            'pickupPhone' => $data['pickupPhone'] ?? null,
            'pickupAddress' => $data['pickupAddress'] ?? null,
            'pickupState' => $data['pickupState'] ?? null,
            'packagingWeightKg' => $data['packagingWeightKg'] ?? 0,
        ])->save();

        return redirect()->route('settings', ['section' => 'delivery'])->with('status', $enabled
            ? 'Saved. Customers can choose doorstep delivery for products that have a weight.'
            : 'Saved. Doorstep delivery is off for your shop.');
    }

    public function testAccount(FezDelivery $fez): RedirectResponse
    {
        abort_unless($this->canManageDeliverySettings(), 403);
        $account = DeliveryAccount::query()->where('tenantId', $this->tenantId())->first();

        if (! $account) {
            return back()->withErrors(['fezUserId' => 'Save your Fez Business credentials first.']);
        }

        try {
            $fez->authenticate($account, true);
        } catch (\Throwable $e) {
            return back()->withErrors(['fezUserId' => $e->getMessage()]);
        }

        return back()->with('status', 'Fez connection successful'.($account->orgName ? ' for '.$account->orgName : '').'.');
    }

    public function book(Order $order, DeliveryBooking $booking): RedirectResponse
    {
        $delivery = $this->deliveryForOrder($order);
        if ($order->status !== 'COMPLETED') {
            return back()->withErrors(['delivery' => 'Book Fez only after this order has been paid/completed.']);
        }

        try {
            $booking->book($delivery);
        } catch (\RuntimeException $exception) {
            return back()->withErrors(['delivery' => $exception->getMessage()]);
        }
        if ($delivery->paidBySalesDock()) {
            return back()->with('status', 'Delivery updated.');
        }

        return back()->with('status', $delivery->refresh()->status === 'AWAITING_FEZ_PAYMENT'
            ? 'Fez created the delivery but is waiting for wallet payment. Top up in Fez, then refresh this order.'
            : 'Fez delivery updated.');
    }

    public function refresh(Delivery $delivery, DeliveryBooking $booking): RedirectResponse
    {
        $this->guardDelivery($delivery);
        $booking->refresh($delivery);

        return back()->with('status', 'Delivery status refreshed.');
    }

    public function cancel(Request $request, Delivery $delivery, DeliveryBooking $booking): RedirectResponse
    {
        $this->guardDelivery($delivery);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        try {
            $booking->cancel($delivery, (string) ($data['reason'] ?? 'Cancelled from SalesDock'));
        } catch (\Throwable $e) {
            return back()->withErrors(['delivery' => $e->getMessage()]);
        }

        return back()->with('status', $delivery->paidBySalesDock()
            ? 'Delivery cancelled. Refund the customer if they no longer want the order.'
            : 'Fez delivery cancelled. Any eligible refund goes back to the merchant Fez wallet.');
    }

    public function registerWebhook(FezDelivery $fez): RedirectResponse
    {
        abort_unless($this->canManageDeliverySettings(), 403);
        $account = DeliveryAccount::query()->where('tenantId', $this->tenantId())->firstOrFail();
        $url = route('delivery.webhook.account', ['accountId' => $account->id]);
        try {
            $fez->registerWebhook($account, $url);
        } catch (\Throwable $exception) {
            report($exception);

            return back()->withErrors(['delivery' => 'Could not register the webhook. Confirm the saved Fez credentials and public HTTPS address, then retry.']);
        }
        AuditLog::query()->create([
            'tenantId' => $account->tenantId, 'userId' => $this->user()->id,
            'action' => 'FEZ_WEBHOOK_REGISTERED',
            'details' => ['accountId' => $account->id, 'environment' => $account->environment, 'url' => $url],
            'timestamp' => now(),
        ]);

        return back()->with('status', 'Fez webhook registered for this business.');
    }

    public function webhook(Request $request, FezDelivery $fez, DeliveryBooking $booking, ?string $accountId = null): JsonResponse
    {
        $payload = $request->validate([
            'orderNumber' => ['required_without:orderNo', 'string', 'max:255'],
            'orderNo' => ['required_without:orderNumber', 'string', 'max:255'],
            'status' => ['required_without:orderStatus', 'string', 'max:100'],
            'orderStatus' => ['required_without:status', 'string', 'max:100'],
        ]);
        $orderNumber = $payload['orderNumber'] ?? $payload['orderNo'];
        $status = $payload['status'] ?? $payload['orderStatus'];
        $matches = Delivery::query()->where('provider', 'FEZ')->where('providerOrderNo', $orderNumber)
            ->when($accountId !== null, fn ($query) => $accountId === DeliveryAccount::PLATFORM_ID
                ? $query->where('billedTo', 'PLATFORM')
                : $query->where('deliveryAccountId', $accountId)->where('billedTo', 'SHOP'))
            ->limit(2)->get();
        if ($matches->count() !== 1) {
            return response()->json(['ok' => false, 'message' => 'Delivery could not be matched to one Fez account.'], 404);
        }
        $delivery = $matches->first();
        $account = match (true) {
            $delivery->paidBySalesDock() => DeliveryAccount::platform(),
            $delivery->deliveryAccountId !== null => DeliveryAccount::query()->whereKey($delivery->deliveryAccountId)->first(),
            default => DeliveryAccount::query()->where('tenantId', $delivery->tenantId)->first(),
        };
        $timestamp = (string) $request->header('X-Timestamp', '');
        if (! $account || $account->tenantId !== ($delivery->paidBySalesDock() ? null : $delivery->tenantId) || ! $fez->webhookSignatureValid(
            $account, $orderNumber, $status, $timestamp, (string) $request->header('X-Signature', '')
        )) {
            return response()->json(['ok' => false, 'message' => 'Invalid or expired Fez webhook signature.'], 401);
        }

        return DB::transaction(function () use ($delivery, $booking, $payload, $orderNumber, $status, $timestamp): JsonResponse {
            $delivery = Delivery::query()->lockForUpdate()->findOrFail($delivery->id);
            $event = WebhookEvent::query()->firstOrCreate(
                ['reference' => 'FEZ:'.$delivery->id.':'.hash('sha256', $orderNumber."\n".$status."\n".$timestamp)],
                ['gateway' => 'FEZ', 'eventType' => $status, 'payload' => $payload, 'createdAt' => now()]
            );
            if ($event->processed) {
                RefreshFezDelivery::dispatch($delivery->id)->afterCommit();

                return response()->json(['ok' => true, 'duplicate' => true]);
            }
            $booking->applyWebhook($delivery, $status, $payload);
            $event->forceFill(['processed' => true, 'processedAt' => now(), 'error' => null])->save();
            RefreshFezDelivery::dispatch($delivery->id)->afterCommit();

            return response()->json(['ok' => true]);
        });
    }

    private function deliveryForOrder(Order $order): Delivery
    {
        abort_unless($order->tenantId === $this->tenantId(), 404);
        abort_unless(BranchAccess::seesOrder($this->user(), $order), 404);
        $delivery = Delivery::query()->where('orderId', $order->id)->where('tenantId', $this->tenantId())->first();
        abort_unless($delivery, 404);

        return $delivery;
    }

    private function guardDelivery(Delivery $delivery): void
    {
        abort_unless($delivery->tenantId === $this->tenantId(), 404);
        abort_unless(BranchAccess::seesOrder($this->user(), Order::query()->findOrFail($delivery->orderId)), 404);
    }

    private function canManageDeliverySettings(): bool
    {
        $user = $this->user()->loadMissing('role');
        if ($user->isSuperAdmin || $user->role?->name === 'Owner') {
            return true;
        }
        if ($user->role?->name === 'Staff Admin') {
            return false;
        }

        $role = $user->role?->role ?? 'CASHIER';
        if (! in_array($role, ['MANAGER', 'ADMIN', 'SUPER_ADMIN'], true)) {
            return false;
        }

        return ! empty(Permissions::normalize($user->role?->permissions ?? [])['canManageSettings']);
    }
}
