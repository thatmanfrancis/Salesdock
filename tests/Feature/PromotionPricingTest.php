<?php

namespace Tests\Feature;

use App\Http\Middleware\ShareWorkspace;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\Role;
use App\Models\SalesLedger;
use App\Models\StorefrontConfig;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\OrderEditor;
use App\Services\PromotionPricing;
use App\Services\SaleRecorder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PromotionPricingTest extends TestCase
{
    private const MIGRATION = 'let_promotions_cover_several_products';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-30 12:00:00');
        $this->migrate(fn (string $path): bool => ! str_contains($path, 'create_branch_stocks_table'));
        // That migration only runs on Postgres, so the parts these pages read are added here.
        Schema::table('stock_movements', fn (Blueprint $table) => $table->string('branchId')->nullable());
        Schema::create('branch_stocks', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('tenantId');
            $table->string('branchId');
            $table->string('productId');
            $table->integer('quantity')->default(0);
            $table->timestamps();
        });
    }

    #[TestWith(['PERCENTAGE', 10, 9000.0])]
    #[TestWith(['PERCENTAGE', 33.33, 6667.0])]
    #[TestWith(['FIXED', 1500, 8500.0])]
    #[TestWith(['FIXED', 10000, 10000.0])]
    public function test_a_promotion_sets_the_price_of_the_products_it_covers(string $type, float $value, float $price): void
    {
        [$user, $product, $other] = $this->shop();
        $this->promote($user, [$product], ['discountType' => $type, 'discountValue' => $value]);

        $prices = app(PromotionPricing::class)->prices($user->tenantId, [$product, $other]);

        $this->assertSame($price, $prices[$product->id]['price']);
        $this->assertSame(4000.0, $prices[$other->id]['price']);
    }

    public function test_the_lowest_price_wins_and_promotions_do_not_stack(): void
    {
        [$user, $product, $other] = $this->shop();
        $this->promote($user, [], ['name' => 'Everything', 'discountValue' => 10]);
        $this->promote($user, [$product], ['name' => 'Better', 'discountValue' => 25]);

        $prices = app(PromotionPricing::class)->prices($user->tenantId, [$product, $other]);

        $this->assertSame([7500.0, 'Better'], [$prices[$product->id]['price'], $prices[$product->id]['promotion']]);
        $this->assertSame([3600.0, 'Everything'], [$prices[$other->id]['price'], $prices[$other->id]['promotion']]);
    }

    #[TestWith([['isActive' => false]])]
    #[TestWith([['startDatetime' => '2026-12-31 00:00:00']])]
    #[TestWith([['endDatetime' => '2026-12-30 11:59:59']])]
    public function test_promotions_that_are_off_or_out_of_date_change_nothing(array $promotion): void
    {
        [$user, $product] = $this->shop();
        $this->promote($user, [$product], $promotion);
        $this->promote($this->shop()[0], []);

        $this->assertSame(10000.0, app(PromotionPricing::class)->price($product)['price']);
    }

    public function test_promotions_stop_when_the_plan_no_longer_includes_them(): void
    {
        [$user, $product] = $this->shop();
        $this->promote($user, []);
        $plan = Plan::query()->create(['name' => 'Pro', 'tier' => 'ENTERPRISE', 'monthlyPrice' => 1, 'quarterlyPrice' => 1, 'annualPrice' => 1, 'features' => ['Promotions & Discounts']]);
        $subscription = Subscription::query()->create(['tenantId' => $user->tenantId, 'planId' => $plan->id, 'status' => 'ACTIVE', 'currentPeriodStart' => now()->subMonth(), 'currentPeriodEnd' => now()->addDay()]);

        $this->assertSame(9000.0, app(PromotionPricing::class)->price($product)['price']);
        $subscription->forceFill(['status' => 'CANCELLED'])->save();
        $this->assertSame(10000.0, app(PromotionPricing::class)->price($product)['price']);
    }

    public function test_the_register_shows_and_records_the_promotion_price(): void
    {
        [$user, $product, $other] = $this->shop();
        $this->promote($user, [$product], ['name' => 'Weekend sale']);
        $this->actingAs($user);

        $this->get(route('pos'))->assertOk()->assertSee('data-price="9000"', false)->assertSee('data-regular="10000"', false);
        $this->getJson(route('pos.stock'))->assertOk()->assertJsonPath("prices.{$product->id}.price", 9000)->assertJsonPath("prices.{$other->id}.price", 4000);
        $this->sale([$product->id => 2, $other->id => 1], [$product->id => 9000, $other->id => 4000])->assertOk()->assertJsonPath('total', '₦23,650.00');

        $order = Order::query()->sole();
        $this->assertSame(['22000.00', '0.00', '1650.00', '23650.00'], [$order->totalAmount, $order->discountAmount, $order->taxAmount, $order->netAmount]);
        $item = OrderItem::query()->where('productId', $product->id)->sole();
        $this->assertSame(['9000.00', '10000.00', '2000.00', '18000.00', false, 'Weekend sale'],
            [$item->unitPrice, $item->originalPrice, $item->discountAmount, $item->lineTotal, $item->isPriceOverridden, $item->overrideReason]);
        $this->assertEquals(22000, SalesLedger::query()->sole()->grossRevenue);
        $this->assertDatabaseHas('sales_ledger_items', ['productId' => $product->id, 'sellingPrice' => 9000, 'lineTotal' => 18000]);
        $this->get(route('orders.show', $order))->assertOk()->assertSee('Weekend sale, was');
    }

    public function test_a_sale_is_stopped_when_the_price_changed_after_the_cashier_saw_it(): void
    {
        [$user, $product] = $this->shop();
        $this->promote($user, [$product]);
        $this->actingAs($user);

        $this->sale([$product->id => 1], [$product->id => 10000])->assertUnprocessable()->assertJsonValidationErrors('cart');

        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(10, $product->fresh()->currentStock);
    }

    /** @param  array<string, string>  $change */
    #[TestWith([9000, ['endDatetime' => '2026-12-30 11:00:00'], '9000.00'])]
    #[TestWith([9000, ['isActive' => '0'], '9000.00'])]
    #[TestWith([10000, [], '10000.00'])]
    #[TestWith([null, [], '10000.00'])]
    #[TestWith([100, [], '9000.00'])]
    public function test_an_offline_sale_keeps_the_price_the_customer_paid(?float $shown, array $change, string $recorded): void
    {
        [$user, $product] = $this->shop();
        $promotion = $this->promote($user, [$product]);
        if ($change !== []) {
            $promotion->forceFill($change)->save();
        }
        $this->actingAs($user);

        $this->sale([$product->id => 1], $shown === null ? [] : [$product->id => $shown], ['soldOfflineAt' => '2026-12-30T10:00:00.000Z'])->assertOk();

        $this->assertSame($recorded, OrderItem::query()->sole()->unitPrice);
    }

    public function test_an_old_promotion_cannot_be_claimed_by_backdating_an_offline_sale(): void
    {
        [$user, $product] = $this->shop();
        $this->promote($user, [$product], ['endDatetime' => '2026-12-05 00:00:00']);
        $this->actingAs($user);

        $this->sale([$product->id => 1], [$product->id => 9000], ['soldOfflineAt' => '2026-12-04T10:00:00.000Z'])->assertOk();

        $this->assertSame('10000.00', OrderItem::query()->sole()->unitPrice);
    }

    public function test_the_online_store_charges_the_promotion_price_from_shelf_to_order(): void
    {
        [$user, $product] = $this->shop();
        $this->promote($user, [$product]);
        $slug = $user->tenant->slug;

        $this->get(route('store.show', $slug))->assertOk()->assertSee('₦9,000')->assertSee('₦10,000')->assertSee('10% off');
        $this->get(route('store.product', [$slug, $product]))->assertOk()->assertSee('₦9,000')->assertSee('₦10,000');
        $this->getJson(route('store.show', ['slug' => $slug, 'q' => 'slides']))->assertOk()->assertJsonPath('products.0.price', 9000);
        $this->postJson(route('store.cart.add', $slug), ['productId' => $product->id, 'qty' => 2])->assertOk();
        $this->get(route('store.cart', $slug))->assertOk()->assertSee('₦9,000')->assertSee('₦18,000');
        $this->putJson(route('store.cart.update', $slug), ['qty' => [$product->id => 3]])->assertOk()->assertJsonPath('subtotal', 27000);
        $this->get(route('store.checkout', $slug))->assertOk()->assertSee('name="shownSubtotal" value="27000"', false);

        $this->checkout($slug, 30000)->assertSessionHasErrors('cart');
        $this->assertDatabaseCount('orders', 0);
        $this->checkout($slug, 27000)->assertRedirect()->assertSessionHasNoErrors();

        $order = Order::query()->sole();
        $this->assertSame(['27000.00', '29025.00'], [$order->totalAmount, $order->netAmount]);
    }

    public function test_a_shop_can_create_edit_and_turn_off_a_promotion_for_several_products(): void
    {
        [$user, $product, $other] = $this->shop();
        $this->actingAs($user);
        $pricing = app(PromotionPricing::class);

        $this->post(route('promotions.store'), $this->form(['productIds' => [$product->id, $other->id]]))->assertSessionHasNoErrors();
        $promotion = Promotion::query()->sole();
        $this->assertSame([9000.0, 3600.0], array_column($pricing->prices($user->tenantId, [$product, $other]), 'price'));
        // Midnight to midnight in Nigeria.
        $this->assertSame(['2026-12-29 23:00:00', '2026-12-31 22:59:59'], [$promotion->startDatetime->toDateTimeString(), $promotion->endDatetime->toDateTimeString()]);
        $this->get(route('promotions'))->assertOk()->assertSee('+1 more')->assertSee('30 Dec 2026 → 31 Dec 2026');

        $this->put(route('promotions.update', $promotion), $this->form(['productIds' => [$other->id], 'discountValue' => 50]))->assertSessionHasNoErrors();
        $this->assertSame([10000.0, 2000.0], array_column($pricing->prices($user->tenantId, [$product, $other]), 'price'));

        $this->post(route('promotions.toggle', $promotion));
        $this->assertSame(4000.0, $pricing->price($other)['price']);
        $this->post(route('promotions.toggle', $promotion));
        $this->assertSame(2000.0, $pricing->price($other)['price']);

        $this->delete(route('promotions.destroy', $promotion))->assertRedirect();
        $this->assertDatabaseCount('promotion_products', 0);
    }

    public function test_a_promotion_set_up_early_starts_by_itself(): void
    {
        [$user, $product] = $this->shop();
        $this->actingAs($user)->post(route('promotions.store'), $this->form(['productIds' => [$product->id], 'startDate' => '2027-01-01', 'endDate' => '2027-01-02']));

        $this->assertSame('Scheduled', Promotion::query()->sole()->status());
        $this->assertSame(10000.0, app(PromotionPricing::class)->price($product)['price']);
        $this->travelTo('2027-01-01 00:00:00');
        $this->assertSame(9000.0, app(PromotionPricing::class)->price($product)['price']);
    }

    public function test_a_promotion_needs_products_from_the_same_shop(): void
    {
        [$user] = $this->shop();
        [, $foreign] = $this->shop();
        $this->actingAs($user);

        $this->post(route('promotions.store'), $this->form())->assertSessionHasErrors('productIds');
        $this->post(route('promotions.store'), $this->form(['productIds' => [$foreign->id]]))->assertSessionHasErrors('productIds');
        $this->assertDatabaseCount('promotions', 0);

        $this->post(route('promotions.store'), $this->form(['coverage' => 'ALL']))->assertSessionHasNoErrors();
        $this->assertTrue(Promotion::query()->sole()->coversAllProducts);
    }

    public function test_the_product_page_adds_and_removes_the_product_from_promotions(): void
    {
        [$user, $product, $other] = $this->shop();
        $promotion = $this->promote($user, [$other]);
        $off = $this->promote($user, [$product], ['name' => 'Off', 'isActive' => false]);
        $this->actingAs($user);

        $this->post(route('products.promo', $product), ['promotionIds' => [$promotion->id]])->assertSessionHasNoErrors();
        $this->get(route('products.show', $product).'?tab=promo')->assertOk()->assertSee('Selling at ₦9,000.00');
        $this->post(route('products.promo', $product));

        $this->assertSame([$other->id], $promotion->fresh()->products->pluck('id')->all());
        $this->assertSame([$product->id], $off->fresh()->products->pluck('id')->all());
    }

    public function test_an_admin_quantity_change_keeps_the_promotion_price(): void
    {
        [$user, $product, $other] = $this->shop();
        $this->promote($user, []);
        $order = app(SaleRecorder::class)->sell($user->tenantId, [['productId' => $product->id, 'qty' => 1]], ['method' => 'TRANSFER', 'channel' => 'ONLINE', 'complete' => false])->refresh();
        $item = OrderItem::query()->sole();

        app(OrderEditor::class)->updateItems($order, [$item->id => ['quantity' => 3, 'unitPrice' => 9000]], ['productId' => $other->id, 'quantity' => 1], 0, 0, 'More', OrderEditor::version($order), $user);

        $item->refresh();
        $this->assertSame(['3000.00', false, 'Sale'], [$item->discountAmount, $item->isPriceOverridden, $item->overrideReason]);
        $this->assertDatabaseHas('order_items', ['productId' => $other->id, 'unitPrice' => 3600, 'discountAmount' => 400]);
        $this->assertSame('30600.00', $order->fresh()->totalAmount);
    }

    public function test_existing_promotions_keep_their_products_and_days(): void
    {
        $this->artisan('migrate:rollback', ['--path' => glob(database_path('migrations/*'.self::MIGRATION.'.php')), '--realpath' => true])->assertExitCode(0);
        [$user, $product, $other] = $this->shop();
        $row = ['tenantId' => $user->tenantId, 'name' => 'Old', 'discountType' => 'PERCENTAGE', 'discountValue' => 10, 'startDatetime' => '2026-12-30 00:00:00', 'endDatetime' => '2026-12-31 23:59:59', 'isActive' => true, 'updatedAt' => now()];
        DB::table('promotions')->insert([['id' => 'one', 'productId' => $product->id] + $row, ['id' => 'all', 'productId' => null] + $row]);
        $other->forceFill(['activePromoId' => 'one'])->save();

        $this->migrate(fn (string $path): bool => str_contains($path, self::MIGRATION));

        $one = Promotion::query()->findOrFail('one');
        $this->assertFalse($one->coversAllProducts);
        $this->assertEqualsCanonicalizing([$product->id, $other->id], $one->products->pluck('id')->all());
        $this->assertSame(['2026-12-29 23:00:00', '2026-12-31 22:59:59'], [$one->startDatetime->toDateTimeString(), $one->endDatetime->toDateTimeString()]);
        $this->assertTrue(Promotion::query()->findOrFail('all')->coversAllProducts);
    }

    /** @param  callable(string): bool  $wanted */
    private function migrate(callable $wanted): void
    {
        $this->artisan('migrate', ['--path' => array_values(array_filter(glob(database_path('migrations/*.php')), $wanted)), '--realpath' => true, '--no-interaction' => true])->assertExitCode(0);
    }

    /** @return array{User, Product, Product} */
    private function shop(): array
    {
        $slug = 'shop-'.Str::lower(Str::random(10));
        $tenant = Tenant::query()->create(['name' => 'Shop '.$slug, 'slug' => $slug, 'email' => $slug.'@example.test', 'profileCompletedAt' => now()]);
        StorefrontConfig::query()->create(['tenantId' => $tenant->id, 'storeName' => 'Test shop', 'isPublic' => true, 'bankName' => 'GTBank', 'bankAccount' => '0123456789', 'accountName' => 'Test shop', 'updatedAt' => now()]);
        $role = Role::query()->create(['tenantId' => $tenant->id, 'name' => 'Owner', 'role' => 'ADMIN', 'permissions' => []]);
        $user = User::query()->create(['tenantId' => $tenant->id, 'roleId' => $role->id, 'name' => 'Owner', 'email' => 'owner-'.$slug.'@example.test', 'isActive' => true]);
        $product = Product::query()->create(['tenantId' => $tenant->id, 'sku' => 'SKU-1', 'name' => 'Leather slides', 'price' => 10000, 'currentStock' => 10]);
        $other = Product::query()->create(['tenantId' => $tenant->id, 'sku' => 'SKU-2', 'name' => 'Cotton scarf', 'price' => 4000, 'currentStock' => 10]);
        // The shop is on a plan with every feature unless a test says otherwise.
        $this->withoutMiddleware(ShareWorkspace::class);

        return [$user, $product, $other];
    }

    /**
     * @param  list<Product>  $products  Empty for every product.
     * @param  array<string, mixed>  $data
     */
    private function promote(User $user, array $products, array $data = []): Promotion
    {
        $promotion = Promotion::query()->create($data + [
            'tenantId' => $user->tenantId, 'name' => 'Sale', 'discountType' => 'PERCENTAGE', 'discountValue' => 10, 'coversAllProducts' => $products === [],
            'startDatetime' => '2026-12-01 00:00:00', 'endDatetime' => '2026-12-31 00:00:00', 'isActive' => true,
        ]);
        $promotion->products()->sync(array_map(fn (Product $product): string => $product->id, $products));

        return $promotion;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function form(array $data = []): array
    {
        return $data + ['name' => 'Sale', 'discountType' => 'PERCENTAGE', 'discountValue' => 10, 'coverage' => 'PRODUCTS', 'startDate' => '2026-12-30', 'endDate' => '2026-12-31'];
    }

    /**
     * @param  array<string, int>  $quantities
     * @param  array<string, float>  $shown
     * @param  array<string, mixed>  $extra
     */
    private function sale(array $quantities, array $shown, array $extra = []): TestResponse
    {
        return $this->postJson(route('pos.store'), $extra + ['qty' => $quantities, 'shown' => $shown, 'method' => 'CASH']);
    }

    private function checkout(string $slug, float $shownSubtotal): TestResponse
    {
        return $this->from(route('store.checkout', $slug))->post(route('store.checkout.store', $slug), [
            'customerName' => 'Ada Okafor', 'customerEmail' => 'ada@example.test', 'customerPhone' => '08031234567', 'method' => 'TRANSFER', 'shownSubtotal' => $shownSubtotal,
        ]);
    }
}
