<?php

namespace App\Services;

use App\Models\BillingInvoice;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Subscription payments typed into SalesDock's own card form and charged by Flutterwave.
 *
 * Card numbers, CVVs, PINs and OTPs only pass through the current request: never log, store or flash them.
 */
class CardCheckout
{
    private const ATTEMPTS_PER_HOUR = 10;

    /** How long a bank approval page or an unanswered charge may still complete before another card can be tried. */
    private const SETTLING_MINUTES = 20;

    public function __construct(
        private PaymentManager $payments,
        private RecurringBilling $recurring,
        private BillingService $billing,
        private SaleRecorder $sales,
    ) {}

    /**
     * @param  array{cardNumber: string, expiryMonth: string, expiryYear: string, cvv: string}  $card
     * @param  array<string, string>|null  $authorization  The PIN or billing address asked for by the previous step.
     * @return array<string, mixed>
     */
    public function charge(BillingInvoice $invoice, Request $request, #[SensitiveParameter] array $card, #[SensitiveParameter] ?array $authorization, ?string $attempt): array
    {
        return $this->locked($invoice, function () use ($invoice, $request, $card, $authorization, $attempt): array {
            $gateway = $this->gateway();
            $autoRenew = $authorization === null && $this->recurring->renewalRequested($invoice, $request);
            $invoice->refresh();
            if ($invoice->status === 'PAID') {
                return $this->finished($invoice);
            }
            $this->recurring->assertPayable($invoice);
            $metadata = $invoice->billingMetadata ?? [];
            if ($authorization !== null) {
                $this->assertStep($metadata, $authorization['mode'] === 'pin' ? 'pin' : 'address', $attempt);
            } else {
                if ($this->tooManyAttempts($invoice)) {
                    throw $this->error('Too many card attempts for this invoice. Wait an hour before trying again.');
                }
                if (($metadata['checkoutState'] ?? null) === TransferCheckout::STATE) {
                    app(TransferCheckout::class)->release($invoice);
                    if ($invoice->status === 'PAID') {
                        return $this->finished($invoice);
                    }
                    $metadata = $invoice->billingMetadata ?? [];
                }
                if (isset($metadata['checkoutState']) && ! ($metadata['cardForm'] ?? false)) {
                    throw $this->error('A checkout is already open for this invoice. Reload this page to continue it.');
                }
                $this->releasePrevious($invoice);
                if ($invoice->status === 'PAID') {
                    return $this->finished($invoice);
                }
                $this->recurring->beginAttempt($invoice, $request, $autoRenew);
                $metadata = $this->save($invoice, ['cardForm' => true, 'attemptedAt' => now()->toISOString()]);
            }

            return $this->submit($invoice, fn (): array => $gateway->chargeCard([
                'reference' => $metadata['attemptReference'],
                'amount' => (float) $invoice->amount,
                'email' => $this->recurring->payerEmail($invoice, $request),
                'name' => (string) $invoice->tenant?->name,
                'redirect' => $this->resultUrl($invoice),
            ], array_filter([
                'card_number' => $card['cardNumber'],
                'expiry_month' => $card['expiryMonth'],
                'expiry_year' => $card['expiryYear'],
                'cvv' => $card['cvv'],
                'authorization' => $authorization,
            ])));
        });
    }

    /** @return array<string, mixed> */
    public function confirmOtp(BillingInvoice $invoice, #[SensitiveParameter] string $otp, ?string $attempt): array
    {
        return $this->locked($invoice, function () use ($invoice, $otp, $attempt): array {
            $gateway = $this->gateway();
            $invoice->refresh();
            if ($invoice->status === 'PAID') {
                return $this->finished($invoice);
            }
            $this->recurring->assertPayable($invoice);
            $metadata = $invoice->billingMetadata ?? [];
            $this->assertStep($metadata, 'otp', $attempt);

            return $this->submit($invoice, fn (): array => $gateway->validateCardCharge((string) $metadata['cardFlwRef'], $otp));
        });
    }

    /**
     * Makes sure the last card attempt can no longer take money before a new one starts. Settles it if it already did.
     */
    public function releasePrevious(BillingInvoice $invoice): void
    {
        $metadata = $invoice->billingMetadata ?? [];
        $state = $metadata['checkoutState'] ?? null;
        if (! ($metadata['cardForm'] ?? false) || $state === null || $state === 'DECLINED') {
            return;
        }
        $step = $metadata['cardStep'] ?? null;
        $recent = Carbon::parse($metadata['attemptedAt'] ?? '2000-01-01')->addMinutes(self::SETTLING_MINUTES)->isFuture();
        $gateway = $this->payments->driver($metadata['provider']);
        try {
            $payment = $gateway->verifyByReference($metadata['attemptReference']);
        } catch (Throwable $exception) {
            $notFound = in_array($exception->getCode(), [400, 404], true);
            // The provider has no charge yet while it is still asking for a PIN or address.
            if (! $notFound || ($recent && ! in_array($step, ['pin', 'address'], true))) {
                throw new RuntimeException('Your last card payment is still being confirmed. Do not pay again yet; check back in a few minutes.', previous: $exception);
            }
            $this->save($invoice, ['checkoutState' => 'DECLINED', 'cardStep' => null, 'cardFlwRef' => null, 'cardRedirect' => null]);

            return;
        }
        if ($gateway->successful($payment['status'] ?? null)) {
            if ($this->billing->settlePayment($payment, $gateway, $this->sales) !== 'invoice') {
                throw new RuntimeException('Your last card payment needs a review. Do not pay again; contact support.');
            }
            $invoice->refresh();

            return;
        }
        $failed = in_array(strtolower((string) ($payment['status'] ?? '')), ['failed', 'cancelled', 'canceled', 'abandoned'], true);
        // An OTP charge completes only through confirmOtp(), which rejects codes for a replaced attempt.
        if (! $failed && $recent && $step !== 'otp') {
            throw new RuntimeException($step === 'redirect'
                ? 'Your bank has not finished approving the last card. Continue the bank approval, or try another card in a few minutes.'
                : 'Your last card payment is still being confirmed. Do not pay again yet; check back in a few minutes.');
        }
        $this->save($invoice, ['checkoutState' => 'DECLINED', 'cardStep' => null, 'cardFlwRef' => null, 'cardRedirect' => null]);
    }

    /**
     * @param  Closure(): array{next: string, id: string, flwRef: string, message: string, redirect: ?string, fields: list<string>}  $send
     * @return array<string, mixed>
     */
    private function submit(BillingInvoice $invoice, Closure $send): array
    {
        $wasOtp = ($invoice->billingMetadata['cardStep'] ?? null) === 'otp';
        try {
            $step = $send();
        } catch (Throwable $exception) {
            $code = $exception->getCode();
            $rejected = $code === 200 || ($code >= 400 && $code < 500 && $code !== 408);
            Log::warning('Subscription card charge was not accepted', ['invoice' => $invoice->invoiceNumber, 'status' => $code]);
            if (! $rejected) {
                $this->save($invoice, ['checkoutState' => 'UNCERTAIN', 'cardStep' => null]);
                throw $this->error('We could not confirm the result of this payment. Do not pay again yet; check back in a few minutes.');
            }
            if ($wasOtp) {
                throw $this->error('That code was not accepted: '.$this->reason($exception->getMessage()));
            }
            $this->save($invoice, ['checkoutState' => 'DECLINED', 'cardStep' => null, 'cardFlwRef' => null, 'cardRedirect' => null]);
            throw $this->error(in_array($code, [401, 403, 422], true) || str_contains(strtolower($exception->getMessage()), 'encryption key')
                ? 'Card payments are not available right now. You were not charged. Please contact support.'
                : 'The card was not accepted: '.$this->reason($exception->getMessage()));
        }
        if ($step['next'] === 'failed') {
            $this->save($invoice, ['checkoutState' => 'DECLINED', 'cardStep' => null, 'cardFlwRef' => null, 'cardRedirect' => null]);
            throw $this->error('The card was declined: '.$this->reason($step['message']));
        }
        if ($step['next'] === 'done') {
            $this->save($invoice, ['checkoutState' => 'CARD', 'cardStep' => 'done', 'cardFlwRef' => null, 'cardRedirect' => null]);

            return $this->finished($invoice, $step['id']);
        }
        if ($step['next'] === 'pending' || ($step['next'] === 'otp' && $step['flwRef'] === '')) {
            $this->save($invoice, ['checkoutState' => 'UNCERTAIN', 'cardStep' => null]);
            throw $this->error('Your bank is still confirming this payment. Do not pay again yet; check back in a few minutes.');
        }
        $metadata = $this->save($invoice, ['checkoutState' => 'CARD', 'cardStep' => $step['next'],
            'cardFlwRef' => $step['flwRef'] ?: null, 'cardRedirect' => $step['redirect']]);

        return ['next' => $step['next'], 'attempt' => $metadata['attemptReference'], 'message' => mb_substr($step['message'], 0, 200),
            'fields' => $step['fields'], 'url' => $step['redirect']];
    }

    /** The normal payment result page verifies the charge with the provider before anything is activated. */
    private function finished(BillingInvoice $invoice, string $transactionId = ''): array
    {
        return ['next' => 'done', 'url' => $this->resultUrl($invoice, $transactionId ?: ($invoice->status === 'PAID' ? (string) $invoice->gatewayRef : ''))];
    }

    private function resultUrl(BillingInvoice $invoice, string $transactionId = ''): string
    {
        return route('billing.verify', array_filter(['ref' => $invoice->invoiceNumber,
            'tx_ref' => $invoice->billingMetadata['attemptReference'] ?? null, 'transaction_id' => $transactionId]));
    }

    /** @param  array<string, mixed>  $metadata */
    private function assertStep(array $metadata, string $step, ?string $attempt): void
    {
        if (($metadata['cardForm'] ?? false) !== true || ($metadata['cardStep'] ?? null) !== $step
            || ! is_string($attempt) || ! hash_equals((string) $metadata['attemptReference'], $attempt)) {
            throw $this->error('This payment step has expired. Enter your card details again.');
        }
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function save(BillingInvoice $invoice, array $changes): array
    {
        $metadata = array_merge($invoice->billingMetadata ?? [], $changes);
        $invoice->forceFill(['billingMetadata' => $metadata])->save();

        return $metadata;
    }

    private function tooManyAttempts(BillingInvoice $invoice): bool
    {
        $key = 'card-attempts:'.$invoice->id;
        if (RateLimiter::tooManyAttempts($key, self::ATTEMPTS_PER_HOUR)) {
            return true;
        }
        RateLimiter::hit($key, 3600);

        return false;
    }

    private function gateway(): Flutterwave
    {
        return $this->payments->cardForm() ?? throw $this->error('The card form is not available. Reload this page to pay another way.');
    }

    private function reason(string $message): string
    {
        // Never repeat anything that looks like a card number back to the page.
        $message = trim(preg_replace('/\d{9,}/', '…', $message) ?? '');

        return $message === '' ? 'try another card or contact your bank.' : mb_substr($message, 0, 200);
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
