<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\Product;
use App\Models\Role;
use App\Models\StorefrontConfig;
use App\Models\Tenant;
use App\Models\User;
use App\Services\OrderEditor;
use App\Services\SaleRecorder;
use App\Support\Naira;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OrderWhatsAppTest extends TestCase
{
    private const ENDPOINT = 'https://graph.facebook.com/v27.0/12345/messages';

    private const MAIL = 'https://api.zeptomail.com/v1.1/email';

    private Tenant $tenant;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $paths = array_values(array_filter(glob(database_path('migrations/*.php')), fn (string $path): bool => ! str_contains($path, 'create_branch_stocks_table')));
        $this->artisan('migrate', ['--path' => $paths, '--realpath' => true, '--no-interaction' => true])->assertExitCode(0);
        $this->createBranchStockSchema();
        config(['services.turnstile.site_key' => '', 'services.turnstile.secret' => '',
            'services.zeptomail.key' => 'fake-mail-key', 'services.zeptomail.from' => 'support@example.test']);
        Http::preventStrayRequests();

        $this->tenant = Tenant::query()->create(['name' => 'Test shop', 'slug' => 'test-shop', 'email' => 'shop@example.test', 'phone' => '08012345678']);
        StorefrontConfig::query()->create(['tenantId' => $this->tenant->id, 'storeName' => 'Test shop', 'isPublic' => true, 'bankName' => 'GTBank', 'bankAccount' => '0123456789', 'accountName' => 'Test shop', 'updatedAt' => now()]);
        $this->product = Product::query()->create(['tenantId' => $this->tenant->id, 'sku' => 'SKU-1', 'name' => 'Leather slides', 'price' => 9500, 'currentStock' => 10]);
    }

    public function test_checkout_offers_whatsapp_only_when_an_order_template_is_ready(): void
    {
        $this->fill();
        $checkout = route('store.checkout', $this->tenant->slug);

        $this->get($checkout)->assertOk()->assertDontSee('whatsAppUpdates', false);
        $this->enableMeta(['order_placed_template' => '', 'order_paid_template' => '']);
        $this->get($checkout)->assertOk()->assertDontSee('whatsAppUpdates', false);
        $this->enableMeta(['enabled' => false]);
        $this->get($checkout)->assertOk()->assertDontSee('whatsAppUpdates', false);
        $this->enableMeta();
        $this->get($checkout)->assertOk()->assertSee('name="whatsAppUpdates" value="1" >', false);
    }

    public function test_customer_who_agrees_hears_when_the_order_is_in_and_when_it_is_paid(): void
    {
        $this->enableMeta();
        $this->fakeSends();

        $order = $this->placeOrder(['whatsAppUpdates' => '1']);
        $values = ['Test shop', $order->paymentRef, Naira::format($order->netAmount), route('store.order', [$this->tenant->slug, $order->paymentRef])];
        $this->assertSame([['order_received', '2348031234567', $values]], $this->whatsApps()->all());

        app(SaleRecorder::class)->completePending($order, 'transfer');
        app(SaleRecorder::class)->completePending($order->fresh(), 'transfer');
        $this->app->make(DeferredCallbackCollection::class)->invoke();

        $this->assertSame([['order_received', '2348031234567', $values], ['order_payment_confirmed', '2348031234567', $values]], $this->whatsApps()->all());
        $this->assertCount(2, $this->emails());
    }

    public function test_nothing_is_sent_on_whatsapp_without_the_customers_agreement(): void
    {
        $this->enableMeta();
        $this->fakeSends();

        $this->assertFalse((bool) $this->placeOrder([])->whatsAppUpdates);

        $this->assertCount(0, $this->whatsApps());
        $this->assertCount(1, $this->emails());
    }

    public function test_agreement_is_not_recorded_while_whatsapp_is_off(): void
    {
        $this->fakeSends();

        $this->assertFalse((bool) $this->placeOrder(['whatsAppUpdates' => '1'])->whatsAppUpdates);

        $this->assertCount(0, $this->whatsApps());
    }

    public function test_a_failed_whatsapp_message_does_not_affect_the_order_or_its_email(): void
    {
        $this->enableMeta();
        $this->fakeSends(false);

        $this->assertSame('PENDING', $this->placeOrder(['whatsAppUpdates' => '1'])->status);

        $this->assertCount(1, $this->whatsApps());
        $this->assertCount(1, $this->emails());
    }

    public function test_changing_the_phone_number_ends_whatsapp_updates(): void
    {
        $this->enableMeta();
        $this->fakeSends();
        $order = $this->placeOrder(['whatsAppUpdates' => '1']);
        $role = Role::query()->create(['tenantId' => $this->tenant->id, 'name' => 'ADMIN', 'role' => 'ADMIN', 'permissions' => []]);
        $admin = User::query()->create(['tenantId' => $this->tenant->id, 'roleId' => $role->id, 'name' => 'Admin', 'email' => 'admin@example.test', 'passwordHash' => 'x', 'pin' => hash('sha256', '7391')]);

        app(OrderEditor::class)->updateDetails($order, ['notes' => 'Call first'], OrderEditor::version($order), $admin);
        $this->assertTrue($order->fresh()->whatsAppUpdates);
        app(OrderEditor::class)->updateDetails($order->fresh(), ['customerPhone' => '08039999999'], OrderEditor::version($order->fresh()), $admin);
        $this->assertFalse($order->fresh()->whatsAppUpdates);
    }

    /** @param  array<string, mixed>  $overrides */
    private function enableMeta(array $overrides = []): void
    {
        PlatformSetting::writeMetaWhatsApp($overrides + ['enabled' => true, 'phone_number_id' => '12345', 'access_token' => 'test-token',
            'order_placed_template' => 'order_received', 'order_paid_template' => 'order_payment_confirmed']);
    }

    private function fakeSends(bool $accepted = true): void
    {
        Http::fake([
            self::ENDPOINT => $accepted ? Http::response(['messages' => [['id' => 'wamid.1']]]) : Http::response(['error' => ['code' => 131026]], 400),
            self::MAIL => Http::response(['message' => 'Accepted']),
        ]);
    }

    private function fill(): void
    {
        $this->postJson(route('store.cart.add', $this->tenant->slug), ['productId' => $this->product->id, 'qty' => 1])->assertOk();
    }

    /** @param  array<string, string>  $extra */
    private function placeOrder(array $extra): Order
    {
        $this->fill();
        $this->post(route('store.checkout.store', $this->tenant->slug), $extra + [
            'customerName' => 'Ada Okafor', 'customerEmail' => 'ada@example.test', 'customerPhone' => '0803 123 4567',
            'deliveryMethod' => 'PICKUP', 'method' => 'TRANSFER',
        ])->assertRedirect()->assertSessionHasNoErrors();

        return Order::query()->sole();
    }

    /** @return Collection<int, array{0: string, 1: string, 2: list<string>}> */
    private function whatsApps(): Collection
    {
        return Http::recorded(fn (ClientRequest $request): bool => $request->url() === self::ENDPOINT)->values()
            ->map(fn (array $pair): array => [$pair[0]['template']['name'], $pair[0]['to'], array_column($pair[0]['template']['components'][0]['parameters'], 'text')]);
    }

    /** @return Collection<int, mixed> */
    private function emails(): Collection
    {
        return Http::recorded(fn (ClientRequest $request): bool => $request->url() === self::MAIL);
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
