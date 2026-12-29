<?php

namespace Tests\Feature;

use App\Http\Middleware\ShareWorkspace;
use App\Models\Branch;
use App\Models\Notification;
use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\Product;
use App\Models\Role;
use App\Models\StorefrontConfig;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BillingService;
use App\Services\PaymentManager;
use App\Services\SaleRecorder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class OnlineReservationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $paths = array_values(array_filter(glob(database_path('migrations/*.php')), fn (string $path): bool => ! str_contains($path, 'create_branch_stocks_table')));
        $this->artisan('migrate', ['--path' => $paths, '--realpath' => true, '--no-interaction' => true])->assertExitCode(0);
        $this->createBranchStockSchema();
        Http::preventStrayRequests();
    }

    public function test_unpaid_transfer_order_is_cancelled_after_24_hours_and_returns_its_stock(): void
    {
        [$user, $product] = $this->shop();
        $order = $this->order($user, $product, 'TRANSFER');
        $this->assertSame(3, $product->fresh()->reservedQty);

        $this->travel(23)->hours();
        $this->release();
        $this->assertSame('PENDING', $order->fresh()->status);
        $this->assertSame(3, $product->fresh()->reservedQty);

        $this->travel(61)->minutes();
        $this->release();
        $this->release();

        $this->assertSame('CANCELLED', $order->fresh()->status);
        $this->assertSame(0, $product->fresh()->reservedQty);
        $this->assertSame(10, $product->fresh()->currentStock);
        $this->assertSame(1, Notification::query()->where('title', 'Unpaid online order cancelled')->count());
    }

    public function test_paid_reserved_and_in_store_orders_are_left_alone(): void
    {
        [$user, $product] = $this->shop();
        $paid = $this->order($user, $product, 'TRANSFER');
        app(SaleRecorder::class)->completePending($paid, 'test');
        $reserved = $this->order($user, $product, 'TRANSFER');
        $reserved->forceFill(['status' => 'RESERVED'])->save();
        $held = $this->order($user, $product, 'CASH', 'POS');

        $this->travel(5)->days();
        $this->release();

        $this->assertSame(['COMPLETED', 'RESERVED', 'PENDING'], [$paid->fresh()->status, $reserved->fresh()->status, $held->fresh()->status]);
        $this->assertSame(6, $product->fresh()->reservedQty);
    }

    public function test_card_payment_that_was_never_reported_completes_the_order_instead(): void
    {
        [$user, $product] = $this->shop();
        $order = $this->openedCardOrder($user, $product);
        $this->fakeVerify($order, 'success');

        $this->travel(25)->hours();
        $this->release();

        $this->assertSame('COMPLETED', $order->fresh()->status);
        $this->assertSame([7, 0], [$product->fresh()->currentStock, $product->fresh()->reservedQty]);
    }

    #[TestWith(['abandoned'])]
    #[TestWith(['failed'])]
    public function test_abandoned_card_payment_is_released(string $status): void
    {
        [$user, $product] = $this->shop();
        $order = $this->openedCardOrder($user, $product);
        $this->fakeVerify($order, $status);

        $this->travel(25)->hours();
        $this->release();

        $this->assertSame('CANCELLED', $order->fresh()->status);
        $this->assertSame(0, $product->fresh()->reservedQty);
    }

    public function test_order_waits_while_the_payment_company_cannot_answer_but_not_forever(): void
    {
        [$user, $product] = $this->shop();
        $order = $this->openedCardOrder($user, $product);
        Http::fake(['api.paystack.co/transaction/verify/*' => Http::response(['status' => false, 'message' => 'Down'], 502)]);

        $this->travel(25)->hours();
        $this->release();
        $this->assertSame('PENDING', $order->fresh()->status);

        $this->travel(48)->hours();
        $this->release();
        $this->assertSame('CANCELLED', $order->fresh()->status);
    }

    #[TestWith([10, 'COMPLETED', 7])]
    #[TestWith([2, 'CANCELLED', 2])]
    public function test_late_card_payment_completes_only_when_stock_is_still_there(int $stock, string $status, int $left): void
    {
        [$user, $product] = $this->shop();
        $order = $this->order($user, $product, 'CARD');
        $this->travel(25)->hours();
        $this->release();
        $product->forceFill(['currentStock' => $stock, 'reservedQty' => 0])->save();

        $payment = ['id' => 9, 'tx_ref' => $order->paymentRef.'__ATTEMPT', 'amount' => (float) $order->netAmount, 'currency' => 'NGN', 'status' => 'success', 'method' => 'CARD'];
        app(BillingService::class)->settlePayment($payment, app(PaymentManager::class)->active(), app(SaleRecorder::class));

        $this->assertSame($status, $order->fresh()->status);
        $this->assertSame([$left, 0], [$product->fresh()->currentStock, $product->fresh()->reservedQty]);
        $this->assertSame($status === 'CANCELLED', (bool) (Transaction::query()->sole()->metadata['needsReview'] ?? false));
    }

    public function test_staff_can_reopen_a_released_order_and_get_another_24_hours(): void
    {
        [$user, $product] = $this->shop();
        $order = $this->order($user, $product, 'TRANSFER');
        $this->travel(25)->hours();
        $this->release();
        $this->withoutMiddleware(ShareWorkspace::class)->actingAs($user);

        $this->get(route('orders.show', $order))->assertOk()->assertSee('Reopen order');
        $this->post(route('orders.reopen', $order))->assertRedirect()->assertSessionHasNoErrors();
        $this->release();
        $this->assertSame('PENDING', $order->fresh()->status);
        $this->assertSame(3, $product->fresh()->reservedQty);

        $this->post(route('orders.status', $order), ['status' => 'COMPLETED'])->assertSessionHasNoErrors();
        $this->assertSame('COMPLETED', $order->fresh()->status);
        $this->assertSame([7, 0], [$product->fresh()->currentStock, $product->fresh()->reservedQty]);
        $this->assertSame('SUCCESS', Transaction::query()->sole()->status);
    }

    public function test_reopening_needs_stock_and_an_order_released_for_late_payment(): void
    {
        [$user, $product] = $this->shop();
        $order = $this->order($user, $product, 'TRANSFER');
        $this->withoutMiddleware(ShareWorkspace::class)->actingAs($user);
        $this->post(route('orders.reopen', $order))->assertSessionHasErrors('order');

        $this->travel(25)->hours();
        $this->release();
        $product->forceFill(['currentStock' => 2])->save();
        $this->post(route('orders.reopen', $order))->assertSessionHasErrors('order');
        $this->assertSame('CANCELLED', $order->fresh()->status);
        $this->assertSame(0, $product->fresh()->reservedQty);

        [$stranger] = $this->shop();
        $this->actingAs($stranger)->post(route('orders.reopen', $order))->assertNotFound();
    }

    public function test_customer_sees_why_the_order_was_cancelled(): void
    {
        [$user, $product] = $this->shop();
        $order = $this->order($user, $product, 'TRANSFER');
        $this->travel(25)->hours();
        $this->release();

        $this->get(route('store.order', [$user->tenant->slug, $order->paymentRef]))->assertOk()->assertSee('do not pay again');
    }

    private function release(): void
    {
        $this->artisan('orders:release-unpaid-online')->assertExitCode(0);
    }

    private function openedCardOrder(User $user, Product $product): Order
    {
        $order = $this->order($user, $product, 'CARD');
        Http::fake(['api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/example']])]);
        $this->post(route('store.pay.start', [$user->tenant->slug, $order->paymentRef]))->assertRedirect('https://checkout.paystack.com/example');
        $reference = Transaction::query()->where('orderId', $order->id)->sole()->metadata['onlineAttempts'][0]['reference'];
        Http::assertSent(fn ($request): bool => $request['reference'] === $reference);

        return $order;
    }

    private function fakeVerify(Order $order, string $status): void
    {
        $reference = Transaction::query()->where('orderId', $order->id)->sole()->metadata['onlineAttempts'][0]['reference'];
        Http::fake(['api.paystack.co/transaction/verify/'.$reference => Http::response(['status' => true, 'data' => [
            'id' => 5, 'reference' => $reference, 'status' => $status, 'amount' => (int) round((float) $order->netAmount * 100), 'currency' => 'NGN', 'channel' => 'card',
        ]])]);
    }

    private function order(User $user, Product $product, string $method, string $channel = 'ONLINE'): Order
    {
        return app(SaleRecorder::class)->sell($user->tenantId, [['productId' => $product->id, 'qty' => 3]], [
            'method' => $method, 'complete' => false, 'channel' => $channel, 'customerEmail' => 'ada@example.test',
        ]);
    }

    private function shop(array $policy = []): array
    {
        $slug = 'shop-'.Str::lower(Str::random(10));
        $tenant = Tenant::query()->create(['name' => 'Test shop', 'slug' => $slug, 'email' => $slug.'@example.test'] + $policy);
        $branch = Branch::query()->create(['tenantId' => $tenant->id, 'name' => 'Ikeja', 'isMain' => true]);
        $role = Role::query()->create(['tenantId' => $tenant->id, 'name' => 'Owner', 'role' => 'ADMIN', 'permissions' => []]);
        $user = User::query()->create(['tenantId' => $tenant->id, 'branchId' => $branch->id, 'roleId' => $role->id, 'name' => 'Owner', 'email' => $tenant->email]);
        $product = Product::query()->create(['tenantId' => $tenant->id, 'name' => 'Milk', 'sku' => 'MILK', 'price' => 100, 'costPrice' => 50, 'currentStock' => 10]);
        PlatformSetting::writePayment(['provider' => 'paystack', 'platform_split' => 0, 'paystack' => ['secret_key' => 'sk_test_example']]);
        StorefrontConfig::query()->create(['tenantId' => $tenant->id, 'storeName' => 'Test shop', 'paystackSubaccountCode' => 'ACCT_shop', 'updatedAt' => now()]);

        return [$user, $product];
    }

    private function createBranchStockSchema(): void
    {
        Schema::create('branch_stocks', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('tenantId');
            $table->string('branchId');
            $table->string('productId');
            $table->integer('quantity')->default(0);
            $table->timestamp('createdAt')->useCurrent();
            $table->timestamp('updatedAt')->useCurrent();
            $table->unique(['branchId', 'productId']);
            $table->foreign('tenantId')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('branchId')->references('id')->on('branches')->cascadeOnDelete();
            $table->foreign('productId')->references('id')->on('products')->cascadeOnDelete();
        });
        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->string('branchId')->nullable();
        });
    }
}
