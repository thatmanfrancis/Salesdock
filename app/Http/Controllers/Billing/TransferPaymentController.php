<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\BillingInvoice;
use App\Services\TransferCheckout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TransferPaymentController extends Controller
{
    public function store(Request $request, string $invoice, TransferCheckout $checkout): JsonResponse
    {
        abort_unless($request->expectsJson(), 404);

        return $this->respond($checkout->open($this->invoice($invoice), $request));
    }

    public function show(Request $request, string $invoice, TransferCheckout $checkout): JsonResponse
    {
        abort_unless($request->expectsJson(), 404);

        return $this->respond($checkout->check($this->invoice($invoice)));
    }

    private function invoice(string $number): BillingInvoice
    {
        return BillingInvoice::query()->where('invoiceNumber', $number)->firstOrFail();
    }

    /** @param  array<string, mixed>  $result */
    private function respond(array $result): JsonResponse
    {
        return response()->json($result)->header('Cache-Control', 'no-store, private');
    }
}
