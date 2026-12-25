<?php

namespace Tests\Feature;

use App\Http\Middleware\ShareWorkspace;
use App\Models\PlatformSetting;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Services\RestockWatcher;
use App\Services\SupplierMessenger;
use App\Services\ZohoWhatsApp;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ZohoCpaasWhatsAppTest extends TestCase
{
    private const ENDPOINT = 'https://cpaas.zoho.com/v1.1/whatsapp';

    protected function setUp(): void
    {
        parent::setUp();
        $paths = array_values(array_filter(glob(database_path('migrations/*.php')), fn (string $path): bool => ! str_contains($path, 'create_branch_stocks_table')));
        $this->artisan('migrate', ['--path' => $paths, '--realpath' => true, '--no-interaction' => true])->assertExitCode(0);
        config(['services.zeptomail.key' => '', 'services.zeptomail.from' => '', 'services.meta_whatsapp.enabled' => false]);
        Http::preventStrayRequests();
    }

    public function test_alerts_and_purchase_orders_use_cpaas_even_when_meta_is_enabled(): void
    {
        $this->enableCpaas();
        config(['services.meta_whatsapp.enabled' => true]);
        Http::fake([self::ENDPOINT => Http::response(['status' => 'success', 'data' => ['message_id' => 'm1']])]);

        $whatsapp = app(ZohoWhatsApp::class);
        $this->assertTrue($whatsapp->sendRestockAlert('0803 000 0000', ['shop' => 'My Shop', 'stock' => '0', 'order_ref' => 'ABC']));
        $this->assertTrue($whatsapp->sendPurchaseOrder('08030000000', ['shop' => "My\nShop", 'owner_phone' => '']));

        Http::assertSentCount(2);
        Http::assertSent(fn (ClientRequest $request): bool => $request->hasHeader('Authorization', 'Zoho-enczapikey test-key')
            && $request['from'] === '+2348010000000' && $request['to'] === '+2348030000000'
            && $request['template_alias'] === 'low_stock_alert'
            && $request['merge_info'] === ['shop' => 'My Shop', 'stock' => '0', 'order_ref' => 'ABC']
            && $request['client_reference'] === 'ABC');
        Http::assertSent(fn (ClientRequest $request): bool => $request['template_alias'] === 'purchase_order'
            && $request['merge_info'] === ['shop' => 'My Shop', 'owner_phone' => '—']);
    }

    public function test_a_rejected_message_is_reported_as_not_sent(): void
    {
        $this->enableCpaas();
        Http::fake([self::ENDPOINT => Http::response(['error' => ['code' => 'TM_4001']], 401)]);

        $this->assertFalse(app(ZohoWhatsApp::class)->sendRestockAlert('08030000000', ['shop' => 'My Shop']));
    }

    public function test_salesiq_purchase_order_does_not_borrow_the_low_stock_template(): void
    {
        PlatformSetting::writeZohoWhatsApp([
            'enabled' => true, 'client_id' => 'c', 'client_secret' => 's', 'refresh_token' => 'r',
            'screen_name' => 'n', 'app_id' => '1', 'department_id' => '2', 'restock_template_id' => 'restock',
        ]);
        Http::fake();

        $this->assertFalse(app(ZohoWhatsApp::class)->sendPurchaseOrder('08030000000', ['shop' => 'My Shop']));
        Http::assertNothingSent();
    }

    public function test_low_stock_alerts_the_owner_but_not_the_supplier(): void
    {
        $this->enableCpaas();
        Http::fake([self::ENDPOINT => Http::response(['status' => 'success'])]);
        $this->withoutDefer();
        [$tenant, $supplier] = $this->shopWithSupplier();
        $product = $this->lowProduct($tenant, $supplier);

        app(RestockWatcher::class)->check($product->id);

        $this->assertSame(1, PurchaseOrder::query()->where('supplierId', $supplier->id)->count());
        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $request): bool => $request['to'] === '+2348030000001'
            && $request['template_alias'] === 'low_stock_alert' && $request['merge_info']['product'] === 'Rice');
    }

    public function test_supplier_receives_the_purchase_order_once_the_owner_sends_it(): void
    {
        $this->enableCpaas();
        Http::fake([self::ENDPOINT => Http::response(['status' => 'success'])]);
        [$tenant, $supplier] = $this->shopWithSupplier();
        $product = $this->lowProduct($tenant, $supplier);
        $order = PurchaseOrder::query()->create(['tenantId' => $tenant->id, 'supplierId' => $supplier->id, 'status' => 'DRAFT', 'urgency' => 'LOW', 'totalCost' => 500]);
        PurchaseOrderItem::query()->create(['purchaseOrderId' => $order->id, 'productId' => $product->id, 'quantityOrdered' => 5, 'quantityReceived' => 0, 'unitCost' => 100, 'lineTotal' => 500, 'createdAt' => now()]);

        $this->assertSame('whatsapp', app(SupplierMessenger::class)->sendPurchaseOrder($order, $supplier, $tenant));
        Http::assertSent(fn (ClientRequest $request): bool => $request['to'] === '+2348030000002'
            && $request['template_alias'] === 'purchase_order' && $request['merge_info']['items'] === '5 × Rice');
    }

    public function test_only_platform_admins_can_change_or_test_the_settings(): void
    {
        $this->post(route('admin.settings.cpaas'))->assertRedirect('/login');
        $this->post(route('admin.settings.cpaas.test'))->assertRedirect('/login');
        $this->withoutMiddleware(ShareWorkspace::class);
        [$tenant] = $this->shopWithSupplier();
        $this->actingAs($this->user($tenant, 'ADMIN'))->post(route('admin.settings.cpaas'), ['cpaas_enabled' => '1'])->assertForbidden();
        $this->assertFalse(PlatformSetting::zohoCpaas()['enabled']);
    }

    public function test_platform_admin_saves_settings_and_sends_a_test(): void
    {
        [$tenant] = $this->shopWithSupplier();
        $this->actingAs($this->user($tenant, 'SUPER_ADMIN', true));

        $this->post(route('admin.settings.cpaas'), ['cpaas_enabled' => '1'])->assertSessionHasErrors(['cpaas_api_key', 'cpaas_from_number']);
        $this->post(route('admin.settings.cpaas.test'), ['cpaas_test_phone' => '08030000000'])->assertSessionHasErrors('cpaas_test_phone');
        $this->post(route('admin.settings.cpaas'), ['cpaas_enabled' => '1', 'cpaas_api_key' => 'secret-key-1234', 'cpaas_from_number' => '08010000000'])->assertSessionHasNoErrors();
        $this->post(route('admin.settings.cpaas'), ['cpaas_enabled' => '1', 'cpaas_api_key' => ''])->assertSessionHasNoErrors();
        $this->assertSame('secret-key-1234', PlatformSetting::zohoCpaas()['api_key']);
        $this->get(route('admin.settings'))->assertOk()->assertSee('WhatsApp (Zoho CPaaS)')->assertDontSee('secret-key-1234');

        Http::fake([self::ENDPOINT => Http::response(['status' => 'success'])]);
        $this->post(route('admin.settings.cpaas.test'), ['cpaas_test_phone' => '08030000000'])->assertSessionHasNoErrors()->assertSessionHas('status');
        Http::assertSentCount(1);
    }

    private function enableCpaas(): void
    {
        PlatformSetting::writeZohoCpaas(['enabled' => true, 'api_key' => 'test-key', 'from_number' => '08010000000']);
    }

    /**
     * @return array{0: Tenant, 1: Supplier}
     */
    private function shopWithSupplier(): array
    {
        $tenant = Tenant::query()->create(['name' => 'My Shop', 'slug' => 'my-shop', 'phone' => '08030000001', 'restockDrafts' => true]);
        $supplier = Supplier::query()->create(['tenantId' => $tenant->id, 'name' => 'Ada Foods', 'contactWhatsapp' => '08030000002', 'isActive' => true, 'restockDrafts' => true]);

        return [$tenant, $supplier];
    }

    private function lowProduct(Tenant $tenant, Supplier $supplier): Product
    {
        DB::table('plans')->insert(['id' => 'plan-test', 'name' => 'Test', 'tier' => 'STARTER', 'monthlyPrice' => 0, 'quarterlyPrice' => 0,
            'annualPrice' => 0, 'features' => json_encode(['Supplier Management']), 'updatedAt' => now()]);
        Subscription::query()->create(['tenantId' => $tenant->id, 'planId' => 'plan-test', 'status' => 'ACTIVE',
            'currentPeriodStart' => now(), 'currentPeriodEnd' => now()->addMonth()]);

        return Product::withoutEvents(fn (): Product => Product::query()->forceCreate([
            'id' => 'product-test',
            'tenantId' => $tenant->id, 'supplierId' => $supplier->id, 'name' => 'Rice', 'sku' => 'RICE', 'isActive' => true,
            'currentStock' => 1, 'minThreshold' => 5, 'costPrice' => 100, 'price' => 150,
        ]));
    }

    private function user(Tenant $tenant, string $roleType, bool $superAdmin = false): User
    {
        $role = Role::query()->create(['tenantId' => $tenant->id, 'name' => $roleType, 'role' => $roleType, 'permissions' => []]);
        $user = User::query()->create(['tenantId' => $tenant->id, 'roleId' => $role->id, 'name' => 'Admin', 'email' => strtolower($roleType).'@example.test',
            'passwordHash' => bcrypt('test-password'), 'pin' => hash('sha256', '7391'), 'pinIsDefault' => false]);
        $user->forceFill(['isSuperAdmin' => $superAdmin])->save();

        return $user;
    }
}
