<?php

namespace Tests\Feature;

use App\Http\Middleware\ShareWorkspace;
use App\Models\PlatformSetting;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantRegistration;
use App\Models\User;
use App\Services\ZohoWhatsApp;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class MetaWhatsAppTest extends TestCase
{
    private const ENDPOINT = 'https://graph.facebook.com/v27.0/12345/messages';

    private const MAIL = 'https://api.zeptomail.com/v1.1/email';

    protected function setUp(): void
    {
        parent::setUp();
        $paths = array_values(array_filter(glob(database_path('migrations/*.php')), fn (string $path): bool => ! str_contains($path, 'create_branch_stocks_table')));
        $this->artisan('migrate', ['--path' => $paths, '--realpath' => true, '--no-interaction' => true])->assertExitCode(0);
        config(['services.turnstile.site_key' => '', 'services.turnstile.secret' => '',
            'services.zeptomail.key' => 'fake-mail-key', 'services.zeptomail.from' => 'support@example.test']);
        Http::preventStrayRequests();
    }

    public function test_signup_hides_whatsapp_until_it_is_fully_set_up(): void
    {
        $this->get(route('register'))->assertOk()->assertDontSee('name="channel"', false);
        $this->enableMeta(['otp_template' => '']);
        $this->get(route('register'))->assertOk()->assertDontSee('name="channel"', false);
        $this->enableMeta(['enabled' => false]);
        $this->get(route('register'))->assertOk()->assertDontSee('name="channel"', false);
        $this->enableMeta();
        $this->get(route('register'))->assertOk()->assertSee('name="channel"', false)->assertSee('name="phone"', false);
    }

    public function test_choosing_whatsapp_while_it_is_off_sends_the_code_by_email(): void
    {
        Http::fake([self::MAIL => Http::response(['message' => 'Accepted'])]);

        $this->signUp(['channel' => 'whatsapp', 'phone' => '08030000000'])->assertSessionHasNoErrors();

        $signup = TenantRegistration::query()->firstOrFail();
        $this->assertSame('email', $signup->verificationChannel);
        $this->assertNull($signup->phone);
        Http::assertSentCount(1);
    }

    public function test_signup_code_goes_to_whatsapp_and_verifies_the_phone(): void
    {
        $this->enableMeta();
        Http::fake([self::ENDPOINT => Http::response(['messages' => [['id' => 'wamid.1']]])]);

        $this->signUp(['channel' => 'whatsapp', 'phone' => '0803 000 0000'])->assertRedirect(route('register.verification'))->assertSessionHasNoErrors();

        Http::assertSentCount(1);
        $sent = Http::recorded()->first()[0];
        $code = $sent['template']['components'][0]['parameters'][0]['text'];
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertSame(['name' => 'signup_code', 'language' => ['code' => 'en_US'], 'components' => [
            ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $code]]],
            ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $code]]],
        ]], $sent['template']);
        $this->assertSame('2348030000000', $sent['to']);

        $this->get(route('register.verification'))->assertOk()->assertSee('number ending in 0000')->assertSee('Send a new code on WhatsApp');
        $this->post(route('register.verify-otp'), ['email' => 'sample@example.test', 'otp' => $code])->assertRedirect(route('register.complete'));
        $signup = TenantRegistration::query()->firstOrFail();
        $this->assertNotNull($signup->phoneVerifiedAt);
        $this->assertFalse($signup->emailVerified);
        $this->assertSame('+2348030000000', Tenant::query()->firstOrFail()->phone);
        $this->assertAuthenticated();
    }

    public function test_code_is_emailed_when_whatsapp_fails(): void
    {
        $this->enableMeta();
        Http::fake([
            self::ENDPOINT => Http::response(['error' => ['code' => 131026, 'message' => 'Undeliverable']], 400),
            self::MAIL => Http::response(['message' => 'Accepted']),
        ]);

        $this->signUp(['channel' => 'whatsapp', 'phone' => '08030000000'])
            ->assertSessionHas('status', 'WhatsApp did not go through, so we emailed your code instead.');

        $mail = Http::recorded(fn (ClientRequest $request): bool => $request->url() === self::MAIL)->first()[0];
        preg_match('/letter-spacing:5px;">(\d{6})</', $mail['htmlbody'], $matches);
        $this->post(route('register.verify-otp'), ['email' => 'sample@example.test', 'otp' => $matches[1]])->assertRedirect(route('register.complete'));
        $signup = TenantRegistration::query()->firstOrFail();
        $this->assertTrue($signup->emailVerified);
        $this->assertNull($signup->phoneVerifiedAt);
    }

    public function test_someone_waiting_on_whatsapp_can_switch_to_email(): void
    {
        $this->enableMeta();
        Http::fake([self::ENDPOINT => Http::response(['messages' => [['id' => 'wamid.1']]]), self::MAIL => Http::response(['message' => 'Accepted'])]);
        $this->signUp(['channel' => 'whatsapp', 'phone' => '08030000000']);

        $this->travel(2)->minutes();
        $this->post(route('register.resend'), ['email' => 'sample@example.test'])->assertRedirect(route('register.verification'));

        $this->assertSame('email', TenantRegistration::query()->firstOrFail()->verificationChannel);
        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === self::MAIL);
    }

    #[TestWith([''])]
    #[TestWith(['123'])]
    #[TestWith(['+44 7700 900123'])]
    public function test_whatsapp_codes_need_a_nigerian_mobile_number(string $phone): void
    {
        $this->enableMeta();
        Http::fake();

        $this->signUp(['channel' => 'whatsapp', 'phone' => $phone])->assertSessionHasErrors('phone');

        $this->assertSame(0, TenantRegistration::query()->count());
        Http::assertNothingSent();
    }

    public function test_meta_is_used_before_zoho_for_alerts(): void
    {
        $this->enableMeta(['restock_template' => 'low_stock_alert']);
        PlatformSetting::writeZohoCpaas(['enabled' => true, 'api_key' => 'k', 'from_number' => '08010000000']);
        Http::fake([self::ENDPOINT => Http::response(['messages' => [['id' => 'wamid.1']]])]);

        $this->assertTrue(app(ZohoWhatsApp::class)->sendRestockAlert('08030000000', ['shop' => 'My Shop']));
        Http::assertSentCount(1);
    }

    public function test_keys_are_encrypted_masked_and_shown_only_after_the_admin_password(): void
    {
        $this->actingAs($this->user('SUPER_ADMIN'));
        $this->post(route('admin.settings.meta'), ['meta_enabled' => '1'])->assertSessionHasErrors('meta_enabled');
        $this->post(route('admin.settings.meta'), ['meta_enabled' => '1', 'meta_phone_number_id' => '9988776655', 'meta_access_token' => 'EAAsecret1234', 'meta_otp_template' => 'signup_code'])->assertSessionHasNoErrors();
        $this->post(route('admin.settings.meta'), ['meta_enabled' => '1', 'meta_otp_template' => ''])->assertSessionHasNoErrors();

        $saved = PlatformSetting::metaWhatsApp();
        $this->assertSame(['9988776655', 'EAAsecret1234', ''], [$saved['phone_number_id'], $saved['access_token'], $saved['otp_template']]);
        $this->assertStringNotContainsString('EAAsecret1234', (string) DB::table('platform_settings')->where('key', 'metaWhatsApp')->value('value'));
        $this->get(route('admin.settings'))->assertOk()->assertSee('View saved keys')->assertDontSee('EAAsecret1234')->assertDontSee('9988776655');

        $this->postJson(route('admin.settings.meta.reveal'), ['password' => 'wrong'])->assertUnprocessable()->assertJsonMissingPath('access_token');
        $this->postJson(route('admin.settings.meta.reveal'), ['password' => 'test-password'])->assertOk()
            ->assertJson(['access_token' => 'EAAsecret1234', 'phone_number_id' => '9988776655'])
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_shop_owners_cannot_view_change_or_test_the_keys(): void
    {
        $this->enableMeta();
        $this->withoutMiddleware(ShareWorkspace::class);
        $this->actingAs($this->user('ADMIN'));

        $this->postJson(route('admin.settings.meta.reveal'), ['password' => 'test-password'])->assertForbidden();
        $this->postJson(route('admin.settings.meta'), [])->assertForbidden();
        $this->postJson(route('admin.settings.meta.test'), [])->assertForbidden();
        $this->assertTrue(PlatformSetting::metaWhatsApp()['enabled']);
    }

    public function test_admin_test_message_reports_what_meta_said(): void
    {
        $this->enableMeta();
        $this->actingAs($this->user('SUPER_ADMIN'));
        Http::fake([self::ENDPOINT => Http::sequence()
            ->push(['error' => ['code' => 132001, 'message' => 'Template name does not exist']], 404)
            ->push(['messages' => [['id' => 'wamid.1']]])]);
        $payload = ['meta_test_message' => 'otp', 'meta_test_phone' => '08030000000'];

        $this->post(route('admin.settings.meta.test'), $payload)->assertSessionHasErrors(['meta_test_phone' => 'Meta did not accept the message: Template name does not exist']);
        $this->post(route('admin.settings.meta.test'), $payload)->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->post(route('admin.settings.meta.test'), ['meta_test_message' => 'restock'] + $payload)->assertSessionHasErrors('meta_test_phone');
        Http::assertSentCount(2);
    }

    public function test_order_templates_are_saved_and_can_be_tested(): void
    {
        $this->actingAs($this->user('SUPER_ADMIN'));
        Http::fake([self::ENDPOINT => Http::response(['messages' => [['id' => 'wamid.1']]])]);
        $this->post(route('admin.settings.meta'), ['meta_enabled' => '1', 'meta_phone_number_id' => '12345', 'meta_access_token' => 'test-token',
            'meta_order_placed_template' => 'order_received', 'meta_order_paid_template' => 'order_payment_confirmed'])->assertSessionHasNoErrors();
        $this->get(route('admin.settings'))->assertOk()->assertSee('value="order_received"', false)->assertSee('value="order_payment_confirmed"', false);

        foreach (['order_placed' => 'order_received', 'order_paid' => 'order_payment_confirmed'] as $message => $template) {
            $this->post(route('admin.settings.meta.test'), ['meta_test_message' => $message, 'meta_test_phone' => '08030000000'])->assertSessionHasNoErrors();
            Http::assertSent(fn (ClientRequest $request): bool => $request['template']['name'] === $template && count($request['template']['components'][0]['parameters']) === 4);
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function enableMeta(array $overrides = []): void
    {
        PlatformSetting::writeMetaWhatsApp($overrides + ['enabled' => true, 'phone_number_id' => '12345', 'access_token' => 'test-token', 'otp_template' => 'signup_code']);
    }

    /**
     * @param  array<string, string>  $extra
     */
    private function signUp(array $extra): TestResponse
    {
        return $this->post(route('register'), $extra + ['businessName' => 'Sample shop', 'email' => 'sample@example.test',
            'password' => 'Sample-password', 'password_confirmation' => 'Sample-password']);
    }

    private function user(string $roleType): User
    {
        $tenant = Tenant::query()->create(['name' => 'My Shop', 'slug' => 'my-shop']);
        $role = Role::query()->create(['tenantId' => $tenant->id, 'name' => $roleType, 'role' => $roleType, 'permissions' => []]);

        return User::query()->create(['tenantId' => $tenant->id, 'roleId' => $role->id, 'name' => 'Admin', 'email' => strtolower($roleType).'@example.test',
            'passwordHash' => bcrypt('test-password'), 'pin' => hash('sha256', '7391'), 'pinIsDefault' => false]);
    }
}
