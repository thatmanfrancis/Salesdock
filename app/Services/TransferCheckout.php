<?php

namespace App\Services;

use App\Models\BillingInvoice;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Subscription payments by bank transfer. Each attempt gets its own account number from the provider,
 * so the provider can confirm the money without anyone checking a bank statement.
 */
class TransferCheckout
{
    public const STATE = 'TRANSFER';

    /** How long an account number is shown. A later transfer is still settled if the provider accepts it. */
    private const MINUTES = 30;

    public function __construct(
        private PaymentManager $payments,
        private RecurringBilling $recurring,
        private BillingService $billing,
        private SaleRecorder $sales,
    ) {}

    /** @return array{bankName: string, accountNumber: string, accountName: string, amount: float, expiresAt: string}|null */
    public static function current(BillingInvoice $invoice): ?array
    {
        $metadata = $invoice->billingMetadata ?? [];
        $account = $metadata['transferAccount'] ?? null;

        return ($metadata['checkoutState'] ?? null) === self::STATE && $account && Carbon::parse($account['expiresAt'])->isFuture()
            ? $account : null;
    }

    /** @return array<string, mixed> */
    public function open(BillingInvoice $invoice, Request $request): array
    {
        return $this->locked($invoice, function () use ($invoice, $request): array {
            if (! $this->payments->transferEnabled()) {
                throw $this->error('Bank transfer is not available. Please pay by card.');
            }
            $invoice->refresh();
            if ($invoice->status === 'PAID') {
                return $this->result($invoice);
            }
            $this->recurring->assertPayable($invoice);
            if (self::current($invoice)) {
                return $this->result($invoice);
            }
            $this->releaseCard($invoice);
            $this->release($invoice);
            if ($invoice->status === 'PAID') {
                return $this->result($invoice);
            }

            $gateway = $this->payments->active();
            $metadata = $this->recurring->beginAttempt($invoice, $request, false, true);
            $expiresAt = now()->addMinutes(self::MINUTES)->toIso8601String();
            try {
                $account = $gateway->transferAccount([
                    'reference' => $metadata['attemptReference'], 'amount' => (float) $invoice->amount,
                    'email' => $this->recurring->payerEmail($invoice, $request), 'name' => (string) $invoice->tenant?->name,
                    'expiresAt' => $expiresAt,
                ]);
            } catch (Throwable $exception) {
                // Nobody has seen an account number, so no money can arrive for this attempt.
                Log::warning('Subscription transfer account was not created', ['invoice' => $invoice->invoiceNumber, 'status' => $exception->getCode()]);
                $this->save($invoice, ['checkoutState' => null]);
                throw $this->error('We could not get an account number. Try again, or pay by card.');
            }
            $this->save($invoice, [
                'checkoutState' => self::STATE,
                'transferAccount' => ['bankName' => $account['bankName'], 'accountNumber' => $account['accountNumber'],
                    'accountName' => trim((string) preg_replace('/^please make a bank transfer to\s*/i', '', $account['accountName'])),
                    'amount' => (float) $invoice->amount, 'expiresAt' => $expiresAt],
                'transferReferences' => [...($invoice->billingMetadata['transferReferences'] ?? []), $metadata['attemptReference']],
            ]);

            return $this->result($invoice);
        });
    }

    /** @return array<string, mixed> */
    public function check(BillingInvoice $invoice): array
    {
        $invoice->refresh();
        if ($invoice->status !== 'PAID' && ($invoice->billingMetadata['checkoutState'] ?? null) === self::STATE) {
            try {
                $this->settleReceived($invoice);
            } catch (Throwable $exception) {
                // The page asks again shortly, and the provider's webhook settles it on its own.
                Log::info('Subscription transfer is not confirmed yet', ['invoice' => $invoice->invoiceNumber, 'status' => $exception->getCode()]);
            }
        }

        return $this->result($invoice);
    }

    /** Settles a transfer that already arrived, or closes it so the shop can pay another way. */
    public function release(BillingInvoice $invoice): void
    {
        if (($invoice->billingMetadata['checkoutState'] ?? null) !== self::STATE) {
            return;
        }
        try {
            $this->settleReceived($invoice);
        } catch (Throwable $exception) {
            if ($exception::class === RuntimeException::class && $exception->getCode() === 0) {
                throw $exception;
            }
            // The provider has no transaction until the money arrives.
            if (! in_array($exception->getCode(), [400, 404], true)) {
                throw new RuntimeException('We could not check your bank transfer. Try again in a moment, before paying another way.', previous: $exception);
            }
        }
        if ($invoice->status !== 'PAID') {
            $this->save($invoice, ['checkoutState' => null]);
        }
    }

    private function settleReceived(BillingInvoice $invoice): void
    {
        $metadata = $invoice->billingMetadata;
        $gateway = $this->payments->driver($metadata['provider']);
        $payment = $gateway->verifyByReference($metadata['attemptReference']);
        if (! $gateway->successful($payment['status'] ?? null)) {
            return;
        }
        $settled = $this->billing->settlePayment($payment, $gateway, $this->sales);
        $invoice->refresh();
        if ($settled !== 'invoice') {
            throw new RuntimeException('Your transfer needs a review. Do not pay again; contact support.');
        }
    }

    /** Makes sure no card payment for this invoice is still in progress. */
    private function releaseCard(BillingInvoice $invoice): void
    {
        $metadata = $invoice->billingMetadata ?? [];
        if ($metadata['cardForm'] ?? false) {
            app(CardCheckout::class)->releasePrevious($invoice);

            return;
        }
        if (in_array($metadata['checkoutState'] ?? null, ['STARTING', 'UNCERTAIN'], true)) {
            throw new RuntimeException('Your last payment is still being confirmed. Do not pay again yet; check back in a few minutes.');
        }
        if (($metadata['checkoutState'] ?? null) !== 'READY') {
            return;
        }
        $gateway = $this->payments->driver($metadata['provider']);
        try {
            $payment = $gateway->verifyByReference($metadata['attemptReference']);
        } catch (Throwable $exception) {
            if (! in_array($exception->getCode(), [400, 404], true)) {
                throw new RuntimeException('We could not check your card payment. Try again in a moment, before paying another way.', previous: $exception);
            }

            return;
        }
        if ($gateway->successful($payment['status'] ?? null)) {
            if ($this->billing->settlePayment($payment, $gateway, $this->sales) !== 'invoice') {
                throw new RuntimeException('Your last card payment needs a review. Do not pay again; contact support.');
            }
            $invoice->refresh();
        }
    }

    /** @return array<string, mixed> */
    private function result(BillingInvoice $invoice): array
    {
        if ($invoice->status === 'PAID') {
            return ['next' => 'done', 'url' => route('billing.verify', array_filter(['ref' => $invoice->invoiceNumber,
                'tx_ref' => $invoice->billingMetadata['attemptReference'] ?? null, 'transaction_id' => (string) $invoice->gatewayRef]))];
        }
        if (! empty($invoice->billingMetadata['reviewPayments'])) {
            return ['next' => 'review', 'message' => 'Your transfer did not match the amount due. Do not pay again; contact support.'];
        }
        $account = self::current($invoice);

        return $account ? ['next' => 'transfer', 'account' => $account] : ['next' => 'expired'];
    }

    /** @param  array<string, mixed>  $changes */
    private function save(BillingInvoice $invoice, array $changes): void
    {
        $invoice->forceFill(['billingMetadata' => array_merge($invoice->billingMetadata ?? [], $changes)])->save();
    }

    private function error(string $message): ValidationException
    {
        return ValidationException::withMessages(['payment' => $message]);
    }

    /**
     * @param  Closure(): array<string, mixed>  $work
     * @return array<string, mixed>
     */
    private function locked(BillingInvoice $invoice, Closure $work): array
    {
        try {
            return Cache::lock('billing-checkout-'.$invoice->id, 90)->block(3, $work);
        } catch (LockTimeoutException) {
            throw $this->error('Another payment is in progress for this invoice. Try again in a moment.');
        } catch (RuntimeException $exception) {
            // Only our own messages are fit to show; subclasses such as database errors are not.
            throw $exception::class === RuntimeException::class ? $this->error($exception->getMessage()) : $exception;
        }
    }
}
