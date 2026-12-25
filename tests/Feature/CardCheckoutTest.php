<?php

namespace Tests\Feature;

use App\Http\Middleware\ShareWorkspace;
use App\Models\BillingInvoice;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\RecurringBilling;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CardCheckoutTest extends TestCase
{
    private const KEY = 'FLWSECK_TESTabcdef123456';

    private const CARD = ['cardNumber' => '5531 8866 5214 2950', 'expiry' => '09/32', 'cvv' => '564'];

    private User $owner;

    private BillingInvoice $invoice;

    /** @var list<array<string, mixed>> */
    private array $charges = [];

    /** @var list<mixed> */
    private array $chargeReplies = [];

    /** @var array<string, mixed>|null */
    private ?array $verification = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('t', 32)), 'services.zeptomail.key' => '', 'services.zeptomail.from' => '']);
        $paths = array_values(array_filter(glob(database_path('migrations/*.php')), fn (string $path): bool => ! str_contains($path, 'create_branch_stocks_table')));
        $this->artisan('migrate', ['--path' => $paths, '--realpath' => true, '--no-interaction' => true])->assertExitCode(0);
        $this->withoutMiddleware(ShareWorkspace::class);

        $tenant = Tenant::query()->create(['name' => 'Shop', 'slug' => 'shop', 'email' => 'owner@example.test', 'isActive' => true]);
        $role = Role::query()->create(['tenantId' => $tenant->id, 'name' => 'Owner', 'role' => 'ADMIN', 'permissions' => []]);
        $this->owner = User::query()->create(['tenantId' => $tenant->id, 'roleId' => $role->id, 'name' => 'Owner', 'email' => $tenant->email]);
        $plan = Plan::query()->create(['name' => 'Grower', 'tier' => 'PROFESSIONAL', 'monthlyPrice' => 1000, 'quarterlyPrice' => 3000, 'annualPrice' => 12000, 'features' => [], 'updatedAt' => now()]);
        Subscription::query()->create(['tenantId' => $tenant->id, 'planId' => $plan->id, 'status' => 'TRIALING', 'currentPeriodStart' => now(), 'currentPeriodEnd' => now()->addMonth(), 'trialEndsAt' => now()->addMonth(), 'updatedAt' => now()]);
        $this->invoice = BillingInvoice::query()->create(['tenantId' => $tenant->id, 'invoiceNumber' => 'INV-card', 'billingCycle' => 'MONTHLY', 'amount' => 1000,
            'gateway' => 'FLUTTERWAVE', 'gatewayRef' => $plan->id, 'periodStart' => now(), 'periodEnd' => now()->addMonth(), 'dueDate' => now()->addMinutes(30)]);
        $this->settings();
        $this->fakeFlutterwave();
    }

    public function test_card_form_appears_only_when_switched_on_and_blocks_outside_scripts(): void
    {
        $page = $this->actingAs($this->owner)->get(route('billing.pay', $this->invoice))->assertOk()
            ->assertSee('data-card-pay', false)->assertSee('Card number')->assertSee('Renew automatically')->assertSee('Bank transfer');
        $this->assertStringContainsString("script-src 'self' 'unsafe-inline';", (string) $page->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));

        $this->settings(cardForm: false);
        $this->get(route('billing.pay', $this->invoice))->assertOk()->assertDontSee('data-card-pay', false)->assertSee('Pay with Flutterwave');
        $this->charge()->assertUnprocessable();
        $this->assertSame([], $this->charges);
    }

    public function test_paystack_keeps_its_hosted_checkout(): void
    {
        $this->settings(provider: 'paystack');

        $this->actingAs($this->owner)->get(route('billing.pay', $this->invoice))->assertOk()->assertDontSee('data-card-pay', false)->assertSee('Pay with Paystack');
    }

    public function test_pin_and_otp_payment_activates_the_plan_with_consented_renewal(): void
    {
        $this->chargeReplies = [$this->step(['mode' => 'pin', 'fields' => ['pin']]), $this->step(['mode' => 'otp'], ['id' => 55, 'flw_ref' => 'FLW-1', 'status' => 'pending', 'processor_response' => 'Enter the OTP'])];
        $this->actingAs($this->owner);
        $first = $this->charge(['autoRenew' => 1, 'authorizationVersion' => RecurringBilling::TERMS_VERSION])->assertOk()->assertJsonPath('next', 'pin');
        $second = $this->charge(['pin' => '3310', 'attempt' => $first->json('attempt')])->assertOk()->assertJsonPath('next', 'otp')->assertJsonPath('message', 'Enter the OTP');
        $this->assertSame($this->charges[0]['tx_ref'], $this->charges[1]['tx_ref']);
        $this->assertSame(['mode' => 'pin', 'pin' => '3310'], $this->charges[1]['authorization']);
        $this->assertSame('5531886652142950', $this->charges[1]['card_number']);
        $this->assertEquals(1000, $this->charges[1]['amount']);
        $this->assertSame('PENDING', $this->invoice->fresh()->status);

        $this->verified('successful');
        $done = $this->postJson(route('billing.card.otp', 'INV-card'), ['otp' => '12345', 'attempt' => $second->json('attempt')])->assertOk()->assertJsonPath('next', 'done');
        $this->get($done->json('url'))->assertRedirect(route('billing'));

        $subscription = Subscription::query()->firstOrFail();
        $this->assertSame('PAID', $this->invoice->fresh()->status);
        $this->assertSame('ACTIVE', $subscription->status);
        $this->assertTrue($subscription->autoRenew);
        $this->assertStringNotContainsString('5531886652142950', (string) json_encode($this->invoice->fresh()->getRawOriginal()));
        $this->assertStringNotContainsString('3310', (string) json_encode($this->invoice->fresh()->billingMetadata['cardStep'] ?? ''));
    }

    public function test_bank_approval_redirect_is_returned_and_can_be_resumed(): void
    {
        $this->chargeReplies = [$this->step(['mode' => 'redirect', 'redirect' => 'https://bank.example/3ds'], ['id' => 55, 'flw_ref' => 'FLW-1', 'status' => 'pending'])];
        $this->actingAs($this->owner);
        $this->charge()->assertOk()->assertJsonPath('next', 'redirect')->assertJsonPath('url', 'https://bank.example/3ds');
        $this->assertStringContainsString('ref=INV-card', $this->charges[0]['redirect_url']);
        $this->get(route('billing.pay', $this->invoice))->assertSee('https://bank.example/3ds', false);

        $this->verified('pending');
        $this->charge()->assertUnprocessable()->assertJsonValidationErrors('payment');
        $this->assertCount(1, $this->charges);

        $this->travel(21)->minutes();
        $this->chargeReplies = [$this->step(['mode' => 'pin'])];
        $this->charge()->assertOk()->assertJsonPath('next', 'pin');
        $this->assertNotSame($this->charges[0]['tx_ref'], $this->charges[1]['tx_ref']);
    }

    public function test_declined_card_can_be_replaced_with_a_new_reference(): void
    {
        $this->chargeReplies = [Http::response(['status' => 'error', 'message' => 'Card 5531886652142950 declined'], 400), $this->step(['mode' => 'pin'])];
        $this->actingAs($this->owner);
        $message = $this->charge()->assertUnprocessable()->json('errors.payment.0');
        $this->assertStringNotContainsString('5531886652142950', $message);
        $this->charge()->assertOk();
        $this->assertNotSame($this->charges[0]['tx_ref'], $this->charges[1]['tx_ref']);
    }

    public function test_unclear_result_blocks_a_second_charge_and_settles_the_first(): void
    {
        $this->chargeReplies = [Http::response([], 502)];
        $this->actingAs($this->owner);
        $this->charge()->assertUnprocessable();
        $this->charge()->assertUnprocessable();
        $this->assertCount(1, $this->charges);

        $this->verified('successful');
        $this->charge()->assertOk()->assertJsonPath('next', 'done');
        $this->assertCount(1, $this->charges);
        $this->assertSame('PAID', $this->invoice->fresh()->status);
    }

    public function test_hosted_checkout_also_waits_for_an_unclear_card_charge(): void
    {
        $this->chargeReplies = [Http::response([], 502)];
        $this->actingAs($this->owner);
        $this->charge()->assertUnprocessable();
        $this->settings(cardForm: false);
        $this->verified('successful');
        $this->post(route('billing.start', 'INV-card'))->assertSessionHasErrors('payment');
        $this->assertSame('PAID', $this->invoice->fresh()->status);
        Http::assertNotSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/v3/payments'));
    }

    public function test_replaced_attempt_cannot_be_confirmed(): void
    {
        $otp = fn (): mixed => $this->step(['mode' => 'otp'], ['id' => 55, 'flw_ref' => 'FLW-1', 'status' => 'pending']);
        $this->chargeReplies = [$otp(), $otp()];
        $this->actingAs($this->owner);
        $old = $this->charge()->json('attempt');
        $this->verified('pending');
        $this->charge()->assertOk();
        $this->postJson(route('billing.card.otp', 'INV-card'), ['otp' => '12345', 'attempt' => $old])->assertUnprocessable();
        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'validate-charge'));
    }

    /** @param  array<string, string>  $card */
    #[TestWith([['cardNumber' => '5531886652142951']])]
    #[TestWith([['expiry' => '01/20']])]
    #[TestWith([['expiry' => '13/32']])]
    #[TestWith([['cvv' => '12']])]
    public function test_bad_card_details_never_reach_the_provider(array $card): void
    {
        $this->actingAs($this->owner)->charge($card)->assertUnprocessable();
        $this->assertSame([], $this->charges);
    }

    public function test_card_attempts_are_limited_for_each_invoice(): void
    {
        $this->chargeReplies = array_fill(0, 12, Http::response(['status' => 'error', 'message' => 'Declined'], 400));
        $this->withoutMiddleware(ThrottleRequests::class)->actingAs($this->owner);
        foreach (range(1, 12) as $ignored) {
            $this->charge()->assertUnprocessable();
        }
        $this->assertCount(10, $this->charges);
    }

    public function test_switch_cannot_be_saved_without_an_encryption_key(): void
    {
        PlatformSetting::write('payment', []);
        $this->owner->forceFill(['isSuperAdmin' => true])->save();
        $data = ['provider' => 'flutterwave', 'platform_split_percent' => 1.5, 'card_form_enabled' => 1];
        $this->actingAs($this->owner->fresh())->post(route('admin.settings.payments'), $data)->assertSessionHasErrors('card_form_enabled');
        $this->post(route('admin.settings.payments'), $data + ['flutterwave_encryption_key' => self::KEY])->assertSessionHasNoErrors();
        $this->assertTrue(PlatformSetting::payment()['card_form_enabled']);
        $this->get(route('admin.settings'))->assertOk()->assertDontSee(self::KEY);
    }

    /** @param  array<string, mixed>  $extra */
    private function charge(array $extra = []): TestResponse
    {
        return $this->postJson(route('billing.card', 'INV-card'), array_merge(self::CARD, $extra));
    }

    private function settings(bool $cardForm = true, string $provider = 'flutterwave'): void
    {
        PlatformSetting::writePayment(['provider' => $provider, 'platform_split' => 0, 'recurring_enabled' => true, 'card_form_enabled' => $cardForm,
            'paystack' => ['secret_key' => 'sk_test_saved'], 'flutterwave' => ['secret_key' => 'FLWSECK_TEST-saved-X', 'secret_hash' => 'hash', 'encryption_key' => self::KEY]]);
    }

    /**
     * @param  array<string, mixed>  $authorization
     * @param  array<string, mixed>  $data
     */
    private function step(array $authorization, array $data = []): mixed
    {
        return Http::response(['status' => 'success', 'message' => 'Charge initiated', 'data' => $data, 'meta' => ['authorization' => $authorization]]);
    }

    private function verified(string $status): void
    {
        $this->verification = ['id' => 55, 'tx_ref' => $this->invoice->fresh()->billingMetadata['attemptReference'], 'amount' => 1000, 'currency' => 'NGN', 'status' => $status,
            'payment_type' => 'card', 'created_at' => now()->toISOString(), 'customer' => ['email' => 'payer@example.test'],
            'card' => ['token' => 'FLW-token', 'last_4digits' => '2950', 'type' => 'MASTERCARD', 'expiry' => '09/32']];
    }

    private function fakeFlutterwave(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'api.flutterwave.com/v3/charges?type=card' => function (ClientRequest $request) {
                $this->assertSame(['client'], array_keys($request->data()));
                $this->charges[] = json_decode((string) openssl_decrypt(base64_decode($request['client']), 'DES-EDE3', self::KEY, OPENSSL_RAW_DATA), true);

                return array_shift($this->chargeReplies);
            },
            'api.flutterwave.com/v3/validate-charge' => fn () => Http::response(['status' => 'success', 'data' => ['id' => 55, 'status' => 'successful', 'flw_ref' => 'FLW-1']]),
            'api.flutterwave.com/v3/transactions/*' => fn () => $this->verification
                ? Http::response(['status' => 'success', 'data' => $this->verification])
                : Http::response(['status' => 'error', 'message' => 'No transaction was found for this id'], 400),
            'api.flutterwave.com/v3/payments' => Http::response(['status' => 'success', 'data' => ['link' => 'https://checkout.flutterwave.com/test']]),
        ]);
    }
}
