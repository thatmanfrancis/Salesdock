<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\Role;
use App\Models\StorefrontConfig;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StorefrontSettingsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $paths = array_values(array_filter(glob(database_path('migrations/*.php')), fn (string $path): bool => ! str_contains($path, 'create_branch_stocks_table')));
        $this->artisan('migrate', ['--path' => $paths, '--realpath' => true, '--no-interaction' => true])->assertExitCode(0);
        Http::preventStrayRequests();
        Http::fake(['api.paystack.co/bank?*' => Http::response(['status' => true, 'data' => [['code' => '035', 'name' => 'Wema Bank']]])]);
    }

    public function test_live_store_shows_its_link_with_ways_to_share_it(): void
    {
        $owner = $this->owner(['isPublic' => true]);

        $this->actingAs($owner)->get(route('settings', ['section' => 'storefront']))->assertOk()
            ->assertSee(route('store.show', 'test-shop'))
            ->assertSee('Live')->assertSee('Open store')->assertSee('Share on WhatsApp');
    }

    public function test_hidden_store_says_so_and_offers_no_dead_link_to_share(): void
    {
        $owner = $this->owner(['isPublic' => false]);

        $this->actingAs($owner)->get(route('settings', ['section' => 'storefront']))->assertOk()
            ->assertSee('Hidden')->assertDontSee('Open store')->assertDontSee('Share on WhatsApp');
    }

    public function test_banner_and_accent_colour_are_saved_and_shown_again(): void
    {
        Storage::fake('public');
        $owner = $this->owner(['isPublic' => true, 'bankCode' => '035', 'bankAccount' => '0123456789', 'paystackSubaccountCode' => 'ACCT_test']);

        $this->actingAs($owner)->post(route('settings.update'), [
            'section' => 'storefront', 'storeName' => 'Test shop', 'accentColor' => '#2563eb', 'isPublic' => '1',
            'bankCode' => '035', 'bankAccount' => '0123456789', 'banner' => UploadedFile::fake()->image('front.png', 1600, 400),
        ])->assertSessionHasNoErrors()->assertRedirect(route('settings', ['section' => 'storefront']));

        $store = StorefrontConfig::query()->where('tenantId', $owner->tenantId)->firstOrFail();
        $this->assertSame('#2563eb', $store->accentColor);
        $this->assertCount(1, Storage::disk('public')->allFiles('shops/'.$owner->tenantId));
        $this->actingAs($owner)->get(route('settings', ['section' => 'storefront']))->assertOk()
            ->assertSee('src="'.$store->bannerImageUrl.'"', false)
            ->assertSee('data-swatch="#2563eb" aria-label="Blue" title="Blue" aria-pressed="true"', false);
    }

    private function owner(array $store): User
    {
        $tenant = Tenant::query()->create(['name' => 'Test shop', 'slug' => 'test-shop', 'email' => 'shop@example.test', 'isActive' => true]);
        $role = Role::query()->create(['tenantId' => $tenant->id, 'name' => 'Owner', 'role' => 'ADMIN', 'permissions' => []]);
        PlatformSetting::writePayment(['provider' => 'paystack', 'platform_split' => 0.015, 'paystack' => ['secret_key' => 'sk_test_example']]);
        $plan = Plan::query()->forceCreate(['name' => 'Test plan', 'tier' => 'PROFESSIONAL', 'monthlyPrice' => 1000, 'quarterlyPrice' => 3000, 'annualPrice' => 12000, 'features' => ['Storefront / Online Store']]);
        Subscription::query()->create(['tenantId' => $tenant->id, 'planId' => $plan->id, 'status' => 'ACTIVE', 'currentPeriodStart' => now(), 'currentPeriodEnd' => now()->addMonth()]);
        StorefrontConfig::query()->forceCreate($store + ['updatedAt' => now(), 'tenantId' => $tenant->id, 'storeName' => 'Test shop']);

        return User::query()->create(['tenantId' => $tenant->id, 'roleId' => $role->id, 'name' => 'Owner', 'email' => $tenant->email, 'passwordHash' => Hash::make('test-password')]);
    }
}
