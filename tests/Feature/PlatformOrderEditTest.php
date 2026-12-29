<?php

namespace Tests\Feature;

use App\Http\Middleware\ShareWorkspace;
use App\Jobs\BookFezDelivery;
use App\Models\ActivityLog;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\DeliveryAccount;
use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Refund;
use App\Models\Role;
use App\Models\SalesLedger;
use App\Models\SalesLedgerItem;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\User;
use App\Models\VatSettings;
use App\Services\OrderEditor;
use App\Services\SaleRecorder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PlatformOrderEditTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $paths = array_values(array_filter(glob(database_path('migrations/*.php')), fn (string $path): bool => ! str_contains($path, 'create_branch_stocks_table')));
        $this->artisan('migrate', ['--path' => $paths, '--realpath' => true, '--no-interaction' => true])->assertExitCode(0);
        $this->createBranchStockSchema();
        Http::preventStrayRequests();
    }

    #[TestWith(['/orders'])]
    #[TestWith(['/unauthorized'])]
    #[TestWith(['/dashboard'])]
    public function test_admin_lands_on_the_admin_home_after_signing_in_from_a_shop_page(string $page): void
    {
        $this->admin();
        $this->get($page)->assertRedirect('/login');
        $this->signIn()->assertRedirect(route('admin.home'));
    }

    public function test_admin_still_returns_to_the_admin_page_they_came_from(): void
    {
        $this->admin();
        $this->get('/admin/orders?status=PENDING')->assertRedirect('/login');
        $this->signIn()->assertRedirect(url('/admin/orders?status=PENDING'));
    }

    #[TestWith(['/orders'])]
    #[TestWith(['/unauthorized'])]
    #[TestWith(['/support'])]
    public function test_a_shop_page_sends_the_admin_home_instead_of_refusing(string $page): void
    {
        $this->actingAs($this->admin())->get($page)->assertRedirect(route('admin.home'));
    }

    public function test_shop_staff_return_to_their_page_but_not_to_an_admin_page(): void
    {
        [$owner] = $this->shop();
        $this->assertSame(url('/orders'), $owner->landingUrl(url('/orders')));
        $this->assertSame(route('dashboard'), $owner->landingUrl(url('/admin/orders')));
        $this->assertSame(route('dashboard'), $owner->landingUrl(null));
    }

    public function test_only_a_platform_admin_can_open_or_edit_orders_here(): void
    {
        [$owner, $product] = $this->shop();
        $order = $this->order($owner, $product);
        $this->actingAs($owner);
        $this->get(route('admin.orders'))->assertRedirect(route('unauthorized'));
        $this->items($order, [5, 100])->assertRedirect(route('unauthorized'));
        $this->assertSame(3, OrderItem::query()->sole()->quantity);
    }

    public function test_admin_finds_orders_from_every_shop(): void
    {
        [$first, $milk] = $this->shop();
        [$second, $bread] = $this->shop();
        $one = $this->order($first, $milk);
        $two = $this->order($second, $bread);
        $this->actingAs($this->admin());
        $this->get(route('admin.orders'))->assertOk()->assertSee($one->paymentRef)->assertSee($two->paymentRef);
        $this->get(route('admin.orders', ['q' => strtolower($one->paymentRef)]))->assertSee($one->paymentRef)->assertDontSee($two->paymentRef);
        $this->get(route('admin.orders', ['shop' => $second->tenantId]))->assertSee($two->paymentRef)->assertDontSee($one->paymentRef);
        $this->get(route('admin.orders.show', $one))->assertOk()->assertSee('Save items and prices');
    }

    public function test_editing_an_unpaid_order_moves_held_stock_and_the_amount_due(): void
    {
        [$owner, $product] = $this->shop();
        $bread = $this->product($owner->tenantId, 'Bread', 40);
        $order = $this->order($owner, $product);
        $this->assertSame('322.50', $order->netAmount);

        $this->actingAs($admin = $this->admin());
        $this->items($order, [5, 90], ['productId' => $bread->id, 'addQuantity' => 2, 'discount' => 30])->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertSame(['530.00', '30.00', '39.75', '539.75'], [$order->totalAmount, $order->discountAmount, $order->taxAmount, $order->netAmount]);
        $this->assertSame([10, 5], [$product->fresh()->currentStock, $product->fresh()->reservedQty]);
        $this->assertSame(2, $bread->fresh()->reservedQty);
        $this->assertSame('539.75', Transaction::query()->sole()->amount);
        $this->assertSame($admin->id, AuditLog::query()->sole()->userId);
        $this->assertSame(1, ActivityLog::query()->where('module', 'ORDERS')->count());
        $this->assertStringContainsString('Wrong count', Notification::query()->where('title', 'SalesDock changed an order')->sole()->message);

        app(SaleRecorder::class)->completePending($order, 'test');
        $this->assertSame([5, 0], [$product->fresh()->currentStock, $product->fresh()->reservedQty]);
    }

    public function test_editing_a_completed_sale_corrects_stock_books_and_customer_but_not_the_payment(): void
    {
        [$owner, $product] = $this->shop();
        $order = $this->order($owner, $product);
        app(SaleRecorder::class)->completePending($order, 'test');
        $product->forceFill(['costPrice' => 80])->save();

        $this->actingAs($this->admin());
        $this->items($order, [1, 100])->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertSame('107.50', $order->netAmount);
        $this->assertSame([9, 0], [$product->fresh()->currentStock, $product->fresh()->reservedQty]);
        $ledger = SalesLedger::query()->sole();
        $this->assertSame(['100.00', '107.50', '7.50', '50.00', '57.50'], [$ledger->grossRevenue, $ledger->netRevenue, $ledger->totalVat, $ledger->totalCogs, $ledger->grossProfit]);
        $this->assertSame(1, SalesLedgerItem::query()->sole()->quantity);
        $this->assertSame('322.50', Transaction::query()->sole()->amount);
        $this->assertSame([107.5, 1], [(float) Customer::query()->sole()->totalSpend, Customer::query()->sole()->loyaltyPoints]);
        $this->get(route('admin.orders.show', $order))->assertSee('₦215.00 more than this order now costs');
    }

    public function test_editing_a_reserved_order_keeps_its_stock_right_through_to_completion(): void
    {
        [$owner, $product] = $this->shop();
        $order = $this->order($owner, $product);
        $this->withoutMiddleware(ShareWorkspace::class)->actingAs($owner)->post(route('orders.status', $order), ['status' => 'RESERVED'])->assertSessionHasNoErrors();
        $this->assertSame([7, 3], [$product->fresh()->currentStock, $product->fresh()->reservedQty]);

        $this->actingAs($this->admin());
        $this->items($order, [11, 100])->assertSessionHasErrors('items');
        $this->items($order, [10, 100])->assertSessionHasNoErrors();
        $this->assertSame([0, 10], [$product->fresh()->currentStock, $product->fresh()->reservedQty]);
        $this->items($order, [2, 100])->assertSessionHasNoErrors();
        $this->changeStatus($order, 'complete')->assertSessionHasNoErrors();
        $this->assertSame([8, 0], [$product->fresh()->currentStock, $product->fresh()->reservedQty]);
    }

    public function test_vat_inclusive_prices_and_service_charge_are_kept(): void
    {
        [$owner, $product] = $this->shop();
        VatSettings::query()->create(['tenantId' => $owner->tenantId, 'globalVatRate' => 7.5, 'isInclusive' => true, 'updatedAt' => now()]);
        $order = $this->order($owner, $product, ['serviceRate' => 0.02]);
        $this->assertSame('306.00', $order->netAmount);
        VatSettings::query()->update(['isInclusive' => false]);

        $this->actingAs($this->admin());
        $this->items($order, [2, 100])->assertSessionHasNoErrors();
        $order->refresh();
        $this->assertSame([204.0, 4.0, 13.95], [(float) $order->netAmount, (float) $order->serviceCharge, (float) $order->taxAmount]);
    }

    public function test_changing_only_the_discount_keeps_the_recorded_vat(): void
    {
        [$owner, $product] = $this->shop();
        $order = $this->order($owner, $product);
        VatSettings::query()->create(['tenantId' => $owner->tenantId, 'globalVatRate' => 20, 'isInclusive' => false, 'updatedAt' => now()]);
        $this->actingAs($this->admin());
        $this->items($order, [3, 100], ['discount' => 10])->assertSessionHasNoErrors();
        $this->assertSame(['22.50', '312.50'], [$order->fresh()->taxAmount, $order->fresh()->netAmount]);
    }

    public function test_items_cannot_exceed_stock_empty_the_order_or_come_from_another_shop(): void
    {
        [$owner, $product] = $this->shop();
        [, $foreign] = $this->shop();
        $order = $this->order($owner, $product);
        $this->actingAs($this->admin());
        $this->items($order, [11, 100])->assertSessionHasErrors('items');
        $this->items($order, [0, 100])->assertSessionHasErrors('items');
        $this->items($order, [3, 100], ['productId' => $foreign->id, 'addQuantity' => 1])->assertSessionHasErrors('productId');
        $this->items($order, [3, 100], ['reason' => ''])->assertSessionHasErrors('reason');
        $this->assertSame([3, 3], [OrderItem::query()->sole()->quantity, $product->fresh()->reservedQty]);
    }

    public function test_total_cannot_drop_below_refunds_already_recorded(): void
    {
        [$owner, $product] = $this->shop();
        $order = $this->order($owner, $product);
        app(SaleRecorder::class)->completePending($order, 'test');
        Refund::query()->create(['tenantId' => $owner->tenantId, 'orderId' => $order->id, 'amount' => 200, 'reason' => 'Damaged', 'status' => 'PROCESSED']);
        $this->actingAs($this->admin());
        $this->items($order, [1, 100])->assertSessionHasErrors('items');
        $this->assertSame(7, $product->fresh()->currentStock);
    }

    public function test_total_is_fixed_while_the_customer_has_a_payment_page_open(): void
    {
        [$owner, $product] = $this->shop();
        $order = $this->order($owner, $product, ['method' => 'CARD']);
        Transaction::query()->sole()->forceFill(['metadata' => ['onlineAttempts' => [['gateway' => 'paystack', 'reference' => 'x', 'at' => now()->toIso8601String()]]]])->save();
        $this->actingAs($this->admin());
        $this->items($order, [2, 100])->assertSessionHasErrors('items');
        $this->travel(61)->minutes();
        $this->items($order, [2, 100])->assertSessionHasNoErrors();
        $this->assertSame('x', Transaction::query()->sole()->metadata['onlineAttempts'][0]['reference']);
    }

    public function test_a_stale_page_cannot_overwrite_a_newer_change(): void
    {
        [$owner, $product] = $this->shop();
        $order = $this->order($owner, $product);
        $stale = OrderEditor::version($order);
        app(SaleRecorder::class)->completePending($order, 'test');
        $this->actingAs($this->admin());
        $this->items($order, [1, 100], ['version' => $stale])->assertSessionHasErrors('order');
        $this->assertSame(7, $product->fresh()->currentStock);
    }

    public function test_details_reach_an_unbooked_delivery_but_not_one_fez_already_has(): void
    {
        [$owner, $product] = $this->shop();
        [$order, $delivery] = $this->fezOrder($owner, $product);
        $this->actingAs($this->admin());
        $details = ['customerName' => 'Ada Obi', 'customerPhone' => '0803', 'customerEmail' => 'ada@example.test', 'customerAddress' => '9 New Road', 'deliveryState' => 'Lagos', 'notes' => null];
        $this->details($order, $details)->assertSessionHasNoErrors();
        $this->assertSame('9 New Road', $delivery->fresh()->recipient['address']);
        $this->assertSame('Ring twice', $delivery->fresh()->recipient['notes']);
        $this->items($order, [2, 100], ['deliveryFee' => 700])->assertSessionHasNoErrors();
        $this->assertSame(['700.00', '915.00'], [$delivery->fresh()->quotedFee, $order->fresh()->netAmount]);

        $delivery->forceFill(['status' => 'BOOKED', 'providerOrderNo' => 'FEZ1'])->save();
        $this->details($order, ['customerAddress' => '10 Other Road'] + $details)->assertSessionHasErrors('customerAddress');
        $this->items($order, [1, 100])->assertSessionHasErrors('items');
        $this->details($order, ['notes' => 'Call first'] + $details)->assertSessionHasNoErrors();
        $this->assertSame(['9 New Road', 'Call first'], [$order->fresh()->customerAddress, $order->fresh()->notes]);
    }

    public function test_marking_as_paid_warns_about_and_books_fez_only_once_saved(): void
    {
        Queue::fake();
        [$owner, $product] = $this->shop();
        [$order] = $this->fezOrder($owner, $product);
        $this->actingAs($this->admin());
        $this->get(route('admin.orders.show', $order))->assertSee("charges the shop's Fez wallet", false);
        Queue::assertNothingPushed();
        $this->changeStatus($order, 'complete')->assertSessionHasNoErrors();
        Queue::assertPushed(BookFezDelivery::class, 1);
        $this->assertSame('COMPLETED', $order->fresh()->status);
    }

    public function test_cancelling_and_returning_put_stock_back_and_cannot_repeat(): void
    {
        [$owner, $product] = $this->shop();
        $this->actingAs($this->admin());
        $cancelled = $this->order($owner, $product);
        $this->changeStatus($cancelled, 'cancel')->assertSessionHasNoErrors();
        $this->changeStatus($cancelled, 'cancel')->assertSessionHasErrors('status');
        $this->items($cancelled, [1, 100])->assertSessionHasErrors('items');
        $this->assertSame([10, 0], [$product->fresh()->currentStock, $product->fresh()->reservedQty]);

        $returned = $this->order($owner, $product);
        app(SaleRecorder::class)->completePending($returned, 'test');
        $this->changeStatus($returned, 'return')->assertSessionHasNoErrors();
        $this->assertSame([10, 0], [$product->fresh()->currentStock, $product->fresh()->reservedQty]);
        $this->assertSame(['CANCELLED', 'RETURNED'], [$cancelled->fresh()->status, $returned->fresh()->status]);
    }

    /** @param array{0: int, 1: float} $line */
    private function items(Order $order, array $line, array $extra = []): TestResponse
    {
        $item = OrderItem::query()->where('orderId', $order->id)->orderBy('id')->first();

        return $this->put(route('admin.orders.items', $order), $extra + [
            'version' => OrderEditor::version($order->fresh()), 'reason' => 'Wrong count',
            'items' => [$item->id => ['quantity' => $line[0], 'unitPrice' => $line[1]]],
        ]);
    }

    private function details(Order $order, array $data): TestResponse
    {
        return $this->put(route('admin.orders.details', $order), $data + ['version' => OrderEditor::version($order->fresh())]);
    }

    private function changeStatus(Order $order, string $action): TestResponse
    {
        return $this->post(route('admin.orders.status', $order), ['action' => $action, 'statusReason' => 'Asked by the shop', 'version' => OrderEditor::version($order->fresh())]);
    }

    private function signIn(): TestResponse
    {
        return $this->post('/login', ['email' => 'admin@example.test', 'password' => 'secret-password']);
    }

    private function admin(): User
    {
        $tenant = Tenant::query()->create(['name' => 'SalesDock', 'slug' => 'salesdock', 'email' => 'admin@example.test']);
        $role = Role::query()->create(['tenantId' => $tenant->id, 'name' => 'Super Admin', 'role' => 'SUPER_ADMIN', 'permissions' => []]);

        return User::query()->create(['tenantId' => $tenant->id, 'roleId' => $role->id, 'name' => 'Platform admin', 'email' => 'admin@example.test', 'isSuperAdmin' => true, 'isActive' => true, 'passwordHash' => Hash::make('secret-password')]);
    }

    private function order(User $owner, Product $product, array $meta = []): Order
    {
        return app(SaleRecorder::class)->sell($owner->tenantId, [['productId' => $product->id, 'qty' => 3]], $meta + [
            'method' => 'TRANSFER', 'complete' => false, 'channel' => 'ONLINE', 'customerName' => 'Ada Obi', 'customerPhone' => '0801', 'customerEmail' => 'ada@example.test',
        ])->refresh();
    }

    /** @return array{Order, Delivery} */
    private function fezOrder(User $owner, Product $product): array
    {
        $account = DeliveryAccount::query()->create(['tenantId' => $owner->tenantId, 'userId' => 'u', 'password' => 'p', 'enabled' => true, 'autoBook' => true]);
        $order = $this->order($owner, $product, ['deliveryMethod' => 'FEZ', 'deliveryState' => 'Lagos', 'deliveryFee' => 500, 'customerAddress' => '1 Old Road']);
        $delivery = Delivery::query()->create(['tenantId' => $owner->tenantId, 'orderId' => $order->id, 'deliveryAccountId' => $account->id, 'reference' => 'SD-FEZ-1', 'status' => 'NOT_BOOKED', 'quotedFee' => 500,
            'recipient' => ['name' => 'Ada Obi', 'phone' => '0801', 'address' => '1 Old Road', 'state' => 'Lagos', 'notes' => 'Ring twice']]);

        return [$order, $delivery];
    }

    /** @return array{User, Product} */
    private function shop(): array
    {
        $slug = 'shop-'.Str::lower(Str::random(10));
        $tenant = Tenant::query()->create(['name' => 'Shop '.$slug, 'slug' => $slug, 'email' => $slug.'@example.test']);
        $branch = Branch::query()->create(['tenantId' => $tenant->id, 'name' => 'Ikeja', 'isMain' => true]);
        $role = Role::query()->create(['tenantId' => $tenant->id, 'name' => 'Owner', 'role' => 'ADMIN', 'permissions' => []]);
        $owner = User::query()->create(['tenantId' => $tenant->id, 'branchId' => $branch->id, 'roleId' => $role->id, 'name' => 'Owner', 'email' => $tenant->email, 'isActive' => true]);

        return [$owner, $this->product($tenant->id, 'Milk', 100)];
    }

    private function product(string $tenantId, string $name, float $price): Product
    {
        return Product::query()->create(['tenantId' => $tenantId, 'name' => $name, 'sku' => strtoupper($name), 'price' => $price, 'costPrice' => $price / 2, 'currentStock' => 10]);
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
        });
        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->string('branchId')->nullable();
        });
    }
}
