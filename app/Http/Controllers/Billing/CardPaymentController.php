<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\BillingInvoice;
use App\Services\CardCheckout;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CardPaymentController extends Controller
{
    public function charge(Request $request, string $invoice, CardCheckout $checkout): JsonResponse
    {
        $this->assertSecure($request);
        $record = BillingInvoice::query()->where('invoiceNumber', $invoice)->firstOrFail();
        $request->merge(['cardNumber' => preg_replace('/[\s-]/', '', $request->string('cardNumber')->value())]);
        $data = $request->validate([
            'cardNumber' => ['required', 'digits_between:12,19', function (string $attribute, mixed $value, Closure $fail): void {
                if (! self::passesLuhn((string) $value)) {
                    $fail('Check the card number.');
                }
            }],
            'expiry' => ['required', 'regex:/^(0[1-9]|1[0-2])\/\d{2}$/', function (string $attribute, mixed $value, Closure $fail): void {
                if (preg_match('/^(0[1-9]|1[0-2])\/(\d{2})$/', (string) $value, $parts)
                    && now()->setDate(2000 + (int) $parts[2], (int) $parts[1], 1)->endOfMonth()->isPast()) {
                    $fail('This card has expired.');
                }
            }],
            'cvv' => ['required', 'digits_between:3,4'],
            'attempt' => ['nullable', 'string', 'max:191'],
            'pin' => ['nullable', 'digits:4'],
            'address' => ['nullable', 'array:city,address,state,country,zipcode'],
            'address.*' => ['required', 'string', 'max:120'],
        ], [
            'cardNumber.*' => 'Check the card number.',
            'expiry.regex' => 'Enter the expiry date as MM/YY.',
            'cvv.*' => 'Check the security code on the card.',
            'pin.*' => 'Enter your 4-digit card PIN.',
        ]);
        $authorization = match (true) {
            isset($data['pin']) => ['mode' => 'pin', 'pin' => $data['pin']],
            ! empty($data['address']) => ['mode' => 'avs_noauth'] + $data['address'],
            default => null,
        };
        [$month, $year] = explode('/', $data['expiry']);

        return $this->respond($checkout->charge($record, $request, [
            'cardNumber' => $data['cardNumber'], 'expiryMonth' => $month, 'expiryYear' => $year, 'cvv' => $data['cvv'],
        ], $authorization, $data['attempt'] ?? null));
    }

    public function otp(Request $request, string $invoice, CardCheckout $checkout): JsonResponse
    {
        $this->assertSecure($request);
        $record = BillingInvoice::query()->where('invoiceNumber', $invoice)->firstOrFail();
        $data = $request->validate(['otp' => ['required', 'string', 'regex:/^[A-Za-z0-9]{4,12}$/'], 'attempt' => ['required', 'string', 'max:191']],
            ['otp.*' => 'Enter the code from your bank.']);

        return $this->respond($checkout->confirmOtp($record, $data['otp'], $data['attempt']));
    }

    public static function secure(Request $request): bool
    {
        return $request->isSecure() || app()->environment('local', 'testing');
    }

    private function assertSecure(Request $request): void
    {
        abort_unless(self::secure($request) && $request->expectsJson(), 404);
    }

    /** @param  array<string, mixed>  $result */
    private function respond(array $result): JsonResponse
    {
        return response()->json($result)->header('Cache-Control', 'no-store, private');
    }

    private static function passesLuhn(string $number): bool
    {
        $sum = 0;
        foreach (array_reverse(str_split($number)) as $index => $digit) {
            $value = (int) $digit * ($index % 2 ? 2 : 1);
            $sum += $value > 9 ? $value - 9 : $value;
        }

        return $sum % 10 === 0;
    }
}
