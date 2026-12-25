<?php

namespace Tests\Feature;

use App\Http\Middleware\ShareWorkspace;
use App\Models\BillingInvoice;
use App\Models\Notification;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BillingService;
use App\Services\PaymentManager;
use App\Services\SaleRecorder;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class TransferCheckoutTest extends TestCase
{
    private User $owner;

    private BillingInvoice $invoice;

    /** @var array<string, array<string, mixed>> Provider transactions by reference. */
    private array $transactions = [];

    /** @var list<array<string, mixed>> */
    private array $accounts = [];

    private bool $transferRefused = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('t', 32)), 'services.zeptomail.key' => '', 'services.zeptomail.from' => '']);
        $paths = array_values(array_filter(glob(database_path('migrations/*.php')), fn (string $path): bool => ! str_contains($path, 'create_branch_stocks_table')));
        $this->artisan('migrate', ['--path' => $paths, '--realpath' => true, '--no-interaction' => true])->assertExitCode(0);
        $this->withoutMiddleware([ShareWorkspace::class, ThrottleRequests::class]);

        $tenant = Tenant::query()->create(['name' => 'Shop', 'slug' => 'shop', 'email' => 'owner@example.test', 'isActive' => true]);
        $role = Role::query()->create(['tenantId' => $tenant->id, 'name' => 'Owner', 'role' => 'ADMIN', 'permissions' => []]);
        $this->owner = User::query()->create(['tenantId' => $tenant->id, 'roleId' => $role->id, 'name' => 'Owner', 'email' => $tenant->email]);
        $plan = Plan::query()->create(['name' => 'Grower', 'tier' => 'PROFESSIONAL', 'monthlyPrice' => 1000, 'quarterlyPrice' => 3000, 'annualPrice' => 12000, 'features' => [], 'updatedAt' => now()]);
        Subscription::query()->create(['tenantId' => $tenant->id, 'planId' => $plan->id, 'status' => 'TRIALING', 'currentPeriodStart' => now(), 'currentPeriodEnd' => now()->addMonth(), 'trialEndsAt' => now()->addMonth(), 'updatedAt' => now()]);
        $this->invoice = BillingInvoice::query()->create(['tenantId' => $tenant->id, 'invoiceNumber' => 'INV-transfer', 'billingCycle' => 'MONTHLY', 'amount' => 1000,
            'gateway' => 'FLUTTERWAVE', 'gatewayRef' => $plan->id, 'periodStart' => now(), 'periodEnd' => now()->addMonth(), 'dueDate' => now()->addMinutes(30)]);
        $this->settings();
        $this->fakeGateways();
        $this->actingAs($this->owner);
    }

    #[TestWith(['flutterwave'])]
    #[TestWith(['paystack'])]
    public function test_transfer_to_the_issued_account_activates_the_plan_without_renewal(string $provider): void
    {
        $this->settings(provider: $provider);
        $this->get(route('billing.pay', $this->invoice))->assertOk()->assertSee('Bank transfer')->assertSee('Get account number');

        $this->open()->assertOk()->assertJsonPath('next', 'transfer')->assertJsonPath('account.accountNumber', '0067100155')
            ->assertJsonPath('account.bankName', 'Test Bank');
        $this->assertArrayNotHasKey('subaccount', $this->accounts[0]);
        $this->assertArrayNotHasKey('subaccounts', $this->accounts[0]);
        $this->poll()->assertJsonPath('next', 'transfer');
        $this->assertSame('PENDING', $this->invoice->fresh()->status);

        $this->receive($this->reference());
        $this->poll()->assertJsonPath('next', 'done');

        $invoice = $this->invoice->fresh();
        $subscription = Subscription::query()->firstOrFail();
        $this->assertSame('PAID', $invoice->status);
        $this->assertSame('TRANSFER', $invoice->billingMetadata['paymentMethod']);
        $this->assertSame('ACTIVE', $subscription->status);
        $this->assertFalse($subscription->autoRenew);
        $this->assertNull($subscription->recurringAuthorization);
    }

    public function test_open_account_is_reused_until_it_expires(): void
    {
        $this->open();
        $first = $this->reference();
        $this->open()->assertJsonPath('next', 'transfer');
        $this->get(route('billing.pay', $this->invoice))->assertOk()->assertSee('0067100155');
        $this->assertCount(1, $this->accounts);

        $this->travel(31)->minutes();
        $this->poll()->assertJsonPath('next', 'expired');
        $this->open()->assertJsonPath('next', 'transfer');
        $this->assertCount(2, $this->accounts);
        $this->assertNotSame($first, $this->reference());

        // Money sent late to the first account still pays the invoice.
        $this->assertSame('invoice', $this->settle($first));
        $this->assertSame('PAID', $this->invoice->fresh()->status);
    }

    public function test_transfer_with_a_reference_salesdock_did_not_issue_is_not_applied(): void
    {
        $this->open();

        $this->assertNull($this->settle('INV-transfer__OTHER1'));
        $this->assertSame('PENDING', $this->invoice->fresh()->status);
    }

    public function test_wrong_amount_and_second_payment_are_flagged_once_instead_of_applied(): void
    {
        $this->open();
        $this->assertSame('review', $this->settle($this->reference(), 900));
        $this->assertSame('review', $this->settle($this->reference(), 900));
        $this->assertSame('PENDING', $this->invoice->fresh()->status);
        $this->assertSame(1, Notification::query()->where('title', 'Transfer needs review')->count());
        $this->poll()->assertJsonPath('next', 'review');

        $this->assertSame('invoice', $this->settle($this->reference(), id: 78));
        $end = Subscription::query()->firstOrFail()->currentPeriodEnd->toISOString();
        $this->assertSame('review', $this->settle($this->reference(), id: 79));
        $this->assertSame('78', $this->invoice->fresh()->gatewayRef);
        $this->assertSame($end, Subscription::query()->firstOrFail()->currentPeriodEnd->toISOString());
    }

    public function test_switching_to_card_first_settles_a_transfer_that_already_arrived(): void
    {
        $this->open();
        $this->receive($this->reference());

        $this->post(route('billing.start', 'INV-transfer'))->assertRedirect();

        $this->assertSame('PAID', $this->invoice->fresh()->status);
        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/v3/payments'));
    }

    public function test_switching_to_card_without_a_transfer_opens_the_card_checkout(): void
    {
        $this->open();

        $this->post(route('billing.start', 'INV-transfer'))->assertRedirect('https://checkout.flutterwave.com/test');

        $this->assertSame('READY', $this->invoice->fresh()->billingMetadata['checkoutState']);
    }

    public function test_unclear_card_payment_blocks_a_transfer(): void
    {
        $this->invoice->update(['billingMetadata' => ['provider' => 'flutterwave', 'checkoutState' => 'UNCERTAIN', 'attemptReference' => 'INV-transfer__CARD01']]);

        $this->open()->assertUnprocessable();

        $this->assertSame([], $this->accounts);
    }

    public function test_refused_account_leaves_card_payment_available(): void
    {
        $this->transferRefused = true;
        $this->open()->assertUnprocessable()->assertJsonValidationErrors('payment');

        $this->post(route('billing.start', 'INV-transfer'))->assertRedirect('https://checkout.flutterwave.com/test');
    }

    public function test_transfer_can_be_switched_off(): void
    {
        $this->settings(transfer: false);

        $this->get(route('billing.pay', $this->invoice))->assertOk()->assertDontSee('Bank transfer');
        $this->open()->assertUnprocessable();
        $this->assertSame([], $this->accounts);
    }

    private function open(): TestResponse
    {
        return $this->postJson(route('billing.transfer', 'INV-transfer'));
    }

    private function poll(): TestResponse
    {
        return $this->getJson(route('billing.transfer.status', 'INV-transfer'));
    }

    private function reference(): string
    {
        return $this->invoice->fresh()->billingMetadata['attemptReference'];
    }

    private function receive(string $reference, float $amount = 1000, int $id = 77): void
    {
        $this->transactions[$reference] = ['id' => $id, 'tx_ref' => $reference, 'reference' => $reference, 'amount' => $amount, 'currency' => 'NGN',
            'status' => 'successful', 'payment_type' => 'bank_transfer', 'channel' => 'bank_transfer', 'created_at' => now()->toISOString()];
    }

    private function settle(string $reference, float $amount = 1000, int $id = 77): ?string
    {
        $this->receive($reference, $amount, $id);
        $gateway = app(PaymentManager::class)->active();

        return app(BillingService::class)->settlePayment($gateway->verifyByReference($reference), $gateway, app(SaleRecorder::class));
    }

    private function settings(string $provider = 'flutterwave', bool $transfer = true): void
    {
        PlatformSetting::writePayment(['provider' => $provider, 'platform_split' => 0, 'recurring_enabled' => true, 'transfer_enabled' => $transfer,
            'paystack' => ['secret_key' => 'sk_test_saved'], 'flutterwave' => ['secret_key' => 'FLWSECK_TEST-saved-X', 'secret_hash' => 'hash']]);
    }

    private function fakeGateways(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'api.flutterwave.com/v3/charges?type=bank_transfer' => function (ClientRequest $request) {
                if ($this->transferRefused) {
                    return Http::response(['status' => 'error', 'message' => 'Not enabled'], 400);
                }
                $this->accounts[] = $request->data();

                return Http::response(['status' => 'success', 'meta' => ['authorization' => ['transfer_account' => '0067100155', 'transfer_bank' => 'Test Bank', 'transfer_amount' => '1000.00', 'transfer_note' => 'Please make a bank transfer to SalesDock']]]);
            },
            'api.paystack.co/charge' => function (ClientRequest $request) {
                $this->accounts[] = $request->data();

                return Http::response(['status' => true, 'data' => ['reference' => $request['reference'], 'account_number' => '0067100155', 'bank' => ['name' => 'Test Bank']]]);
            },
            'api.flutterwave.com/v3/transactions/verify_by_reference?*' => fn (ClientRequest $request) => isset($this->transactions[$request['tx_ref']])
                ? Http::response(['status' => 'success', 'data' => $this->transactions[$request['tx_ref']]])
                : Http::response(['status' => 'error', 'message' => 'No transaction was found for this id'], 400),
            'api.paystack.co/transaction/verify/*' => function (ClientRequest $request) {
                $transaction = $this->transactions[rawurldecode(basename(parse_url($request->url(), PHP_URL_PATH)))] ?? null;

                return $transaction
                    ? Http::response(['status' => true, 'data' => array_merge($transaction, ['amount' => $transaction['amount'] * 100, 'status' => 'success'])])
                    : Http::response(['status' => false, 'message' => 'Transaction reference not found'], 400);
            },
            'api.flutterwave.com/v3/payments' => Http::response(['status' => 'success', 'data' => ['link' => 'https://checkout.flutterwave.com/test']]),
        ]);
    }
}
