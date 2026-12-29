<?php

namespace Tests\Feature;

use App\Http\Middleware\ShareWorkspace;
use App\Models\Branch;
use App\Models\Notification;
use App\Models\Order;
use App\Models\Product;
use App\Models\Role;
use App\Models\StorefrontConfig;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\User;
use App\Services\SaleRecorder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Testing\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class OrderPaymentProofTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $paths = array_values(array_filter(glob(database_path('migrations/*.php')), fn (string $path): bool => ! str_contains($path, 'create_branch_stocks_table')));
        $this->artisan('migrate', ['--path' => $paths, '--realpath' => true, '--no-interaction' => true])->assertExitCode(0);
        $this->createBranchStockSchema();
        Storage::fake('local');
        config(['services.zeptomail.key' => 'test-key', 'services.zeptomail.from' => 'hello@example.test']);
        Http::preventStrayRequests();
        Http::fake(['api.zeptomail.com/*' => Http::response(['data' => []])]);
    }

    public function test_customer_sends_a_screenshot_and_the_shop_sees_it_with_the_order(): void
    {
        [$user, $product] = $this->shop();
        $order = $this->order($user, $product);
        $this->get(route('store.order', [$user->tenant->slug, $order->paymentRef]))->assertOk()
            ->assertSee('Send your payment screenshot')->assertDontSee('transfer description');

        $this->send($user, $order)->assertRedirect(route('store.order', [$user->tenant->slug, $order->paymentRef]))->assertSessionHasNoErrors();

        $first = $this->proofPath($order);
        Storage::disk('local')->assertExists($first);
        $this->assertSame(1, Notification::query()->where('tenantId', $user->tenantId)->where('title', 'Payment screenshot to check')->count());
        $this->get(route('store.order', [$user->tenant->slug, $order->paymentRef]))->assertOk()
            ->assertSee('Your screenshot was sent')->assertDontSee($first);

        $this->withoutMiddleware(ShareWorkspace::class)->actingAs($user);
        $this->get(route('orders.show', $order))->assertOk()->assertSee(route('orders.payment-proof', $order), false)
            ->assertSee('check that <strong>₦322.50</strong> is in your account', false);
        $this->get(route('orders.payment-proof', $order))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->send($user, $order)->assertSessionHasNoErrors();
        Storage::disk('local')->assertMissing($first)->assertExists($this->proofPath($order));
    }

    public function test_only_staff_of_the_shop_can_open_the_screenshot(): void
    {
        [$user, $product] = $this->shop();
        $order = $this->order($user, $product);
        $this->send($user, $order);

        $this->get(route('orders.payment-proof', $order))->assertRedirect(route('login'));
        [$stranger] = $this->shop();
        $this->withoutMiddleware(ShareWorkspace::class)->actingAs($stranger)->get(route('orders.payment-proof', $order))->assertNotFound();
    }

    public function test_other_files_and_finished_orders_are_refused(): void
    {
        [$user, $product] = $this->shop();
        $order = $this->order($user, $product);

        $this->send($user, $order, UploadedFile::fake()->createWithContent('pay.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'))->assertSessionHasErrors('proof');
        $this->send($user, $order, $this->screenshot()->size(6000))->assertSessionHasErrors('proof');
        app(SaleRecorder::class)->completePending($order, 'test');
        $this->send($user, $order)->assertSessionHasErrors('proof');

        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_order_with_a_screenshot_waits_for_the_shop(): void
    {
        [$user, $product] = $this->shop();
        $order = $this->order($user, $product);
        $this->send($user, $order);

        $this->travel(5)->days();
        $this->artisan('orders:release-unpaid-online')->assertExitCode(0);

        $this->assertSame('PENDING', $order->fresh()->status);
        $this->assertSame(3, $product->fresh()->reservedQty);
    }

    public function test_customer_can_still_send_a_screenshot_after_the_order_was_released(): void
    {
        [$user, $product] = $this->shop();
        $order = $this->order($user, $product);
        $this->travel(25)->hours();
        $this->artisan('orders:release-unpaid-online')->assertExitCode(0);
        $this->assertSame('CANCELLED', $order->fresh()->status);

        $this->send($user, $order)->assertSessionHasNoErrors();

        $this->assertStringContainsString('reopen the order', Notification::query()->where('title', 'Payment screenshot to check')->sole()->message);
    }

    public function test_transfer_customer_is_emailed_the_link_and_details_then_the_confirmation(): void
    {
        [$user, $product] = $this->shop();
        $slug = $user->tenant->slug;
        $this->postJson(route('store.cart.add', $slug), ['productId' => $product->id, 'qty' => 2])->assertOk();
        $this->post(route('store.checkout.store', $slug), [
            'customerName' => 'Ada Okafor', 'customerEmail' => 'ada@example.test', 'customerPhone' => '08031234567',
            'deliveryMethod' => 'PICKUP', 'method' => 'TRANSFER',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $order = Order::query()->sole();

        $this->assertSame(1, $this->emails()->count());
        $placed = $this->emails()->first()['htmlbody'];
        foreach ([route('store.order', [$slug, $order->paymentRef]), '0123456789', '2 × Milk', '₦200', 'Hi Ada.'] as $detail) {
            $this->assertStringContainsString($detail, $placed);
        }

        $this->withoutMiddleware(ShareWorkspace::class)->actingAs($user);
        $this->post(route('orders.status', $order), ['status' => 'COMPLETED'])->assertSessionHasNoErrors();

        $this->assertSame(2, $this->emails()->count());
        $paid = $this->emails()->last();
        $this->assertSame('ada@example.test', $paid['to'][0]['email_address']['address']);
        $this->assertStringContainsString('Payment confirmed', $paid['subject']);
        $this->assertStringContainsString(route('store.order', [$slug, $order->paymentRef]), $paid['htmlbody']);
    }

    public function test_card_customer_gets_one_confirmation_and_unsafe_names_are_left_out(): void
    {
        [$user, $product] = $this->shop();
        $order = $this->order($user, $product, 'CARD', ['customerName' => 'win.example.com/prize now']);

        app(SaleRecorder::class)->completePending($order, 'card-1', true);
        app(SaleRecorder::class)->completePending($order->fresh(), 'card-1', true);
        $this->app->make(DeferredCallbackCollection::class)->invoke();

        $this->assertSame(1, $this->emails()->count());
        $this->assertStringNotContainsString('win.example.com', $this->emails()->first()['htmlbody']);
    }

    private function emails(): Collection
    {
        return Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'zeptomail'))->map(fn (array $pair): array => $pair[0]->data())->values();
    }

    private function proofPath(Order $order): string
    {
        return Transaction::query()->where('orderId', $order->id)->sole()->metadata['paymentProof']['path'];
    }

    private function send(User $user, Order $order, ?UploadedFile $file = null): TestResponse
    {
        return $this->post(route('store.order.proof', [$user->tenant->slug, $order->paymentRef]), ['proof' => $file ?? $this->screenshot()]);
    }

    private function screenshot(): File
    {
        return UploadedFile::fake()->createWithContent('payment.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    }

    /** @param  array<string, mixed>  $meta */
    private function order(User $user, Product $product, string $method = 'TRANSFER', array $meta = []): Order
    {
        return app(SaleRecorder::class)->sell($user->tenantId, [['productId' => $product->id, 'qty' => 3]], $meta + [
            'method' => $method, 'complete' => false, 'channel' => 'ONLINE', 'customerEmail' => 'ada@example.test', 'customerName' => 'Ada Okafor',
        ]);
    }

    /** @return array{0: User, 1: Product} */
    private function shop(): array
    {
        $slug = 'shop-'.Str::lower(Str::random(10));
        $tenant = Tenant::query()->create(['name' => 'Test shop', 'slug' => $slug, 'email' => $slug.'@example.test']);
        $branch = Branch::query()->create(['tenantId' => $tenant->id, 'name' => 'Ikeja', 'isMain' => true]);
        $role = Role::query()->create(['tenantId' => $tenant->id, 'name' => 'Owner', 'role' => 'ADMIN', 'permissions' => []]);
        $user = User::query()->create(['tenantId' => $tenant->id, 'branchId' => $branch->id, 'roleId' => $role->id, 'name' => 'Owner', 'email' => $tenant->email]);
        $product = Product::query()->create(['tenantId' => $tenant->id, 'name' => 'Milk', 'sku' => 'MILK', 'price' => 100, 'costPrice' => 50, 'currentStock' => 10]);
        StorefrontConfig::query()->create(['tenantId' => $tenant->id, 'storeName' => 'Test shop', 'isPublic' => true, 'bankName' => 'GTBank', 'bankAccount' => '0123456789', 'accountName' => 'Test shop', 'updatedAt' => now()]);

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
