<?php

namespace Tests\Feature;

use App\Http\Middleware\ShareWorkspace;
use App\Jobs\BookFezDelivery;
use App\Jobs\RefreshFezDelivery;
use App\Models\Delivery;
use App\Models\DeliveryAccount;
use App\Models\DeliveryCharge;
use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\Product;
use App\Models\Refund;
use App\Models\Role;
use App\Models\StorefrontConfig;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BillingService;
use App\Services\DeliveryBooking;
use App\Services\DeliveryStatement;
use App\Services\Paystack;
use App\Services\SaleRecorder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

/** Doorstep delivery booked and paid for on one SalesDock Fez account. */
class SharedDeliveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $paths = array_values(array_filter(glob(database_path('migrations/*.php')), fn (string $path): bool => ! str_contains($path, 'create_branch_stocks_table')));
        $this->artisan('migrate', ['--path' => $paths, '--realpath' => true, '--no-interaction' => true])->assertExitCode(0);
        // The branch stock migration is written for PostgreSQL, so the test database gets the same table by hand.
        Schema::create('branch_stocks', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('tenantId');
            $table->string('branchId');
            $table->string('productId');
            $table->integer('quantity')->default(0);
            $table->timestamp('createdAt')->useCurrent();
            $table->timestamp('updatedAt')->useCurrent();
        });
        Schema::table('stock_movements', fn (Blueprint $table) => $table->string('branchId')->nullable());
        config(['services.zeptomail.key' => 'mail-key', 'services.zeptomail.from' => 'hello@example.test']);
        PlatformSetting::write('adminNotifyEmails', ['ops@example.test']);
        PlatformSetting::writePayment(['provider' => 'paystack', 'platform_split' => 0.015, 'paystack' => ['secret_key' => 'sk_test_example']]);
        Http::fake([
            '*/order/cost' => Http::response(['status' => 'Success', 'Cost' => [], 'data' => ['totalCost' => 2951.16]]),
            'api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/abc']]),
            'api.paystack.co/transaction/verify/*' => fn (ClientRequest $request) => $this->verified($request),
            'api.zeptomail.com/*' => Http::response(['data' => []]),
            '*/order' => Http::response(['status' => 'Error', 'description' => 'Insufficient wallet balance'], 400),
        ]);
    }

    public function test_switched_off_by_default_so_shops_keep_their_own_account(): void
    {
        [$tenant, $product] = $this->shop(['userId' => 'shop-login', 'password' => 'shop-pass', 'status' => 'CONNECTED', 'authToken' => 'shop-token', 'tokenExpiresAt' => now()->addHour()]);
        $this->platformAccount();
        $this->assertFalse(PlatformSetting::delivery()['shared']);

        $this->order($tenant, $product);
        $this->pay($tenant);

        $this->assertSame('SHOP', Delivery::query()->sole()->billedTo);
        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/order/cost') && $request->hasHeader('Authorization', 'Bearer shop-token'));
        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/transaction/initialize')
            && $request['transaction_charge'] === 15319 && ! isset($request['bearer']));
    }

    public function test_delivery_fee_goes_to_salesdock_and_the_shop_carries_the_gateway_fee(): void
    {
        [$tenant, $product] = $this->sharedShop();
        $this->order($tenant, $product);
        $this->pay($tenant)->assertRedirect('https://checkout.paystack.com/abc');

        $this->assertSame('PLATFORM', Delivery::query()->sole()->billedTo);
        $this->assertEqualsWithDelta(13316.85, (float) Order::query()->sole()->netAmount, 0.01);
        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/order/cost') && $request->hasHeader('Authorization', 'Bearer platform-token'));
        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/transaction/initialize')
            && $request['amount'] === 1331685 && $request['transaction_charge'] === 310435 && $request['bearer'] === 'subaccount' && $request['subaccount'] === 'ACCT_shop');
    }

    public function test_pickup_orders_are_split_as_before(): void
    {
        [$tenant, $product] = $this->sharedShop();
        $this->order($tenant, $product, ['deliveryMethod' => 'PICKUP']);
        $this->pay($tenant);

        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/transaction/initialize')
            && $request['transaction_charge'] === 15319 && ! isset($request['bearer']));
    }

    public function test_delivery_cannot_be_paid_by_direct_transfer(): void
    {
        [$tenant, $product] = $this->sharedShop();
        $this->cart($tenant, $product);
        $this->get(route('store.checkout', $tenant->slug))->assertOk()->assertSee('Doorstep delivery is paid online');
        $this->place($tenant, ['method' => 'TRANSFER'])->assertSessionHasErrors('method');
        $this->assertDatabaseCount('orders', 0);

        $this->place($tenant, ['method' => 'TRANSFER', 'deliveryMethod' => 'PICKUP'])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_unpaid_delivery_order_never_shows_the_shops_bank_details(): void
    {
        [$tenant, $product] = $this->sharedShop();
        $order = $this->order($tenant, $product);
        $page = fn (): TestResponse => $this->get(route('store.order', [$tenant->slug, $order->paymentRef, 'status' => 'cancelled']))->assertOk();
        $page()->assertDontSee('0123456789');

        // Even when online payment stops working, transfer must not become the fallback.
        PlatformSetting::write('payment', ['provider' => 'paystack']);
        config(['services.paystack.secret_key' => '']);
        $page()->assertDontSee('0123456789');
    }

    #[TestWith(['no-payout'])]
    #[TestWith(['no-login'])]
    #[TestWith(['no-phone'])]
    #[TestWith(['live-fez-test-payments'])]
    #[TestWith(['no-weight'])]
    public function test_delivery_is_not_offered_when_something_is_missing(string $missing): void
    {
        [$tenant, $product] = $this->sharedShop();
        match ($missing) {
            'no-payout' => StorefrontConfig::query()->update(['paystackSubaccountCode' => null]),
            'no-login' => DeliveryAccount::query()->whereKey('salesdock')->update(['status' => 'ERROR']),
            'no-phone' => DeliveryAccount::query()->where('tenantId', $tenant->id)->update(['pickupPhone' => null]),
            'live-fez-test-payments' => DeliveryAccount::query()->whereKey('salesdock')->update(['environment' => 'production']),
            'no-weight' => $product->update(['weightKg' => null]),
        };
        $this->cart($tenant, $product);

        $this->getJson(route('store.delivery-quote', [$tenant->slug, 'state' => 'Lagos']))->assertUnprocessable();
        $this->place($tenant)->assertSessionHasErrors('deliveryMethod');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_confirmed_payment_records_the_fee_and_books_the_rider(): void
    {
        Queue::fake([BookFezDelivery::class]);
        [$tenant, $product] = $this->sharedShop();
        $order = $this->order($tenant, $product);
        $this->pay($tenant);
        $this->returnFromPayment($tenant, $order);

        $delivery = Delivery::query()->sole();
        $this->assertSame('COMPLETED', $order->refresh()->status);
        $this->assertEqualsWithDelta(2951.16, (float) $delivery->feeCollected, 0.001);
        $this->assertNotNull($delivery->feeCollectedAt);
        Queue::assertPushed(BookFezDelivery::class, fn (BookFezDelivery $job): bool => $job->deliveryId === $delivery->id);
    }

    public function test_marking_an_order_as_paid_by_hand_never_books_at_salesdocks_cost(): void
    {
        Queue::fake([BookFezDelivery::class]);
        [$tenant, $product, $owner] = $this->sharedShop();
        $order = $this->order($tenant, $product);
        app(SaleRecorder::class)->completePending($order, 'STAFF-'.$order->id);

        Queue::assertNotPushed(BookFezDelivery::class);
        $this->withoutMiddleware(ShareWorkspace::class)->actingAs($owner)->post(route('orders.delivery.book', $order))->assertSessionHasErrors('delivery');
        $this->assertSame('NOT_BOOKED', Delivery::query()->sole()->status);
        Http::assertNotSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/v1/order'));
        $this->get(route('orders.show', $order))->assertOk()->assertSee('marked as paid by hand')->assertDontSee('Book pickup');
    }

    public function test_payment_arriving_after_staff_completed_the_order_allows_booking(): void
    {
        [$tenant, $product] = $this->sharedShop();
        $order = $this->order($tenant, $product);
        $this->pay($tenant);
        app(SaleRecorder::class)->completePending($order, 'STAFF-'.$order->id);
        $this->settle($order);

        $this->assertTrue(Delivery::query()->sole()->mayBeBooked());
    }

    public function test_refunded_order_cannot_be_booked(): void
    {
        [$tenant, $product] = $this->sharedShop(['autoBook' => false]);
        $order = $this->paidOrder($tenant, $product);
        Refund::query()->create(['tenantId' => $tenant->id, 'orderId' => $order->id, 'amount' => $order->netAmount, 'reason' => 'Customer changed mind', 'status' => 'APPROVED']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('refunded');
        app(DeliveryBooking::class)->book(Delivery::query()->sole());
    }

    public function test_empty_wallet_alerts_salesdock_and_not_the_shop(): void
    {
        [$tenant, $product, $owner] = $this->sharedShop(['autoBook' => false]);
        $order = $this->paidOrder($tenant, $product);
        $this->withoutMiddleware(ShareWorkspace::class)->actingAs($owner)->post(route('orders.delivery.book', $order))->assertSessionHasNoErrors();

        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/v1/order') && $request->hasHeader('Authorization', 'Bearer platform-token')
            && $request[0]['thirdparty'] === 'true' && $request[0]['senderName'] === 'Test shop' && $request[0]['senderPhone'] === '08012345678');
        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'zeptomail') && $request['to'][0]['email_address']['address'] === 'ops@example.test'
            && str_contains($request['htmlbody'], 'Insufficient wallet balance'));
        $notice = DB::table('notifications')->where('tenantId', $tenant->id)->where('type', 'DELIVERY_ATTENTION')->sole();
        $this->assertStringNotContainsStringIgnoringCase('wallet', $notice->message);
        $this->get(route('orders.show', $order))->assertOk()->assertDontSee('wallet')->assertSee('Try booking again');
    }

    public function test_updates_for_shared_deliveries_are_checked_with_the_salesdock_secret(): void
    {
        Queue::fake([RefreshFezDelivery::class]);
        [$tenant, $product] = $this->sharedShop(['autoBook' => false, 'secretKey' => 'shop-secret']);
        $this->paidOrder($tenant, $product);
        $delivery = Delivery::query()->sole();
        $delivery->update(['providerOrderNo' => 'FEZ-1', 'status' => 'BOOKED']);
        $send = function (string $account, string $secret): TestResponse {
            $time = (string) now()->timestamp;

            return $this->postJson(route('delivery.webhook.account', $account), ['orderNumber' => 'FEZ-1', 'status' => 'Delivered'], ['X-Timestamp' => $time, 'X-Signature' => hash_hmac('sha256', 'FEZ-1Delivered'.$time, $secret)]);
        };

        $send('salesdock', 'shop-secret')->assertUnauthorized();
        $send($delivery->deliveryAccountId, 'shop-secret')->assertNotFound();
        $send('salesdock', 'platform-secret')->assertOk();
        $this->assertSame('DELIVERED', $delivery->refresh()->status);
    }

    public function test_deliveries_booked_earlier_finish_on_the_shops_account(): void
    {
        [$tenant, $product] = $this->shop(['userId' => 'shop-login', 'password' => 'shop-pass', 'status' => 'CONNECTED', 'authToken' => 'shop-token', 'tokenExpiresAt' => now()->addHour()]);
        $this->order($tenant, $product);
        $this->platformAccount();
        PlatformSetting::writeDelivery(['shared' => true]);
        $delivery = Delivery::query()->sole();

        $this->assertSame($tenant->id, app(DeliveryBooking::class)->account($delivery)->tenantId);
        $this->assertTrue($delivery->mayBeBooked());
    }

    public function test_debt_is_taken_only_after_a_limit_is_set_and_only_once(): void
    {
        [$tenant, $product] = $this->sharedShop();
        $debt = fn () => app(DeliveryStatement::class)->owed($tenant->id);
        DeliveryCharge::query()->create(['tenantId' => $tenant->id, 'kind' => 'CHARGE', 'amount' => 1500, 'reason' => 'Heavier parcel']);

        $this->order($tenant, $product, ['deliveryMethod' => 'PICKUP']);
        $this->pay($tenant);
        Http::assertSent(fn (ClientRequest $request): bool => ($request['transaction_charge'] ?? null) === 15319);
        Order::query()->update(['status' => 'CANCELLED']);

        PlatformSetting::writeDelivery(['recovery_percent' => 10]);
        $first = $this->order($tenant, $product, ['deliveryMethod' => 'PICKUP']);
        $this->pay($tenant, $first);
        $this->assertEqualsWithDelta(1021.25, $this->taken($first), 0.001);
        // The first payment is still open, so only the rest of the debt may be taken from the next one.
        $second = $this->order($tenant, $product, ['deliveryMethod' => 'PICKUP']);
        $this->pay($tenant, $second);
        $this->assertEqualsWithDelta(478.75, $this->taken($second), 0.001);
        $this->assertEqualsWithDelta(1500, $debt(), 0.001);

        foreach ([$first, $first, $second] as $order) {
            $this->settle($order);
        }
        $this->assertEqualsWithDelta(0, $debt(), 0.001);
        $this->assertSame(2, DeliveryCharge::query()->where('kind', 'RECOVERED')->count());
    }

    public function test_admin_connects_the_account_and_needs_a_password_to_see_it(): void
    {
        Http::fake(['*/user/authenticate' => Http::response(['authDetails' => ['authToken' => 'new-token'], 'orgDetails' => ['orgName' => 'SalesDock', 'secret-key' => 'from-fez']])]);
        $this->actingAs($this->admin());
        $this->post(route('admin.settings.delivery'), ['enabled' => 1, 'shared' => 1])->assertSessionHasErrors('shared');
        $this->post(route('admin.settings.fez'), ['environment' => 'sandbox', 'fezUserId' => 'desk@example.test', 'fezPassword' => 'fez-pass'])->assertSessionHasNoErrors();
        $this->post(route('admin.settings.delivery'), ['enabled' => 1, 'shared' => 1])->assertSessionHasNoErrors();
        $this->assertTrue(PlatformSetting::delivery()['shared']);
        $this->assertStringNotContainsString('fez-pass', (string) DB::table('delivery_accounts')->where('id', 'salesdock')->value('password'));

        $this->get(route('admin.settings'))->assertOk()->assertSee('Connected as SalesDock')->assertDontSee('fez-pass')->assertDontSee('desk@example.test')->assertDontSee('from-fez');
        $this->postJson(route('admin.settings.fez.reveal'), ['password' => 'wrong'])->assertUnprocessable()->assertJsonMissingPath('user_id');
        $this->postJson(route('admin.settings.fez.reveal'), ['password' => 'secret-password'])->assertOk()
            ->assertExactJson(['user_id' => 'desk@example.test', 'password' => 'fez-pass', 'secret_key' => 'from-fez']);
    }

    public function test_shops_cannot_reach_the_admin_account_or_statement(): void
    {
        [, , $owner] = $this->sharedShop();
        $this->withoutMiddleware(ShareWorkspace::class)->actingAs($owner);
        foreach ([['postJson', 'admin.settings.fez.reveal'], ['postJson', 'admin.settings.fez'], ['getJson', 'admin.deliveries']] as [$verb, $route]) {
            $this->assertContains($this->{$verb}(route($route))->getStatusCode(), [302, 403, 404]);
        }
    }

    public function test_shop_settings_ask_for_pickup_details_and_no_login(): void
    {
        [$tenant, , $owner] = $this->sharedShop(['userId' => 'old-login', 'password' => 'old-pass']);
        $this->withoutMiddleware(ShareWorkspace::class)->actingAs($owner)->get(route('settings', ['section' => 'delivery']))->assertOk()
            ->assertSee('Pickup address')->assertDontSee('fezPassword')->assertDontSee('Fez');

        $this->post(route('settings.delivery'), ['enabled' => 1, 'pickupName' => 'Shop', 'pickupPhone' => '123', 'pickupAddress' => '1 Road', 'pickupState' => 'Lagos'])->assertSessionHasErrors('pickupPhone');
        $this->post(route('settings.delivery'), ['enabled' => 1, 'pickupName' => 'Shop', 'pickupPhone' => '08031234567', 'pickupAddress' => '1 Road', 'pickupState' => 'Lagos'])->assertSessionHasNoErrors();
        $account = DeliveryAccount::query()->where('tenantId', $tenant->id)->sole();
        $this->assertSame(['1 Road', 'old-login'], [$account->pickupAddress, $account->userId]);
    }

    public function test_admin_statement_shows_the_difference_and_records_charges(): void
    {
        [$tenant, $product, $owner] = $this->sharedShop(['autoBook' => false]);
        $order = $this->paidOrder($tenant, $product);
        $delivery = Delivery::query()->sole();
        $delivery->update(['actualFee' => 3951.16, 'status' => 'DELIVERED']);

        $this->actingAs($this->admin());
        $this->get(route('admin.deliveries'))->assertOk()->assertSee($order->paymentRef)->assertSee('₦2,951.16')->assertSee('−₦1,000.00');
        $this->post(route('admin.deliveries.charge', $delivery), ['amount' => 1000, 'reason' => 'Parcel was heavier'])->assertSessionHasNoErrors();
        $this->post(route('admin.deliveries.clear', $tenant), ['amount' => 1000.01, 'reason' => 'Paid by transfer'])->assertSessionHasErrors('amount');
        $this->post(route('admin.deliveries.clear', $tenant), ['amount' => 400, 'reason' => 'Paid by transfer'])->assertSessionHasNoErrors();
        $this->get(route('admin.deliveries', ['shop' => $tenant->id]))->assertOk()->assertSee('₦600.00')->assertSee('Parcel was heavier');
        $this->assertDatabaseHas('audit_logs', ['tenantId' => $tenant->id, 'action' => 'DELIVERY_CHARGE']);
        $this->assertDatabaseHas('audit_logs', ['tenantId' => $tenant->id, 'action' => 'DELIVERY_CLEARED']);

        $this->withoutMiddleware(ShareWorkspace::class)->actingAs($owner)->get(route('settings', ['section' => 'delivery']))->assertOk()->assertSee('You owe SalesDock ₦600.00')->assertSee('Parcel was heavier');
        $this->get(route('admin.orders.show', $order));
    }

    private function taken(Order $order): float
    {
        return (float) (last(Transaction::query()->where('orderId', $order->id)->sole()->metadata['onlineAttempts'])['recovery'] ?? 0);
    }

    private function verified(ClientRequest $request): mixed
    {
        $reference = basename($request->url());
        $order = Order::query()->where('paymentRef', Str::before($reference, '__'))->first();
        $attempts = Transaction::query()->where('orderId', $order?->id)->first()?->metadata['onlineAttempts'] ?? [];
        if ($attempts === []) {
            return Http::response(['status' => false, 'message' => 'Transaction reference not found'], 400);
        }

        return Http::response(['status' => true, 'data' => ['id' => crc32($order->id), 'status' => 'success', 'reference' => end($attempts)['reference'],
            'amount' => (int) round((float) $order->netAmount * 100), 'currency' => 'NGN', 'channel' => 'card', 'metadata' => ['reference' => $order->paymentRef]]]);
    }

    private function settle(Order $order): void
    {
        $payment = app(Paystack::class)->verifyByReference(last(Transaction::query()->where('orderId', $order->id)->sole()->metadata['onlineAttempts'])['reference']);
        app(BillingService::class)->settlePayment($payment, app(Paystack::class), app(SaleRecorder::class));
    }

    private function returnFromPayment(Tenant $tenant, Order $order): void
    {
        $attempt = last(Transaction::query()->where('orderId', $order->id)->sole()->metadata['onlineAttempts'])['reference'];
        $this->get(route('store.order', [$tenant->slug, $order->paymentRef, 'reference' => $attempt]))->assertOk();
    }

    private function paidOrder(Tenant $tenant, Product $product): Order
    {
        $order = $this->order($tenant, $product);
        $this->pay($tenant, $order);
        $this->returnFromPayment($tenant, $order);

        return $order->refresh();
    }

    private function pay(Tenant $tenant, ?Order $order = null): TestResponse
    {
        $order ??= Order::query()->sole();

        return $this->post(route('store.pay.start', [$tenant->slug, $order->paymentRef]));
    }

    private function cart(Tenant $tenant, Product $product): void
    {
        $this->postJson(route('store.cart.add', $tenant->slug), ['productId' => $product->id, 'qty' => 1])->assertOk();
    }

    /** @param  array<string, mixed>  $data */
    private function place(Tenant $tenant, array $data = []): TestResponse
    {
        return $this->post(route('store.checkout.store', $tenant->slug), $data + [
            'customerName' => 'Ada Okafor', 'customerEmail' => 'ada@example.test', 'customerPhone' => '08031234567',
            'customerAddress' => '5 Broad Street', 'deliveryState' => 'Lagos', 'deliveryMethod' => 'FEZ', 'method' => 'CARD',
        ]);
    }

    /** @param  array<string, mixed>  $data */
    private function order(Tenant $tenant, Product $product, array $data = []): Order
    {
        $before = Order::query()->pluck('id');
        $this->cart($tenant, $product);
        $this->place($tenant, $data)->assertSessionHasNoErrors();

        return Order::query()->whereNotIn('id', $before)->sole();
    }

    private function platformAccount(): DeliveryAccount
    {
        return DeliveryAccount::query()->create([
            'id' => 'salesdock', 'environment' => 'sandbox', 'status' => 'CONNECTED', 'enabled' => true,
            'userId' => 'platform-login', 'password' => 'platform-pass', 'secretKey' => 'platform-secret',
            'authToken' => 'platform-token', 'tokenExpiresAt' => now()->addHour(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $account
     * @return array{0: Tenant, 1: Product, 2: User}
     */
    private function sharedShop(array $account = []): array
    {
        $this->platformAccount();
        PlatformSetting::writeDelivery(['shared' => true]);

        return $this->shop($account);
    }

    /**
     * @param  array<string, mixed>  $account
     * @return array{0: Tenant, 1: Product, 2: User}
     */
    private function shop(array $account = []): array
    {
        $tenant = Tenant::query()->create(['name' => 'Test shop', 'slug' => 'shop-'.Str::lower(Str::random(8)), 'email' => 'shop@example.test', 'phone' => '08012345678', 'address' => '12 Allen Avenue']);
        $role = Role::query()->create(['tenantId' => $tenant->id, 'name' => 'Owner', 'role' => 'ADMIN', 'permissions' => []]);
        $owner = User::query()->create(['tenantId' => $tenant->id, 'roleId' => $role->id, 'name' => 'Owner', 'email' => $tenant->slug.'@example.test', 'isActive' => true]);
        StorefrontConfig::query()->create(['tenantId' => $tenant->id, 'storeName' => 'Test shop', 'isPublic' => true, 'bankName' => 'GTBank', 'bankAccount' => '0123456789', 'accountName' => 'Test shop', 'paystackSubaccountCode' => 'ACCT_shop', 'updatedAt' => now()]);
        DeliveryAccount::query()->create($account + [
            'tenantId' => $tenant->id, 'environment' => 'sandbox', 'enabled' => true, 'autoBook' => true,
            'pickupName' => 'Test shop', 'pickupPhone' => '08012345678', 'pickupAddress' => '12 Allen Avenue', 'pickupState' => 'Lagos',
        ]);
        $product = Product::query()->create(['tenantId' => $tenant->id, 'sku' => 'SKU-1', 'name' => 'Leather slides', 'price' => 9500, 'currentStock' => 10, 'weightKg' => 1]);

        return [$tenant, $product, $owner];
    }

    private function admin(): User
    {
        $tenant = Tenant::query()->create(['name' => 'SalesDock', 'slug' => 'salesdock', 'email' => 'admin@example.test']);
        $role = Role::query()->create(['tenantId' => $tenant->id, 'name' => 'Super Admin', 'role' => 'SUPER_ADMIN', 'permissions' => []]);

        return User::query()->create(['tenantId' => $tenant->id, 'roleId' => $role->id, 'name' => 'Platform admin', 'email' => 'admin@example.test', 'isSuperAdmin' => true, 'isActive' => true, 'passwordHash' => Hash::make('secret-password')]);
    }
}
