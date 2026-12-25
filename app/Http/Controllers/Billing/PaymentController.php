<?php

namespace App\Http\Controllers\Billing;

use App\Contracts\PaymentGateway;
use App\Http\Controllers\Controller;
use App\Models\BillingInvoice;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\WebhookEvent;
use App\Services\BillingService;
use App\Services\PaymentManager;
use App\Services\RecurringBilling;
use App\Services\SaleRecorder;
use App\Services\TransferCheckout;
use App\Support\PlanTour;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class PaymentController extends Controller
{
    public function checkout(Request $request, string $invoice, PaymentManager $payments): Response
    {
        return $this->payPage($request, BillingInvoice::query()->where('invoiceNumber', $invoice)->where('status', 'PENDING')->firstOrFail(), $payments);
    }

    public function pay(Request $request, BillingInvoice $invoice, PaymentManager $payments): Response
    {
        abort_unless($invoice->tenantId === $this->user()->tenantId, 404);
        abort_unless($invoice->status === 'PENDING', 404);

        return $this->payPage($request, $invoice, $payments);
    }

    private function payPage(Request $request, BillingInvoice $invoice, PaymentManager $payments): Response
    {
        $metadata = $invoice->billingMetadata ?? [];
        $gateway = isset($metadata['provider']) ? $payments->driver($metadata['provider']) : $payments->active();
        $hostedOpen = isset($metadata['checkoutState']) && $metadata['checkoutState'] !== TransferCheckout::STATE && ! ($metadata['cardForm'] ?? false);
        $cardForm = $payments->cardForm() !== null && ! $hostedOpen && CardPaymentController::secure($request);

        $response = response()->view('billing.pay', [
            'invoice' => $invoice,
            'canAutoRenew' => app(RecurringBilling::class)->canAuthorize(Auth::user(), $invoice->tenantId) && app(RecurringBilling::class)->supportsCycle($invoice->billingCycle),
            'ready' => $gateway->ready(),
            'gatewayLabel' => $gateway->label(),
            'cardForm' => $cardForm,
            'transfer' => $payments->transferEnabled(),
            'transferAccount' => TransferCheckout::current($invoice),
            'planName' => Plan::query()->find($metadata['planId'] ?? $invoice->gatewayRef)?->name,
            'replacesPlan' => Subscription::query()->where('tenantId', $invoice->tenantId)->where('status', 'ACTIVE')->where('currentPeriodEnd', '>', now())->exists(),
        ]);
        if ($cardForm) {
            // Keep analytics, chat and every other outside script away from the card fields.
            $response->headers->add([
                'Cache-Control' => 'no-store, private',
                'Referrer-Policy' => 'same-origin',
                'Content-Security-Policy' => "default-src 'self'; script-src 'self' 'unsafe-inline'; connect-src 'self'; style-src 'self' 'unsafe-inline' https://fonts.bunny.net; font-src 'self' https://fonts.bunny.net; img-src 'self' data:; frame-src 'none'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
            ]);
        }

        return $response;
    }

    public function start(Request $request, string $invoice, PaymentManager $payments)
    {
        $record = BillingInvoice::query()->where('invoiceNumber', $invoice)->where('status', 'PENDING')->firstOrFail();
        $gateway = $payments->active();

        try {
            $link = app(RecurringBilling::class)->startCheckout($record, $request);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (\Throwable $e) {
            Log::warning($gateway->label().' checkout link failed', ['invoice' => $record->invoiceNumber, 'error' => $e->getMessage()]);

            return back()->withErrors(['payment' => 'We could not open the payment page: '.$e->getMessage()]);
        }

        return redirect()->away($link);
    }

    public function verify(Request $request, PaymentManager $payments, BillingService $billing, SaleRecorder $sales)
    {
        $ref = (string) $request->query('ref', $request->query('reference', ''));
        abort_unless($ref !== '', 404);
        $back = Auth::check() ? 'billing' : 'login';
        $record = BillingInvoice::query()->where('invoiceNumber', $ref)->first();
        $gateway = ! empty($record?->billingMetadata['provider'])
            ? $payments->driver($record->billingMetadata['provider']) : $payments->active();

        if (in_array($request->query('status'), ['cancelled', 'failed'], true)) {
            $cancelled = $request->query('status') === 'cancelled';

            return $this->failed($ref, $back, $cancelled ? 'cancelled' : 'failed', $cancelled
                ? 'Payment was cancelled. You can try the same invoice again.'
                : 'Payment did not go through. You can try the same invoice again.');
        }

        try {
            $payment = $this->resolvePayment($request, $gateway, $ref);
        } catch (\Throwable $e) {
            return $this->failed($ref, $back, 'failed', 'We could not confirm the payment yet: '.$e->getMessage().' If you were charged, it will update automatically within a few minutes.');
        }

        if ($gateway->baseReference((string) ($payment['tx_ref'] ?? '')) !== $ref || in_array($billing->settlePayment($payment, $gateway, $sales), [null, 'review'], true)) {
            return $this->failed($ref, $back, 'failed', 'Payment did not complete. You can try the same invoice again.');
        }

        $invoice = BillingInvoice::query()->where('invoiceNumber', $ref)->first();
        session()->put(PlanTour::SESSION_KEY, ['state' => 'success', 'invoice' => $invoice?->id]);

        return redirect()->route($back)->with('status', 'Payment received. Your subscription is active.');
    }

    /**
     * Signed-in owners get the result modal; guests (paying straight after sign-up) get the error on the pay page.
     */
    private function failed(string $ref, string $back, string $state, string $message)
    {
        if (! Auth::check()) {
            return $this->returnTo($ref, $back)->withErrors(['payment' => $message]);
        }

        $invoice = BillingInvoice::query()->where('invoiceNumber', $ref)->first();
        session()->put(PlanTour::SESSION_KEY, ['state' => $state, 'invoice' => $invoice?->id, 'message' => $message]);

        return $this->returnTo($ref, $back);
    }

    public function webhook(Request $request, PaymentManager $payments, BillingService $billing, SaleRecorder $sales)
    {
        return $this->handleWebhook($request, $payments->driver('flutterwave'), $billing, $sales);
    }

    public function webhookPaystack(Request $request, PaymentManager $payments, BillingService $billing, SaleRecorder $sales)
    {
        return $this->handleWebhook($request, $payments->driver('paystack'), $billing, $sales);
    }

    private function handleWebhook(Request $request, PaymentGateway $gateway, BillingService $billing, SaleRecorder $sales)
    {
        if (! $gateway->webhookTrusted($request)) {
            return response('invalid signature', 401);
        }

        $payload = $request->json()->all();
        $eventType = (string) ($payload['event'] ?? $payload['event.type'] ?? '');
        $supportedEvents = $gateway->name() === 'paystack' ? ['charge.success'] : ['charge.completed'];
        if (! in_array($eventType, $supportedEvents, true)) {
            return response('ignored');
        }
        [$transactionId, $reference] = $this->webhookIds($gateway, $payload);
        if ($transactionId === '' && $reference === '') {
            return response('missing reference', 422);
        }

        $event = WebhookEvent::query()->firstOrCreate(
            ['reference' => $gateway->name().':'.$eventType.':'.($transactionId !== '' ? $transactionId : $reference)],
            [
                'gateway' => $gateway->name(),
                'eventType' => (string) ($payload['event'] ?? $payload['event.type'] ?? 'charge.completed'),
                'payload' => $payload,
                'createdAt' => now(),
            ]
        );

        if ($event->processed) {
            return response('ok');
        }

        try {
            $payment = $transactionId !== ''
                ? $gateway->verifyTransaction($transactionId)
                : $gateway->verifyByReference($reference);
            if ($gateway->successful($payment['status'] ?? null)) {
                $result = $billing->settlePayment($payment, $gateway, $sales);
                if ($result === null) {
                    $event->forceFill(['error' => 'No matching payable invoice or order.'])->save();

                    return response('unmatched', 422);
                }
            }
            $event->forceFill(['processed' => true, 'processedAt' => now(), 'error' => null])->save();
        } catch (\Throwable $e) {
            $event->forceFill(['error' => $e->getMessage()])->save();

            return response('verify failed', 502);
        }

        return response('ok');
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function webhookIds(PaymentGateway $gateway, array $payload): array
    {
        if ($gateway->name() === 'paystack') {
            $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];

            return [
                (string) ($data['id'] ?? ''),
                (string) ($data['reference'] ?? ''),
            ];
        }

        return [
            (string) ($payload['data']['id'] ?? $payload['id'] ?? ''),
            (string) ($payload['data']['tx_ref'] ?? $payload['txRef'] ?? ''),
        ];
    }

    private function resolvePayment(Request $request, PaymentGateway $gateway, string $ref): array
    {
        $transactionId = (string) $request->query('transaction_id', '');
        if ($transactionId !== '') {
            return $gateway->verifyTransaction($transactionId);
        }

        $txRef = (string) $request->query('tx_ref', $request->query('reference', $request->query('trxref', $ref)));

        return $gateway->verifyByReference($txRef !== '' ? $txRef : $ref);
    }

    /**
     * Sends a failed or cancelled payment back to the invoice so it can be retried.
     */
    private function returnTo(string $invoiceNumber, string $fallback)
    {
        $invoice = BillingInvoice::query()->where('invoiceNumber', $invoiceNumber)->where('status', 'PENDING')->first();
        if (! $invoice) {
            return redirect()->route($fallback);
        }

        return Auth::check() && Auth::user()->tenantId === $invoice->tenantId
            ? redirect()->route('billing.pay', $invoice)
            : redirect()->route('billing.checkout', ['invoice' => $invoice->invoiceNumber]);
    }
}
