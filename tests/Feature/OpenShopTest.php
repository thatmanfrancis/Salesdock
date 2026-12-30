<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\DeliveryAccount;
use App\Models\Notification;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Refund;
use App\Models\Role;
use App\Models\StorefrontConfig;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\SaleRecorder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class OpenShopTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $paths = array_values(array_filter(glob(database_path('migrations/*.php')), fn (string $path): bool => ! str_contains($path, 'create_branch_stocks_table')));
        $this->artisan('migrate', ['--path' => $paths, '--realpath' => true, '--no-interaction' => true])->assertExitCode(0);
        $this->createBranchStockSchema();
        Http::preventStrayRequests();
        Mail::fake();

        $tenant = Tenant::query()->create(['name' => 'SalesDock', 'slug' => 'salesdock', 'email' => 'admin@example.test']);
        $role = Role::query()->create(['tenantId' => $tenant->id, 'name' => 'Super Admin', 'role' => 'SUPER_ADMIN', 'permissions' => []]);
        $this->admin = User::query()->create(['tenantId' => $tenant->id, 'roleId' => $role->id, 'name' => 'Ngozi', 'email' => 'admin@example.test', 'isSuperAdmin' => true, 'isActive' => true, 'passwordHash' => Hash::make('secret-password')]);
    }

    #[TestWith(['/dashboard'])]
    #[TestWith(['/orders'])]
    #[TestWith(['/customers'])]
    #[TestWith(['/products'])]
    #[TestWith(['/refunds'])]
    #[TestWith(['/pos'])]
    #[TestWith(['/staff'])]
    #[TestWith(['/roles'])]
    #[TestWith(['/branches'])]
    #[TestWith(['/settings'])]
    #[TestWith(['/billing'])]
    #[TestWith(['/notifications'])]
    #[TestWith(['/activity-logs'])]
    public function test_admin_sees_the_shops_own_pages_with_a_way_out(string $page): void
    {
        [$owner] = $this->shop();
        $this->open($owner);

        $this->get($page)->assertOk()->assertSee('You are in')->assertSee('Leave shop')
            ->assertSee(Tenant::query()->find($owner->tenantId)->name);
    }

    public function test_pages_outside_the_plan_open_and_say_so(): void
    {
        [$owner] = $this->shop(['Order Management']);
        $this->open($owner);

        $this->get('/orders')->assertOk()->assertDontSee('does not include this page');
        $this->get('/staff')->assertOk()->assertSee('does not include this page');
    }

    #[TestWith([null])]
    #[TestWith(['SUSPENDED'])]
    #[TestWith(['EXPIRED'])]
    public function test_a_shop_without_a_working_plan_can_still_be_corrected(?string $status): void
    {
        [$owner, $product] = $this->shop(status: $status);
        $this->open($owner);

        $this->post(route('products.stock', $product), ['type' => 'ADJUSTMENT_IN', 'quantity' => 4])->assertSessionHasNoErrors();
        $this->assertSame(14, $product->fresh()->currentStock);
    }

    public function test_a_tab_left_open_on_one_shop_cannot_save_into_the_next(): void
    {
        [$first] = $this->shop();
        [$second, $product] = $this->shop();
        $this->open($first);
        preg_match('/[A-Za-z0-9]+\|[A-Za-z0-9]*\|\d+\|[a-f0-9]{64}/', $this->get('/products')->assertOk()->getContent(), $old);
        $this->assertStringStartsWith($first->tenantId.'|', $old[0]);
        $this->open($second);

        $this->post(route('products.stock', $product), ['workspace' => $old[0], 'type' => 'ADJUSTMENT_IN', 'quantity' => 4])
            ->assertSessionHasErrors(['shop' => 'Nothing was saved. That page was opened for a different shop. Open it again from here first.']);
        $this->post(route('customers.store'), ['workspace' => $old[0], 'name' => 'Wrong shop', 'phone' => '0803'])->assertSessionHasErrors('shop');
        $this->assertSame(10, $product->fresh()->currentStock);
        $this->assertFalse(Customer::query()->where('name', 'Wrong shop')->exists());
    }

    public function test_admin_can_edit_customers_products_branches_and_roles(): void
    {
        [$owner, $product] = $this->shop();
        $customer = Customer::query()->create(['tenantId' => $owner->tenantId, 'name' => 'Ada', 'phone' => '0801', 'isActive' => true]);
        $this->open($owner, '/customers/'.$customer->id)->assertRedirect('/customers/'.$customer->id);

        $this->put(route('customers.update', $customer), ['name' => 'Ada Obi', 'phone' => '0802', 'isActive' => 1])->assertSessionHasNoErrors();
        $this->assertSame(['Ada Obi', '0802'], [$customer->fresh()->name, $customer->fresh()->phone]);

        $this->put(route('products.update', $product), ['name' => 'Milk 1L', 'sku' => 'MILK', 'category' => 'Food', 'price' => 150, 'costPrice' => 60, 'minThreshold' => 5, 'availabilityMode' => 'BOTH', 'unit' => 'pcs'])->assertSessionHasNoErrors();
        $this->assertSame(['Milk 1L', 150.0], [$product->fresh()->name, (float) $product->fresh()->price]);

        $this->post(route('branches.store'), ['name' => 'Yaba', 'address' => '', 'phone' => ''])->assertSessionHasNoErrors();
        $this->assertSame($owner->tenantId, Branch::query()->where('name', 'Yaba')->sole()->tenantId);

        $this->post(route('roles.store'), ['name' => 'Stock keeper', 'role' => 'CASHIER'])->assertSessionHasNoErrors();
        $this->assertSame($owner->tenantId, Role::query()->where('name', 'Stock keeper')->sole()->tenantId);
    }

    public function test_admin_can_add_staff_and_change_their_role(): void
    {
        [$owner] = $this->shop();
        $cashier = Role::query()->create(['tenantId' => $owner->tenantId, 'name' => 'Cashier', 'role' => 'CASHIER', 'permissions' => []]);
        $manager = Role::query()->create(['tenantId' => $owner->tenantId, 'name' => 'Manager', 'role' => 'MANAGER', 'permissions' => []]);
        $this->open($owner);

        $this->post(route('staff.store'), ['name' => 'Tunde', 'email' => 'tunde@example.test', 'password' => 'secret-pass', 'phone' => '', 'roleId' => $cashier->id, 'branchId' => $owner->branchId])->assertSessionHasNoErrors();
        $member = User::query()->where('email', 'tunde@example.test')->sole();
        $this->put(route('staff.update', $member), ['name' => 'Tunde', 'roleId' => $manager->id, 'branchId' => $owner->branchId])->assertSessionHasNoErrors();
        $this->assertSame([$owner->tenantId, $manager->id], [$member->fresh()->tenantId, $member->fresh()->roleId]);
    }

    public function test_admin_can_sell_refund_and_void_for_the_shop(): void
    {
        [$owner, $product] = $this->shop();
        $this->open($owner);

        $this->post(route('pos.store'), ['qty' => [$product->id => 2], 'method' => 'CASH'])->assertSessionHasNoErrors();
        $order = Order::query()->sole();
        $this->assertSame([$owner->tenantId, $this->admin->id, 'COMPLETED'], [$order->tenantId, $order->cashierId, $order->status]);
        $this->assertSame(8, $product->fresh()->currentStock);

        $this->post(route('refunds.store'), ['orderId' => $order->id, 'amount' => 50, 'reason' => 'Damaged'])->assertSessionHasNoErrors();
        $refund = Refund::query()->sole();
        $this->post(route('refunds.approve', $refund))->assertSessionHasNoErrors();
        $this->post(route('refunds.process', $refund))->assertSessionHasNoErrors();
        $this->assertSame('PROCESSED', $refund->fresh()->status);

        $this->post(route('pos.store'), ['qty' => [$product->id => 3], 'method' => 'CASH'])->assertSessionHasNoErrors();
        $second = Order::query()->whereKeyNot($order->id)->sole();
        $this->post(route('orders.void', $second), ['reason' => 'Rung up twice'])->assertSessionHasNoErrors();
        $this->assertSame('CANCELLED', $second->fresh()->status);
        $this->assertSame(8, $product->fresh()->currentStock);
    }

    public function test_admin_can_cancel_a_fez_delivery_that_is_not_booked_yet(): void
    {
        [$owner, $product] = $this->shop();
        $account = DeliveryAccount::query()->create(['tenantId' => $owner->tenantId, 'userId' => 'u', 'password' => 'p', 'enabled' => true]);
        $order = app(SaleRecorder::class)->sell($owner->tenantId, [['productId' => $product->id, 'qty' => 1]], ['method' => 'TRANSFER', 'complete' => false, 'channel' => 'ONLINE', 'deliveryMethod' => 'FEZ', 'deliveryState' => 'Lagos', 'deliveryFee' => 500, 'customerName' => 'Ada']);
        $delivery = Delivery::query()->create(['tenantId' => $owner->tenantId, 'orderId' => $order->id, 'deliveryAccountId' => $account->id, 'reference' => 'F1', 'status' => 'NOT_BOOKED', 'recipient' => ['name' => 'Ada']]);
        $this->open($owner);

        $this->get(route('orders.show', $order))->assertOk();
        $this->post(route('orders.delivery.book', $order))->assertSessionHasErrors('delivery');
        $this->post(route('deliveries.cancel', $delivery), ['reason' => 'Customer will collect'])->assertSessionHasNoErrors();
        $this->assertSame('CANCELLED', $delivery->fresh()->status);
    }

    public function test_shop_staff_who_manage_orders_can_cancel_a_delivery(): void
    {
        [$owner, $product] = $this->shop();
        $order = app(SaleRecorder::class)->sell($owner->tenantId, [['productId' => $product->id, 'qty' => 1]], ['method' => 'TRANSFER', 'complete' => false, 'channel' => 'ONLINE', 'customerName' => 'Ada']);
        $delivery = Delivery::query()->create(['tenantId' => $owner->tenantId, 'orderId' => $order->id, 'reference' => 'F2', 'status' => 'NOT_BOOKED', 'recipient' => ['name' => 'Ada']]);
        $role = Role::query()->create(['tenantId' => $owner->tenantId, 'name' => 'Cashier', 'role' => 'CASHIER', 'permissions' => ['canUsePOS' => true]]);
        $cashier = User::query()->create(['tenantId' => $owner->tenantId, 'roleId' => $role->id, 'name' => 'Till', 'email' => 'till@example.test', 'isActive' => true]);

        $this->actingAs($cashier)->post(route('deliveries.cancel', $delivery))->assertRedirect(route('unauthorized'));
        $this->assertSame('NOT_BOOKED', $delivery->fresh()->status);
        $this->actingAs($owner)->post(route('deliveries.cancel', $delivery))->assertSessionHasNoErrors();
        $this->assertSame('CANCELLED', $delivery->fresh()->status);
    }

    public function test_another_shops_records_stay_out_of_reach(): void
    {
        [$first] = $this->shop();
        [, $other] = $this->shop();
        $this->open($first);

        $this->get(route('products.show', $other))->assertNotFound();
        $this->post(route('products.stock', $other), ['type' => 'ADJUSTMENT_IN', 'quantity' => 1])->assertNotFound();
        $this->assertSame(10, $other->fresh()->currentStock);
    }

    public function test_the_shop_can_see_who_changed_what_and_the_admin_account_is_untouched(): void
    {
        [$owner, $product] = $this->shop();
        $before = $this->admin->fresh()->getAttributes();
        $this->open($owner);
        $this->post(route('products.stock', $product), ['type' => 'ADJUSTMENT_IN', 'quantity' => 0])->assertSessionHasErrors();
        $this->assertSame(0, ActivityLog::query()->where('actionType', 'SALESDOCK_CHANGED_SHOP')->count());
        $this->post(route('products.stock', $product), ['type' => 'ADJUSTMENT_IN', 'quantity' => 1])->assertSessionHasNoErrors();
        $this->post(route('products.stock', $product), ['type' => 'ADJUSTMENT_IN', 'quantity' => 1])->assertSessionHasNoErrors();

        $logs = ActivityLog::query()->where('actionType', 'SALESDOCK_CHANGED_SHOP')->get();
        $this->assertCount(2, $logs);
        $this->assertSame([$owner->tenantId, $this->admin->id, 'INVENTORY', 'Ngozi from SalesDock made a change: Products stock changed'], [$logs[0]->tenantId, $logs[0]->userId, $logs[0]->module, $logs[0]->description]);
        $this->assertSame(1, Notification::query()->where('tenantId', $owner->tenantId)->where('title', 'SalesDock is making changes in your shop')->count());
        $this->assertSame($before, $this->admin->fresh()->getAttributes());
    }

    public function test_admin_pages_keep_working_while_a_shop_is_open_and_leaving_ends_it(): void
    {
        [$owner] = $this->shop();
        $this->open($owner);
        $this->get(route('admin.orders'))->assertOk()->assertDontSee('Leave shop');
        $this->get('/dashboard')->assertOk()->assertSee('Leave shop');

        $this->post(route('admin.open-shop.leave'))->assertRedirect(route('admin.tenants.show', $owner->tenantId));
        $this->get('/dashboard')->assertDontSee('Leave shop');
        $this->get('/orders')->assertRedirect(route('admin.home'));
    }

    public function test_opening_or_leaving_a_shop_retires_forms_from_other_tabs(): void
    {
        [$first] = $this->shop();
        [$second] = $this->shop();
        $this->open($first);
        $token = session()->token();
        $this->open($second);
        $this->assertNotSame($token, $token = session()->token());
        $this->post(route('admin.open-shop.leave'));
        $this->assertNotSame($token, session()->token());
    }

    public function test_paying_support_and_reading_notices_stay_with_the_shop(): void
    {
        [$owner] = $this->shop();
        $note = Notification::query()->create(['tenantId' => $owner->tenantId, 'type' => 'SYSTEM', 'title' => 'Hi', 'message' => 'Hi', 'createdAt' => now()]);
        $this->open($owner);

        $this->post(route('billing.choose'), ['planId' => 'x'])->assertSessionHasErrors('shop');
        $this->post(route('notifications.read'))->assertSessionHasErrors('shop');
        $this->postJson(route('support.store'), ['subject' => 'x', 'message' => 'y'])->assertForbidden();
        $this->get('/support')->assertRedirect(route('admin.support'));
        $this->assertFalse((bool) $note->fresh()->isRead);
    }

    public function test_changing_the_bank_account_needs_the_admins_own_password(): void
    {
        [$owner] = $this->shop();
        $store = StorefrontConfig::query()->create(['tenantId' => $owner->tenantId, 'storeName' => 'Shop', 'bankName' => 'Old Bank', 'bankCode' => '001', 'bankAccount' => '0000000001', 'accountName' => 'Shop', 'updatedAt' => now()]);
        $this->open($owner);

        $this->post(route('settings.update'), ['section' => 'payments', 'bankName' => 'New', 'bankCode' => '058', 'bankAccount' => '0123456789', 'accountName' => 'Shop', 'password' => 'wrong'])->assertSessionHasErrors('password');
        $this->assertSame('0000000001', $store->fresh()->bankAccount);
    }

    public function test_only_a_platform_admin_can_open_a_shop_and_only_at_a_shop_page(): void
    {
        [$owner] = $this->shop();
        [$other] = $this->shop();
        $this->actingAs($owner)->post(route('admin.tenants.open', $other->tenantId))->assertRedirect(route('unauthorized'));
        $this->assertNull(session('open_shop'));

        $this->actingAs($this->admin)->post(route('admin.tenants.open', $owner->tenantId), ['to' => 'https://evil.example/'])->assertSessionHasErrors('to');
        $this->post(route('admin.tenants.open', $owner->tenantId), ['to' => '//evil.example'])->assertSessionHasErrors('to');
        $this->assertNull(session('open_shop'));
    }

    public function test_an_open_shop_left_in_the_session_does_nothing_for_another_account(): void
    {
        [$owner] = $this->shop();
        [$other] = $this->shop();
        $this->withSession(['open_shop' => ['admin' => $this->admin->id, 'shop' => $other->tenantId, 'told' => false]])
            ->actingAs($owner)->get('/dashboard')->assertOk()->assertDontSee('Leave shop');
    }

    private function open(User $owner, ?string $to = null)
    {
        return $this->actingAs($this->admin->fresh())->post(route('admin.tenants.open', $owner->tenantId), array_filter(['to' => $to]))->assertSessionHasNoErrors();
    }

    /**
     * @param  list<string>|null  $features
     * @return array{User, Product}
     */
    private function shop(?array $features = null, ?string $status = 'ACTIVE'): array
    {
        $slug = 'shop-'.Str::lower(Str::random(10));
        $tenant = Tenant::query()->create(['name' => 'Shop '.$slug, 'slug' => $slug, 'email' => $slug.'@example.test', 'profileCompletedAt' => now()]);
        $branch = Branch::query()->create(['tenantId' => $tenant->id, 'name' => 'Ikeja', 'isMain' => true]);
        $role = Role::query()->create(['tenantId' => $tenant->id, 'name' => 'Owner', 'role' => 'ADMIN', 'permissions' => []]);
        $owner = User::query()->create(['tenantId' => $tenant->id, 'branchId' => $branch->id, 'roleId' => $role->id, 'name' => 'Owner', 'email' => $tenant->email, 'isActive' => true]);
        $product = Product::query()->create(['tenantId' => $tenant->id, 'name' => 'Milk', 'sku' => 'MILK', 'price' => 100, 'costPrice' => 50, 'currentStock' => 10]);
        if ($status) {
            $plan = Plan::query()->firstOrCreate(['name' => 'Plan '.md5(serialize($features))], ['tier' => 'STARTER', 'monthlyPrice' => 1000, 'quarterlyPrice' => 3000, 'annualPrice' => 12000, 'maxUsers' => 10, 'maxBranches' => 5, 'maxProducts' => 100, 'features' => $features ?? ['POS Terminal', 'Order Management', 'Basic Inventory', 'Customer Records', 'Refund Management', 'Staff Management', 'Multi-branch Support', 'Role Management', 'Activity Logs'], 'isActive' => true]);
            Subscription::query()->create(['tenantId' => $tenant->id, 'planId' => $plan->id, 'status' => $status, 'billingCycle' => 'MONTHLY', 'currentPeriodStart' => now()->subMonth(), 'currentPeriodEnd' => $status === 'EXPIRED' ? now()->subDay() : now()->addMonth()]);
        }

        return [$owner, $product];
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
