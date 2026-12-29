<?php

namespace Tests\Feature;

use App\Http\Middleware\ShareWorkspace;
use App\Jobs\RefreshFezDelivery;
use App\Models\Delivery;
use App\Models\DeliveryAccount;
use App\Models\Notification;
use App\Models\Order;
use App\Models\Refund;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\DeliveryBooking;
use App\Services\FezDelivery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class FezDeliveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $paths = array_values(array_filter(glob(database_path('migrations/*.php')), fn (string $path): bool => ! str_contains($path, 'create_branch_stocks_table')));
        $this->artisan('migrate', ['--path' => $paths, '--realpath' => true, '--no-interaction' => true])->assertExitCode(0);
    }

    public function test_signed_webhook_is_processed_once_without_changing_customer_payment(): void
    {
        Queue::fake([RefreshFezDelivery::class]);
        $this->freezeTime();
        [$user, $account, $delivery] = $this->shop();
        $delivery->update(['paymentStatus' => 'unpaid']);
        $headers = $this->headers($account, $delivery, 'Delivered');
        $url = route('delivery.webhook.account', ['accountId' => $account->id]);
        $payload = ['orderNumber' => $delivery->providerOrderNo, 'status' => 'Delivered', 'paymentStatus' => 'paid'];

        $this->postJson($url, $payload, $headers)->assertOk()->assertJsonPath('ok', true);
        $this->postJson($url, $payload, $headers)->assertOk()->assertJsonPath('duplicate', true);

        $this->assertSame('DELIVERED', $delivery->fresh()->status);
        $this->assertSame('unpaid', $delivery->fresh()->paymentStatus);
        $this->assertSame('COMPLETED', $delivery->order->fresh()->status);
        $this->assertDatabaseCount('webhook_events', 1);
        $this->assertDatabaseCount('delivery_events', 1);
        Queue::assertPushed(RefreshFezDelivery::class, fn ($job): bool => $job->deliveryId === $delivery->id);
        Queue::assertPushed(RefreshFezDelivery::class, 1);
        $this->assertDatabaseCount('sales_ledger', 0);
    }

    #[TestWith(['unsigned'])]
    #[TestWith(['wrong-secret'])]
    #[TestWith(['expired'])]
    #[TestWith(['future'])]
    public function test_untrusted_callbacks_do_not_write_events_or_change_delivery(string $type): void
    {
        Queue::fake([RefreshFezDelivery::class]);
        $this->freezeTime();
        [, $account, $delivery] = $this->shop();
        $timestamp = (string) (now()->timestamp + match ($type) {
            'expired' => -301, 'future' => 301, default => 0
        });
        $message = $delivery->providerOrderNo.'Delivered'.$timestamp;
        $signature = $type === 'unsigned' ? hash('sha256', $message) : hash_hmac('sha256', $message, $type === 'wrong-secret' ? 'wrong' : $account->secretKey);

        $this->postJson(route('delivery.webhook.account', ['accountId' => $account->id]), ['orderNumber' => $delivery->providerOrderNo, 'status' => 'Delivered'], ['X-Timestamp' => $timestamp, 'X-Signature' => $signature])->assertUnauthorized();

        $this->assertSame('BOOKED', $delivery->fresh()->status);
        $this->assertDatabaseCount('webhook_events', 0);
        Queue::assertNotPushed(RefreshFezDelivery::class);
    }

    public function test_delayed_status_cannot_move_delivered_shipment_backwards(): void
    {
        Queue::fake([RefreshFezDelivery::class]);
        [, $account, $delivery] = $this->shop();
        $delivery->update(['status' => 'DELIVERED', 'providerStatus' => 'Delivered', 'deliveredAt' => now()]);

        $this->postJson(route('delivery.webhook.account', ['accountId' => $account->id]), ['orderNumber' => $delivery->providerOrderNo, 'status' => 'Picked-Up'], $this->headers($account, $delivery, 'Picked-Up'))->assertOk();

        $this->assertSame('DELIVERED', $delivery->fresh()->status);
        $this->assertSame('Delivered', $delivery->fresh()->providerStatus);
        Queue::assertPushed(RefreshFezDelivery::class);
    }

    public function test_account_scoped_callback_resolves_order_number_collision_safely(): void
    {
        Queue::fake([RefreshFezDelivery::class]);
        [, $account, $delivery] = $this->shop();
        [, , $other] = $this->shop();
        $other->update(['providerOrderNo' => $delivery->providerOrderNo]);
        $payload = ['orderNumber' => $delivery->providerOrderNo, 'status' => 'Delivered'];
        $headers = $this->headers($account, $delivery, 'Delivered');

        $this->postJson(route('delivery.webhook'), $payload, $headers)->assertNotFound();
        $this->postJson(route('delivery.webhook.account', ['accountId' => $account->id]), $payload, $headers)->assertOk();

        $this->assertSame('DELIVERED', $delivery->fresh()->status);
        $this->assertSame('BOOKED', $other->fresh()->status);
        Queue::assertPushed(RefreshFezDelivery::class, fn ($job): bool => $job->deliveryId === $delivery->id);
    }

    public function test_malformed_webhook_is_rejected_before_event_storage(): void
    {
        $this->postJson(route('delivery.webhook'), ['orderNumber' => ['invalid'], 'status' => 'Delivered'])->assertUnprocessable();
        $this->assertDatabaseCount('webhook_events', 0);
    }

    public function test_account_registers_its_own_https_callback(): void
    {
        [$user, $account] = $this->shop();
        URL::forceRootUrl('https://salesdock.example.test');
        URL::forceScheme('https');
        $url = route('delivery.webhook.account', ['accountId' => $account->id]);
        Http::preventStrayRequests();
        Http::fake(['https://apisandbox.fezdelivery.co/v1/webhooks/store' => Http::response(['status' => 'Success', 'data' => ['webhook' => $url]])]);

        $this->withoutMiddleware(ShareWorkspace::class)->actingAs($user)->post(route('settings.delivery.webhook'))->assertRedirect()->assertSessionHasNoErrors();

        Http::assertSent(fn ($request): bool => $request['webhook'] === $url && $request->hasHeader('secret-key', $account->secretKey) && $request->hasHeader('Authorization', 'Bearer sandbox-token'));
        $this->assertDatabaseHas('audit_logs', ['tenantId' => $account->tenantId, 'action' => 'FEZ_WEBHOOK_REGISTERED']);
    }

    public function test_inactive_registration_is_not_reported_as_connected(): void
    {
        [$user, $account] = $this->shop();
        URL::forceRootUrl('https://salesdock.example.test');
        URL::forceScheme('https');
        $url = route('delivery.webhook.account', ['accountId' => $account->id]);
        Http::preventStrayRequests();
        Http::fake(['https://apisandbox.fezdelivery.co/v1/webhooks/store' => Http::response(['status' => 'Success', 'data' => [
            'webhook' => $url, 'webhooks' => [['url' => $url, 'is_active' => 0]],
        ]])]);

        $this->withoutMiddleware(ShareWorkspace::class)->actingAs($user)->post(route('settings.delivery.webhook'))->assertSessionHasErrors('delivery');

        $this->assertDatabaseCount('audit_logs', 0);
        Http::assertSentCount(1);
    }

    public function test_webhook_registration_rejects_http_callback_without_sending_credentials(): void
    {
        [$user] = $this->shop();
        URL::forceRootUrl('http://salesdock.example.test');
        URL::forceScheme('http');
        Http::preventStrayRequests();

        $this->withoutMiddleware(ShareWorkspace::class)->actingAs($user)->post(route('settings.delivery.webhook'))->assertSessionHasErrors('delivery');

        Http::assertNothingSent();
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_cashier_cannot_register_business_webhook(): void
    {
        [$user] = $this->shop();
        $role = Role::query()->create(['tenantId' => $user->tenantId, 'name' => 'Cashier', 'role' => 'CASHIER', 'permissions' => []]);
        $user->update(['roleId' => $role->id]);
        Http::preventStrayRequests();

        $this->withoutMiddleware(ShareWorkspace::class)->actingAs($user)->post(route('settings.delivery.webhook'))->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_refresh_reads_documented_order_details_and_nested_tracking_proof(): void
    {
        [, , $delivery] = $this->shop();
        Http::preventStrayRequests();
        Http::fake([
            'https://apisandbox.fezdelivery.co/v1/orders/*' => Http::response(['status' => 'Success', 'orderDetails' => [['orderNo' => $delivery->providerOrderNo, 'orderStatus' => 'Delivered', 'paymentStatus' => 'paid', 'cost' => '3398.36']]]),
            'https://apisandbox.fezdelivery.co/v1/order/track/*' => Http::response(['order' => ['orderNo' => $delivery->providerOrderNo, 'proofOfDelivery' => 'proof-reference'], 'history' => [['orderStatus' => 'Delivered']]]),
        ]);

        app(DeliveryBooking::class)->refresh($delivery);

        $this->assertSame('DELIVERED', $delivery->fresh()->status);
        $this->assertSame('3398.36', $delivery->fresh()->actualFee);
        $this->assertSame('paid', $delivery->fresh()->paymentStatus);
        $this->assertSame('proof-reference', $delivery->fresh()->proofOfDelivery);
        $this->assertCount(1, $delivery->fresh()->trackingHistory);
        Http::assertSentCount(2);
    }

    public function test_refresh_does_not_apply_details_for_another_order(): void
    {
        [, , $delivery] = $this->shop();
        Http::preventStrayRequests();
        Http::fake(['https://apisandbox.fezdelivery.co/v1/orders/*' => Http::response(['orderDetails' => [['orderNo' => 'ANOTHER', 'orderStatus' => 'Delivered']]])]);

        app(DeliveryBooking::class)->refresh($delivery);

        $this->assertSame('BOOKED', $delivery->fresh()->status);
        $this->assertNotNull($delivery->fresh()->lastError);
        Http::assertSentCount(1);
    }

    public function test_timed_out_booking_is_recovered_by_reference_without_creating_twice(): void
    {
        [, , $delivery] = $this->shop();
        $delivery->update(['providerOrderNo' => null, 'status' => 'NOT_BOOKED']);
        Http::preventStrayRequests();
        Http::fake([
            'https://apisandbox.fezdelivery.co/v1/order' => Http::failedConnection(),
            'https://apisandbox.fezdelivery.co/v1/orders/search/*' => Http::response(['data' => ['orderNumber' => 'FEZ-RECOVERED', 'waybillNumber' => $delivery->reference]]),
            'https://apisandbox.fezdelivery.co/v1/orders/FEZ-RECOVERED' => Http::response(['orderDetails' => [['orderNo' => 'FEZ-RECOVERED', 'orderStatus' => 'Pending Pick-Up', 'paymentStatus' => 'paid']]]),
            'https://apisandbox.fezdelivery.co/v1/order/track/*' => Http::response(['history' => []]),
        ]);

        app(DeliveryBooking::class)->book($delivery);
        $this->assertSame('BOOKING_UNCERTAIN', $delivery->fresh()->status);
        app(DeliveryBooking::class)->book($delivery);

        $this->assertSame('FEZ-RECOVERED', $delivery->fresh()->providerOrderNo);
        $this->assertSame('PENDING_PICKUP', $delivery->fresh()->status);
        $this->assertCount(1, Http::recorded(fn ($request): bool => $request->method() === 'POST' && $request->url() === 'https://apisandbox.fezdelivery.co/v1/order'));
        Http::assertSentCount(4);
    }

    public function test_unconfirmed_reference_lookup_never_recreates_uncertain_booking(): void
    {
        [, , $delivery] = $this->shop();
        $delivery->update(['providerOrderNo' => null, 'status' => 'BOOKING_UNCERTAIN']);
        Http::preventStrayRequests();
        Http::fake(['https://apisandbox.fezdelivery.co/v1/orders/search/*' => Http::response(['data' => []])]);

        app(DeliveryBooking::class)->book($delivery);

        $this->assertSame('BOOKING_UNCERTAIN', $delivery->fresh()->status);
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request): bool => $request->method() === 'POST');
    }

    public function test_not_delivered_does_not_normalize_to_delivered(): void
    {
        $this->assertSame('NEEDS_ATTENTION', app(FezDelivery::class)->normalizeStatus('Not Delivered'));
        $this->assertSame('NEEDS_ATTENTION', app(FezDelivery::class)->normalizeStatus('Failed Pick-Up', 'paid'));
        $this->assertSame('NEEDS_ATTENTION', app(FezDelivery::class)->normalizeStatus('Rejected At Drop-off', 'paid'));
        $this->assertSame('PENDING_PICKUP', app(FezDelivery::class)->normalizeStatus('Dropped-off', 'paid'));
        $this->assertSame('IN_TRANSIT', app(FezDelivery::class)->normalizeStatus('Dispatched', 'unpaid'));
    }

    public function test_successful_booking_is_claimed_before_request_and_not_created_twice(): void
    {
        [, , $delivery] = $this->shop();
        $delivery->update(['providerOrderNo' => null, 'status' => 'NOT_BOOKED']);
        Http::preventStrayRequests();
        Http::fake([
            'https://apisandbox.fezdelivery.co/v1/order' => function ($request) use ($delivery) {
                $this->assertSame(0, DB::transactionLevel());
                $this->assertSame('BOOKING_UNCERTAIN', $delivery->fresh()->status);
                $this->assertSame($delivery->reference, $request[0]['uniqueID']);

                return Http::response(['orderNos' => [$delivery->reference => 'FEZ-BOOKED']]);
            },
            'https://apisandbox.fezdelivery.co/v1/orders/FEZ-BOOKED' => Http::response(['orderDetails' => [['orderNo' => 'FEZ-BOOKED', 'orderStatus' => 'Pending Payment', 'paymentStatus' => 'unpaid']]]),
            'https://apisandbox.fezdelivery.co/v1/order/track/*' => Http::response(['history' => []]),
        ]);

        app(DeliveryBooking::class)->book($delivery);
        app(DeliveryBooking::class)->book($delivery);

        $this->assertSame('AWAITING_FEZ_PAYMENT', $delivery->fresh()->status);
        $this->assertSame('FEZ-BOOKED', $delivery->fresh()->providerOrderNo);
        Http::assertSentCount(5);
        $this->assertCount(1, Http::recorded(fn ($request): bool => $request->method() === 'POST'));
    }

    public function test_refresh_recovers_uncertain_booking_without_creating_a_new_order(): void
    {
        [, , $delivery] = $this->shop();
        $delivery->update(['providerOrderNo' => null, 'status' => 'BOOKING_UNCERTAIN']);
        Http::preventStrayRequests();
        Http::fake(['https://apisandbox.fezdelivery.co/v1/orders/search/*' => Http::response(['data' => []])]);

        app(DeliveryBooking::class)->refresh($delivery);

        $this->assertSame('BOOKING_UNCERTAIN', $delivery->fresh()->status);
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request): bool => $request->method() === 'POST');
    }

    public function test_pending_customer_payment_prevents_delivery_booking(): void
    {
        [, , $delivery] = $this->shop();
        $delivery->order->update(['status' => 'PENDING']);
        $delivery->update(['providerOrderNo' => null, 'status' => 'NOT_BOOKED']);
        Http::preventStrayRequests();
        try {
            app(DeliveryBooking::class)->book($delivery);
            $this->fail('Unpaid sale was allowed to book delivery.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Confirm customer payment before booking delivery.', $exception->getMessage());
        }
        $this->assertSame('NOT_BOOKED', $delivery->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_late_refresh_cannot_undo_a_delivered_webhook(): void
    {
        [, , $delivery] = $this->shop();
        $delivery->update(['status' => 'DELIVERED', 'providerStatus' => 'Delivered', 'deliveredAt' => now()]);
        Http::preventStrayRequests();
        Http::fake([
            'https://apisandbox.fezdelivery.co/v1/orders/*' => Http::response(['orderDetails' => [['orderNo' => $delivery->providerOrderNo, 'orderStatus' => 'Picked-Up', 'paymentStatus' => 'paid']]]),
            'https://apisandbox.fezdelivery.co/v1/order/track/*' => Http::response(['history' => []]),
        ]);

        app(DeliveryBooking::class)->refresh($delivery);

        $this->assertSame('DELIVERED', $delivery->fresh()->status);
        $this->assertSame('Delivered', $delivery->fresh()->providerStatus);
        Http::assertSentCount(2);
    }

    public function test_uncertain_booking_cannot_be_cancelled_without_a_provider_reference(): void
    {
        [, , $delivery] = $this->shop();
        $delivery->update(['providerOrderNo' => null, 'status' => 'BOOKING_UNCERTAIN']);
        Http::preventStrayRequests();
        try {
            app(DeliveryBooking::class)->cancel($delivery, 'Cancelled');
            $this->fail('Unknown Fez booking was cancelled locally.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Confirm the existing Fez booking', $exception->getMessage());
        }
        $this->assertSame('BOOKING_UNCERTAIN', $delivery->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_validation_does_not_flash_fez_credentials_into_session(): void
    {
        [$user] = $this->shop();

        $this->withoutMiddleware(ShareWorkspace::class)->actingAs($user)
            ->post(route('settings.delivery'), ['environment' => 'invalid', 'fezUserId' => 'private-user', 'fezPassword' => 'private-password', 'fezSecretKey' => 'private-key'])
            ->assertSessionHasErrors('environment')->assertSessionMissing('_old_input.fezUserId')
            ->assertSessionMissing('_old_input.fezPassword')->assertSessionMissing('_old_input.fezSecretKey');
    }

    public function test_delivery_setup_does_not_reset_an_existing_booking(): void
    {
        [, $account, $delivery] = $this->shop();

        $same = app(DeliveryBooking::class)->createForOrder($delivery->order, $account, [], [], 999, 2);

        $this->assertSame($delivery->id, $same->id);
        $this->assertSame($delivery->providerOrderNo, $same->providerOrderNo);
        $this->assertSame('BOOKED', $same->status);
        $this->assertArrayNotHasKey('secretKey', $account->toArray());
    }

    public function test_background_refresh_updates_details_after_minimal_delivered_callback(): void
    {
        [, , $delivery] = $this->shop();
        $delivery->update(['status' => 'DELIVERED', 'paymentStatus' => 'unpaid', 'lastError' => 'Waiting for Fez wallet']);
        Http::preventStrayRequests();
        Http::fake([
            'https://apisandbox.fezdelivery.co/v1/orders/*' => Http::response(['orderDetails' => [['orderNo' => $delivery->providerOrderNo, 'orderStatus' => 'Delivered', 'paymentStatus' => 'paid']]]),
            'https://apisandbox.fezdelivery.co/v1/order/track/*' => Http::response(['order' => ['orderNo' => $delivery->providerOrderNo, 'proofOfDelivery' => 'signed-proof']]),
        ]);

        (new RefreshFezDelivery($delivery->id))->handle(app(DeliveryBooking::class));

        $this->assertSame('paid', $delivery->fresh()->paymentStatus);
        $this->assertNull($delivery->fresh()->lastError);
        $this->assertSame('signed-proof', $delivery->fresh()->proofOfDelivery);
        Http::assertSentCount(2);
    }

    public function test_booking_sends_state_weight_and_reference_the_way_fez_documents_them(): void
    {
        [, , $delivery] = $this->shop();
        $delivery->update([
            'providerOrderNo' => null, 'status' => 'NOT_BOOKED', 'weightKg' => 2.1,
            'recipient' => ['name' => 'Ada', 'phone' => '08000000000', 'address' => '1 Test Road', 'state' => 'FCT - Abuja'],
            'pickup' => ['name' => 'Shop', 'phone' => '08000000001', 'address' => '2 Test Road', 'state' => 'FCT - Abuja'],
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://apisandbox.fezdelivery.co/v1/order' => Http::response(['orderNos' => [$delivery->reference => 'FEZ-ABUJA']]),
            'https://apisandbox.fezdelivery.co/v1/orders/*' => Http::response(['orderDetails' => [['orderNo' => 'FEZ-ABUJA', 'orderStatus' => 'Pending Pick-Up', 'paymentStatus' => 'paid']]]),
            'https://apisandbox.fezdelivery.co/v1/order/track/*' => Http::response(['history' => []]),
        ]);

        app(DeliveryBooking::class)->book($delivery);

        Http::assertSent(fn ($request): bool => $request->url() === 'https://apisandbox.fezdelivery.co/v1/order'
            && $request[0]['recipientState'] === 'FCT' && $request[0]['pickUpState'] === 'FCT'
            && $request[0]['weight'] === 3 && $request[0]['waybillNumber'] === $delivery->reference);
    }

    public function test_reported_problem_alerts_shop_once_and_clears_when_fez_tries_again(): void
    {
        Queue::fake([RefreshFezDelivery::class]);
        $this->freezeTime();
        [, $account, $delivery] = $this->shop();
        $delivery->update(['status' => 'IN_TRANSIT']);
        $url = route('delivery.webhook.account', ['accountId' => $account->id]);

        $this->postJson($url, ['orderNumber' => $delivery->providerOrderNo, 'status' => 'Not Delivered'], $this->headers($account, $delivery, 'Not Delivered'))->assertOk();
        $this->assertSame('NEEDS_ATTENTION', $delivery->fresh()->status);

        Http::preventStrayRequests();
        Http::fake([
            'https://apisandbox.fezdelivery.co/v1/orders/*' => Http::response(['orderDetails' => [['orderNo' => $delivery->providerOrderNo, 'orderStatus' => 'Not Delivered', 'paymentStatus' => 'paid']]]),
            'https://apisandbox.fezdelivery.co/v1/order/track/*' => Http::response(['history' => []]),
        ]);
        $this->travel(2)->hours();
        app(DeliveryBooking::class)->refresh($delivery->fresh());
        $this->assertSame(1, Notification::query()->where('tenantId', $delivery->tenantId)->where('title', 'Fez delivery needs attention')->count());

        $this->postJson($url, ['orderNumber' => $delivery->providerOrderNo, 'status' => 'Dispatched'], $this->headers($account, $delivery, 'Dispatched'))->assertOk();
        $this->assertSame('IN_TRANSIT', $delivery->fresh()->status);
    }

    public function test_late_problem_report_cannot_undo_a_completed_delivery(): void
    {
        Queue::fake([RefreshFezDelivery::class]);
        [, $account, $delivery] = $this->shop();
        $delivery->update(['status' => 'DELIVERED']);

        $this->postJson(route('delivery.webhook.account', ['accountId' => $account->id]), ['orderNumber' => $delivery->providerOrderNo, 'status' => 'Not Delivered'], $this->headers($account, $delivery, 'Not Delivered'))->assertOk();

        $this->assertSame('DELIVERED', $delivery->fresh()->status);
        $this->assertSame(0, Notification::query()->where('tenantId', $delivery->tenantId)->count());
    }

    public function test_checkout_offers_fez_only_after_a_tested_connection_and_pickup_address(): void
    {
        [, $account] = $this->shop();
        $fez = app(FezDelivery::class);

        $this->assertNull($fez->accountFor($account->tenantId));
        $account->update(['pickupAddress' => '2 Test Road', 'pickupState' => 'Lagos']);
        $this->assertNull($fez->accountFor($account->tenantId));
        $account->update(['status' => 'CONNECTED']);
        $this->assertSame($account->id, $fez->accountFor($account->tenantId)?->id);
        $account->update(['pickupState' => null]);
        $this->assertNull($fez->accountFor($account->tenantId));
    }

    public function test_enabling_without_a_pickup_address_is_refused(): void
    {
        [$user, $account] = $this->shop();
        $account->update(['enabled' => false]);
        Http::preventStrayRequests();

        $this->withoutMiddleware(ShareWorkspace::class)->actingAs($user)->post(route('settings.delivery'), ['environment' => 'sandbox', 'enabled' => 1])->assertSessionHasErrors('pickupAddress');

        $this->assertFalse($account->fresh()->enabled);
        Http::assertNothingSent();
    }

    public function test_saved_login_is_shown_masked(): void
    {
        $this->assertSame('ow•••@example.test', (new DeliveryAccount(['userId' => 'owner@example.test']))->maskedUserId());
    }

    #[TestWith([200, true, 'CONNECTED'])]
    #[TestWith([401, false, 'ERROR'])]
    public function test_enabling_tests_the_connection_first(int $response, bool $enabled, string $status): void
    {
        [$user, $account] = $this->shop();
        $account->update(['enabled' => false]);
        Http::preventStrayRequests();
        Http::fake(['https://apisandbox.fezdelivery.co/v1/user/authenticate' => Http::response($response === 200
            ? ['authDetails' => ['authToken' => 'new-token'], 'orgDetails' => ['secret-key' => 'new-secret']]
            : ['status' => 'Error', 'description' => 'Invalid login'], $response)]);

        $result = $this->withoutMiddleware(ShareWorkspace::class)->actingAs($user)->post(route('settings.delivery'), [
            'environment' => 'sandbox', 'enabled' => 1, 'pickupAddress' => '2 Test Road', 'pickupState' => 'Lagos',
        ]);

        $enabled ? $result->assertSessionHasNoErrors() : $result->assertSessionHasErrors('fezUserId');
        $this->assertSame($enabled, $account->fresh()->enabled);
        $this->assertSame($status, $account->fresh()->status);
        $this->assertSame('2 Test Road', $account->fresh()->pickupAddress);
    }

    public function test_fez_outage_does_not_disconnect_a_working_account(): void
    {
        [, $account] = $this->shop();
        $account->update(['status' => 'CONNECTED']);
        Http::preventStrayRequests();
        Http::fake(['https://apisandbox.fezdelivery.co/v1/user/authenticate' => Http::response([], 503)]);

        try {
            app(FezDelivery::class)->authenticate($account, true);
            $this->fail('The outage was not reported.');
        } catch (\RuntimeException) {
            $this->assertSame('CONNECTED', $account->fresh()->status);
        }
    }

    public function test_approving_a_refund_reminds_staff_about_an_active_delivery(): void
    {
        [$user, , $delivery] = $this->shop();
        $refund = Refund::query()->create(['tenantId' => $delivery->tenantId, 'orderId' => $delivery->orderId, 'amount' => 500, 'reason' => 'Changed mind', 'status' => 'PENDING']);

        $this->withoutMiddleware(ShareWorkspace::class)->actingAs($user)->post(route('refunds.approve', $refund))
            ->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'Its Fez delivery is still active'));

        $this->assertSame('BOOKED', $delivery->fresh()->status);
        $this->assertNull($delivery->fill(['status' => 'DELIVERED'])->refundReminder());
    }

    public function test_saved_webhook_address_is_never_used_as_the_fez_api_address(): void
    {
        [$user, $account] = $this->shop();
        $account->update(['baseUrl' => 'https://test.salesdock.ng/delivery/webhook/fez', 'enabled' => false, 'status' => 'ERROR']);
        Http::preventStrayRequests();
        Http::fake(['https://apisandbox.fezdelivery.co/v1/user/authenticate' => Http::response(['authDetails' => ['authToken' => 'new-token'], 'orgDetails' => ['secret-key' => 'new-secret']])]);

        $this->withoutMiddleware(ShareWorkspace::class)->actingAs($user)->post(route('settings.delivery'), [
            'environment' => 'sandbox', 'baseUrl' => 'https://test.salesdock.ng/delivery/webhook/fez',
        ])->assertSessionHasNoErrors()->assertSessionHas('status', fn (string $status): bool => str_starts_with($status, 'Fez is connected.'));

        $this->assertNull($account->fresh()->baseUrl);
        $this->assertSame('CONNECTED', $account->fresh()->status);
        $this->assertFalse($account->fresh()->enabled);
        Http::assertSentCount(1);
    }

    public function test_live_account_logs_in_at_the_live_fez_address(): void
    {
        [, $account] = $this->shop();
        $account->update(['environment' => 'production']);
        Http::preventStrayRequests();
        Http::fake(['https://api.fezdelivery.co/v1/user/authenticate' => Http::response(['authDetails' => ['authToken' => 'live-token']])]);

        app(FezDelivery::class)->authenticate($account, true);

        $this->assertSame('live-token', $account->fresh()->authToken);
    }

    public function test_rejected_login_explains_that_test_and_live_accounts_differ(): void
    {
        [, $account] = $this->shop();
        Http::preventStrayRequests();
        Http::fake(['https://apisandbox.fezdelivery.co/v1/user/authenticate' => Http::response(['status' => 'Error', 'description' => 'Invalid username or password'], 400)]);

        $this->expectExceptionMessage('change Environment to Production');
        app(FezDelivery::class)->authenticate($account, true);
    }

    public function test_unreachable_fez_is_reported_plainly(): void
    {
        [, $account] = $this->shop();
        Http::preventStrayRequests();
        Http::fake(['https://apisandbox.fezdelivery.co/v1/user/authenticate' => Http::failedConnection()]);

        $this->expectExceptionMessage('SalesDock could not reach Fez from its server.');
        app(FezDelivery::class)->authenticate($account, true);
    }

    public function test_failed_booking_shows_the_reason_fez_gave_for_that_order(): void
    {
        [, , $delivery] = $this->shop();
        $delivery->update(['providerOrderNo' => null, 'status' => 'NOT_BOOKED']);
        Http::preventStrayRequests();
        Http::fake(['https://apisandbox.fezdelivery.co/v1/order' => Http::response(['status' => 'Error', 'description' => 'Error creating orders', 'orderNos' => [$delivery->reference => 'Insufficient wallet balance']], 400)]);

        app(DeliveryBooking::class)->book($delivery);

        $this->assertSame('BOOKING_FAILED', $delivery->fresh()->status);
        $this->assertSame('Insufficient wallet balance', $delivery->fresh()->lastError);
    }

    /** @return array{User, DeliveryAccount, Delivery} */
    private function shop(): array
    {
        $tenant = Tenant::query()->create(['name' => 'Test shop', 'slug' => 'fez-'.Str::lower(Str::random(10)), 'email' => 'shop@example.test']);
        $role = Role::query()->create(['tenantId' => $tenant->id, 'name' => 'Owner', 'role' => 'ADMIN', 'permissions' => []]);
        $user = User::query()->create(['tenantId' => $tenant->id, 'roleId' => $role->id, 'name' => 'Owner', 'email' => $tenant->slug.'@example.test']);
        $account = DeliveryAccount::query()->create([
            'tenantId' => $tenant->id, 'environment' => 'sandbox',
            'userId' => 'sandbox-user', 'password' => 'sandbox-password', 'secretKey' => 'test-signing-secret',
            'authToken' => 'sandbox-token', 'tokenExpiresAt' => now()->addHour(), 'enabled' => true,
        ]);
        $order = Order::query()->create(['tenantId' => $tenant->id, 'cashierId' => $user->id, 'channel' => 'ONLINE', 'status' => 'COMPLETED', 'totalAmount' => 1000, 'netAmount' => 1000]);
        $delivery = Delivery::query()->create(['tenantId' => $tenant->id, 'orderId' => $order->id, 'deliveryAccountId' => $account->id, 'providerOrderNo' => 'FEZ-'.Str::upper(Str::random(8)), 'reference' => 'SD-FEZ-'.$order->id, 'status' => 'BOOKED']);

        return [$user, $account, $delivery];
    }

    /** @return array<string, string> */
    private function headers(DeliveryAccount $account, Delivery $delivery, string $status): array
    {
        $timestamp = (string) now()->timestamp;

        return ['X-Timestamp' => $timestamp, 'X-Signature' => hash_hmac('sha256', $delivery->providerOrderNo.$status.$timestamp, $account->secretKey)];
    }
}
