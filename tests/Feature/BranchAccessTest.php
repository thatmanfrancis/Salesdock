<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\DeliveryAccount;
use App\Models\Expense;
use App\Models\Hold;
use App\Models\Notification;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\PurchaseOrder;
use App\Models\Refund;
use App\Models\Role;
use App\Models\StaffPayroll;
use App\Models\StorefrontConfig;
use App\Models\Subscription;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BranchInventory;
use App\Services\DeliveryBooking;
use App\Services\SaleRecorder;
use App\Support\BranchAccess;
use App\Support\Permissions;
use App\Support\PlanFeatures;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class BranchAccessTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as startTransaction;
    }

    /** Runs on SQLite by default, or on a Postgres copy of the real schema when DB_CONNECTION=pgsql. */
    public function beginDatabaseTransaction(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $this->startTransaction();
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $paths = array_values(array_filter(glob(database_path('migrations/*.php')), fn (string $path): bool => ! str_contains($path, 'create_branch_stocks_table')));
            $this->artisan('migrate', ['--path' => $paths, '--realpath' => true, '--no-interaction' => true])->assertExitCode(0);
            Schema::create('branch_stocks', function (Blueprint $table): void {
                $table->string('id')->primary();
                $table->string('tenantId');
                $table->string('branchId');
                $table->string('productId');
                $table->integer('quantity')->default(0);
                $table->timestamp('restockDraftedAt')->nullable();
                $table->timestamp('createdAt')->useCurrent();
                $table->timestamp('updatedAt')->useCurrent();
                $table->unique(['branchId', 'productId']);
            });
            Schema::table('stock_movements', fn (Blueprint $table) => $table->string('branchId')->nullable());
        }
        Http::preventStrayRequests();
        Mail::fake();
    }

    // ── Staff stay in their branch ────────────────────────────────────────

    public function test_a_manager_sees_only_their_branch_on_every_page(): void
    {
        $shop = $this->shop();
        $manager = $this->staff($shop, 'Lekki manager', 'MANAGER', $shop->lekki);
        $here = $this->sale($shop, $shop->lekki, 'Bola Lekki');
        $there = $this->sale($shop, $shop->ikeja, 'Chidi Ikeja');
        $this->staff($shop, 'Ikeja cashier', 'CASHIER', $shop->ikeja);
        $this->staff($shop, 'Lekki cashier', 'CASHIER', $shop->lekki);

        $this->actingAs($manager);
        $this->get('/dashboard')->assertOk()->assertSee('Bola Lekki')->assertDontSee('Chidi Ikeja')->assertDontSee('class="branch-switch"', false);
        $this->get('/orders')->assertOk()->assertSee('Bola Lekki')->assertDontSee('Chidi Ikeja');
        $this->get('/orders?branch='.$shop->ikeja->id)->assertOk()->assertDontSee('Chidi Ikeja');
        $this->get(route('orders.show', $here))->assertOk();
        $this->get(route('orders.show', $there))->assertNotFound();
        $this->get('/staff')->assertOk()->assertSee('Lekki cashier')->assertDontSee('Ikeja cashier');
        $this->get('/refunds')->assertOk()->assertSee('Bola Lekki')->assertDontSee('Chidi Ikeja');
        $this->get('/inventory')->assertOk()->assertSee('Lekki');
        $this->get('/activity-logs')->assertOk();
    }

    public function test_a_manager_cannot_act_on_another_branch(): void
    {
        $shop = $this->shop();
        $manager = $this->staff($shop, 'Lekki manager', 'MANAGER', $shop->lekki);
        $order = $this->sale($shop, $shop->ikeja, 'Chidi');
        $refund = Refund::query()->create(['tenantId' => $shop->tenant->id, 'orderId' => $order->id, 'amount' => 10, 'reason' => 'x', 'status' => 'PENDING']);
        $cashier = $this->staff($shop, 'Ikeja cashier', 'CASHIER', $shop->ikeja);
        $expense = Expense::query()->create(['tenantId' => $shop->tenant->id, 'branchId' => $shop->ikeja->id, 'createdBy' => $shop->owner->id, 'title' => 'Fuel', 'category' => 'OTHER', 'amount' => 5, 'date' => now()]);
        $payroll = StaffPayroll::query()->create(['tenantId' => $shop->tenant->id, 'branchId' => $shop->ikeja->id, 'userId' => $cashier->id, 'period' => '2026-12', 'baseSalary' => 5, 'netPay' => 5]);
        $supplier = Supplier::query()->create(['tenantId' => $shop->tenant->id, 'name' => 'Dangote', 'isActive' => true]);
        $purchase = PurchaseOrder::query()->create(['tenantId' => $shop->tenant->id, 'branchId' => $shop->ikeja->id, 'supplierId' => $supplier->id, 'status' => 'DRAFT', 'urgency' => 'LOW', 'totalCost' => 0]);

        $this->actingAs($manager);
        $this->post(route('orders.void', $order), ['reason' => 'x'])->assertNotFound();
        $this->post(route('refunds.approve', $refund))->assertNotFound();
        $this->post(route('refunds.store'), ['orderId' => $order->id, 'amount' => 5, 'reason' => 'x'])->assertNotFound();
        $this->get(route('staff.show', $cashier))->assertNotFound();
        $this->put(route('staff.update', $cashier), ['name' => 'Taken', 'roleId' => $cashier->roleId, 'branchId' => $shop->lekki->id])->assertNotFound();
        $this->post(route('staff.status', $cashier))->assertNotFound();
        $this->post(route('staff.pin', $cashier))->assertNotFound();
        $this->delete(route('expenses.destroy', $expense))->assertNotFound();
        $this->post(route('payroll.pay', $payroll))->assertNotFound();
        $this->get(route('payroll.print', $payroll))->assertNotFound();
        $this->get(route('inventory.orders.show', $purchase))->assertNotFound();
        $this->post(route('inventory.orders.cancel', $purchase))->assertNotFound();
        $this->post(route('branch.view'), ['branch' => $shop->ikeja->id])->assertForbidden();
        $this->assertSame('PENDING', $refund->fresh()->status);
        $this->assertSame('COMPLETED', $order->fresh()->status);
    }

    #[TestWith(['/settings'])]
    #[TestWith(['/roles'])]
    #[TestWith(['/branches'])]
    #[TestWith(['/billing'])]
    #[TestWith(['/audit-logs'])]
    #[TestWith(['/financials/tax-filings'])]
    public function test_whole_business_pages_are_for_the_owner(string $page): void
    {
        $shop = $this->shop();
        $this->actingAs($this->staff($shop, 'Manager', 'ADMIN', $shop->lekki))->get($page)->assertRedirect(route('unauthorized'));
    }

    public function test_staff_never_given_a_branch_belong_to_the_main_one(): void
    {
        $shop = $this->shop();
        $manager = $this->staff($shop, 'Loose manager', 'MANAGER', null);
        $this->sale($shop, $shop->lekki, 'Bola Lekki');
        $this->sale($shop, $shop->ikeja, 'Chidi Ikeja');

        $this->actingAs($manager)->get('/orders')->assertOk()->assertSee('Chidi Ikeja')->assertDontSee('Bola Lekki');
    }

    public function test_a_manager_adds_and_keeps_staff_in_their_own_branch(): void
    {
        $shop = $this->shop();
        $manager = $this->staff($shop, 'Lekki manager', 'MANAGER', $shop->lekki);
        $cashier = $this->staff($shop, 'Lekki cashier', 'CASHIER', $shop->lekki);

        $this->actingAs($manager)->post(route('staff.store'), ['name' => 'New', 'email' => 'new@example.test', 'password' => 'password1', 'roleId' => $cashier->roleId, 'branchId' => $shop->ikeja->id])->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame($shop->lekki->id, User::query()->where('email', 'new@example.test')->value('branchId'));
        $this->put(route('staff.update', $cashier), ['name' => 'Same', 'roleId' => $cashier->roleId, 'branchId' => $shop->ikeja->id])->assertSessionHasNoErrors();
        $this->put(route('staff.update', $manager), ['name' => 'Me', 'roleId' => $manager->roleId, 'branchId' => $shop->ikeja->id])->assertSessionHasNoErrors();
        $this->assertSame([$shop->lekki->id, $shop->lekki->id], [$cashier->fresh()->branchId, $manager->fresh()->branchId]);
    }

    public function test_managers_change_their_stock_but_not_the_product_or_promotions(): void
    {
        $shop = $this->shop();
        $promo = Promotion::query()->create(['tenantId' => $shop->tenant->id, 'name' => 'Xmas', 'discountType' => 'PERCENTAGE', 'discountValue' => 10, 'startDatetime' => now()->subDay(), 'endDatetime' => now()->addDay(), 'isActive' => true, 'createdBy' => $shop->owner->id]);
        $this->actingAs($this->staff($shop, 'Lekki manager', 'MANAGER', $shop->lekki));

        $this->get('/products')->assertOk()->assertDontSee('Import CSV');
        $this->get(route('products.show', $shop->milk))->assertOk()->assertDontSee('Update product');
        $this->get('/promotions')->assertOk()->assertDontSee('New promotion</button>', false);
        $this->put(route('products.update', $shop->milk), ['name' => 'Milk', 'sku' => 'MILK', 'price' => 1])->assertForbidden();
        $this->post(route('products.deactivate', $shop->milk))->assertForbidden();
        $this->post(route('products.store'), ['name' => 'X', 'sku' => 'X', 'price' => 1])->assertForbidden();
        $this->post(route('promotions.toggle', $promo))->assertForbidden();

        // Whatever branch the form names, the change lands in their own.
        $this->post(route('products.stock', $shop->milk), ['type' => 'ADJUSTMENT_IN', 'quantity' => 5, 'branchId' => $shop->ikeja->id])->assertSessionHasNoErrors();
        $this->post(route('inventory.adjust'), ['productId' => $shop->milk->id, 'type' => 'ADJUSTMENT_OUT', 'quantity' => 2, 'branchId' => $shop->ikeja->id])->assertSessionHasNoErrors();
        $this->assertSame([20, 13], $this->levels($shop));

        $this->post(route('products.transfer', $shop->milk), ['fromBranchId' => $shop->ikeja->id, 'toBranchId' => $shop->lekki->id, 'quantity' => 1])->assertSessionHasErrors('fromBranchId');
        $this->post(route('products.transfer', $shop->milk), ['fromBranchId' => $shop->lekki->id, 'toBranchId' => $shop->ikeja->id, 'quantity' => 3])->assertSessionHasNoErrors();
        $this->assertSame([23, 10], $this->levels($shop));
    }

    public function test_notices_reach_only_the_branch_they_are_about(): void
    {
        $shop = $this->shop();
        $this->sale($shop, $shop->ikeja, 'Chidi');
        $note = Notification::query()->where('tenantId', $shop->tenant->id)->where('title', 'Sale completed')->firstOrFail();
        $this->assertSame($shop->ikeja->id, $note->branchId);

        $lekki = $this->staff($shop, 'Lekki manager', 'MANAGER', $shop->lekki);
        $this->actingAs($lekki)->getJson(route('notifications.unread'))->assertJson(['unread' => 0]);
        $this->post(route('notifications.read-one', $note))->assertNotFound();
        $this->actingAs($this->staff($shop, 'Ikeja manager', 'MANAGER', $shop->ikeja))->getJson(route('notifications.unread'))->assertJson(['unread' => 1]);
        $this->actingAs($shop->owner)->getJson(route('notifications.unread'))->assertJson(['unread' => 1]);
    }

    public function test_a_supervisor_pin_works_only_in_its_own_branch(): void
    {
        $shop = $this->shop();
        $seller = $this->staff($shop, 'Lekki cashier', 'CASHIER', $shop->lekki);
        $this->staff($shop, 'Ikeja boss', 'MANAGER', $shop->ikeja)->forceFill(['pin' => hash('sha256', '4321')])->save();
        $this->staff($shop, 'Lekki boss', 'MANAGER', $shop->lekki)->forceFill(['pin' => hash('sha256', '8765')])->save();
        $hold = $this->hold($shop, $shop->lekki, $seller);

        $this->actingAs($seller)->post(route('pos.void'), ['reason' => 'x', 'pin' => '4321'])->assertSessionHasErrors('pin');
        $this->post(route('pos.void'), ['reason' => 'x', 'pin' => '8765'])->assertSessionHasNoErrors();
        $this->assertSame('CANCELLED', $hold->fresh()->status);
    }

    public function test_clearing_the_register_leaves_other_branches_parked_sales(): void
    {
        $shop = $this->shop();
        $lekki = $this->staff($shop, 'Lekki boss', 'ADMIN', $shop->lekki);
        $there = $this->hold($shop, $shop->ikeja, $shop->owner);
        $here = $this->hold($shop, $shop->lekki, $lekki);

        $this->actingAs($lekki)->get('/pos')->assertOk()->assertSee($here->reference)->assertDontSee($there->reference);
        $this->post(route('pos.holds.drop', $there))->assertNotFound();
        $this->post(route('pos.void'), ['reason' => 'End of day'])->assertSessionHasNoErrors();
        $this->assertSame(['ACTIVE', 'CANCELLED'], [$there->fresh()->status, $here->fresh()->status]);
    }

    // ── The owner's switch ────────────────────────────────────────────────

    public function test_the_owner_switches_between_one_branch_and_all(): void
    {
        $shop = $this->shop();
        $this->sale($shop, $shop->lekki, 'Bola Lekki');
        $this->sale($shop, $shop->ikeja, 'Chidi Ikeja');
        $this->actingAs($shop->owner);

        $this->get('/orders')->assertOk()->assertSee('Bola Lekki')->assertSee('Chidi Ikeja')->assertSee('class="branch-switch"', false);
        $this->get('/dashboard')->assertOk()->assertSee('Your branches today');
        $this->post(route('branch.view'), ['branch' => $shop->lekki->id])->assertSessionHasNoErrors();
        $this->get('/orders')->assertOk()->assertSee('Bola Lekki')->assertDontSee('Chidi Ikeja');
        $this->get('/dashboard')->assertOk()->assertDontSee('Your branches today');
        foreach (['/products', '/inventory', '/refunds', '/staff', '/promotions', '/pos', '/branches', '/settings', '/settings?section=storefront', '/customers', '/notifications', route('products.show', $shop->milk).'?tab=stock'] as $page) {
            $this->get($page)->assertOk();
        }
        $this->post(route('branch.view'), ['branch' => ''])->assertSessionHasNoErrors();
        $this->get('/orders')->assertSee('Chidi Ikeja');
    }

    public function test_the_owner_cannot_open_another_shops_branch(): void
    {
        $shop = $this->shop();
        $other = $this->shop();
        $this->actingAs($shop->owner)->post(route('branch.view'), ['branch' => $other->lekki->id])->assertNotFound();
        $this->withSession(['branch_view' => ['user' => $shop->owner->id, 'tenant' => $shop->tenant->id, 'branch' => $other->lekki->id]])->get('/dashboard')->assertOk()->assertSee('Your branches today');
    }

    public function test_the_owner_sells_from_the_branch_they_chose(): void
    {
        $shop = $this->shop();
        $this->actingAs($shop->owner)->get('/pos')->assertOk()->assertSee('Which branch are you selling from?');
        $this->postJson(route('pos.store'), $this->cart($shop))->assertStatus(422)->assertJsonValidationErrors('cart');

        $this->post(route('branch.view'), ['branch' => $shop->lekki->id]);
        $this->postJson(route('pos.store'), $this->cart($shop))->assertOk();
        $this->assertSame([20, 9], $this->levels($shop));
    }

    public function test_a_new_expense_and_purchase_order_carry_the_branch(): void
    {
        $shop = $this->shop();
        $supplier = Supplier::query()->create(['tenantId' => $shop->tenant->id, 'name' => 'Dangote', 'isActive' => true]);
        $expense = ['title' => 'Fuel', 'category' => 'OTHER', 'amount' => 500, 'date' => '2026-12-30'];
        $purchase = ['supplierId' => $supplier->id, 'urgency' => 'LOW', 'items' => [['productId' => $shop->milk->id, 'quantity' => 1, 'unitCost' => 1]]];

        $this->actingAs($this->staff($shop, 'Lekki manager', 'MANAGER', $shop->lekki));
        $this->post(route('expenses.store'), $expense + ['branchId' => $shop->ikeja->id])->assertSessionHasNoErrors();
        $this->post(route('inventory.orders.store'), $purchase + ['branchId' => $shop->ikeja->id])->assertSessionHasNoErrors();
        $this->assertSame($shop->lekki->id, Expense::query()->where('tenantId', $shop->tenant->id)->value('branchId'));
        $this->assertSame($shop->lekki->id, PurchaseOrder::query()->where('tenantId', $shop->tenant->id)->value('branchId'));

        $this->actingAs($shop->owner);
        $this->post(route('expenses.store'), ['title' => 'Rent'] + $expense + ['branchId' => $shop->ikeja->id])->assertSessionHasNoErrors();
        $this->post(route('expenses.store'), ['title' => 'Lawyer'] + $expense + ['branchId' => ''])->assertSessionHasNoErrors();
        $this->assertSame($shop->ikeja->id, Expense::query()->where('title', 'Rent')->value('branchId'));
        $this->assertNull(Expense::query()->where('title', 'Lawyer')->value('branchId'));
    }

    // ── Pages left open ───────────────────────────────────────────────────

    public function test_a_page_opened_for_another_branch_cannot_save(): void
    {
        $shop = $this->shop();
        $this->actingAs($shop->owner)->post(route('branch.view'), ['branch' => $shop->ikeja->id]);
        $old = BranchAccess::stamp($shop->tenant->id, $shop->ikeja->id);
        $this->post(route('branch.view'), ['branch' => $shop->lekki->id]);

        $change = ['productId' => $shop->milk->id, 'type' => 'ADJUSTMENT_IN', 'quantity' => 1];
        $this->post(route('inventory.adjust'), $change + ['workspace' => $old])->assertSessionHasErrors('branch');
        $this->postJson(route('inventory.adjust'), $change + ['workspace' => $old])->assertStatus(409);
        $this->assertSame([20, 10], $this->levels($shop));
        $this->post(route('inventory.adjust'), $change + ['workspace' => BranchAccess::stamp($shop->tenant->id, $shop->lekki->id)])->assertSessionHasNoErrors();
        $this->assertSame([20, 11], $this->levels($shop));
        $this->get('/dashboard')->assertSee('const stamp = ', false);
    }

    public function test_a_page_opened_for_another_shop_cannot_save(): void
    {
        $shop = $this->shop();
        $other = $this->shop();
        $old = BranchAccess::stamp($other->tenant->id, null);

        $this->actingAs($shop->owner)->postJson(route('customers.store'), ['name' => 'Wrong shop', 'workspace' => $old])->assertStatus(409);
        $this->postJson(route('pos.store'), $this->cart($shop) + ['workspace' => $old])->assertStatus(409);
        $this->post(route('settings.update'), ['section' => 'business', 'name' => 'Oops', 'workspace' => $old])->assertSessionHasErrors('shop');
        $this->assertDatabaseMissing('customers', ['name' => 'Wrong shop']);
    }

    public function test_a_sale_saved_offline_goes_to_the_branch_it_was_made_in(): void
    {
        $shop = $this->shop();
        $this->actingAs($shop->owner)->post(route('branch.view'), ['branch' => $shop->ikeja->id]);
        $made = BranchAccess::stamp($shop->tenant->id, $shop->ikeja->id);
        $this->post(route('branch.view'), ['branch' => $shop->lekki->id]);

        $this->postJson(route('pos.store'), $this->cart($shop) + ['workspace' => $made])->assertOk();
        $this->assertSame([19, 10], $this->levels($shop));

        $faked = $shop->tenant->id.'|'.$shop->ikeja->id.'|'.time().'|'.str_repeat('a', 64);
        $this->postJson(route('pos.store'), $this->cart($shop) + ['workspace' => $faked])->assertOk();
        $this->assertSame([19, 9], $this->levels($shop));
    }

    // ── Shops with one branch ─────────────────────────────────────────────

    public function test_a_shop_with_one_branch_works_as_before(): void
    {
        $shop = $this->shop(lekki: false);
        $manager = $this->staff($shop, 'Manager', 'MANAGER', $shop->ikeja);
        $order = $this->sale($shop, null, 'Online buyer');

        $this->actingAs($manager)->get('/orders')->assertOk()->assertSee('Online buyer');
        $this->get(route('orders.show', $order))->assertOk();
        $this->get('/products')->assertOk()->assertSee('Import CSV');
        $this->get('/settings')->assertOk();
        $this->get('/roles')->assertOk();
        $this->get('/dashboard')->assertOk()->assertDontSee('class="branch-switch"', false)->assertDontSee('class="branch-here"', false);
        $this->put(route('products.update', $shop->milk), ['name' => 'Milk', 'sku' => 'MILK', 'price' => 120, 'availabilityMode' => 'BOTH'])->assertSessionHasNoErrors();
        $this->actingAs($shop->owner)->get('/pos')->assertOk()->assertDontSee('Which branch are you selling from?');
        $this->postJson(route('pos.store'), $this->cart($shop))->assertOk();
        $this->get('/dashboard')->assertOk()->assertDontSee('Your branches today');
    }

    // ── Online orders ─────────────────────────────────────────────────────

    public function test_online_orders_use_the_branch_the_owner_picked(): void
    {
        $shop = $this->shop();
        StorefrontConfig::query()->create(['tenantId' => $shop->tenant->id, 'storeName' => 'Shop', 'isPublic' => true, 'branchId' => $shop->lekki->id, 'bankAccount' => '0123456789', 'bankName' => 'GTB', 'accountName' => 'Shop', 'updatedAt' => now()]);
        $slug = $shop->tenant->slug;

        $this->getJson(route('store.show', $slug).'?q=Milk')->assertOk()->assertJsonPath('products.0.available', true);
        $this->post(route('store.cart.add', $slug), ['productId' => $shop->milk->id, 'qty' => 11])->assertSessionHasErrors('cart');
        $this->post(route('store.cart.add', $slug), ['productId' => $shop->milk->id, 'qty' => 10])->assertSessionHasNoErrors();
        $this->get(route('store.cart', $slug))->assertOk()->assertDontSee('Please lower the quantity');
        $this->post(route('store.checkout.store', $slug), ['customerName' => 'Ada Obi', 'customerEmail' => 'ada@example.test', 'customerPhone' => '08030000000', 'method' => 'TRANSFER', 'deliveryMethod' => 'PICKUP'])->assertSessionHasNoErrors();
        $order = Order::query()->where('tenantId', $shop->tenant->id)->firstOrFail();
        $this->assertSame($shop->lekki->id, $order->branchId);
        $this->getJson(route('store.show', $slug).'?q=Milk')->assertJsonPath('products.0.available', false);
        $this->assertSame(20, $shop->milk->fresh()->currentStock - 10);
        $this->assertSame(30, (int) $shop->milk->fresh()->currentStock);
    }

    public function test_the_owner_picks_the_online_branch_in_settings(): void
    {
        $shop = $this->shop();
        $this->assertSame($shop->ikeja->id, BranchAccess::online($shop->tenant->id));
        $this->actingAs($this->staff($shop, 'Admin', 'ADMIN', $shop->lekki))->post(route('settings.update'), ['section' => 'storefront', 'branchId' => $shop->lekki->id])->assertRedirect(route('unauthorized'));
        StorefrontConfig::query()->create(['tenantId' => $shop->tenant->id, 'storeName' => 'Shop', 'branchId' => $shop->lekki->id, 'updatedAt' => now()]);
        $this->assertSame($shop->lekki->id, BranchAccess::online($shop->tenant->id));
        $shop->lekki->forceFill(['isActive' => false])->save();
        $this->assertSame($shop->ikeja->id, BranchAccess::online($shop->tenant->id));
    }

    public function test_older_online_orders_show_in_the_online_branch_only(): void
    {
        $shop = $this->shop();
        $this->sale($shop, null, 'Old online buyer');
        $this->actingAs($this->staff($shop, 'Ikeja manager', 'MANAGER', $shop->ikeja))->get('/orders')->assertSee('Old online buyer');
        $this->actingAs($this->staff($shop, 'Lekki manager', 'MANAGER', $shop->lekki))->get('/orders')->assertDontSee('Old online buyer');
    }

    public function test_riders_collect_from_the_online_branch_when_it_has_an_address(): void
    {
        $shop = $this->shop();
        $account = new DeliveryAccount(['tenantId' => $shop->tenant->id, 'pickupName' => 'Shop', 'pickupAddress' => 'Old address', 'pickupState' => 'Lagos', 'pickupPhone' => '0801']);
        $this->assertSame('Old address', app(DeliveryBooking::class)->pickupSnapshot($account, $shop->tenant)['address']);
        $this->actingAs($shop->owner)->put(route('branches.update', $shop->ikeja), ['name' => 'Ikeja', 'isMain' => 1, 'address' => '5 Allen Avenue', 'phone' => '0802', 'state' => 'Nowhere'])->assertSessionHasErrors('state');
        $this->put(route('branches.update', $shop->ikeja), ['name' => 'Ikeja', 'isMain' => 1, 'address' => '5 Allen Avenue', 'phone' => '0802', 'state' => 'Ogun'])->assertSessionHasNoErrors();
        $this->assertSame(['name' => $shop->tenant->name.' Ikeja', 'phone' => '0802', 'address' => '5 Allen Avenue', 'state' => 'Ogun'], app(DeliveryBooking::class)->pickupSnapshot($account, $shop->tenant));
    }

    // ── Plan limits and restocking ────────────────────────────────────────

    public function test_on_a_smaller_plan_the_owner_chooses_which_branches_stay_open(): void
    {
        $shop = $this->shop(maxBranches: 2);
        $third = Branch::query()->create(['tenantId' => $shop->tenant->id, 'name' => 'Yaba', 'isMain' => false, 'isActive' => true, 'createdAt' => now()->addMinute()]);
        app(BranchInventory::class)->add($shop->milk, 5, $third->id, 'ADJUSTMENT_IN');
        $seller = $this->staff($shop, 'Yaba seller', 'CASHIER', $third);

        $this->actingAs($seller)->get('/pos')->assertOk()->assertSee('cannot sell because the plan covers fewer branches');
        $this->postJson(route('pos.store'), $this->cart($shop))->assertStatus(422)->assertJsonValidationErrors('cart');

        $this->actingAs($shop->owner)->get('/branches')->assertOk()->assertSee('Choose which branches stay open');
        $this->post(route('branches.keep'), ['keep' => [$shop->lekki->id, $third->id]])->assertSessionHasErrors('branch');
        $this->post(route('branches.keep'), ['keep' => [$third->id]])->assertSessionHasNoErrors();
        $this->assertSame([true, false, true], [(bool) $shop->ikeja->fresh()->isActive, (bool) $shop->lekki->fresh()->isActive, (bool) $third->fresh()->isActive]);
        $this->actingAs($seller)->postJson(route('pos.store'), $this->cart($shop))->assertOk();
        $this->actingAs($this->staff($shop, 'Lekki seller', 'CASHIER', $shop->lekki))->postJson(route('pos.store'), $this->cart($shop))->assertStatus(422);
    }

    public function test_a_trial_sells_from_every_branch_and_a_lapsed_plan_from_the_main_one(): void
    {
        $shop = $this->shop(maxBranches: 1);
        $this->assertSame([$shop->ikeja->id], BranchAccess::selling($shop->tenant->id));
        $subscription = Subscription::query()->where('tenantId', $shop->tenant->id)->firstOrFail();
        $subscription->forceFill(['status' => 'TRIALING', 'trialEndsAt' => now()->addWeek()])->save();
        $this->assertCount(2, BranchAccess::selling($shop->tenant->id));
        $subscription->forceFill(['status' => 'EXPIRED', 'trialEndsAt' => null])->save();
        $this->assertCount(1, BranchAccess::selling($shop->tenant->id));
    }

    public function test_each_branch_gets_its_own_restock_draft(): void
    {
        $shop = $this->shop(features: ['Supplier Management']);
        $shop->tenant->forceFill(['restockDrafts' => true, 'restockAlertEmail' => false, 'restockAlertWhatsApp' => false])->save();
        $supplier = Supplier::query()->create(['tenantId' => $shop->tenant->id, 'name' => 'Dangote', 'isActive' => true, 'restockDrafts' => true]);
        $shop->milk->forceFill(['supplierId' => $supplier->id, 'minThreshold' => 5])->save();
        $this->assertSame(0, PurchaseOrder::query()->where('tenantId', $shop->tenant->id)->count());

        // Lekki runs low while the shop as a whole still has plenty.
        app(BranchInventory::class)->take($shop->milk->fresh(), 7, $shop->lekki->id, 'ADJUSTMENT_OUT');
        $draft = PurchaseOrder::query()->where('tenantId', $shop->tenant->id)->sole();
        $this->assertSame($shop->lekki->id, $draft->branchId);
        $note = Notification::query()->where('tenantId', $shop->tenant->id)->where('type', 'LOW_STOCK')->sole();
        $this->assertSame($shop->lekki->id, $note->branchId);
        $this->assertStringContainsString('at Lekki', $note->message);

        // Moving stock out of a branch counts too, though the total is unchanged.
        app(BranchInventory::class)->transfer($shop->milk->fresh(), $shop->ikeja->id, $shop->lekki->id, 16);
        $this->assertSame(2, PurchaseOrder::query()->where('tenantId', $shop->tenant->id)->count());
        $this->assertNull(BranchStock::query()->where('branchId', $shop->lekki->id)->value('restockDraftedAt'));
    }

    // ── Pages whose SQL only runs on Postgres ─────────────────────────────

    public function test_money_pages_and_searches_stay_in_the_branch(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Needs Postgres.');
        }
        $shop = $this->shop();
        $here = $this->sale($shop, $shop->lekki, 'Bola Lekki', 2);
        $there = $this->sale($shop, $shop->ikeja, 'Chidi Ikeja', 7);
        foreach ([[$shop->lekki->id, 'Lekki fuel'], [$shop->ikeja->id, 'Ikeja fuel'], [null, 'Head office rent']] as [$branch, $title]) {
            Expense::query()->create(['tenantId' => $shop->tenant->id, 'branchId' => $branch, 'createdBy' => $shop->owner->id, 'title' => $title, 'category' => 'OTHER', 'amount' => 30, 'date' => now()]);
        }
        $manager = $this->staff($shop, 'Lekki manager', 'MANAGER', $shop->lekki);
        $ledger = fn (Order $order) => DB::table('sales_ledger')->where('orderId', $order->id)->value('id');

        $check = function () use ($there): void {
            $this->get('/orders?q=i')->assertOk()->assertSee('Bola Lekki')->assertDontSee('Chidi Ikeja');
            $this->get('/refunds?q='.substr($there->id, 0, 6))->assertOk();
            $this->get('/financials/ledger')->assertOk()->assertSee('₦200.00')->assertDontSee('₦700.00')->assertDontSee('₦900.00');
            $this->get('/financials/ledger/report.pdf')->assertOk()->assertSee('Lekki fuel')->assertDontSee('Ikeja fuel')->assertDontSee('Head office rent')->assertDontSee('₦900.00');
            $this->get('/expenses')->assertOk()->assertSee('Lekki fuel')->assertDontSee('Ikeja fuel')->assertDontSee('Head office rent');
            $csv = $this->get('/expenses/export')->assertOk()->streamedContent();
            $this->assertStringContainsString('Lekki fuel', $csv);
            $this->assertStringNotContainsString('Ikeja fuel', $csv);
            $this->get('/analytics')->assertOk()->assertSee('₦200')->assertDontSee('₦700')->assertDontSee('Branch performance');
            $this->get('/analytics/report.pdf')->assertOk()->assertDontSee('Branch performance');
            $this->get('/products?q=milk')->assertOk()->assertSee('Milk');
            $this->get('/inventory?stock=low')->assertOk();
            $this->get('/payroll')->assertOk();
            $this->get('/activity-logs?q=sale')->assertOk();
            $this->get('/staff?q=a')->assertOk();
        };
        $this->actingAs($manager);
        $check();
        $this->get('/analytics?branch='.$shop->ikeja->id)->assertOk()->assertDontSee('₦700');
        $this->get(route('financials.show', $ledger($here)))->assertOk();
        $this->get(route('financials.show', $ledger($there)))->assertNotFound();

        $this->actingAs($shop->owner)->get('/expenses')->assertSee('Head office rent')->assertSee('Whole business');
        $this->get('/analytics')->assertOk()->assertSee('Branch performance');
        $this->get('/financials/ledger')->assertSee('₦900.00');
        // The owner's bell keeps news from every branch, so it is emptied to read only the pages.
        $this->get('/dashboard')->assertSee('₦700.00 collected.');
        Notification::query()->where('tenantId', $shop->tenant->id)->delete();
        $this->post(route('branch.view'), ['branch' => $shop->lekki->id]);
        $check();
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    /** @return object{tenant: Tenant, owner: User, ikeja: Branch, lekki: ?Branch, milk: Product} Ikeja is the main branch with 20 milk; Lekki has 10. */
    private function shop(bool $lekki = true, int $maxBranches = 5, array $features = []): object
    {
        $slug = 'shop-'.Str::lower(Str::random(10));
        $tenant = Tenant::query()->create(['name' => 'Shop '.$slug, 'slug' => $slug, 'email' => $slug.'@example.test', 'profileCompletedAt' => now(), 'isActive' => true]);
        $ikeja = Branch::query()->create(['tenantId' => $tenant->id, 'name' => 'Ikeja', 'isMain' => true, 'isActive' => true, 'createdAt' => now()->subDay()]);
        $second = $lekki ? Branch::query()->create(['tenantId' => $tenant->id, 'name' => 'Lekki', 'isMain' => false, 'isActive' => true]) : null;
        $role = Role::query()->create(['tenantId' => $tenant->id, 'name' => 'Owner', 'role' => 'ADMIN', 'permissions' => []]);
        $owner = User::query()->create(['tenantId' => $tenant->id, 'branchId' => $ikeja->id, 'roleId' => $role->id, 'name' => 'Owner', 'email' => $tenant->email, 'passwordHash' => 'x', 'isActive' => true]);
        $plan = Plan::query()->create(['name' => 'Plan '.Str::random(8), 'tier' => 'STARTER', 'monthlyPrice' => 1000, 'quarterlyPrice' => 3000, 'annualPrice' => 12000, 'maxUsers' => 20, 'maxBranches' => $maxBranches, 'maxProducts' => 100, 'isActive' => true, 'features' => [
            'POS Terminal', 'Order Management', 'Basic Inventory', 'Advanced Inventory', 'Customer Records', 'Refund Management', 'Staff Management', 'Multi-branch Support', 'Role Management', 'Activity Logs', 'Audit Logs',
            'Promotions & Discounts', 'Storefront / Online Store', 'Expense Tracking', 'Financial Reports', 'Payroll Management', 'Advanced Analytics', 'Purchase Orders', 'Supplier Management', 'Tax Management', ...$features,
            ...PlanFeatures::everything(),
        ]]);
        $plan->forceFill(['features' => array_values(array_diff($plan->features, ['Unlimited Branches']))])->save();
        Subscription::query()->create(['tenantId' => $tenant->id, 'planId' => $plan->id, 'status' => 'ACTIVE', 'billingCycle' => 'MONTHLY', 'currentPeriodStart' => now()->subMonth(), 'currentPeriodEnd' => now()->addMonth()]);
        $milk = Product::query()->create(['tenantId' => $tenant->id, 'name' => 'Milk', 'sku' => 'MILK', 'price' => 100, 'costPrice' => 50, 'currentStock' => 0, 'minThreshold' => 2, 'vatRateOverride' => 0, 'category' => 'General', 'isActive' => true, 'availabilityMode' => 'BOTH']);
        $stock = new BranchInventory;
        $stock->add($milk, 20, $ikeja->id, 'ADJUSTMENT_IN');
        if ($second) {
            $stock->add($milk, 10, $second->id, 'ADJUSTMENT_IN');
        }

        return (object) ['tenant' => $tenant, 'owner' => $owner, 'ikeja' => $ikeja, 'lekki' => $second, 'milk' => $milk->fresh()];
    }

    private function staff(object $shop, string $name, string $level, ?Branch $branch): User
    {
        $role = Role::query()->firstOrCreate(['tenantId' => $shop->tenant->id, 'name' => 'Test '.$level], ['role' => $level, 'permissions' => $level === 'CASHIER' ? Permissions::defaults('Cashier') : array_fill_keys(Permissions::KEYS, true)]);

        return User::query()->create(['tenantId' => $shop->tenant->id, 'branchId' => $branch?->id, 'roleId' => $role->id, 'name' => $name, 'email' => Str::random(12).'@example.test', 'passwordHash' => 'x', 'isActive' => true]);
    }

    private function sale(object $shop, ?Branch $branch, string $customer, int $qty = 1): Order
    {
        return app(SaleRecorder::class)->sell($shop->tenant->id, [['productId' => $shop->milk->id, 'qty' => $qty]], ['branchId' => $branch?->id, 'channel' => $branch ? 'POS' : 'ONLINE', 'method' => 'CASH', 'customerName' => $customer]);
    }

    private function hold(object $shop, Branch $branch, User $cashier): Hold
    {
        $order = app(SaleRecorder::class)->sell($shop->tenant->id, [['productId' => $shop->milk->id, 'qty' => 1]], ['branchId' => $branch->id, 'cashierId' => $cashier->id, 'method' => 'CASH', 'complete' => false]);

        return Hold::query()->create(['tenantId' => $shop->tenant->id, 'orderId' => $order->id, 'cashierId' => $cashier->id, 'reference' => 'Parked in '.$branch->name, 'status' => 'ACTIVE', 'expiresAt' => now()->addHour()]);
    }

    private function cart(object $shop): array
    {
        return ['qty' => [$shop->milk->id => 1], 'method' => 'CASH'];
    }

    /** @return array{int, int} Milk at Ikeja, then at Lekki. */
    private function levels(object $shop): array
    {
        $quantities = (new BranchInventory)->quantities($shop->milk->fresh());

        return [$quantities[$shop->ikeja->id] ?? 0, $quantities[$shop->lekki->id] ?? 0];
    }
}
