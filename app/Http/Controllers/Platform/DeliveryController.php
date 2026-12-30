<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Models\DeliveryCharge;
use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Services\DeliveryStatement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Deliveries SalesDock pays for, and what each shop owes for them. */
class DeliveryController extends Controller
{
    private const PER_PAGE = 20;

    public function index(Request $request, DeliveryStatement $statement): View
    {
        $balances = $statement->balances();
        $shops = Tenant::query()->withTrashed()
            ->whereIn('id', Delivery::query()->where('billedTo', 'PLATFORM')->select('tenantId'))
            ->orWhereIn('id', array_keys($balances))
            ->orderBy('name')->pluck('name', 'id');
        $shop = (string) $request->query('shop', '');
        $shop = $shops->has($shop) ? $shop : '';
        $attention = $request->boolean('attention');

        $query = Delivery::query()->where('billedTo', 'PLATFORM')
            ->when($shop !== '', fn ($query) => $query->where('tenantId', $shop));
        // Only parcels with both amounts can be compared, so one waiting for a Fez price does not look like a profit.
        $sums = (clone $query)->toBase()->whereNotNull('feeCollected')->whereNotNull('actualFee')->where('status', '!=', 'CANCELLED')
            ->selectRaw('coalesce(sum("feeCollected"), 0) as collected, coalesce(sum("actualFee"), 0) as charged')->first();
        $needsAttention = (clone $query)->whereIn('status', Delivery::ATTENTION_STATUSES)->count();
        $query->when($attention, fn ($query) => $query->whereIn('status', Delivery::ATTENTION_STATUSES));
        $total = (clone $query)->count();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($pages, max(1, (int) $request->query('page', 1)));
        $deliveries = $query->latest('createdAt')->forPage($page, self::PER_PAGE)->get();

        return view('platform.deliveries', [
            'deliveries' => $deliveries,
            'orders' => Order::query()->whereIn('id', $deliveries->pluck('orderId'))->get()->keyBy('id'),
            'charged' => DeliveryCharge::query()->whereIn('deliveryId', $deliveries->pluck('id'))->where('kind', 'CHARGE')->get()
                ->groupBy('deliveryId')->map(fn ($rows): float => (float) $rows->sum('amount')),
            'shops' => $shops,
            'shop' => $shop,
            'attention' => $attention,
            'owed' => array_filter($shop === '' ? $balances : [$shop => $balances[$shop] ?? 0], fn (float|int $amount): bool => $amount != 0),
            'history' => $shop === '' ? collect() : DeliveryCharge::query()->with('order')->where('tenantId', $shop)->latest('createdAt')->limit(50)->get(),
            'shared' => PlatformSetting::delivery()['shared'],
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'cards' => [
                ['label' => 'Customers paid', 'value' => '₦'.number_format((float) $sums->collected, 2)],
                ['label' => 'Fez charged', 'value' => '₦'.number_format((float) $sums->charged, 2)],
                ['label' => 'Difference', 'value' => self::signed((float) $sums->collected - (float) $sums->charged), 'class' => $sums->charged > $sums->collected ? 'loss' : ''],
                ['label' => 'Need attention', 'value' => number_format($needsAttention), 'class' => $needsAttention > 0 ? 'loss' : ''],
            ],
        ]);
    }

    public function charge(Request $request, Delivery $delivery, DeliveryStatement $statement): RedirectResponse
    {
        $data = $this->entry($request);
        $statement->charge($delivery, (float) $data['amount'], $data['reason'], $request->user());

        return back()->with('status', '₦'.number_format((float) $data['amount'], 2).' added to what this shop owes.');
    }

    public function clear(Request $request, Tenant $tenant, DeliveryStatement $statement): RedirectResponse
    {
        $data = $this->entry($request);
        $statement->clear($tenant->id, (float) $data['amount'], $data['reason'], $request->user());

        return back()->with('status', '₦'.number_format((float) $data['amount'], 2).' cleared from what '.$tenant->name.' owes.');
    }

    public static function signed(float $amount): string
    {
        return ($amount < 0 ? '−' : '').'₦'.number_format(abs($amount), 2);
    }

    /** @return array{amount: string, reason: string} */
    private function entry(Request $request): array
    {
        return $request->validate([
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:9999999'],
            'reason' => ['required', 'string', 'min:5', 'max:300'],
        ]);
    }
}
