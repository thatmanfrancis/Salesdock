<?php

namespace Tests\Feature;

use App\Models\Delivery;
use App\Models\DeliveryAccount;
use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\Product;
use App\Models\StorefrontConfig;
use App\Models\Tenant;
use App\Models\VatSettings;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class StorefrontCheckoutTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $paths = array_values(array_filter(glob(database_path('migrations/*.php')), fn (string $path): bool => ! str_contains($path, 'create_branch_stocks_table')));
        $this->artisan('migrate', ['--path' => $paths, '--realpath' => true, '--no-interaction' => true])->assertExitCode(0);
        Http::preventStrayRequests();
        Http::fake(['*fezdelivery.co/*' => Http::response(['status' => 'Success', 'data' => ['totalCost' => 2500]])]);
    }

    #[TestWith([false, 'TRANSFER', 'PICKUP'])]
    #[TestWith([false, 'CARD', 'PICKUP'])]
    #[TestWith([false, 'CARD', 'FEZ'])]
    #[TestWith([true, 'CARD', 'PICKUP'])]
    public function test_checkout_totals_match_the_order_that_is_recorded(bool $vatIncluded, string $method, string $delivery): void
    {
        [$tenant, $product] = $this->shop();
        VatSettings::query()->create(['tenantId' => $tenant->id, 'globalVatRate' => 7.5, 'isInclusive' => $vatIncluded, 'updatedAt' => now()]);
        $this->addToCart($tenant, $product, 2);

        $view = $this->get(route('store.checkout', $tenant->slug))->assertOk();
        $totals = $view->viewData('totals');
        $shown = $totals['subtotal'] + ($totals['vatIncluded'] ? 0 : $totals['vat'])
            + ($method === 'CARD' ? $totals['serviceCharge'] : 0)
            + ($delivery === 'FEZ' ? 2500 : 0);
        $this->placeOrder($tenant, ['method' => $method, 'deliveryMethod' => $delivery])->assertRedirect()->assertSessionHasNoErrors();

        $order = Order::query()->where('tenantId', $tenant->id)->sole();
        $this->assertEqualsWithDelta((float) $order->netAmount, $shown, 0.01);
        $this->assertEqualsWithDelta((float) $order->serviceCharge, $method === 'CARD' ? $totals['serviceCharge'] : 0, 0.001);
    }

    public function test_bank_transfer_is_neither_offered_nor_accepted_without_a_bank_account(): void
    {
        [$tenant, $product] = $this->shop(['bankAccount' => null, 'bankName' => null]);
        $this->addToCart($tenant, $product);

        $this->get(route('store.checkout', $tenant->slug))->assertOk()
            ->assertDontSee('value="TRANSFER"', false)->assertSee('value="CARD"', false);
        $this->placeOrder($tenant, ['method' => 'TRANSFER'])->assertSessionHasErrors('method');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_cart_quantity_changes_return_the_new_totals(): void
    {
        [$tenant, $product] = $this->shop();
        $this->addToCart($tenant, $product);

        $this->putJson(route('store.cart.update', $tenant->slug), ['qty' => [$product->id => 3]])->assertOk()
            ->assertJsonPath('cartCount', 3)->assertJsonPath("items.{$product->id}", 3)->assertJsonPath('subtotal', 28500);
        $this->putJson(route('store.cart.update', $tenant->slug), ['qty' => [$product->id => 99]])->assertUnprocessable();
        $this->putJson(route('store.cart.update', $tenant->slug), ['qty' => [$product->id => 0]])->assertOk()->assertJsonPath('cartCount', 0);
    }

    public function test_customers_never_see_the_delivery_company_name(): void
    {
        [$tenant, $product] = $this->shop();
        $this->addToCart($tenant, $product);
        $visible = fn (TestResponse $page): string => strip_tags(preg_replace('/<(script|style)\b.*?<\/\1>/s', '', $page->assertOk()->getContent()));

        $checkout = $visible($this->get(route('store.checkout', $tenant->slug)));
        $this->assertStringContainsString('Doorstep delivery', $checkout);
        $this->assertStringNotContainsStringIgnoringCase('fez', $checkout);
        $this->assertStringNotContainsStringIgnoringCase('fez', $this->getJson(route('store.delivery-quote', [$tenant->slug, 'state' => 'Lagos']))->assertOk()->getContent());

        $this->placeOrder($tenant, ['method' => 'TRANSFER', 'deliveryMethod' => 'FEZ']);
        $order = Order::query()->sole();
        foreach (['PENDING' => 'NOT_BOOKED', 'COMPLETED' => 'PENDING_PICKUP'] as $status => $deliveryStatus) {
            $order->forceFill(['status' => $status])->save();
            Delivery::query()->where('orderId', $order->id)->update(['status' => $deliveryStatus, 'providerOrderNo' => $status === 'COMPLETED' ? 'ABC123' : null]);
            $page = $visible($this->get(route('store.order', [$tenant->slug, $order->paymentRef])));
            $this->assertStringContainsString('Doorstep delivery', $page);
            $this->assertStringNotContainsStringIgnoringCase('fez', $page);
        }
        $this->assertStringContainsString('Tracking number: ABC123', $page);
    }

    public function test_order_page_tells_a_transfer_customer_how_to_pay(): void
    {
        [$tenant, $product] = $this->shop();
        $this->addToCart($tenant, $product);
        $this->placeOrder($tenant, ['method' => 'TRANSFER', 'deliveryMethod' => 'FEZ']);
        $order = Order::query()->sole();
        $this->assertDatabaseHas('notifications', ['tenantId' => $tenant->id, 'type' => 'NEW_ORDER', 'entityId' => $order->id]);

        $this->get(route('store.order', [$tenant->slug, $order->paymentRef]))->assertOk()
            ->assertSee('Pay by bank transfer')->assertSee('0123456789')->assertSee('Delivery to Lagos')->assertDontSee('PENDING');

        $order->forceFill(['status' => 'COMPLETED'])->save();
        $this->get(route('store.order', [$tenant->slug, $order->paymentRef]))->assertOk()
            ->assertSee('Thank you, Ada')->assertDontSee('Pay by bank transfer');
    }

    public function test_unpaid_card_order_can_be_paid_again_from_the_order_page(): void
    {
        PlatformSetting::writePayment(['provider' => 'paystack', 'platform_split' => 0.015, 'paystack' => ['secret_key' => 'sk_test_example']]);
        [$tenant, $product] = $this->shop(['paystackSubaccountCode' => 'ACCT_shop']);
        $this->addToCart($tenant, $product);
        $this->placeOrder($tenant, ['method' => 'CARD']);
        $order = Order::query()->sole();

        $this->get(route('store.order', [$tenant->slug, $order->paymentRef, 'status' => 'cancelled']))->assertOk()
            ->assertSee(route('store.pay', [$tenant->slug, $order->paymentRef]), false)->assertDontSee('Pay by bank transfer');
    }

    public function test_search_suggests_only_this_shops_visible_products(): void
    {
        [$tenant, $product] = $this->shop();
        $this->shop();
        Product::query()->create(['tenantId' => $tenant->id, 'sku' => 'SKU-2', 'name' => 'Leather belt', 'price' => 4000, 'isActive' => false]);
        Product::query()->create(['tenantId' => $tenant->id, 'sku' => 'SKU-3', 'name' => 'Cotton scarf', 'price' => 3000]);

        $this->getJson(route('store.show', ['slug' => $tenant->slug, 'q' => 'leather']))->assertOk()
            ->assertJsonPath('total', 1)->assertJsonCount(1, 'products')
            ->assertJsonPath('products.0.url', route('store.product', [$tenant->slug, $product]))
            ->assertJsonPath('products.0.available', true);
    }

    /**
     * @param  array<string, mixed>  $store
     * @return array{0: Tenant, 1: Product}
     */
    private function shop(array $store = []): array
    {
        $tenant = Tenant::query()->create(['name' => 'Test shop', 'slug' => 'shop-'.Str::lower(Str::random(8)), 'email' => 'shop@example.test', 'phone' => '08012345678', 'address' => '12 Allen Avenue']);
        StorefrontConfig::query()->create($store + ['tenantId' => $tenant->id, 'storeName' => 'Test shop', 'isPublic' => true, 'bankName' => 'GTBank', 'bankAccount' => '0123456789', 'accountName' => 'Test shop', 'updatedAt' => now()]);
        DeliveryAccount::query()->create([
            'tenantId' => $tenant->id, 'environment' => 'sandbox', 'status' => 'CONNECTED', 'enabled' => true,
            'userId' => 'sandbox-user', 'password' => 'sandbox-password', 'secretKey' => 'test-secret',
            'authToken' => 'sandbox-token', 'tokenExpiresAt' => now()->addHour(), 'pickupAddress' => '12 Allen Avenue', 'pickupState' => 'Lagos',
        ]);
        $product = Product::query()->create(['tenantId' => $tenant->id, 'sku' => 'SKU-1', 'name' => 'Leather slides', 'price' => 9500, 'currentStock' => 10]);

        return [$tenant, $product];
    }

    private function addToCart(Tenant $tenant, Product $product, int $quantity = 1): void
    {
        $this->postJson(route('store.cart.add', $tenant->slug), ['productId' => $product->id, 'qty' => $quantity])->assertOk();
    }

    /** @param  array<string, mixed>  $data */
    private function placeOrder(Tenant $tenant, array $data): TestResponse
    {
        return $this->post(route('store.checkout.store', $tenant->slug), $data + [
            'customerName' => 'Ada Okafor', 'customerEmail' => 'ada@example.test', 'customerPhone' => '08031234567',
            'customerAddress' => '5 Broad Street', 'deliveryState' => 'Lagos', 'deliveryMethod' => 'PICKUP',
        ]);
    }
}
