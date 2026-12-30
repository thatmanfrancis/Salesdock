<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Delivery;
use App\Models\DeliveryAccount;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\User;
use App\Services\FezDelivery;
use App\Services\OrderEditor;
use App\Services\PromotionPricing;
use App\Support\OrderTotals;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrderController extends Controller
{
    private const STATUSES = ['PENDING' => 'Pending', 'RESERVED' => 'Reserved', 'COMPLETED' => 'Completed', 'CANCELLED' => 'Cancelled', 'RETURNED' => 'Returned'];

    private const CHANNELS = ['POS' => 'POS', 'ONLINE' => 'Online', 'WHATSAPP' => 'WhatsApp', 'INSTAGRAM' => 'Instagram', 'LINK' => 'Link'];

    public function index(Request $request): View
    {
        $shops = Tenant::query()->withTrashed()->orderBy('name')->pluck('name', 'id');
        $q = mb_substr(trim((string) $request->query('q', '')), 0, 80);
        $pick = function (string $key, array $allowed) use ($request): string {
            $value = (string) $request->query($key, '');

            return in_array($value, $allowed, true) ? $value : '';
        };
        $shop = $pick('shop', $shops->keys()->all());
        $status = $pick('status', array_keys(self::STATUSES));
        $channel = $pick('channel', array_keys(self::CHANNELS));
        $from = $this->day($request, 'from');
        $to = $this->day($request, 'to');

        $query = Order::query()
            ->when($shop !== '', fn ($rows) => $rows->where('tenantId', $shop))
            ->when($status !== '', fn ($rows) => $rows->where('status', $status))
            ->when($channel !== '', fn ($rows) => $rows->where('channel', $channel))
            ->when($from, fn ($rows) => $rows->where('createdAt', '>=', $from->copy()->utc()))
            ->when($to, fn ($rows) => $rows->where('createdAt', '<=', $to->copy()->endOfDay()->utc()));
        if ($q !== '') {
            $like = '%'.addcslashes($q, '%_\\').'%';
            $query->where(fn ($rows) => $rows->whereLike('customerName', $like)
                ->orWhereLike('customerPhone', $like)
                ->orWhereLike('customerEmail', $like)
                ->orWhereLike('paymentRef', $like)
                ->orWhereLike('id', $like));
        }

        $perPage = 20;
        $total = (clone $query)->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, (int) $request->query('page', 1)));

        return view('platform.orders', [
            'orders' => $query->latest('createdAt')->forPage($page, $perPage)->get(),
            'shops' => $shops,
            'statuses' => self::STATUSES,
            'channels' => self::CHANNELS,
            'q' => $q,
            'shop' => $shop,
            'status' => $status,
            'channel' => $channel,
            'from' => $from?->toDateString() ?? '',
            'to' => $to?->toDateString() ?? '',
            'filtered' => $q !== '' || $shop !== '' || $status !== '' || $channel !== '' || $from || $to,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ]);
    }

    public function show(Order $order, OrderEditor $editor): View
    {
        $items = OrderItem::query()->where('orderId', $order->id)->orderBy('id')->get();
        $transactions = Transaction::query()->where('orderId', $order->id)->latest('createdAt')->get();
        $delivery = Delivery::query()->where('orderId', $order->id)->first();
        $books = $delivery?->paidBySalesDock() === false && in_array($order->status, ['PENDING', 'RESERVED'], true) && DeliveryAccount::query()
            ->whereKey($delivery->deliveryAccountId)->where('enabled', true)->where('autoBook', true)->exists();

        $products = Product::query()->where('tenantId', $order->tenantId)->where('isActive', true)->orderBy('name')->get(['id', 'name', 'price']);
        $prices = app(PromotionPricing::class)->prices($order->tenantId, $products);

        return view('platform.order', [
            'order' => $order,
            'version' => OrderEditor::version($order),
            'shop' => Tenant::query()->withTrashed()->find($order->tenantId),
            'items' => $items,
            'names' => Product::query()->whereIn('id', $items->pluck('productId'))->pluck('name', 'id'),
            'products' => $products->mapWithKeys(fn (Product $product): array => [$product->id => $product->name.' (₦'.number_format($prices[$product->id]['price'], 2).')'])->all(),
            'totals' => OrderTotals::lines($order),
            'includedVat' => OrderTotals::includedVat($order),
            'transactions' => $transactions,
            'proof' => $transactions->first(fn (Transaction $transaction): bool => isset($transaction->metadata['paymentProof']))?->metadata['paymentProof'],
            'paid' => (float) $transactions->where('status', 'SUCCESS')->sum('amount'),
            'delivery' => $delivery,
            'withFez' => $editor->withFez($delivery),
            'booksDelivery' => $books,
            'itemsLocked' => $editor->itemsLocked($order, $delivery, $transactions->first()),
            'actions' => $editor->actions($order),
            'states' => FezDelivery::states(),
            'statuses' => self::STATUSES,
            'channels' => self::CHANNELS,
            'cashier' => $order->cashierId ? User::query()->whereKey($order->cashierId)->value('name') : null,
            'branch' => $order->branchId ? Branch::query()->whereKey($order->branchId)->value('name') : null,
        ]);
    }

    public function updateDetails(Request $request, Order $order, OrderEditor $editor): RedirectResponse
    {
        $data = $request->validate([
            'version' => ['required', 'string'],
            'customerName' => ['nullable', 'string', 'max:255'],
            'customerEmail' => ['nullable', 'email', 'max:255'],
            'customerPhone' => ['nullable', 'string', 'max:50'],
            'customerAddress' => ['nullable', 'string', 'max:500'],
            'deliveryState' => ['nullable', Rule::in(FezDelivery::states())],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);
        $editor->updateDetails($order, $data, $data['version'], $request->user());

        return redirect()->route('admin.orders.show', $order)->with('status', 'Customer details saved.');
    }

    public function updateItems(Request $request, Order $order, OrderEditor $editor): RedirectResponse
    {
        $data = $request->validate([
            'version' => ['required', 'string'],
            'items' => ['required', 'array'],
            'items.*.quantity' => ['required', 'integer', 'min:0', 'max:100000'],
            'items.*.unitPrice' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'productId' => ['nullable', 'string'],
            'addQuantity' => ['nullable', 'required_with:productId', 'integer', 'min:1', 'max:100000'],
            'discount' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'deliveryFee' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'reason' => ['required', 'string', 'max:255'],
        ], [
            'items.*.quantity.*' => 'Enter each quantity as a whole number, or 0 to remove the item.',
            'items.*.unitPrice.*' => 'Enter a price for each item.',
            'reason.required' => 'Say why the order is changing. The shop sees this.',
        ]);
        $editor->updateItems(
            $order,
            array_map(fn (array $line): array => ['quantity' => (int) $line['quantity'], 'unitPrice' => round((float) $line['unitPrice'], 2)], $data['items']),
            filled($data['productId'] ?? null) ? ['productId' => $data['productId'], 'quantity' => (int) $data['addQuantity']] : null,
            round((float) ($data['discount'] ?? 0), 2),
            round((float) ($data['deliveryFee'] ?? $order->deliveryFee), 2),
            trim($data['reason']),
            $data['version'],
            $request->user(),
        );

        return redirect()->route('admin.orders.show', $order)->with('status', 'Order items saved.');
    }

    public function updateStatus(Request $request, Order $order, OrderEditor $editor): RedirectResponse
    {
        $data = $request->validate([
            'version' => ['required', 'string'],
            'action' => ['required', 'in:complete,cancel,return,reopen'],
            'statusReason' => ['required', 'string', 'max:255'],
        ], ['statusReason.required' => 'Say why the status is changing. The shop sees this.']);
        $editor->changeStatus($order, $data['action'], trim($data['statusReason']), $data['version'], $request->user());

        $reminder = $data['action'] === 'return' ? Delivery::query()->where('orderId', $order->id)->first()?->refundReminder() : null;

        return redirect()->route('admin.orders.show', $order)->with('status', trim('Order status changed. '.$reminder));
    }

    public function paymentProof(Order $order): StreamedResponse
    {
        $path = Transaction::query()->where('orderId', $order->id)->first()?->metadata['paymentProof']['path'] ?? null;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, 'payment-'.$order->paymentRef.'.'.pathinfo($path, PATHINFO_EXTENSION), [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function day(Request $request, string $key): ?Carbon
    {
        $value = (string) $request->query($key, '');

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) ? Carbon::parse($value, 'Africa/Lagos')->startOfDay() : null;
    }
}
