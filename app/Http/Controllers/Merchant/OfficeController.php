<?php

namespace App\Http\Controllers\Merchant;

use App\Models\ActivityLog;
use App\Models\AuditLog;
use App\Models\BillingInvoice;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\DeliveryAccount;
use App\Models\DeliveryCharge;
use App\Models\Expense;
use App\Models\ExpenseItem;
use App\Models\FinancialGoal;
use App\Models\Notification;
use App\Models\Order;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\Product;
use App\Models\Role;
use App\Models\SalesLedger;
use App\Models\StaffPayroll;
use App\Models\StorefrontConfig;
use App\Models\Subscription;
use App\Models\Supplier;
use App\Models\TaxFiling;
use App\Models\Tenant;
use App\Models\TenantRegistration;
use App\Models\User;
use App\Models\VatSettings;
use App\Services\BranchOverview;
use App\Services\DeliveryStatement;
use App\Services\FezDelivery;
use App\Services\PaymentManager;
use App\Services\PosPayments;
use App\Services\RecurringBilling;
use App\Services\StorePayouts;
use App\Services\SubscriptionPricing;
use App\Services\TaxReturns;
use App\Support\Approval;
use App\Support\AuthMail;
use App\Support\BranchAccess;
use App\Support\Notices;
use App\Support\Password;
use App\Support\Permissions;
use App\Support\PlanFeatures;
use App\Support\Totp;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OfficeController extends MerchantController
{
    private const EXPENSE_METHODS = [
        'CASH' => 'Cash',
        'TRANSFER' => 'Bank transfer',
        'POS' => 'POS / Card',
        'OTHER' => 'Other',
    ];

    public function ledger(Request $request)
    {
        abort_unless($this->managesFinancials(), 403);

        $tenantId = $this->tenantId();
        $channels = [
            '' => 'All',
            'POS' => 'POS',
            'ONLINE' => 'Online',
            'WHATSAPP' => 'WhatsApp',
            'INSTAGRAM' => 'Instagram',
            'LINK' => 'Link',
        ];
        $channel = (string) $request->query('channel', '');
        if (! array_key_exists($channel, $channels)) {
            $channel = '';
        }
        $staff = BranchAccess::staff(User::query()->where('tenantId', $tenantId), $tenantId, $this->branchId())->orderBy('name')->pluck('name', 'id');
        $cashierId = (string) $request->query('cashier', '');
        if ($cashierId !== '' && ! $staff->has($cashierId)) {
            $cashierId = '';
        }
        $from = $this->ledgerDay((string) $request->query('from', ''));
        $to = $this->ledgerDay((string) $request->query('to', ''), true);

        $query = $this->branchLedger($tenantId, $this->branchId());
        if ($channel !== '') {
            $query->where('channel', $channel);
        }
        if ($cashierId !== '') {
            $query->where('cashierId', $cashierId);
        }
        if ($from) {
            $query->where('createdAt', '>=', $from);
        }
        if ($to) {
            $query->where('createdAt', '<=', $to);
        }

        $totals = (clone $query)->toBase()->selectRaw('coalesce(sum("grossRevenue"), 0) as gross_revenue, coalesce(sum("netRevenue"), 0) as net_revenue, coalesce(sum("totalVat"), 0) as total_vat, coalesce(sum("grossProfit"), 0) as gross_profit')->first();
        $chart = $this->ledgerChart(clone $query, $from, $to);
        $perPage = 20;
        $total = (clone $query)->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, (int) $request->query('page', 1)));
        $entries = $query->with('cashier')->latest('createdAt')->forPage($page, $perPage)->get();

        return view('merchant.financials', [
            'entries' => $entries,
            'channels' => $channels,
            'channel' => $channel,
            'cashiers' => ['' => 'All'] + $staff->all(),
            'cashierId' => $cashierId,
            'from' => $from ? $from->format('Y-m-d') : '',
            'to' => $to ? $to->format('Y-m-d') : '',
            'page' => $page,
            'pages' => $pages,
            'filtered' => $channel !== '' || $cashierId !== '' || $from || $to,
            'chart' => $chart,
            'summary' => [
                ['label' => 'Gross revenue', 'value' => $this->money($totals->gross_revenue ?? 0)],
                ['label' => 'Net revenue', 'value' => $this->money($totals->net_revenue ?? 0)],
                ['label' => 'Total VAT', 'value' => $this->money($totals->total_vat ?? 0)],
                ['label' => 'Gross profit', 'value' => $this->money($totals->gross_profit ?? 0)],
            ],
        ]);
    }

    public function financialsPdf(Request $request)
    {
        abort_unless($this->managesFinancials(), 403);

        $tenantId = $this->tenantId();
        $channels = [
            '' => 'All',
            'POS' => 'POS',
            'ONLINE' => 'Online',
            'WHATSAPP' => 'WhatsApp',
            'INSTAGRAM' => 'Instagram',
            'LINK' => 'Link',
        ];
        $channel = (string) $request->query('channel', '');
        if (! array_key_exists($channel, $channels)) {
            $channel = '';
        }
        $staff = BranchAccess::staff(User::query()->where('tenantId', $tenantId), $tenantId, $this->branchId())->orderBy('name')->pluck('name', 'id');
        $cashierId = (string) $request->query('cashier', '');
        if ($cashierId !== '' && ! $staff->has($cashierId)) {
            $cashierId = '';
        }
        $from = $this->ledgerDay((string) $request->query('from', ''));
        $to = $this->ledgerDay((string) $request->query('to', ''), true);

        $query = $this->branchLedger($tenantId, $this->branchId());
        if ($channel !== '') {
            $query->where('channel', $channel);
        }
        if ($cashierId !== '') {
            $query->where('cashierId', $cashierId);
        }
        if ($from) {
            $query->where('createdAt', '>=', $from);
        }
        if ($to) {
            $query->where('createdAt', '<=', $to);
        }

        $totals = (clone $query)->toBase()->selectRaw('coalesce(sum("grossRevenue"), 0) as gross_revenue, coalesce(sum("netRevenue"), 0) as net_revenue, coalesce(sum("totalVat"), 0) as total_vat, coalesce(sum("grossProfit"), 0) as gross_profit')->first();
        $entries = $query->with('cashier')->latest('createdAt')->limit(500)->get();
        $filters = [];
        if ($branchName = $this->branchName()) {
            $filters[] = 'Branch '.$branchName;
        }
        if ($channel !== '') {
            $filters[] = 'Channel '.$channels[$channel];
        }
        if ($cashierId !== '') {
            $filters[] = 'Cashier '.($staff[$cashierId] ?? 'Selected');
        }
        if ($from) {
            $filters[] = 'From '.$from->timezone('Africa/Lagos')->format('d M Y');
        }
        if ($to) {
            $filters[] = 'To '.$to->timezone('Africa/Lagos')->format('d M Y');
        }

        $spendQuery = Expense::query()->where('tenantId', $tenantId)->when($this->branchId(), fn ($spend, $branchId) => $spend->where('branchId', $branchId));
        if ($from) {
            $spendQuery->where('date', '>=', $from);
        }
        if ($to) {
            $spendQuery->where('date', '<=', $to);
        }
        $spent = (float) (clone $spendQuery)->sum('amount');
        $spendByCategory = (clone $spendQuery)->toBase()
            ->selectRaw('category, coalesce(sum(amount), 0) as total')
            ->groupBy('category')
            ->orderByDesc('total')
            ->get();
        $expenses = $spendQuery->with('items')->orderByDesc('date')->limit(500)->get();
        $netProfit = (float) ($totals->gross_profit ?? 0) - $spent;

        $range = $from || $to
            ? trim(($from ? $from->timezone('Africa/Lagos')->format('d M Y') : 'Start').' – '.($to ? $to->timezone('Africa/Lagos')->format('d M Y') : 'Now'))
            : 'All time';

        return view('merchant.financials-report', $this->reportBrand([
            'title' => $branchName ? 'Financials report · '.$branchName : 'Financials report',
            'range' => $range,
            'backUrl' => route('financials', $request->query()),
            'fingerprint' => implode('|', [
                'financials',
                $branchName ?? 'all',
                $range,
                (string) ($totals->gross_revenue ?? 0),
                (string) ($totals->net_revenue ?? 0),
                (string) ($totals->total_vat ?? 0),
                (string) ($totals->gross_profit ?? 0),
                (string) $entries->count(),
                (string) $spent,
                (string) $expenses->count(),
            ]),
            'summary' => [
                ['label' => 'Gross revenue', 'value' => $this->money($totals->gross_revenue ?? 0)],
                ['label' => 'Net revenue', 'value' => $this->money($totals->net_revenue ?? 0)],
                ['label' => 'Total VAT', 'value' => $this->money($totals->total_vat ?? 0)],
                ['label' => 'Gross profit', 'value' => $this->money($totals->gross_profit ?? 0)],
                ['label' => 'Operating expenses', 'value' => $this->money($spent)],
                ['label' => 'Net profit', 'value' => ($netProfit < 0 ? '−' : '').$this->money(abs($netProfit))],
            ],
            'entries' => $entries,
            'filters' => $filters,
            'expenses' => $expenses,
            'spendByCategory' => $spendByCategory,
            'expenseLabels' => $this->expenseCategories(),
            'expenseMethods' => self::EXPENSE_METHODS,
        ]));
    }

    public function storeGoal(Request $request)
    {
        abort_if($this->branchLimited(), 403);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'type' => ['required', 'in:REVENUE,ORDERS,PROFIT,NEW_CUSTOMERS'],
            'period' => ['required', 'in:DAILY,WEEKLY,MONTHLY,QUARTERLY,YEARLY,CUSTOM'],
            'targetValue' => ['required', 'numeric', 'min:0'],
            'startDate' => ['required', 'date'],
            'endDate' => ['required', 'date'],
            'notes' => ['nullable', 'string'],
        ]);
        FinancialGoal::query()->create($data + [
            'tenantId' => $this->tenantId(),
            'createdBy' => $this->user()->id,
        ]);

        return back()->with('status', 'Goal saved.');
    }

    public function showLedger(SalesLedger $ledger)
    {
        abort_unless($this->managesFinancials(), 403);
        abort_unless($ledger->tenantId === $this->tenantId(), 404);
        abort_if($this->branchLimited() && ! $this->branchLedger($ledger->tenantId, $this->branchId())->whereKey($ledger->id)->exists(), 404);
        $ledger->load(['cashier', 'items']);

        return view('merchant.ledger', [
            'entry' => $ledger,
            'ref' => strtoupper(substr((string) $ledger->orderId, -8)),
        ]);
    }

    public function taxFilings(Request $request, TaxReturns $returns)
    {
        abort_unless($this->managesTaxFilings(), 403);

        $tenantId = $this->tenantId();
        $returns->ensure($tenantId);
        $currentYear = now('Africa/Lagos')->format('Y');
        $closed = now('Africa/Lagos')->startOfMonth()->subMonth()->format('Y-m');
        $year = (string) $request->query('year', $currentYear);
        if (! preg_match('/^\d{4}$/', $year)) {
            $year = $currentYear;
        }

        $years = TaxFiling::query()
            ->where('tenantId', $tenantId)
            ->where('period', '<=', $closed)
            ->toBase()
            ->selectRaw('left(period, 4) as year')
            ->distinct()
            ->orderByDesc('year')
            ->pluck('year');
        $yearOptions = [$currentYear => $currentYear];
        foreach ($years as $value) {
            $yearOptions[(string) $value] = (string) $value;
        }
        krsort($yearOptions);

        $query = TaxFiling::query()
            ->where('tenantId', $tenantId)
            ->where('period', 'like', $year.'-%')
            ->where('period', '<=', $closed);
        $perPage = 20;
        $total = (clone $query)->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, (int) $request->query('page', 1)));

        return view('merchant.tax-filings', [
            'filings' => $query->orderByDesc('period')->forPage($page, $perPage)->get(),
            'year' => $year,
            'years' => $yearOptions,
            'page' => $page,
            'pages' => $pages,
            'filtered' => $year !== $currentYear,
        ]);
    }

    public function showTaxFiling(Request $request, TaxFiling $filing, TaxReturns $returns)
    {
        $filing = $this->guardTaxFiling($filing);
        $q = trim((string) $request->query('q', ''));
        $ledger = $returns->ledger($filing->tenantId, $filing->period);
        if ($q !== '') {
            $ledger->where(function ($inner) use ($q) {
                $inner->where('orderId', 'ilike', '%'.$q.'%')
                    ->orWhere('paymentMethod', 'ilike', '%'.$q.'%');
            });
        }
        $perPage = 20;
        $total = (clone $ledger)->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, (int) $request->query('page', 1)));

        return view('merchant.tax-filing', [
            'filing' => $filing,
            'entries' => $ledger->forPage($page, $perPage)->get(),
            'totals' => $returns->totals($filing->tenantId, $filing->period),
            'q' => $q,
            'page' => $page,
            'pages' => $pages,
            'filtered' => $q !== '',
        ]);
    }

    public function taxFilingPdf(TaxFiling $filing, TaxReturns $returns)
    {
        $filing = $this->guardTaxFiling($filing);
        $filing->load('tenant');

        return view('merchant.tax-return', [
            'filing' => $filing,
            'tenant' => $filing->tenant,
            'entries' => $returns->ledger($filing->tenantId, $filing->period)->get(),
            'totals' => $returns->totals($filing->tenantId, $filing->period),
        ]);
    }

    public function fileTaxFiling(Request $request, TaxFiling $filing)
    {
        $filing = $this->guardTaxFiling($filing);
        abort_unless($filing->status !== 'FILED', 403);

        $data = $request->validate([
            'submissionRef' => ['required', 'string', 'max:120'],
            'proof' => ['nullable', 'file', 'max:5120', 'mimes:jpg,jpeg,png,pdf'],
            'form' => ['nullable', 'string'],
        ]);
        $path = $request->file('proof')?->store('tax-proofs/'.$filing->tenantId, 'local');
        $filing->forceFill([
            'status' => 'FILED',
            'submissionRef' => trim($data['submissionRef']),
            'attachmentUrl' => $path,
            'filedAt' => now(),
            'totalTaxPaid' => $filing->totalVat,
        ])->save();
        $actor = $this->user();
        Approval::log($request, $filing->tenantId, $actor->id, $actor->id, 'TAX_SETTINGS_UPDATED', [
            'filingId' => $filing->id,
            'period' => $filing->period,
            'status' => 'FILED',
            'submissionRef' => $filing->submissionRef,
        ]);

        return redirect()->route('tax-filings')->with('status', 'Filing marked as submitted.');
    }

    public function expenses(Request $request)
    {
        abort_unless($this->managesFinancials(), 403);

        $tenantId = $this->tenantId();
        $categories = $this->expenseCategories();
        [
            'range' => $range,
            'query' => $query,
            'from' => $from,
            'to' => $to,
            'fromDay' => $fromDay,
            'toDay' => $toDay,
            'category' => $category,
            'search' => $search,
            'filtered' => $filtered,
            'today' => $defaultTo,
        ] = $this->expenseFilters($request);

        $spent = (clone $range)->toBase()->selectRaw('coalesce(sum(amount), 0) as total')->value('total');
        $pills = (clone $range)->toBase()
            ->selectRaw('category, coalesce(sum(amount), 0) as total')
            ->groupBy('category')
            ->orderByDesc('total')
            ->get();
        $topItems = ExpenseItem::query()
            ->whereIn('expenseId', (clone $range)->select('id'))
            ->toBase()
            ->selectRaw('min(name) as name, coalesce(sum(amount), 0) as total, count(*) as times')
            ->groupByRaw('lower(name)')
            ->orderByDesc('total')
            ->limit(8)
            ->get();
        $suggestions = ExpenseItem::query()
            ->where('tenantId', $tenantId)
            ->when($this->branchLimited(), fn ($items) => $items->whereIn('expenseId', Expense::query()->where('tenantId', $tenantId)->where('branchId', $this->branchId())->select('id')))
            ->toBase()
            ->selectRaw('min(name) as name, count(*) as uses')
            ->groupByRaw('lower(name)')
            ->orderByDesc('uses')
            ->limit(200)
            ->pluck('name');
        $books = $this->branchLedger($tenantId, $this->branchId())
            ->whereBetween('createdAt', [$from, $to])
            ->toBase()
            ->selectRaw('coalesce(sum("grossRevenue"), 0) as gross, coalesce(sum("totalCogs"), 0) as cogs, coalesce(sum("grossProfit"), 0) as profit')
            ->first();
        $gross = (float) ($books->gross ?? 0);
        $cogs = (float) ($books->cogs ?? 0);
        $profit = (float) ($books->profit ?? 0);
        $operating = (float) $spent;
        $net = $profit - $operating;

        $totalAmount = (clone $query)->toBase()->selectRaw('coalesce(sum(amount), 0) as total')->value('total');
        $perPage = 20;
        $total = (clone $query)->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, (int) $request->query('page', 1)));

        return view('merchant.expenses', [
            'branchNames' => BranchAccess::multi($tenantId) ? BranchAccess::all($tenantId)->pluck('name', 'id') : collect(),
            'viewing' => $this->branchId(),
            'viewingName' => $this->branchName(),
            'expenses' => $query->with('items')->orderByDesc('date')->orderByDesc('createdAt')->forPage($page, $perPage)->get(),
            'categories' => ['' => 'All'] + $categories,
            'labels' => $categories,
            'methods' => self::EXPENSE_METHODS,
            'category' => $category,
            'search' => $search,
            'from' => $fromDay,
            'to' => $toDay,
            'today' => $defaultTo,
            'page' => $page,
            'pages' => $pages,
            'filtered' => $filtered,
            'totalAmount' => (float) $totalAmount,
            'pills' => $pills,
            'topItems' => $topItems,
            'suggestions' => $suggestions,
            'pnl' => [
                'gross' => $gross,
                'cogs' => $cogs,
                'profit' => $profit,
                'profitMargin' => $gross > 0 ? round(($profit / $gross) * 100, 1) : 0,
                'operating' => $operating,
                'net' => $net,
                'netMargin' => $gross > 0 ? round(($net / $gross) * 100, 1) : 0,
            ],
        ]);
    }

    public function storeExpense(Request $request)
    {
        abort_unless($this->managesFinancials(), 403);
        $expense = new Expense([
            'tenantId' => $this->tenantId(),
            'branchId' => $this->branchId(),
            'createdBy' => $this->user()->id,
        ]);
        $this->saveExpense($request, $expense);

        return back()->with('status', 'Expense logged.');
    }

    public function updateExpense(Request $request, Expense $expense)
    {
        $expense = $this->guardExpense($expense);
        $this->saveExpense($request, $expense);

        return back()->with('status', 'Expense saved.');
    }

    public function destroyExpense(Expense $expense)
    {
        $expense = $this->guardExpense($expense);
        $expense->delete();

        return back()->with('status', 'Expense deleted.');
    }

    public function exportExpenses(Request $request)
    {
        abort_unless($this->managesFinancials(), 403);

        ['query' => $query, 'fromDay' => $fromDay, 'toDay' => $toDay] = $this->expenseFilters($request);
        $labels = $this->expenseCategories();
        $expenses = $query->with('items')->orderBy('date')->orderBy('createdAt')->get();

        return response()->streamDownload(function () use ($expenses, $labels) {
            $out = fopen('php://output', 'w');
            $write = fn (array $row) => fputcsv($out, array_map(
                fn ($cell) => is_string($cell) && preg_match('/^[=+\-@]/', $cell) ? "'".$cell : $cell,
                $row
            ), escape: '');
            fwrite($out, "\xEF\xBB\xBF");
            $write(['Date', 'Title', 'Category', 'Payment', 'Item', 'Quantity', 'Unit', 'Item amount', 'Expense total', 'Notes']);
            foreach ($expenses as $expense) {
                $base = [
                    $expense->date?->timezone('Africa/Lagos')->format('Y-m-d'),
                    $expense->title,
                    $labels[$expense->category] ?? $expense->category,
                    self::EXPENSE_METHODS[$expense->paymentMethod ?? ''] ?? '',
                ];
                if ($expense->items->isEmpty()) {
                    $write([...$base, '', '', '', '', $expense->amount, $expense->notes]);

                    continue;
                }
                foreach ($expense->items as $item) {
                    $write([...$base, $item->name, $item->quantity, $item->unit, $item->amount, $expense->amount, $expense->notes]);
                }
            }
            fclose($out);
        }, 'expenses-'.$fromDay.'-to-'.$toDay.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function analytics(Request $request)
    {
        abort_unless($this->managesAnalytics(), 403);

        $tenantId = $this->tenantId();
        [$period, $start, $end, $prevStart, $prevEnd] = $this->analyticsWindow($request);
        [$branchId, $branchNames] = $this->analyticsBranch($request, $tenantId);
        $current = $this->analyticsTotals($tenantId, $start, $end, $branchId);
        $previous = $this->analyticsTotals($tenantId, $prevStart, $prevEnd, $branchId);
        $gross = $current['gross'];

        return view('merchant.analytics', [
            'branch' => $branchId ?? '',
            'branchNames' => $branchNames,
            'branchLabel' => $branchId ? $branchNames[$branchId] : null,
            'period' => $period,
            'periods' => [
                '7' => 'Last 7 days',
                '30' => 'Last 30 days',
                '90' => 'Last 90 days',
                '365' => 'Last year',
                'custom' => 'Custom range',
            ],
            'from' => $start->copy()->timezone('Africa/Lagos')->toDateString(),
            'to' => $end->copy()->timezone('Africa/Lagos')->toDateString(),
            'range' => $start->copy()->timezone('Africa/Lagos')->format('d M').' – '.$end->copy()->timezone('Africa/Lagos')->format('d M Y'),
            'filtered' => $period !== '30' || ($branchId !== null && ! $this->branchId()),
            'kpis' => [
                'gross' => $gross,
                'cogs' => $current['cogs'],
                'vat' => $current['vat'],
                'profit' => $current['profit'],
                'net' => $current['net'],
                'orders' => $current['orders'],
                'aov' => $current['orders'] > 0 ? $gross / $current['orders'] : 0,
                'margin' => $gross > 0 ? round(($current['profit'] / $gross) * 100, 1) : 0,
                'cogsShare' => $gross > 0 ? round(($current['cogs'] / $gross) * 100, 1) : 0,
                'revenueGrowth' => $this->growth($gross, $previous['gross']),
                'profitGrowth' => $this->growth($current['profit'], $previous['profit']),
            ],
            'chart' => $this->analyticsChart($tenantId, $start, $end, $branchId),
            'channels' => $this->analyticsChannels($tenantId, $start, $end, $branchId),
            'dayparts' => $this->analyticsDayparts($tenantId, $start, $end, $branchId),
            'branches' => $this->branchId() ? [] : $this->analyticsBranches($tenantId, $start, $end),
            'oneBranch' => (bool) $this->branchId(),
            'staffRows' => $this->analyticsStaff($tenantId, $start, $end, $branchId),
            'products' => $this->analyticsProducts($tenantId, $start, $end, $branchId),
        ]);
    }

    public function analyticsPdf(Request $request)
    {
        abort_unless($this->managesAnalytics(), 403);

        $tenantId = $this->tenantId();
        [$period, $start, $end, $prevStart, $prevEnd] = $this->analyticsWindow($request);
        [$branchId, $branchNames] = $this->analyticsBranch($request, $tenantId);
        $current = $this->analyticsTotals($tenantId, $start, $end, $branchId);
        $previous = $this->analyticsTotals($tenantId, $prevStart, $prevEnd, $branchId);
        $gross = $current['gross'];

        return view('merchant.analytics-report', $this->reportBrand([
            'title' => $branchId ? 'Analytics report · '.$branchNames[$branchId] : 'Analytics report',
            'range' => $start->copy()->timezone('Africa/Lagos')->format('d M Y').' – '.$end->copy()->timezone('Africa/Lagos')->format('d M Y'),
            'backUrl' => route('analytics', $request->query()),
            'branchLabel' => $branchId ? $branchNames[$branchId] : null,
            'fingerprint' => implode('|', [
                'analytics',
                $period,
                $branchId ?? 'all',
                $start->toIso8601String(),
                $end->toIso8601String(),
                (string) $gross,
                (string) $current['profit'],
                (string) $current['orders'],
            ]),
            'kpis' => [
                'gross' => $gross,
                'cogs' => $current['cogs'],
                'vat' => $current['vat'],
                'profit' => $current['profit'],
                'net' => $current['net'],
                'orders' => $current['orders'],
                'aov' => $current['orders'] > 0 ? $gross / $current['orders'] : 0,
                'margin' => $gross > 0 ? round(($current['profit'] / $gross) * 100, 1) : 0,
                'revenueGrowth' => $this->growth($gross, $previous['gross']),
                'profitGrowth' => $this->growth($current['profit'], $previous['profit']),
            ],
            'channels' => $this->analyticsChannels($tenantId, $start, $end, $branchId),
            'dayparts' => $this->analyticsDayparts($tenantId, $start, $end, $branchId),
            'branches' => $this->branchId() ? [] : $this->analyticsBranches($tenantId, $start, $end),
            'oneBranch' => (bool) $this->branchId(),
            'staffRows' => $this->analyticsStaff($tenantId, $start, $end, $branchId),
            'products' => $this->analyticsProducts($tenantId, $start, $end, $branchId),
            'period' => $period,
        ]));
    }

    public function staff(Request $request)
    {
        abort_unless($this->seesStaff(), 403);

        $tenantId = $this->tenantId();
        $q = trim((string) $request->query('q', ''));
        $roleId = (string) $request->query('role', '');
        $branchId = (string) $request->query('branch', '');
        $status = (string) $request->query('status', '');
        $shopRoles = Role::query()->where('tenantId', $tenantId)->orderBy('name')->get();
        $roles = $shopRoles->pluck('name', 'id');
        $branches = $this->staffBranches($tenantId);
        $viewing = $this->branchId();
        $assignable = $shopRoles->filter(fn (Role $role): bool => $role->name !== 'Owner'
            && $this->canDelegateRole($role->role, $role->permissions ?? []))->pluck('name', 'id');
        [$slots, $limit] = $this->staffSlots($tenantId);

        $query = BranchAccess::staff(User::query()->with(['role', 'branch'])->where('tenantId', $tenantId), $tenantId, $viewing);
        if ($q !== '') {
            $query->where(function ($inner) use ($q) {
                $inner->where('name', 'ilike', '%'.$q.'%')
                    ->orWhere('email', 'ilike', '%'.$q.'%')
                    ->orWhere('phone', 'ilike', '%'.$q.'%');
            });
        }
        if ($roleId !== '' && $roles->has($roleId)) {
            $query->where('roleId', $roleId);
        }
        if ($viewing) {
            $branchId = '';
        }
        if ($branchId === 'none') {
            $query->whereNull('branchId');
        } elseif ($branchId !== '' && $branches->has($branchId)) {
            $query->where('branchId', $branchId);
        }
        if ($status === 'active') {
            $query->where('isActive', true);
        } elseif ($status === 'inactive') {
            $query->where('isActive', false);
        }

        $perPage = 20;
        $total = (clone $query)->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, (int) $request->query('page', 1)));

        return view('merchant.staff', [
            'people' => $query->orderBy('name')->forPage($page, $perPage)->get(),
            'q' => $q,
            'roleId' => $roleId = $roles->has($roleId) ? $roleId : '',
            'branchId' => $branchId = ($branchId === 'none' || $branches->has($branchId) ? $branchId : ''),
            'status' => $status = (in_array($status, ['active', 'inactive'], true) ? $status : ''),
            'roles' => $roles,
            'assignable' => $assignable,
            'branches' => $branches,
            'canWrite' => $this->writesStaff(),
            'viewing' => $viewing,
            'slots' => $slots,
            'limit' => $limit,
            'full' => $slots >= $limit,
            'page' => $page,
            'pages' => $pages,
            'filtered' => $q !== '' || $roleId !== '' || $branchId !== '' || $status !== '',
        ]);
    }

    public function storeStaff(Request $request)
    {
        abort_unless($this->writesStaff(), 403);

        $tenantId = $this->tenantId();
        [$slots, $limit] = $this->staffSlots($tenantId);
        if ($slots >= $limit) {
            return back()->withErrors(['staff' => 'Staff limit reached. Upgrade the plan to add more.'])->withInput();
        }

        if ($this->branchLimited()) {
            $request->merge(['branchId' => $this->branchId()]);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8'],
            'phone' => ['nullable', 'string', 'max:50'],
            'roleId' => ['required', 'string'],
            'branchId' => ['required', 'string'],
            'form' => ['nullable', 'string'],
        ]);
        $email = strtolower(trim($data['email']));
        if (User::query()->whereRaw('lower(email) = ?', [$email])->exists()) {
            return back()->withErrors(['email' => 'That email is already in use.'])->withInput();
        }

        $role = $this->staffRole($tenantId, $data['roleId']);
        $branch = Branch::query()->where('tenantId', $tenantId)->whereKey($data['branchId'])->first();
        if (! $branch) {
            return back()->withErrors(['branchId' => 'Choose a branch for this shop.'])->withInput();
        }

        $user = User::query()->create([
            'tenantId' => $tenantId,
            'name' => $data['name'],
            'email' => $email,
            'passwordHash' => Hash::make($data['password'], ['rounds' => 12]),
            'pin' => hash('sha256', '0000'),
            'pinIsDefault' => true,
            'phone' => ($data['phone'] ?? null) ?: null,
            'roleId' => $role->id,
            'branchId' => $branch->id,
            'isActive' => true,
        ]);

        Approval::log($request, $tenantId, $this->user()->id, $this->user()->id, 'USER_CREATED', [
            'newUserId' => $user->id,
            'email' => $email,
            'roleId' => $role->id,
        ]);

        $shop = Tenant::query()->whereKey($tenantId)->value('name') ?: 'your shop';
        AuthMail::send($email, $user->name, 'Welcome to the team at '.$shop, [
            'preheader' => 'Your SalesDock sign-in details are inside.',
            'heading' => 'Welcome to the team',
            'kicker' => $shop,
            'paragraphs' => [
                'Hi <strong style="color:#111827;">'.e($user->name).'</strong>, an account is ready for you at '.e($shop).'.',
            ],
            'summaryTitle' => 'Sign in',
            'summary' => [
                'Email' => $email,
                'Temporary password' => $data['password'],
                'PIN' => '0000',
                'Role' => $role->name,
            ],
            'url' => route('login'),
            'label' => 'Sign in',
            'note' => 'Change this password after you sign in. The PIN is 0000 until you set your own on the next login.',
        ]);

        return back()->with('status', 'Staff member added.');
    }

    public function showStaff(User $user)
    {
        abort_unless($this->seesStaff(), 403);
        $this->guardStaffBranch($user);
        $user->load(['role', 'branch']);
        $tenantId = $this->tenantId();
        $actor = $this->user();

        return view('merchant.staff-member', [
            'member' => $user,
            'canWrite' => $this->writesStaff() && $this->canManageStaffTarget($user),
            'isOwner' => $user->role?->name === 'Owner',
            'isSelf' => $user->id === $actor->id,
            'roles' => Role::query()->where('tenantId', $tenantId)->where('name', '!=', 'Owner')->orderBy('name')->get()
                ->filter(fn (Role $role): bool => $this->canDelegateRole($role->role, $role->permissions ?? []))->pluck('name', 'id'),
            'branches' => $this->staffBranches($tenantId),
            'fixedBranch' => $this->branchLimited(),
            'activity' => ActivityLog::query()
                ->where('tenantId', $tenantId)
                ->when($user->role?->name === 'Owner' && $this->branchLimited(), fn ($query) => $query->whereRaw('1 = 0'))
                ->where('userId', $user->id)
                ->latest('timestamp')
                ->limit(20)
                ->get(),
            'initials' => $this->initials($user->name),
        ]);
    }

    public function updateStaff(Request $request, User $user): RedirectResponse
    {
        abort_unless($this->writesStaff(), 403);
        $this->guardStaffBranch($user);
        $user->load('role');
        $isOwner = $user->role?->name === 'Owner';
        abort_if($isOwner && $user->id !== $this->user()->id, 403);
        $this->authorizeStaffTarget($user);
        if ($this->branchLimited()) {
            // Only the owner moves people between branches.
            $request->merge(['branchId' => $this->branchId()]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'roleId' => ['nullable', 'string'],
            'branchId' => ['required', 'string'],
            'password' => ['nullable', 'string', 'min:8'],
            'form' => ['nullable', 'string'],
        ]);

        $tenantId = $this->tenantId();
        $branch = Branch::query()->where('tenantId', $tenantId)->whereKey($data['branchId'])->first();
        if (! $branch) {
            return back()->withErrors(['branchId' => 'Choose a branch for this shop.'])->withInput();
        }

        $roleId = $user->roleId;
        if (! $isOwner) {
            if ($user->id === $this->user()->id && ($data['roleId'] ?? '') !== $user->roleId) {
                return back()->withErrors(['roleId' => 'You cannot change your own role.'])->withInput();
            }
            $roleId = $this->staffRole($tenantId, (string) ($data['roleId'] ?? ''))->id;
        }

        $roleChanged = $roleId !== $user->roleId;
        $user->fill([
            'name' => $data['name'],
            'phone' => $data['phone'] ?? null,
            'roleId' => $roleId,
            'branchId' => $branch->id,
        ]);
        if (! empty($data['password'])) {
            $user->passwordHash = Hash::make($data['password'], ['rounds' => 12]);
        }
        $user->save();

        Approval::log($request, $tenantId, $this->user()->id, $this->user()->id, $roleChanged ? 'ROLE_CHANGED' : 'USER_UPDATED', [
            'targetUserId' => $user->id,
            'roleId' => $roleId,
        ]);

        return back()->with('status', 'Staff saved.');
    }

    public function toggleStaff(Request $request, User $user)
    {
        abort_unless($this->writesStaff(), 403);
        $this->guardStaffBranch($user);
        $user->load('role');
        abort_if($user->id === $this->user()->id, 403);
        abort_if($user->role?->name === 'Owner', 403);
        $this->authorizeStaffTarget($user);

        $user->isActive = ! $user->isActive;
        $user->save();

        Approval::log($request, $this->tenantId(), $this->user()->id, $this->user()->id, $user->isActive ? 'USER_UPDATED' : 'USER_DELETED', [
            'targetUserId' => $user->id,
            'email' => $user->email,
            'isActive' => $user->isActive,
        ]);

        return back()->with('status', $user->isActive ? 'Staff reactivated.' : 'Staff deactivated.');
    }

    public function resetStaffPin(Request $request, User $user): RedirectResponse
    {
        abort_unless($this->writesStaff(), 403);
        $this->guardStaffBranch($user);
        abort_if($user->role?->name === 'Owner', 403);
        $this->authorizeStaffTarget($user);

        $user->pin = hash('sha256', '0000');
        $user->pinIsDefault = true;
        $user->save();

        Approval::log($request, $this->tenantId(), $this->user()->id, $this->user()->id, 'USER_UPDATED', [
            'targetUserId' => $user->id,
            'resetPin' => true,
        ]);

        return back()->with('status', 'PIN reset.');
    }

    public function payroll(Request $request)
    {
        abort_unless($this->seesPayroll(), 403);

        $tenantId = $this->tenantId();
        $period = (string) $request->query('period', '');
        $staffId = (string) $request->query('staff', '');
        $status = (string) $request->query('status', '');
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            $period = '';
        }
        $people = BranchAccess::staff(User::query()->where('tenantId', $tenantId), $tenantId, $this->branchId())->orderBy('name')->pluck('name', 'id');
        if (! $people->has($staffId)) {
            $staffId = '';
        }
        if (! in_array($status, ['paid', 'pending'], true)) {
            $status = '';
        }

        $query = BranchAccess::staff(StaffPayroll::query()->with('user.role')->where('tenantId', $tenantId), $tenantId, $this->branchId());
        if ($period !== '') {
            $query->where('period', $period);
        }
        if ($staffId !== '') {
            $query->where('userId', $staffId);
        }
        if ($status === 'paid') {
            $query->where('isPaid', true);
        } elseif ($status === 'pending') {
            $query->where('isPaid', false);
        }

        $summary = (clone $query)->toBase()->selectRaw('coalesce(sum("netPay"), 0) as total, coalesce(sum(case when "isPaid" then "netPay" else 0 end), 0) as paid, count(*) filter (where not "isPaid") as pending, count(*) as payslips')->first();
        $perPage = 20;
        $total = (int) ($summary->payslips ?? 0);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, (int) $request->query('page', 1)));

        return view('merchant.payroll', [
            'rows' => $query->latest('createdAt')->forPage($page, $perPage)->get(),
            'period' => $period,
            'staffId' => $staffId,
            'status' => $status,
            'people' => $people,
            'summary' => [
                'total' => (float) ($summary->total ?? 0),
                'paid' => (float) ($summary->paid ?? 0),
                'pending' => (int) ($summary->pending ?? 0),
                'payslips' => $total,
            ],
            'page' => $page,
            'pages' => $pages,
            'filtered' => $period !== '' || $staffId !== '' || $status !== '',
        ]);
    }

    public function storePayroll(Request $request)
    {
        abort_unless($this->seesPayroll(), 403);

        $data = $this->payrollData($request);
        $tenantId = $this->tenantId();
        $person = $this->payrollPerson($tenantId, $data['userId']);
        if (StaffPayroll::query()->where('userId', $person->id)->where('period', $data['period'])->exists()) {
            return back()->withErrors(['period' => 'Payroll for '.$person->name.' is already recorded for '.$data['period'].'.'])->withInput();
        }

        StaffPayroll::query()->create($this->payrollAmounts($data) + [
            'tenantId' => $tenantId,
            'userId' => $person->id,
            'branchId' => $person->branchId,
            'period' => $data['period'],
            'isPaid' => false,
        ]);

        return back()->with('status', 'Payslip recorded.');
    }

    public function updatePayroll(Request $request, StaffPayroll $payroll)
    {
        abort_unless($this->seesPayroll(), 403);
        $this->guardPayroll($payroll);

        $data = $this->payrollData($request);
        $person = $this->payrollPerson($payroll->tenantId, $data['userId']);
        $clash = StaffPayroll::query()
            ->where('userId', $person->id)
            ->where('period', $data['period'])
            ->whereKeyNot($payroll->id)
            ->exists();
        if ($clash) {
            return back()->withErrors(['period' => 'Payroll for '.$person->name.' is already recorded for '.$data['period'].'.'])->withInput();
        }

        $payroll->fill($this->payrollAmounts($data) + [
            'userId' => $person->id,
            'branchId' => $payroll->userId === $person->id ? $payroll->branchId : $person->branchId,
            'period' => $data['period'],
        ]);
        $payroll->save();

        Approval::log($request, $payroll->tenantId, $this->user()->id, $this->user()->id, 'USER_UPDATED', [
            'payrollId' => $payroll->id,
            'userId' => $person->id,
            'period' => $data['period'],
        ]);

        return back()->with('status', 'Payslip saved.');
    }

    public function payPayroll(Request $request, StaffPayroll $payroll)
    {
        abort_unless($this->seesPayroll(), 403);
        $this->guardPayroll($payroll);
        abort_if($payroll->isPaid, 403);

        $payroll->isPaid = true;
        $payroll->paidAt = Carbon::now();
        $payroll->save();

        Approval::log($request, $this->tenantId(), $this->user()->id, $this->user()->id, 'USER_UPDATED', [
            'payrollId' => $payroll->id,
            'userId' => $payroll->userId,
            'period' => $payroll->period,
            'paid' => true,
        ]);

        return back()->with('status', 'Payslip marked paid.');
    }

    public function printPayroll(StaffPayroll $payroll)
    {
        abort_unless($this->seesPayroll(), 403);
        $this->guardPayroll($payroll);
        $payroll->load('user.role');

        return view('merchant.payslip', [
            'payroll' => $payroll,
            'tenant' => Tenant::query()->find($this->tenantId()),
        ]);
    }

    public function account()
    {
        $email = $this->user()->email;

        return $this->screen('My orders', [
            'columns' => ['When', 'Status', 'Total'],
            'rows' => Order::query()->where('customerEmail', $email)->latest()->limit(50)->get()->map(fn ($order) => [
                optional($order->createdAt)->format('d M Y'),
                e($order->status),
                $this->money($order->netAmount),
            ]),
        ]);
    }

    public function loyalty()
    {
        $customer = Customer::query()->where('email', $this->user()->email)->first();

        return $this->screen('Loyalty', [
            'stats' => [
                ['label' => 'Points', 'value' => $customer->loyaltyPoints ?? 0],
                ['label' => 'Spend', 'value' => $this->money($customer->totalSpend ?? 0)],
                ['label' => 'Orders', 'value' => $customer->totalOrders ?? 0],
            ],
        ]);
    }

    public function viewBranch(Request $request): RedirectResponse
    {
        $user = $this->user();
        abort_unless(BranchAccess::owner($user) && BranchAccess::multi($user->tenantId), 403);
        $branchId = (string) $request->input('branch', '');
        abort_unless($branchId === '' || Branch::query()->where('tenantId', $user->tenantId)->whereKey($branchId)->exists(), 404);
        BranchAccess::pick($user, $branchId ?: null);
        session()->forget(['pos_cart', 'pos_hold']);
        $to = $request->input('to') === 'dashboard' ? redirect()->route('dashboard') : back();

        return $to->with('status', $branchId === ''
            ? 'You are viewing all branches.'
            : 'You are viewing '.Branch::query()->whereKey($branchId)->value('name').'.');
    }

    public function branches(Request $request)
    {
        abort_unless($this->seesBranches(), 403);

        $tenantId = $this->tenantId();
        $q = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', '');
        if (! in_array($status, ['active', 'inactive'], true)) {
            $status = '';
        }
        [$slots, $limit] = $this->branchSlots($tenantId);

        $query = Branch::query()->withCount('users as staffCount')->where('tenantId', $tenantId);
        if ($q !== '') {
            $query->where('name', 'ilike', '%'.$q.'%');
        }
        if ($status === 'active') {
            $query->where('isActive', true);
        } elseif ($status === 'inactive') {
            $query->where('isActive', false);
        }

        $perPage = 20;
        $total = (clone $query)->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, (int) $request->query('page', 1)));

        $multi = BranchAccess::multi($tenantId);
        $planLimit = BranchAccess::planLimit($tenantId);

        return view('merchant.branches', [
            'today' => $multi ? app(BranchOverview::class)->today($tenantId) : [],
            'owner' => BranchAccess::owner($this->user()),
            'tooMany' => $planLimit !== null && $slots > $planLimit
                ? ['limit' => $planLimit, 'open' => BranchAccess::all($tenantId)->where('isActive', true)->values()] : null,
            'states' => FezDelivery::states(),
            'branches' => $query->orderByDesc('isMain')->orderBy('name')->forPage($page, $perPage)->get(),
            'q' => $q,
            'status' => $status,
            'slots' => $slots,
            'limit' => $limit,
            'full' => $slots >= $limit,
            'page' => $page,
            'pages' => $pages,
            'filtered' => $q !== '' || $status !== '',
        ]);
    }

    public function storeBranch(Request $request)
    {
        abort_unless($this->seesBranches(), 403);

        $tenantId = $this->tenantId();
        [$slots, $limit] = $this->branchSlots($tenantId);
        if ($slots >= $limit) {
            return back()->withErrors(['branch' => 'Your plan allows '.$limit.' branch'.($limit === 1 ? '' : 'es').'.'])->withInput();
        }

        $data = $this->branchData($request);
        $main = $request->boolean('isMain');
        DB::transaction(function () use ($tenantId, $data, $main) {
            if ($main) {
                Branch::query()->where('tenantId', $tenantId)->where('isMain', true)->update(['isMain' => false]);
            }
            Branch::query()->create($data + [
                'tenantId' => $tenantId,
                'isMain' => $main,
                'isActive' => true,
            ]);
        });

        return back()->with('status', 'Branch added.');
    }

    public function updateBranch(Request $request, Branch $branch)
    {
        abort_unless($this->seesBranches(), 403);
        abort_unless($branch->tenantId === $this->tenantId(), 404);

        $data = $this->branchData($request);
        $main = $request->boolean('isMain');
        if ($branch->isMain && ! $main) {
            return back()->withErrors(['isMain' => 'The shop keeps one main branch. Mark another branch as main first.'])->withInput();
        }

        DB::transaction(function () use ($branch, $data, $main) {
            if ($main && ! $branch->isMain) {
                Branch::query()->where('tenantId', $branch->tenantId)->where('isMain', true)->update(['isMain' => false]);
            }
            $branch->fill($data + ['isMain' => $main || $branch->isMain]);
            $branch->save();
        });

        return back()->with('status', 'Branch saved.');
    }

    /** On a plan that covers fewer branches, the owner chooses which ones stay open. The rest are kept, but closed. */
    public function keepBranches(Request $request): RedirectResponse
    {
        abort_unless($this->seesBranches() && BranchAccess::owner($this->user()), 403);
        $tenantId = $this->tenantId();
        $keep = $request->validate(['keep' => ['nullable', 'array'], 'keep.*' => ['string']])['keep'] ?? [];
        $limit = BranchAccess::planLimit($tenantId);
        $open = BranchAccess::all($tenantId)->where('isActive', true);
        $main = $open->firstWhere('isMain', true) ?? $open->first();
        $kept = $open->filter(fn (Branch $branch): bool => $branch->id === $main?->id || in_array($branch->id, $keep, true));
        if ($limit !== null && $kept->count() > $limit) {
            return back()->withErrors(['branch' => 'Your plan covers '.$limit.' open branch'.($limit === 1 ? '' : 'es').', counting the main one. Choose fewer, or upgrade.']);
        }
        Branch::query()->where('tenantId', $tenantId)->where('isActive', true)->whereNotIn('id', $kept->pluck('id'))->update(['isActive' => false, 'updatedAt' => now()]);
        BranchAccess::changed();

        return back()->with('status', 'Saved. '.$kept->pluck('name')->join(', ', ' and ').($kept->count() === 1 ? ' stays' : ' stay').' open.');
    }

    public function toggleBranch(Branch $branch)
    {
        abort_unless($this->seesBranches(), 403);
        abort_unless($branch->tenantId === $this->tenantId(), 404);

        if ($branch->isActive && $branch->isMain) {
            return back()->withErrors(['branch' => 'The main branch stays active.']);
        }

        if (! $branch->isActive) {
            [$slots, $limit] = $this->branchSlots($branch->tenantId);
            if ($slots >= $limit) {
                return back()->withErrors(['branch' => 'Your plan allows '.$limit.' branch'.($limit === 1 ? '' : 'es').'.']);
            }
        }

        $branch->isActive = ! $branch->isActive;
        $branch->save();

        return back()->with('status', $branch->isActive ? 'Branch activated.' : 'Branch deactivated.');
    }

    public function settings(Request $request)
    {
        abort_unless($this->seesSettings(), 403);

        $tenant = Tenant::query()->findOrFail($this->tenantId());
        $vat = VatSettings::query()->firstOrNew(['tenantId' => $tenant->id]);
        $store = StorefrontConfig::query()->firstOrNew(['tenantId' => $tenant->id]);
        $subscription = Subscription::query()->with('plan')->where('tenantId', $tenant->id)->first();
        $opensStorefront = PlanFeatures::includes(
            $subscription?->features() ?? [],
            ['Storefront / Online Store', 'White-label Storefront']
        );
        $managesSuppliers = PlanFeatures::includes($subscription?->features() ?? [], ['Supplier Management']);
        $section = (string) $request->query('section', 'business');
        if ($section === 'storefront' && ! $opensStorefront) {
            return redirect()->route('not-eligible');
        }
        if ($section === 'restock' && ! $managesSuppliers) {
            return redirect()->route('not-eligible');
        }
        if (! in_array($section, ['business', 'payments', 'vat', 'storefront', 'delivery', 'restock', 'subscription'], true)) {
            $section = 'business';
        }
        $days = null;
        if ($subscription?->currentPeriodEnd) {
            $seconds = $subscription->currentPeriodEnd->getTimestamp() - now()->getTimestamp();
            $days = (int) ceil($seconds / 86400);
        }

        return view('merchant.settings', [
            'onlineBranch' => BranchAccess::online($tenant->id),
            'onlineBranches' => BranchAccess::multi($tenant->id)
                ? BranchAccess::all($tenant->id)->whereIn('id', BranchAccess::selling($tenant->id))->pluck('name', 'id')->all() : [],
            'section' => $section,
            'tenant' => $tenant,
            'vat' => $vat,
            'store' => $store,
            'subscription' => $subscription,
            'days' => $days,
            'opensStorefront' => $opensStorefront,
            'managesSuppliers' => $managesSuppliers,
            'restock' => $section === 'restock' ? [
                'suppliersOn' => Supplier::query()->where('tenantId', $tenant->id)->where('isActive', true)->where('restockDrafts', true)->count(),
                'suppliers' => Supplier::query()->where('tenantId', $tenant->id)->where('isActive', true)->count(),
                'linkedProducts' => Product::query()->where('tenantId', $tenant->id)->where('isActive', true)->whereNotNull('supplierId')->count(),
                'unlinkedProducts' => Product::query()->where('tenantId', $tenant->id)->where('isActive', true)->whereNull('supplierId')->count(),
            ] : null,
            'storeUrl' => $tenant->slug ? route('store.show', $tenant->slug) : null,
            'banks' => in_array($section, ['storefront', 'payments'], true) ? ($section === 'payments' ? app(PaymentManager::class)->forPos($tenant) : app(PaymentManager::class)->active())->banks() : [],
            'platformSplitPercent' => $section === 'storefront'
                ? round((float) PlatformSetting::payment()['platform_split'] * 100, 1)
                : null,
            'payoutConnected' => in_array($section, ['storefront', 'payments'], true) && $store
                ? (bool) $store->{($section === 'payments' ? app(PaymentManager::class)->forPos($tenant) : app(PaymentManager::class)->active())->subaccountColumn()}
                : false,
            'gatewayLabel' => in_array($section, ['storefront', 'payments'], true) ? ($section === 'payments' ? app(PaymentManager::class)->forPos($tenant) : app(PaymentManager::class)->active())->label() : null,
            'canChangePayoutAccount' => $this->canChangePayoutAccount(),
            'deliveryAccount' => $section === 'delivery' ? DeliveryAccount::query()->firstOrNew(['tenantId' => $tenant->id]) : null,
            'deliveryStates' => $section === 'delivery' ? FezDelivery::states() : [],
            'deliveryConfig' => $section === 'delivery' ? PlatformSetting::delivery() : null,
            'deliveryShared' => $section === 'delivery' && PlatformSetting::delivery()['shared'] ? [
                'paidOnline' => $store && app(PaymentManager::class)->active()->ready() && filled($store->{app(PaymentManager::class)->active()->subaccountColumn()}),
                'available' => app(FezDelivery::class)->enabled() && app(FezDelivery::class)->sharedProblem() === null,
                'noWeight' => Product::query()->where('tenantId', $tenant->id)->where('isActive', true)->whereIn('availabilityMode', ['BOTH', 'ONLINE_ONLY'])
                    ->where(fn ($query) => $query->whereNull('weightKg')->orWhere('weightKg', '<=', 0))->count(),
                'owed' => app(DeliveryStatement::class)->owed($tenant->id),
                'charges' => DeliveryCharge::query()->with('order')->where('tenantId', $tenant->id)->latest('createdAt')->limit(20)->get(),
            ] : null,
            'deliveryAttention' => $section === 'delivery'
                ? Delivery::query()->where('tenantId', $tenant->id)->whereIn('status', Delivery::ATTENTION_STATUSES)->count()
                : 0,
        ]);
    }

    public function resolveBankAccount(Request $request, StorePayouts $payouts): JsonResponse
    {
        abort_unless($this->seesSettings(), 403);
        $data = $request->validate([
            'bankCode' => ['required', 'string', 'max:20'],
            'bankAccount' => ['required', 'string', 'regex:/^[0-9]{10}$/'],
            'posPaymentProvider' => ['nullable', Rule::in(['paystack', 'flutterwave'])],
        ]);

        try {
            $gateway = ! empty($data['posPaymentProvider']) ? app(PaymentManager::class)->driver($data['posPaymentProvider']) : null;
            $accountName = $payouts->resolveAccount($data['bankCode'], $data['bankAccount'], $gateway);
        } catch (\RuntimeException $exception) {
            if ($exception->getCode() === 503) {
                Log::warning('Bank account lookup unavailable', [
                    'provider' => app(PaymentManager::class)->active()->name(),
                    'provider_status' => $exception->getPrevious()?->getCode() ?? $exception->getCode(),
                ]);

                return response()->json([
                    'message' => $exception->getMessage(),
                    'errors' => ['bankAccount' => [$exception->getMessage()]],
                ], 503)->header('Cache-Control', 'no-store');
            }
            throw ValidationException::withMessages(['bankAccount' => $exception->getMessage()]);
        }

        return response()->json(['accountName' => $accountName])->header('Cache-Control', 'no-store');
    }

    public function updateSettings(Request $request)
    {
        abort_unless($this->seesSettings(), 403);

        $section = (string) $request->input('section', 'business');
        if ($section === 'storefront') {
            $features = Subscription::query()->with('plan')->where('tenantId', $this->tenantId())->first()?->features() ?? [];
            if (! PlanFeatures::includes($features, ['Storefront / Online Store', 'White-label Storefront'])) {
                return redirect()->route('not-eligible');
            }
        }

        if ($section === 'restock') {
            $features = Subscription::query()->with('plan')->where('tenantId', $this->tenantId())->first()?->features() ?? [];
            if (! PlanFeatures::includes($features, ['Supplier Management'])) {
                return redirect()->route('not-eligible');
            }
        }

        return match ($section) {
            'payments' => $this->savePayments($request),
            'vat' => $this->saveVat($request),
            'storefront' => $this->saveStorefront($request),
            'restock' => $this->saveRestock($request),
            default => $this->saveBusiness($request),
        };
    }

    private function saveRestock(Request $request)
    {
        $on = $request->boolean('restockDrafts');
        $settings = ['restockDrafts' => $on];
        if ($request->boolean('restockChannelsPresent')) {
            $settings['restockAlertEmail'] = $request->boolean('restockAlertEmail');
            $settings['restockAlertWhatsApp'] = $request->boolean('restockAlertWhatsApp');
        }
        Tenant::query()->whereKey($this->tenantId())->update($settings);

        return redirect()->route('settings', ['section' => 'restock'])->with('status', $on
            ? 'Restock drafts are on. Suppliers you have switched on will get draft orders when stock runs low.'
            : 'Restock drafts are off for the whole shop.');
    }

    /** @param array{bankCode: string, bankAccount: string} $details */
    private function payoutAccountChanged(StorefrontConfig $store, array $details): bool
    {
        return (string) $store->bankCode !== trim($details['bankCode'])
            || (string) $store->bankAccount !== trim($details['bankAccount']);
    }

    /** @param array{bankCode: string, bankAccount: string} $details */
    private function confirmPayoutAccountChange(Request $request, StorefrontConfig $store, array $details, bool $force = false): void
    {
        if (! $force && ! $this->payoutAccountChanged($store, $details)) {
            return;
        }
        abort_unless($this->canChangePayoutAccount(), 403);

        $limiterKey = 'payout-account-password:'.$this->user()->id;
        if (RateLimiter::tooManyAttempts($limiterKey, 5)) {
            throw ValidationException::withMessages(['password' => 'Too many password attempts. Please wait a minute and try again.']);
        }
        $data = $request->validate(['password' => ['required', 'string']], [
            'password.required' => 'Enter your login password to change this bank account.',
        ]);
        if (! Password::check($data['password'], $this->user()->passwordHash)) {
            RateLimiter::hit($limiterKey, 60);
            throw ValidationException::withMessages(['password' => 'The login password is incorrect.']);
        }
        RateLimiter::clear($limiterKey);
    }

    private function savePayments(Request $request): RedirectResponse
    {
        if ($request->boolean('paymentMethodsPresent')) {
            $request->merge(['posPaymentMethods' => $request->input('posPaymentMethods', [])]);
        }
        $data = $request->validate([
            'paymentMethodsPresent' => ['nullable', 'boolean'],
            'posPaymentProvider' => ['nullable', Rule::in(['paystack', 'flutterwave'])],
            'posPaymentMethods' => ['sometimes', 'array', 'min:1'],
            'posPaymentMethods.*' => ['required', 'string', Rule::in(array_keys(Tenant::POS_PAYMENT_METHODS)), 'distinct'],
            'cashlessOnly' => ['nullable', 'boolean'],
            'requireVerifiedPayments' => ['nullable', 'boolean'],
            'bankCode' => ['nullable', 'required_with:bankAccount', 'string', 'max:20'],
            'bankAccount' => ['nullable', 'required_with:bankCode', 'digits:10'],
            'accountName' => ['nullable', 'string', 'max:255'],
        ]);
        $tenant = Tenant::query()->findOrFail($this->tenantId());
        if (array_key_exists('posPaymentProvider', $data) && $data['posPaymentProvider'] !== $tenant->posPaymentProvider) {
            $store = StorefrontConfig::query()->firstOrNew(['tenantId' => $tenant->id]);
            $this->confirmPayoutAccountChange($request, $store, ['bankCode' => (string) $store->bankCode, 'bankAccount' => (string) $store->bankAccount], true);
        }
        $tenant->fill([
            'posPaymentProvider' => array_key_exists('posPaymentProvider', $data) ? $data['posPaymentProvider'] : $tenant->posPaymentProvider,
            'cashlessOnly' => $request->boolean('cashlessOnly'),
            'requireVerifiedPayments' => $request->boolean('requireVerifiedPayments'),
            'posPaymentMethods' => $data['posPaymentMethods'] ?? $tenant->posPaymentMethods,
        ]);
        if ($tenant->enabledPosPaymentMethods() === []) {
            throw ValidationException::withMessages(['posPaymentMethods' => 'Enable at least one payment method that works with your cashless and verification settings.']);
        }
        if (! empty($data['bankAccount'])) {
            $store = StorefrontConfig::query()->firstOrNew(['tenantId' => $tenant->id]);
            $this->confirmPayoutAccountChange($request, $store, $data);
            $gateway = app(PaymentManager::class)->forPos($tenant);
            if ($this->canChangePayoutAccount() && ($this->payoutAccountChanged($store, $data) || ! $store->{$gateway->subaccountColumn()})) {
                try {
                    app(StorePayouts::class)->sync($tenant, $store, $data, $gateway);
                } catch (\RuntimeException $exception) {
                    return back()->withInput($request->except('password'))->withErrors(['bankAccount' => $exception->getMessage()]);
                }
            }
        }
        if ($request->boolean('requireVerifiedPayments')) {
            app(PosPayments::class)->assertReady($tenant->id, $tenant);
        }
        $tenant->forceFill([
            'cashlessOnly' => $request->boolean('cashlessOnly'),
            'requireVerifiedPayments' => $request->boolean('requireVerifiedPayments'),
        ])->save();
        $this->settingsAudit($request, 'payments');

        return redirect()->route('settings', ['section' => 'payments'])->with('status', 'Payment settings saved.');
    }

    public function roles(Request $request)
    {
        abort_unless($this->seesRoles(), 403);

        $builtin = ['Owner', 'Manager', 'Supervisor', 'Cashier', 'Staff Admin'];
        $roles = Role::query()
            ->where('tenantId', $this->tenantId())
            ->withCount('users as peopleCount')
            ->get()
            ->sortBy(fn ($role) => sprintf('%02d%s', ($index = array_search($role->name, $builtin, true)) === false ? 99 : $index, $role->name))
            ->values();
        $picked = $roles->firstWhere('id', (string) $request->query('role', ''));
        $locked = $picked?->name === 'Owner';
        $kept = ['Owner', 'Manager', 'Supervisor', 'Cashier', 'Staff Admin'];

        return view('merchant.roles', [
            'roles' => $roles,
            'picked' => $picked,
            'locked' => $locked,
            'flags' => $locked
                ? array_fill_keys(Permissions::KEYS, true)
                : Permissions::normalize($picked?->permissions ?? []),
            'details' => Permissions::details(),
            'levels' => [
                'CASHIER' => 'Cashier',
                'SUPERVISOR' => 'Supervisor',
                'MANAGER' => 'Manager',
                'ADMIN' => 'Admin',
            ],
            'canDelete' => $picked && ! in_array($picked->name, $kept, true) && ! $picked->isDefault && (int) $picked->peopleCount === 0,
        ]);
    }

    public function storeRole(Request $request)
    {
        abort_unless($this->seesRoles(), 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'role' => ['required', 'in:CASHIER,SUPERVISOR,MANAGER,ADMIN'],
        ]);
        $name = trim($data['name']);
        if (strcasecmp($name, 'Owner') === 0) {
            return back()->withErrors(['name' => 'The name Owner is reserved.'])->withInput();
        }
        $tenantId = $this->tenantId();
        if (Role::query()->where('tenantId', $tenantId)->where('name', $name)->exists()) {
            return back()->withErrors(['name' => 'A role named '.$name.' already exists.'])->withInput();
        }

        $permissions = match ($data['role']) {
            'CASHIER' => Permissions::defaults('Cashier'),
            'SUPERVISOR' => Permissions::defaults('Supervisor'),
            'MANAGER' => Permissions::defaults('Manager'),
            default => Permissions::defaults(''),
        };
        abort_unless($this->canDelegateRole($data['role'], $permissions), 403);

        $role = Role::query()->create([
            'tenantId' => $tenantId,
            'name' => $name,
            'role' => $data['role'],
            'isDefault' => false,
            'permissions' => $permissions,
        ]);

        return redirect()->route('roles', ['role' => $role->id])->with('status', 'Role added.');
    }

    public function updateRole(Request $request, Role $role)
    {
        abort_unless($this->seesRoles(), 403);
        abort_unless($role->tenantId === $this->tenantId(), 404);
        if ($role->name === 'Owner') {
            return back()->withErrors(['role' => 'The owner role stays on every ability.']);
        }
        abort_if($role->id === $this->user()->roleId, 403);
        abort_unless($this->canDelegateRole($role->role, $role->permissions ?? []), 403);

        $flags = array_fill_keys(Permissions::KEYS, false);
        $data = $request->validate(['permissions' => ['sometimes', 'array'], 'permissions.*' => ['string']]);
        foreach ($data['permissions'] ?? [] as $key) {
            if (array_key_exists($key, $flags)) {
                $flags[$key] = true;
            }
        }
        abort_unless($this->canDelegateRole($role->role, $flags), 403);
        $role->permissions = $flags;
        $role->save();

        return redirect()->route('roles', ['role' => $role->id])->with('status', 'Permissions saved.');
    }

    public function destroyRole(Role $role)
    {
        abort_unless($this->seesRoles(), 403);
        abort_unless($role->tenantId === $this->tenantId(), 404);
        if (in_array($role->name, ['Owner', 'Manager', 'Supervisor', 'Cashier', 'Staff Admin'], true) || $role->isDefault) {
            return back()->withErrors(['role' => 'This role stays.']);
        }
        if ($role->users()->exists()) {
            return back()->withErrors(['role' => 'This role still has people on it.']);
        }
        abort_unless($this->canDelegateRole($role->role, $role->permissions ?? []), 403);
        $role->delete();

        return redirect()->route('roles')->with('status', 'Role deleted.');
    }

    public function auditLogs(Request $request)
    {
        abort_unless($this->seesAudit(), 403);

        $actions = $this->auditActions();
        $action = (string) $request->query('action', '');
        if (! array_key_exists($action, $actions)) {
            $action = '';
        }
        $q = mb_substr(trim((string) $request->query('q', '')), 0, 80);
        [$fromAt, $toAt, $from, $to] = $this->historyWindow($request);

        $query = AuditLog::query()->where('tenantId', $this->tenantId())->with(['user', 'supervisor']);
        if ($q !== '') {
            $like = $this->likeTerm($q);
            $query->whereHas('user', fn ($user) => $user->where('name', 'ilike', $like));
        }
        if ($action !== '') {
            $query->where('action', $action);
        }
        $this->applyHistoryWindow($query, $fromAt, $toAt);
        [$page, $pages, $logs] = $this->historyPage($request, $query->latest('timestamp'));

        return view('merchant.audit-logs', [
            'logs' => $logs,
            'actions' => ['' => 'All'] + $actions,
            'labels' => $actions,
            'action' => $action,
            'q' => $q,
            'from' => $from,
            'to' => $to,
            'page' => $page,
            'pages' => $pages,
            'filtered' => $q !== '' || $action !== '' || $from !== '' || $to !== '',
        ]);
    }

    public function activityLogs(Request $request)
    {
        abort_unless($this->seesActivity(), 403);

        $tenantId = $this->tenantId();
        $modules = $this->activityModules();
        $module = (string) $request->query('module', '');
        if (! array_key_exists($module, $modules)) {
            $module = '';
        }
        // The owner works across branches, so a manager's log leaves the owner out.
        $people = BranchAccess::staff(User::query()->where('tenantId', $tenantId), $tenantId, $this->branchId())
            ->when($this->branchLimited(), fn ($staff) => $staff->whereDoesntHave('role', fn ($role) => $role->where('name', 'Owner')))
            ->orderBy('name')->pluck('name', 'id');
        $person = (string) $request->query('person', '');
        if ($person !== '' && ! $people->has($person)) {
            $person = '';
        }
        $q = mb_substr(trim((string) $request->query('q', '')), 0, 80);
        [$fromAt, $toAt, $from, $to] = $this->historyWindow($request);

        $query = ActivityLog::query()->where('tenantId', $tenantId)->with('user')
            ->when($this->branchId(), fn ($logs) => $logs->whereIn('userId', $people->keys()));
        if ($q !== '') {
            $query->where('description', 'ilike', $this->likeTerm($q));
        }
        if ($module !== '') {
            $query->where('module', $module);
        }
        if ($person !== '') {
            $query->where('userId', $person);
        }
        $this->applyHistoryWindow($query, $fromAt, $toAt);
        [$page, $pages, $logs] = $this->historyPage($request, $query->latest('timestamp'));

        return view('merchant.activity-logs', [
            'logs' => $logs,
            'modules' => ['' => 'All'] + $modules,
            'labels' => $modules,
            'module' => $module,
            'people' => ['' => 'All'] + $people->all(),
            'person' => $person,
            'roles' => [
                'CASHIER' => 'Cashier',
                'SUPERVISOR' => 'Supervisor',
                'MANAGER' => 'Manager',
                'ADMIN' => 'Admin',
                'SUPER_ADMIN' => 'Platform admin',
                'CLIENT' => 'Customer',
            ],
            'q' => $q,
            'from' => $from,
            'to' => $to,
            'page' => $page,
            'pages' => $pages,
            'filtered' => $q !== '' || $module !== '' || $person !== '' || $from !== '' || $to !== '',
        ]);
    }

    public function notificationsUnread()
    {
        $user = $this->user();
        if (! $user->tenantId) {
            return response()->json(['unread' => 0]);
        }
        $unread = Notices::scope($user)->where('isRead', false)->count();

        return response()->json(['unread' => $unread]);
    }

    public function notifications(Request $request)
    {
        $user = $this->user();
        abort_unless($user->tenantId, 403);

        $limited = Notices::limited($user);
        $labels = Notices::types($limited);
        $type = (string) $request->query('type', '');
        if (! array_key_exists($type, $labels)) {
            $type = '';
        }
        $allowed = Notices::scope($user);
        $unread = (clone $allowed)->where('isRead', false)->count();
        $query = clone $allowed;
        if ($type !== '') {
            $query->where('type', $type);
        }
        $perPage = 20;
        $total = (clone $query)->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, (int) $request->query('page', 1)));

        return view('merchant.notifications', [
            'notes' => $query->latest('createdAt')->forPage($page, $perPage)->get(),
            'types' => ['' => 'All'] + $labels,
            'labels' => $labels,
            'type' => $type,
            'unread' => $unread,
            'page' => $page,
            'pages' => $pages,
            'filtered' => $type !== '',
        ]);
    }

    public function readNotifications()
    {
        $user = $this->user();
        abort_unless($user->tenantId, 403);
        Notices::scope($user)->where('isRead', false)->update([
            'isRead' => true,
            'readAt' => now(),
        ]);

        return back();
    }

    public function readNotification(Notification $notification)
    {
        $user = $this->user();
        abort_unless($user->tenantId && $notification->tenantId === $user->tenantId, 404);
        abort_unless(Notices::scope($user)->whereKey($notification->id)->exists(), 404);
        $notification->isRead = true;
        $notification->readAt = Carbon::now();
        $notification->save();

        return back();
    }

    public function profile(Request $request)
    {
        $user = $this->user()->loadMissing('role', 'branch');
        $sections = [
            'profile' => 'Profile',
            'password' => 'Password',
            'pin' => 'PIN',
            'two-factor' => 'Two-factor',
            'activity' => 'Activity',
        ];
        $section = (string) $request->query('section', 'profile');
        if (! array_key_exists($section, $sections)) {
            $section = 'profile';
        }
        $pending = $request->session()->get('profile_2fa_secret');
        $activity = collect();
        if ($section === 'activity' && $user->tenantId) {
            $activity = ActivityLog::query()
                ->where('tenantId', $user->tenantId)
                ->where('userId', $user->id)
                ->latest('timestamp')
                ->limit(20)
                ->get();
        }

        return view('merchant.profile', [
            'member' => $user,
            'needsRecoveryEmailConfirmation' => TenantRegistration::query()->where('email', $user->email)
                ->whereNotNull('phoneVerifiedAt')->where('emailVerified', false)->exists(),
            'sections' => $sections,
            'section' => $section,
            'initials' => $this->initials($user->name),
            'pendingSecret' => is_string($pending) ? $pending : null,
            'qr' => is_string($pending) ? Totp::qr(Totp::uri($pending, $user->email)) : null,
            'activity' => $activity,
            'modules' => $this->activityModules(),
        ]);
    }

    public function updateProfile(Request $request)
    {
        return match ($request->input('section')) {
            'password' => $this->savePassword($request),
            'pin' => $this->savePin($request),
            'two-factor' => $this->saveTwoFactor($request),
            default => $this->saveProfileDetails($request),
        };
    }

    private function saveProfileDetails(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'photo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);
        $user = $this->user();
        $user->name = trim($data['name']);
        $user->phone = trim((string) ($data['phone'] ?? '')) ?: null;
        if ($request->hasFile('photo')) {
            $folder = 'people/'.($user->tenantId ?: $user->id);
            $user->avatarUrl = $this->publicUrl($request->file('photo')->store($folder, 'public'));
        }
        $user->save();

        return redirect()->route('profile', ['section' => 'profile'])->with('status', 'Profile saved.');
    }

    private function savePassword(Request $request)
    {
        $data = $request->validate([
            'current' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8'],
            'confirm' => ['required', 'same:password'],
        ], [
            'confirm.same' => 'The passwords do not match.',
        ]);
        $user = $this->user();
        if (! Password::check($data['current'], $user->passwordHash)) {
            return redirect()->route('profile', ['section' => 'password'])->withErrors(['current' => 'That password is not right.']);
        }
        $user->passwordHash = Hash::make($data['password'], ['rounds' => 12]);
        $user->save();

        return redirect()->route('profile', ['section' => 'password'])->with('status', 'Password changed.');
    }

    private function savePin(Request $request)
    {
        $data = $request->validate([
            'current' => ['required', 'string'],
            'pin' => ['required', 'digits:4'],
            'pin_confirmation' => ['required', 'digits:4', 'same:pin'],
        ], [
            'pin_confirmation.same' => 'The PINs do not match.',
        ]);
        $user = $this->user();
        if (! Password::check($data['current'], $user->passwordHash)) {
            return redirect()->route('profile', ['section' => 'pin'])->withErrors(['current' => 'That password is not right.']);
        }
        $user->pin = hash('sha256', $data['pin']);
        $user->pinIsDefault = false;
        $user->save();

        return redirect()->route('profile', ['section' => 'pin'])->with('status', 'PIN updated.');
    }

    private function saveTwoFactor(Request $request)
    {
        $user = $this->user();
        $intent = (string) $request->input('intent');

        if ($intent === 'start' && ! $user->twoFaEnabled) {
            $request->session()->put('profile_2fa_secret', Totp::secret());

            return redirect()->route('profile', ['section' => 'two-factor']);
        }

        if ($intent === 'confirm' && ! $user->twoFaEnabled) {
            $secret = $request->session()->get('profile_2fa_secret');
            $data = $request->validate([
                'code' => ['required', 'digits:6'],
            ]);
            if (! is_string($secret) || ! Totp::verify($secret, $data['code'])) {
                return redirect()->route('profile', ['section' => 'two-factor'])->withErrors(['code' => 'That code is not right.']);
            }
            $user->twoFaSecret = $secret;
            $user->twoFaEnabled = true;
            $user->save();
            $request->session()->forget('profile_2fa_secret');
            $this->profileAudit($request, $user, 'TWO_FA_ENABLED');

            return redirect()->route('profile', ['section' => 'two-factor'])->with('status', 'Two-factor turned on.');
        }

        if ($intent === 'disable' && $user->twoFaEnabled) {
            $data = $request->validate([
                'current' => ['required', 'string'],
            ]);
            if (! Password::check($data['current'], $user->passwordHash)) {
                return redirect()->route('profile', ['section' => 'two-factor'])->withErrors(['current' => 'That password is not right.']);
            }
            $user->twoFaEnabled = false;
            $user->twoFaSecret = null;
            $user->save();
            $request->session()->forget('profile_2fa_secret');
            $this->profileAudit($request, $user, 'TWO_FA_DISABLED');

            return redirect()->route('profile', ['section' => 'two-factor'])->with('status', 'Two-factor turned off.');
        }

        return redirect()->route('profile', ['section' => 'two-factor']);
    }

    private function profileAudit(Request $request, User $user, string $action): void
    {
        if (! $user->tenantId) {
            return;
        }

        Approval::log($request, $user->tenantId, $user->id, $user->id, $action, []);
    }

    public function billing(Request $request, PaymentManager $payments)
    {
        $tenantId = $this->tenantId();
        $cycles = [
            'MONTHLY' => 'Monthly',
            'QUARTERLY' => 'Quarterly',
            'ANNUALLY' => 'Annually',
        ];
        $hints = [
            'MONTHLY' => 'Billed every month',
            'QUARTERLY' => 'Billed every three months',
            'ANNUALLY' => 'Billed once a year',
        ];
        $subscription = Subscription::query()->with('plan')->where('tenantId', $tenantId)->first();
        $cycle = (string) $request->query('cycle', $subscription->billingCycle ?? 'MONTHLY');
        if (! array_key_exists($cycle, $cycles)) {
            $cycle = 'MONTHLY';
        }
        $perPage = 20;
        $invoiceQuery = BillingInvoice::query()->where('tenantId', $tenantId)->latest('createdAt');
        $total = (clone $invoiceQuery)->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, (int) $request->query('page', 1)));
        $gateway = $payments->active();

        return view('merchant.billing', [
            'subscription' => $subscription,
            'renewalSetup' => $subscription && app(RecurringBilling::class)->canAuthorize($this->user(), $tenantId) && ! $subscription->autoRenew
                ? app(RecurringBilling::class)->renewalSetup($subscription) : null,
            'renewalApprovalUrl' => $subscription && app(RecurringBilling::class)->canAuthorize($this->user(), $tenantId)
                ? app(RecurringBilling::class)->renewalApprovalUrl($tenantId) : null,
            'pendingRenewalConsent' => BillingInvoice::query()->where('tenantId', $tenantId)->where('status', 'PENDING')
                ->where('billingMetadata->autoRenewRequested', true)
                ->when($subscription?->recurringConsent['revokedAt'] ?? null, fn ($query, $revokedAt) => $query->where('billingMetadata->consent->acceptedAt', '>', $revokedAt))->exists(),
            'plans' => Plan::query()->purchasable()->orderBy('monthlyPrice')->get(),
            'invoices' => $invoiceQuery->forPage($page, $perPage)->get(),
            'cycles' => $cycles,
            'hints' => $hints,
            'cycle' => $cycle,
            'suffix' => ['MONTHLY' => '/mo', 'QUARTERLY' => '/qtr', 'ANNUALLY' => '/yr'],
            'statuses' => [
                'TRIALING' => 'Trialing',
                'ACTIVE' => 'Active',
                'PAST_DUE' => 'Past due',
                'SUSPENDED' => 'Suspended',
                'CANCELLED' => 'Cancelled',
                'EXPIRED' => 'Expired',
            ],
            'invoiceStatuses' => [
                'PENDING' => 'Pending',
                'PAID' => 'Paid',
                'FAILED' => 'Failed',
                'REFUNDED' => 'Refunded',
                'WAIVED' => 'Waived',
            ],
            'canChange' => $this->changesBilling(),
            'introductoryEligible' => ! BillingInvoice::query()->where('tenantId', $tenantId)->where('status', 'PAID')->exists(),
            'ready' => $gateway->ready(),
            'gatewayLabel' => $gateway->label(),
            'page' => $page,
            'pages' => $pages,
        ]);
    }

    public function invoice(BillingInvoice $invoice)
    {
        return view('merchant.invoice', $this->invoiceData($invoice));
    }

    public function invoiceDocument(BillingInvoice $invoice)
    {
        return view('merchant.invoice-document', $this->invoiceData($invoice));
    }

    /**
     * @return array<string, mixed>
     */
    private function invoiceData(BillingInvoice $invoice): array
    {
        abort_unless($invoice->tenantId === $this->tenantId(), 404);

        $plan = ! empty($invoice->billingMetadata['planId']) ? Plan::query()->find($invoice->billingMetadata['planId']) : null;
        if (! $plan && $invoice->subscriptionId) {
            $plan = Subscription::query()->with('plan')->find($invoice->subscriptionId)?->plan;
        }
        if (! $plan && $invoice->gatewayRef) {
            $plan = Plan::query()->whereKey($invoice->gatewayRef)->first();
        }

        $tenant = Tenant::query()->findOrFail($this->tenantId());
        $owner = User::query()
            ->where('tenantId', $tenant->id)
            ->whereHas('role', fn ($query) => $query->where('name', 'Owner'))
            ->orderBy('createdAt')
            ->first();

        return [
            'invoice' => $invoice,
            'tenant' => $tenant,
            'ownerName' => $owner?->name,
            'plan' => $plan,
            'company' => config('app.company'),
            'docHash' => 'DOC-'.strtoupper(substr(hash('sha256', $invoice->id.'|'.$invoice->status.'|'.config('app.key')), 0, 16)),
            'canChange' => $this->changesBilling(),
            'cycles' => [
                'MONTHLY' => 'Monthly',
                'QUARTERLY' => 'Quarterly',
                'ANNUALLY' => 'Annually',
            ],
            'invoiceStatuses' => [
                'PENDING' => 'Pending',
                'PAID' => 'Paid',
                'FAILED' => 'Failed',
                'REFUNDED' => 'Refunded',
                'WAIVED' => 'Waived',
            ],
        ];
    }

    public function choosePlan(Request $request, PaymentManager $payments)
    {
        abort_unless($this->changesBilling(), 403);

        $data = $request->validate([
            'plan' => ['required', 'string'],
            'cycle' => ['required', 'in:MONTHLY,QUARTERLY,ANNUALLY'],
        ]);
        $tenantId = $this->tenantId();
        if (app(RecurringBilling::class)->hasUncertainRenewal($tenantId)) {
            return back()->withErrors(['plan' => 'An automatic renewal is awaiting confirmation. Check its status before making another payment.']);
        }
        $plan = Plan::query()->purchasable()->whereKey($data['plan'])->first();
        if (! $plan) {
            return back()->withErrors(['plan' => 'Choose a plan from the list.']);
        }
        $subscription = Subscription::query()->where('tenantId', $tenantId)->first();
        if ($subscription && $subscription->status === 'ACTIVE' && $subscription->planId === $plan->id && $subscription->billingCycle === $data['cycle']) {
            return redirect()->route('billing', ['cycle' => $data['cycle']]);
        }

        $pricing = SubscriptionPricing::quote($plan, $data['cycle'], $tenantId);
        $amount = SubscriptionPricing::amount($pricing);
        if ($amount <= 0) {
            return back()->withErrors(['plan' => $plan->name.' is not available on that billing cycle. Choose another cycle.']);
        }
        if (! $payments->active()->ready()) {
            return back()->withErrors(['plan' => 'Online payments are not configured yet. Ask support to finish Admin → Settings → Payments.']);
        }

        $start = Carbon::now();
        $end = $this->periodEnd($start, $data['cycle']);
        $invoice = BillingInvoice::query()
            ->where('tenantId', $tenantId)
            ->where('status', 'PENDING')
            ->whereNull('billingMetadata')
            ->latest('createdAt')
            ->first();
        if ($invoice && $invoice->dueDate && $invoice->dueDate->lt(now())) {
            $invoice->update([
                'status' => 'FAILED',
                'failedAt' => now(),
                'failureReason' => 'Checkout session expired after 30 minutes',
            ]);
            $invoice = null;
        }
        $payload = [
            'billingCycle' => $data['cycle'],
            'amount' => $amount,
            'currency' => 'NGN',
            'gateway' => strtoupper($payments->active()->name()),
            'gatewayRef' => $plan->id,
            'billingMetadata' => ['kind' => 'manual', 'planId' => $plan->id, 'pricing' => $pricing],
            'periodStart' => $start,
            'periodEnd' => $end,
            'dueDate' => now()->addMinutes(30),
        ];
        if ($invoice) {
            $invoice->update($payload);
        } else {
            $invoice = BillingInvoice::query()->create($payload + [
                'tenantId' => $tenantId,
                'invoiceNumber' => 'INV-'.now()->format('YmdHis').'-'.strtoupper(str()->random(5)),
                'status' => 'PENDING',
            ]);
        }

        return redirect()->route('billing.pay', $invoice);
    }

    private function changesBilling(): bool
    {
        $user = $this->user()->loadMissing('role');
        if ($user->isSuperAdmin || $user->role?->name === 'Owner') {
            return true;
        }
        if ($user->role?->name === 'Staff Admin') {
            return false;
        }

        return in_array($user->role?->role ?? 'CASHIER', ['MANAGER', 'ADMIN', 'SUPER_ADMIN'], true);
    }

    private function periodEnd(Carbon $start, string $cycle): Carbon
    {
        return RecurringBilling::periodEnd($start, $cycle);
    }

    private function payrollData(Request $request): array
    {
        return $request->validate([
            'userId' => ['required', 'string'],
            'period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'baseSalary' => ['required', 'numeric', 'min:0'],
            'bonus' => ['nullable', 'numeric', 'min:0'],
            'deductions' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'form' => ['nullable', 'string'],
            'payroll' => ['nullable', 'string'],
        ]);
    }

    private function guardPayroll(StaffPayroll $payroll): void
    {
        abort_unless($payroll->tenantId === $this->tenantId(), 404);
        abort_if($this->branchLimited() && ! BranchAccess::staff(StaffPayroll::query()->whereKey($payroll->id), $payroll->tenantId, $this->branchId())->exists(), 404);
    }

    private function payrollPerson(string $tenantId, string $userId): User
    {
        $person = User::query()->where('tenantId', $tenantId)->whereKey($userId)->first();
        if (! $person || ($this->branchLimited() && BranchAccess::home($person) !== $this->branchId())) {
            throw ValidationException::withMessages([
                'userId' => 'Choose a staff member from this shop.',
            ]);
        }

        return $person;
    }

    private function payrollAmounts(array $data): array
    {
        $bonus = (float) ($data['bonus'] ?? 0);
        $deductions = (float) ($data['deductions'] ?? 0);

        return [
            'baseSalary' => $data['baseSalary'],
            'bonus' => $bonus,
            'deductions' => $deductions,
            'netPay' => (float) $data['baseSalary'] + $bonus - $deductions,
            'notes' => ($data['notes'] ?? '') !== '' ? $data['notes'] : null,
        ];
    }

    private function seesPayroll(): bool
    {
        $user = $this->user()->loadMissing('role');
        if ($user->isSuperAdmin || $user->role?->name === 'Owner') {
            return true;
        }

        $role = $user->role?->role ?? 'CASHIER';
        if (! in_array($role, ['SUPERVISOR', 'MANAGER', 'ADMIN', 'SUPER_ADMIN'], true)) {
            return false;
        }

        return ! empty(Permissions::normalize($user->role?->permissions ?? [])['canManagePayroll']);
    }

    private function seesSettings(): bool
    {
        $user = $this->user()->loadMissing('role');
        if ($user->isSuperAdmin || $user->role?->name === 'Owner') {
            return true;
        }
        if ($user->role?->name === 'Staff Admin') {
            return false;
        }

        $role = $user->role?->role ?? 'CASHIER';
        if (! in_array($role, ['MANAGER', 'ADMIN', 'SUPER_ADMIN'], true)) {
            return false;
        }

        return ! empty(Permissions::normalize($user->role?->permissions ?? [])['canManageSettings']);
    }

    private function seesRoles(): bool
    {
        $user = $this->user()->loadMissing('role');
        if ($user->isSuperAdmin) {
            return true;
        }
        if ($user->role?->name === 'Staff Admin') {
            return false;
        }
        if ($user->role?->name === 'Owner') {
            return true;
        }

        $role = $user->role?->role ?? 'CASHIER';
        if (! in_array($role, ['MANAGER', 'ADMIN', 'SUPER_ADMIN'], true)) {
            return false;
        }

        return ! empty(Permissions::normalize($user->role?->permissions ?? [])['canManageRoles']);
    }

    private function seesAudit(): bool
    {
        $user = $this->user()->loadMissing('role');
        if ($user->isSuperAdmin) {
            return true;
        }
        if ($user->role?->name === 'Staff Admin') {
            return false;
        }
        if ($user->role?->name === 'Owner') {
            return true;
        }

        return in_array($user->role?->role ?? 'CASHIER', ['MANAGER', 'ADMIN', 'SUPER_ADMIN'], true);
    }

    private function seesActivity(): bool
    {
        $user = $this->user()->loadMissing('role');
        if ($user->isSuperAdmin || $user->role?->name === 'Owner') {
            return true;
        }

        return in_array($user->role?->role ?? 'CASHIER', ['SUPERVISOR', 'MANAGER', 'ADMIN', 'SUPER_ADMIN'], true);
    }

    private function historyWindow(Request $request): array
    {
        $fromAt = $this->expenseDay((string) $request->query('from', ''));
        $toAt = $this->expenseDay((string) $request->query('to', ''), true);
        if ($fromAt && $toAt && $fromAt->gt($toAt)) {
            $start = $toAt->copy()->startOfDay();
            $end = $fromAt->copy()->endOfDay();
            $fromAt = $start;
            $toAt = $end;
        }

        return [$fromAt, $toAt, $fromAt?->toDateString() ?? '', $toAt?->toDateString() ?? ''];
    }

    private function applyHistoryWindow($query, $fromAt, $toAt): void
    {
        if ($fromAt) {
            $query->where('timestamp', '>=', $fromAt->copy()->utc());
        }
        if ($toAt) {
            $query->where('timestamp', '<=', $toAt->copy()->utc());
        }
    }

    private function historyPage(Request $request, $query): array
    {
        $perPage = 20;
        $total = (clone $query)->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, (int) $request->query('page', 1)));

        return [$page, $pages, $query->forPage($page, $perPage)->get()];
    }

    private function likeTerm(string $value): string
    {
        return '%'.addcslashes($value, '%_\\').'%';
    }

    private function auditActions(): array
    {
        return [
            'PRICE_OVERRIDE' => 'Price override',
            'DISCOUNT_APPLIED' => 'Discount',
            'LOGIN' => 'Sign in',
            'LOGOUT' => 'Sign out',
            'STOCK_ADJUST' => 'Stock adjustment',
            'PRODUCT_CREATED' => 'Product created',
            'PRODUCT_UPDATED' => 'Product updated',
            'PRODUCT_DELETED' => 'Product deleted',
            'ORDER_CREATED' => 'Order created',
            'ORDER_CANCELLED' => 'Order cancelled',
            'ORDER_RETURNED' => 'Order returned',
            'POS_CHECKOUT_SUCCESS' => 'Checkout',
            'POS_CART_RESERVED' => 'Cart reserved',
            'CASHIER_VOID' => 'Void',
            'REFUND_ISSUED' => 'Refund',
            'USER_CREATED' => 'Staff added',
            'USER_UPDATED' => 'Staff updated',
            'USER_DELETED' => 'Staff deactivated',
            'ROLE_CHANGED' => 'Role changed',
            'SETTINGS_UPDATED' => 'Settings updated',
            'PO_CREATED' => 'Purchase order created',
            'PO_SENT' => 'Purchase order sent',
            'PO_RECEIVED' => 'Purchase order received',
            'PROMO_CREATED' => 'Promotion created',
            'PROMO_EXPIRED' => 'Promotion expired',
            'TAX_SETTINGS_UPDATED' => 'Tax settings updated',
            'BULK_UPLOAD' => 'Bulk upload',
            'TWO_FA_ENABLED' => 'Two-factor on',
            'TWO_FA_DISABLED' => 'Two-factor off',
            'SUPERVISOR_PIN_USED' => 'Supervisor PIN',
        ];
    }

    private function activityModules(): array
    {
        return [
            'POS' => 'POS',
            'INVENTORY' => 'Inventory',
            'ORDERS' => 'Orders',
            'PROCUREMENT' => 'Procurement',
            'FINANCIALS' => 'Financials',
            'STAFF' => 'Staff',
            'ANALYTICS' => 'Analytics',
            'SETTINGS' => 'Settings',
            'AUTH' => 'Sign-in',
            'STOREFRONT' => 'Storefront',
        ];
    }

    private function saveBusiness(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:500'],
            'website' => ['nullable', 'string', 'max:255'],
            'tin' => ['nullable', 'string', 'max:50'],
            'rcNumber' => ['nullable', 'string', 'max:50'],
            'logo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);
        $tenant = Tenant::query()->findOrFail($this->tenantId());
        $tenant->fill([
            'name' => $data['name'],
            'email' => $data['email'] ?: null,
            'phone' => $data['phone'] ?: null,
            'address' => $data['address'] ?: null,
            'website' => $data['website'] ?: null,
            'tin' => $data['tin'] ?: null,
            'rcNumber' => $data['rcNumber'] ?: null,
        ]);
        if ($request->hasFile('logo')) {
            $tenant->logoUrl = $this->publicUrl($request->file('logo')->store('shops/'.$tenant->id, 'public'));
        }
        $tenant->save();
        $this->settingsAudit($request, 'business');

        return redirect()->route('settings', ['section' => 'business'])->with('status', 'Business saved.');
    }

    private function saveVat(Request $request)
    {
        $data = $request->validate([
            'globalVatRate' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);
        $tenant = Tenant::query()->findOrFail($this->tenantId());
        $rate = $data['globalVatRate'];
        $tenant->taxRate = $rate;
        $tenant->save();
        VatSettings::query()->updateOrCreate(
            ['tenantId' => $tenant->id],
            ['globalVatRate' => $rate, 'isInclusive' => $request->boolean('isInclusive'), 'updatedAt' => now()]
        );
        $this->settingsAudit($request, 'vat');

        return redirect()->route('settings', ['section' => 'vat'])->with('status', 'VAT saved.');
    }

    private function saveStorefront(Request $request)
    {
        $banks = app(PaymentManager::class)->active()->banks();
        $canChangePayoutAccount = $this->canChangePayoutAccount();
        $data = $request->validate([
            'storeName' => ['nullable', 'string', 'max:255'],
            'tagline' => ['nullable', 'string', 'max:255'],
            'accentColor' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'customDomain' => ['nullable', 'string', 'max:255'],
            'metaTitle' => ['nullable', 'string', 'max:255'],
            'metaDescription' => ['nullable', 'string', 'max:500'],
            'bankCode' => [Rule::requiredIf($canChangePayoutAccount), 'nullable', 'required_with:bankAccount', 'string', 'max:20', Rule::in(array_keys($banks))],
            'bankAccount' => [Rule::requiredIf($canChangePayoutAccount), 'nullable', 'required_with:bankCode', 'string', 'max:20'],
            'accountName' => ['nullable', 'string', 'max:255'],
            'banner' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'branchId' => ['nullable', 'string', Rule::in(BranchAccess::selling($this->tenantId()))],
        ]);
        $tenant = Tenant::query()->findOrFail($this->tenantId());
        $store = StorefrontConfig::query()->firstOrNew(['tenantId' => $tenant->id]);
        if (! empty($data['bankAccount'])) {
            $this->confirmPayoutAccountChange($request, $store, $data);
        }
        $syncPayoutAccount = $canChangePayoutAccount && ($this->payoutAccountChanged($store, $data)
            || ! $store->{app(PaymentManager::class)->active()->subaccountColumn()});
        $store->fill([
            'storeName' => ($data['storeName'] ?? null) ?: $tenant->name,
            'tagline' => $data['tagline'] ?? null,
            'accentColor' => ($data['accentColor'] ?? null) ?: '#16a34a',
            'customDomain' => $data['customDomain'] ?? null,
            'metaTitle' => $data['metaTitle'] ?? null,
            'metaDescription' => $data['metaDescription'] ?? null,
            'isPublic' => $request->boolean('isPublic'),
            'allowGuestOrder' => $request->boolean('allowGuestOrder'),
            'updatedAt' => now(),
        ]);
        if (! empty($data['branchId']) && BranchAccess::multi($tenant->id)) {
            $store->branchId = $data['branchId'];
        }
        if ($request->hasFile('banner')) {
            $store->bannerImageUrl = $this->publicUrl($request->file('banner')->store('shops/'.$tenant->id, 'public'));
        }

        try {
            if ($syncPayoutAccount) {
                app(StorePayouts::class)->sync($tenant, $store, [
                    'bankCode' => $data['bankCode'],
                    'bankAccount' => $data['bankAccount'],
                    'accountName' => $data['accountName'] ?? null,
                    'bankName' => $banks[$data['bankCode']] ?? null,
                ]);
            } else {
                $store->save();
            }
        } catch (\RuntimeException $e) {
            return back()->withInput($request->except('password'))->withErrors(['bankAccount' => $e->getMessage()]);
        }

        $this->settingsAudit($request, 'storefront');

        return redirect()->route('settings', ['section' => 'storefront'])->with('status', 'Storefront saved. Online payments will settle to this account.');
    }

    private function publicUrl(string $path): string
    {
        $disk = Storage::disk('public');
        if (! $disk instanceof FilesystemAdapter) {
            throw new \RuntimeException('Public disk is not available.');
        }

        return $disk->url($path);
    }

    private function settingsAudit(Request $request, string $section): void
    {
        Approval::log($request, $this->tenantId(), $this->user()->id, $this->user()->id, 'SETTINGS_UPDATED', [
            'section' => $section,
        ]);
    }

    private function seesBranches(): bool
    {
        $user = $this->user()->loadMissing('role');
        if ($user->isSuperAdmin || $user->role?->name === 'Owner') {
            return true;
        }
        if ($user->role?->name === 'Staff Admin') {
            return false;
        }

        $role = $user->role?->role ?? 'CASHIER';
        if (! in_array($role, ['MANAGER', 'ADMIN', 'SUPER_ADMIN'], true)) {
            return false;
        }

        return ! empty(Permissions::normalize($user->role?->permissions ?? [])['canManageBranches']);
    }

    private function branchSlots(string $tenantId): array
    {
        $count = Branch::query()->where('tenantId', $tenantId)->where('isActive', true)->count();
        $subscription = Subscription::query()->with('plan')->where('tenantId', $tenantId)->first();
        $limit = $subscription?->onTrial()
            ? (int) ($subscription->plan?->maxBranches ?? 1)
            : BranchAccess::planLimit($tenantId) ?? 999999;

        return [$count, max(1, $limit)];
    }

    private function branchData(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:500'],
            'phone' => ['nullable', 'string', 'max:50'],
            'state' => ['nullable', 'string', Rule::in(FezDelivery::states())],
            'form' => ['nullable', 'string'],
            'branch' => ['nullable', 'string'],
        ]);

        return [
            'name' => $data['name'],
            'address' => ($data['address'] ?? null) ?: null,
            'phone' => ($data['phone'] ?? null) ?: null,
        ] + ($request->exists('state') ? ['state' => ($data['state'] ?? null) ?: null] : []);
    }

    private function seesStaff(): bool
    {
        $user = $this->user()->loadMissing('role');
        if ($user->isSuperAdmin || $user->role?->name === 'Owner') {
            return true;
        }

        $role = $user->role?->role ?? 'CASHIER';
        if (! in_array($role, ['SUPERVISOR', 'MANAGER', 'ADMIN', 'SUPER_ADMIN'], true)) {
            return false;
        }

        return ! empty(Permissions::normalize($user->role?->permissions ?? [])['canManageStaff']);
    }

    private function writesStaff(): bool
    {
        $user = $this->user()->loadMissing('role');
        if ($user->isSuperAdmin || $user->role?->name === 'Owner') {
            return true;
        }

        $role = $user->role?->role ?? 'CASHIER';
        if (! in_array($role, ['MANAGER', 'ADMIN', 'SUPER_ADMIN'], true)) {
            return false;
        }

        return ! empty(Permissions::normalize($user->role?->permissions ?? [])['canManageStaff']);
    }

    private function staffSlots(string $tenantId): array
    {
        $count = User::query()
            ->where('tenantId', $tenantId)
            ->whereHas('role', fn ($query) => $query->whereNotIn('role', ['ADMIN', 'SUPER_ADMIN']))
            ->count();
        $limit = (int) (Subscription::query()->with('plan')->where('tenantId', $tenantId)->first()?->plan?->maxUsers ?? 5);

        return [$count, max(1, $limit)];
    }

    private function staffRole(string $tenantId, string $roleId): Role
    {
        $role = Role::query()->where('tenantId', $tenantId)->whereKey($roleId)->first();
        if (! $role || $role->name === 'Owner') {
            throw ValidationException::withMessages([
                'roleId' => 'Choose a role for this shop.',
            ]);
        }
        abort_unless($this->canDelegateRole($role->role, $role->permissions ?? []), 403);

        return $role;
    }

    /** @return Collection<string, string> The branches this person may put staff in. */
    private function staffBranches(string $tenantId): Collection
    {
        return Branch::query()->where('tenantId', $tenantId)
            ->when($this->branchLimited(), fn ($query) => $query->whereKey($this->branchId()))
            ->orderBy('name')->pluck('name', 'id');
    }

    private function guardStaffBranch(User $user): void
    {
        abort_unless($user->tenantId === $this->tenantId(), 404);
        abort_if($this->branchLimited() && BranchAccess::home($user) !== $this->branchId(), 404);
    }

    private function authorizeStaffTarget(User $target): void
    {
        abort_unless($this->canManageStaffTarget($target), 403);
    }

    private function canManageStaffTarget(User $target): bool
    {
        $actor = $this->user();
        $target->loadMissing('role');
        if ($target->id === $actor->id) {
            return true;
        }

        if ($target->role?->name === 'Owner' || ($target->isSuperAdmin && ! $actor->isSuperAdmin)) {
            return false;
        }

        return ! $target->role || $this->canDelegateRole($target->role->role, $target->role->permissions ?? []);
    }

    private function canDelegateRole(string $role, array $permissions): bool
    {
        $actor = $this->user()->loadMissing('role');
        if ($actor->isSuperAdmin) {
            return true;
        }
        if ($role === 'SUPER_ADMIN') {
            return false;
        }
        if ($actor->role?->name === 'Owner') {
            return true;
        }

        return Permissions::level($role) <= Permissions::level($actor->role?->role ?? '')
            && array_diff_key(
                array_filter(Permissions::normalize($permissions)),
                array_filter(Permissions::normalize($actor->role?->permissions ?? [])),
            ) === [];
    }

    private function canChangePayoutAccount(): bool
    {
        return $this->user()->loadMissing('role')->role?->name === 'Owner';
    }

    private function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $letters = '';
        foreach (array_slice($parts, 0, 2) as $part) {
            $letters .= mb_strtoupper(mb_substr($part, 0, 1));
        }

        return $letters !== '' ? $letters : '?';
    }

    private function managesAnalytics(): bool
    {
        $user = $this->user()->loadMissing('role');
        if ($user->isSuperAdmin || $user->role?->name === 'Owner') {
            return true;
        }

        $role = $user->role?->role ?? 'CASHIER';
        if (! in_array($role, ['SUPERVISOR', 'MANAGER', 'ADMIN', 'SUPER_ADMIN'], true)) {
            return false;
        }

        return ! empty(Permissions::normalize($user->role?->permissions ?? [])['canViewAnalytics']);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function reportBrand(array $data): array
    {
        $tenant = Tenant::query()->findOrFail($this->tenantId());
        $actor = $this->user();
        $owner = User::query()
            ->where('tenantId', $tenant->id)
            ->whereHas('role', fn ($query) => $query->where('name', 'Owner'))
            ->orderBy('createdAt')
            ->first();

        $fingerprint = (string) ($data['fingerprint'] ?? (($data['title'] ?? 'report').'|'.($data['range'] ?? '')));
        unset($data['fingerprint']);

        $hash = strtoupper(substr(hash('sha256', $tenant->id.'|'.$fingerprint.'|'.config('app.key')), 0, 16));

        return array_merge($data, [
            'businessName' => $tenant->name,
            'ownerName' => $owner?->name ?: $actor->name,
            'preparedBy' => $actor->name,
            'generatedAt' => now('Africa/Lagos')->format('d M Y · h:i A').' WAT',
            'businessAddress' => $tenant->address,
            'businessPhone' => $tenant->phone,
            'businessEmail' => $tenant->email,
            'businessTin' => $tenant->tin,
            'businessRc' => $tenant->rcNumber,
            'docHash' => 'DOC-'.$hash,
        ]);
    }

    private function analyticsWindow(Request $request): array
    {
        $period = (string) $request->query('period', '30');
        if (! in_array($period, ['7', '30', '90', '365', 'custom'], true)) {
            $period = '30';
        }
        $today = now('Africa/Lagos');
        if ($period === 'custom') {
            $start = $this->expenseDay((string) $request->query('from', '')) ?? $today->copy()->subDays(29)->startOfDay();
            $end = $this->expenseDay((string) $request->query('to', ''), true) ?? $today->copy()->endOfDay();
            if ($start->gt($end)) {
                [$start, $end] = [$end->copy()->startOfDay(), $start->copy()->endOfDay()];
            }
        } else {
            $start = $today->copy()->subDays(((int) $period) - 1)->startOfDay();
            $end = $today->copy()->endOfDay();
        }
        $days = (int) $start->copy()->startOfDay()->diffInDays($end->copy()->startOfDay()) + 1;
        $prevEnd = $start->copy()->subDay()->endOfDay();
        $prevStart = $prevEnd->copy()->subDays(max(0, $days - 1))->startOfDay();

        return [$period, $start->copy()->utc(), $end->copy()->utc(), $prevStart->utc(), $prevEnd->utc()];
    }

    /**
     * @return array{0: ?string, 1: Collection<string, string>}
     */
    private function analyticsBranch(Request $request, string $tenantId): array
    {
        $branches = Branch::query()->where('tenantId', $tenantId)->orderByDesc('isMain')->orderBy('name')->pluck('name', 'id');
        if ($viewing = $this->branchId()) {
            return [$viewing, $branches->only([$viewing])];
        }
        $branchId = (string) $request->query('branch', '');

        return [$branches->has($branchId) ? $branchId : null, $branches];
    }

    private function ledgerWindow(string $tenantId, Carbon $start, Carbon $end, ?string $branchId = null): Builder
    {
        return $this->branchLedger($tenantId, $branchId)->whereBetween('createdAt', [$start, $end]);
    }

    /** @return Builder<SalesLedger> */
    private function branchLedger(string $tenantId, ?string $branchId): Builder
    {
        return SalesLedger::query()->where('tenantId', $tenantId)->when($branchId, fn ($query) => $query->whereIn('orderId',
            BranchAccess::orders(Order::query()->select('id')->where('tenantId', $tenantId), $tenantId, $branchId)));
    }

    /** The matching rule for raw SQL that reads orders as "o". It takes one binding, the branch. */
    private function branchSql(string $tenantId, string $branchId): string
    {
        return BranchAccess::online($tenantId) === $branchId ? '(o."branchId" = ? or o."branchId" is null)' : 'o."branchId" = ?';
    }

    private function branchName(): ?string
    {
        $branchId = $this->branchId();

        return $branchId ? Branch::query()->whereKey($branchId)->value('name') : null;
    }

    private function analyticsTotals(string $tenantId, Carbon $start, Carbon $end, ?string $branchId = null): array
    {
        $row = $this->ledgerWindow($tenantId, $start, $end, $branchId)
            ->toBase()
            ->selectRaw('coalesce(sum("grossRevenue"), 0) as gross, coalesce(sum("totalCogs"), 0) as cogs, coalesce(sum("totalVat"), 0) as vat, coalesce(sum("grossProfit"), 0) as profit, coalesce(sum("netRevenue"), 0) as net, count(*) as orders')
            ->first();

        return [
            'gross' => (float) ($row->gross ?? 0),
            'cogs' => (float) ($row->cogs ?? 0),
            'vat' => (float) ($row->vat ?? 0),
            'profit' => (float) ($row->profit ?? 0),
            'net' => (float) ($row->net ?? 0),
            'orders' => (int) ($row->orders ?? 0),
        ];
    }

    private function growth(float $current, float $previous): ?float
    {
        if ($previous <= 0) {
            return null;
        }

        return round((($current - $previous) / $previous) * 100, 1);
    }

    private function analyticsChart(string $tenantId, Carbon $start, Carbon $end, ?string $branchId = null): array
    {
        $rows = $this->ledgerWindow($tenantId, $start, $end, $branchId)
            ->toBase()
            ->selectRaw("to_char((\"createdAt\" AT TIME ZONE 'UTC') AT TIME ZONE 'Africa/Lagos', 'YYYY-MM-DD') as day, coalesce(sum(\"grossRevenue\"), 0) as revenue")
            ->groupByRaw("to_char((\"createdAt\" AT TIME ZONE 'UTC') AT TIME ZONE 'Africa/Lagos', 'YYYY-MM-DD')")
            ->pluck('revenue', 'day');
        $buckets = [];
        foreach ($rows as $day => $revenue) {
            $buckets[substr((string) $day, 0, 10)] = (float) $revenue;
        }
        $rows = $buckets;
        $from = $start->copy()->timezone('Africa/Lagos')->startOfDay();
        $to = $end->copy()->timezone('Africa/Lagos')->startOfDay();
        $days = [];
        $peak = 0.0;
        for ($cursor = $from->copy(); $cursor->lte($to); $cursor->addDay()) {
            $amount = (float) ($rows[$cursor->toDateString()] ?? 0);
            $peak = max($peak, $amount);
            $days[] = ['day' => $cursor->copy(), 'amount' => $amount];
        }
        $peak = max($peak, 1);
        $step = count($days) > 24 ? (int) ceil(count($days) / 8) : 1;

        return [
            'wide' => count($days) > 16,
            'bars' => collect($days)->map(fn ($day, $index) => [
                'label' => $index % $step === 0 ? $day['day']->format('d M') : '',
                'value' => $this->money($day['amount']),
                'height' => $day['amount'] > 0 ? max(round(($day['amount'] / $peak) * 100, 1), 8) : 0,
            ])->all(),
        ];
    }

    private function analyticsChannels(string $tenantId, Carbon $start, Carbon $end, ?string $branchId = null): array
    {
        $labels = ['POS' => 'POS', 'ONLINE' => 'Online', 'WHATSAPP' => 'WhatsApp', 'INSTAGRAM' => 'Instagram', 'LINK' => 'Link'];
        $rows = $this->ledgerWindow($tenantId, $start, $end, $branchId)
            ->toBase()
            ->selectRaw('channel, coalesce(sum("grossRevenue"), 0) as revenue')
            ->groupBy('channel')
            ->pluck('revenue', 'channel');
        $total = max(1, (float) $rows->sum());

        return collect($labels)->map(fn ($label, $key) => [
            'label' => $label,
            'amount' => (float) ($rows[$key] ?? 0),
            'width' => round(((float) ($rows[$key] ?? 0) / $total) * 100, 1),
        ])->values()->all();
    }

    private function analyticsDayparts(string $tenantId, Carbon $start, Carbon $end, ?string $branchId = null): array
    {
        $rows = $this->ledgerWindow($tenantId, $start, $end, $branchId)
            ->toBase()
            ->selectRaw("extract(hour from (\"createdAt\" AT TIME ZONE 'UTC') AT TIME ZONE 'Africa/Lagos') as hour, coalesce(sum(\"grossRevenue\"), 0) as revenue")
            ->groupByRaw("extract(hour from (\"createdAt\" AT TIME ZONE 'UTC') AT TIME ZONE 'Africa/Lagos')")
            ->pluck('revenue', 'hour');
        $parts = ['Morning' => 0.0, 'Afternoon' => 0.0, 'Evening' => 0.0, 'Night' => 0.0];
        foreach ($rows as $hour => $revenue) {
            $hour = (int) $hour;
            $name = $hour >= 6 && $hour < 12 ? 'Morning' : ($hour >= 12 && $hour < 17 ? 'Afternoon' : ($hour >= 17 && $hour < 21 ? 'Evening' : 'Night'));
            $parts[$name] += (float) $revenue;
        }
        $total = max(1, array_sum($parts));

        return collect($parts)->map(fn ($amount, $label) => [
            'label' => $label,
            'amount' => $amount,
            'width' => round(($amount / $total) * 100, 1),
        ])->values()->all();
    }

    private function analyticsBranches(string $tenantId, Carbon $start, Carbon $end): array
    {
        $rows = DB::select('select o."branchId" as branch, coalesce(sum(l."grossRevenue"), 0) as revenue from sales_ledger l left join orders o on o.id = l."orderId" where l."tenantId" = ? and l."createdAt" >= ? and l."createdAt" <= ? group by o."branchId" order by revenue desc', [$tenantId, $start->toDateTimeString(), $end->toDateTimeString()]);
        if ($rows === []) {
            return [];
        }
        $names = Branch::query()->whereIn('id', collect($rows)->pluck('branch')->filter())->pluck('name', 'id');
        $total = max(1, (float) collect($rows)->sum('revenue'));

        return collect($rows)->map(fn ($row) => [
            'id' => $row->branch,
            'label' => $row->branch ? ($names[$row->branch] ?? 'Branch') : 'Unassigned',
            'amount' => (float) $row->revenue,
            'width' => round(((float) $row->revenue / $total) * 100, 1),
        ])->all();
    }

    /**
     * Sales, voids, discounts and refunds per person who rang up the sale.
     *
     * @return list<array{name: string, role: ?string, branch: ?string, active: bool, orders: int, revenue: float, aov: float, discounts: float, voids: int, refunds: int, refunded: float, width: float}>
     */
    private function analyticsStaff(string $tenantId, Carbon $start, Carbon $end, ?string $branchId = null): array
    {
        $window = [$tenantId, $start->toDateTimeString(), $end->toDateTimeString()];
        $branchSql = $branchId ? ' and '.$this->branchSql($tenantId, $branchId) : '';
        $bindings = $branchId ? [...$window, $branchId] : $window;

        $sales = collect(DB::select('select l."cashierId" as cashier, count(*) as orders, coalesce(sum(l."grossRevenue"), 0) as revenue, coalesce(sum(o."discountAmount"), 0) as discounts from sales_ledger l left join orders o on o.id = l."orderId" where l."tenantId" = ? and l."createdAt" >= ? and l."createdAt" <= ?'.$branchSql.' group by l."cashierId"', $bindings))
            ->keyBy(fn ($row) => (string) $row->cashier);
        $voids = collect(DB::select('select o."cashierId" as cashier, count(*) as voids from orders o where o."tenantId" = ? and o."cancelledAt" >= ? and o."cancelledAt" <= ? and o."cancelReason" like \'VOID:%\''.$branchSql.' group by o."cashierId"', $bindings))
            ->keyBy(fn ($row) => (string) $row->cashier);
        $refunds = collect(DB::select('select o."cashierId" as cashier, count(*) as refunds, coalesce(sum(r.amount), 0) as refunded from refunds r inner join orders o on o.id = r."orderId" where r."tenantId" = ? and r."createdAt" >= ? and r."createdAt" <= ? and r.status in (\'APPROVED\', \'PROCESSED\')'.$branchSql.' group by o."cashierId"', $bindings))
            ->keyBy(fn ($row) => (string) $row->cashier);

        $people = User::query()
            ->with(['role', 'branch'])
            ->where('tenantId', $tenantId)
            ->where(function ($query) use ($sales, $voids, $refunds, $branchId) {
                $query->whereIn('id', $sales->keys()->merge($voids->keys())->merge($refunds->keys())->filter()->unique()->values())
                    ->orWhere(fn ($staff) => $staff->where('isActive', true)
                        ->whereHas('role', fn ($role) => $role->where('role', 'CASHIER'))
                        ->when($branchId, fn ($inBranch) => $inBranch->where('branchId', $branchId)));
            })
            ->get()
            ->keyBy('id');

        $keys = $people->keys()->map(fn ($id) => (string) $id);
        if ($sales->has('') || $voids->has('') || $refunds->has('')) {
            $keys->push('');
        }
        $total = max(1, (float) $sales->sum('revenue'));

        return $keys->map(function (string $key) use ($people, $sales, $voids, $refunds, $total) {
            $person = $people->get($key);
            $orders = (int) ($sales[$key]->orders ?? 0);
            $revenue = (float) ($sales[$key]->revenue ?? 0);

            return [
                'name' => $person?->name ?? 'Online store (no cashier)',
                'role' => $person?->role?->name,
                'branch' => $person?->branch?->name,
                'active' => (bool) ($person?->isActive ?? true),
                'orders' => $orders,
                'revenue' => $revenue,
                'aov' => $orders > 0 ? $revenue / $orders : 0,
                'discounts' => (float) ($sales[$key]->discounts ?? 0),
                'voids' => (int) ($voids[$key]->voids ?? 0),
                'refunds' => (int) ($refunds[$key]->refunds ?? 0),
                'refunded' => (float) ($refunds[$key]->refunded ?? 0),
                'width' => round(($revenue / $total) * 100, 1),
            ];
        })->sortByDesc('revenue')->values()->all();
    }

    private function analyticsProducts(string $tenantId, Carbon $start, Carbon $end, ?string $branchId = null): array
    {
        $bindings = [$tenantId, $start->toDateTimeString(), $end->toDateTimeString()];
        $branchSql = '';
        if ($branchId) {
            $branchSql = ' and l."orderId" in (select o.id from orders o where o."tenantId" = ? and '.$this->branchSql($tenantId, $branchId).')';
            array_push($bindings, $tenantId, $branchId);
        }
        $rows = DB::select('select i."productName" as name, i.sku, coalesce(sum(i."lineTotal"), 0) as revenue, coalesce(sum(i.quantity), 0) as qty, coalesce(sum(i."grossProfit"), 0) as profit, coalesce(sum(i."costPrice" * i.quantity), 0) as cogs from sales_ledger_items i inner join sales_ledger l on l.id = i."ledgerId" where l."tenantId" = ? and l."createdAt" >= ? and l."createdAt" <= ?'.$branchSql.' group by i."productName", i.sku order by revenue desc limit 10', $bindings);

        return collect($rows)->map(function ($row) {
            $revenue = (float) $row->revenue;
            $profit = (float) $row->profit;
            $margin = $revenue > 0 ? round(($profit / $revenue) * 100, 1) : 0;

            return [
                'name' => $row->name ?: '—',
                'sku' => $row->sku,
                'qty' => (int) $row->qty,
                'revenue' => $revenue,
                'cogs' => (float) $row->cogs,
                'profit' => $profit,
                'margin' => $margin,
                'tone' => $margin >= 30 ? 'good' : ($margin >= 10 ? 'warn' : 'bad'),
            ];
        })->all();
    }

    private function expenseCategories(): array
    {
        return [
            'RENT' => 'Rent',
            'UTILITIES' => 'Utilities',
            'SALARIES' => 'Salaries',
            'LOGISTICS' => 'Logistics',
            'MARKETING' => 'Marketing',
            'EQUIPMENT' => 'Equipment',
            'SUPPLIES' => 'Supplies',
            'INGREDIENTS' => 'Ingredients / Stock',
            'TAXES' => 'Taxes',
            'INSURANCE' => 'Insurance',
            'PROFESSIONAL' => 'Professional',
            'OTHER' => 'Other',
        ];
    }

    private function expenseDay(string $value, bool $end = false): ?Carbon
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        $date = Carbon::createFromFormat('Y-m-d', $value, 'Africa/Lagos');
        if (! $date || $date->format('Y-m-d') !== $value) {
            return null;
        }

        return $end ? $date->endOfDay() : $date->startOfDay();
    }

    /**
     * Shared filters for the expenses page and its CSV export.
     *
     * @return array{range: Builder, query: Builder, from: Carbon, to: Carbon, fromDay: string, toDay: string, category: string, search: string, filtered: bool, today: string}
     */
    private function expenseFilters(Request $request): array
    {
        $today = now('Africa/Lagos')->startOfDay();
        $monthStart = $today->copy()->startOfMonth();
        $category = (string) $request->query('category', '');
        if (! array_key_exists($category, $this->expenseCategories())) {
            $category = '';
        }
        $search = mb_substr(trim((string) $request->query('q', '')), 0, 80);
        $from = $this->expenseDay((string) $request->query('from', '')) ?? $monthStart->copy();
        $to = $this->expenseDay((string) $request->query('to', ''), true) ?? $today->copy()->endOfDay();
        if ($from->gt($to)) {
            $from = $monthStart->copy();
            $to = $today->copy()->endOfDay();
        }
        $fromDay = $from->copy()->timezone('Africa/Lagos')->toDateString();
        $toDay = $to->copy()->timezone('Africa/Lagos')->toDateString();
        $from = $from->copy()->utc();
        $to = $to->copy()->utc();

        $range = Expense::query()->where('tenantId', $this->tenantId())->whereBetween('date', [$from, $to])
            ->when($this->branchId(), fn ($spend, $branchId) => $spend->where('branchId', $branchId));
        $query = clone $range;
        if ($category !== '') {
            $query->where('category', $category);
        }
        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(function ($row) use ($like) {
                $row->where('title', 'ilike', $like)
                    ->orWhere('notes', 'ilike', $like)
                    ->orWhereHas('items', fn ($item) => $item->where('name', 'ilike', $like));
            });
        }

        return [
            'range' => $range,
            'query' => $query,
            'from' => $from,
            'to' => $to,
            'fromDay' => $fromDay,
            'toDay' => $toDay,
            'category' => $category,
            'search' => $search,
            'filtered' => $category !== '' || $search !== '' || $fromDay !== $monthStart->toDateString() || $toDay !== $today->toDateString(),
            'today' => $today->toDateString(),
        ];
    }

    private function saveExpense(Request $request, Expense $expense): void
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'category' => ['required', 'in:'.implode(',', array_keys($this->expenseCategories()))],
            'paymentMethod' => ['nullable', 'in:'.implode(',', array_keys(self::EXPENSE_METHODS))],
            'amount' => ['nullable', 'numeric', 'gt:0', 'max:999999999999'],
            'date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['nullable', 'array', 'max:50'],
            'items.*.name' => ['nullable', 'string', 'max:120'],
            'items.*.quantity' => ['nullable', 'numeric', 'gt:0', 'max:9999999999'],
            'items.*.unit' => ['nullable', 'string', 'max:30'],
            'items.*.amount' => ['nullable', 'numeric', 'gt:0', 'max:999999999999'],
            'form' => ['nullable', 'string'],
            'expense' => ['nullable', 'string'],
        ]);

        $items = [];
        $errors = [];
        foreach (array_values($data['items'] ?? []) as $index => $row) {
            $name = trim((string) ($row['name'] ?? ''));
            $amount = $row['amount'] ?? null;
            if ($name === '' && ($amount === null || $amount === '')) {
                continue;
            }
            if ($name === '') {
                $errors["items.$index.name"] = 'Name every item that has an amount.';
            }
            if ($amount === null || $amount === '') {
                $errors["items.$index.amount"] = 'Enter an amount for '.($name ?: 'each item').'.';
            }
            $unit = trim((string) ($row['unit'] ?? ''));
            $items[] = [
                'name' => $name,
                'quantity' => ($row['quantity'] ?? '') !== '' ? $row['quantity'] : null,
                'unit' => $unit !== '' ? $unit : null,
                'amount' => (float) $amount,
            ];
        }
        if ($items === [] && empty($data['amount'])) {
            $errors['amount'] = 'Enter an amount or add at least one item.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $amount = $items !== [] ? round(array_sum(array_column($items, 'amount')), 2) : (float) $data['amount'];

        // The owner, looking at every branch, says which one an expense is for. Left empty, it is for the whole business.
        if (! $this->branchId() && $request->exists('branchId') && BranchAccess::multi($expense->tenantId)) {
            $expense->branchId = BranchAccess::all($expense->tenantId)->firstWhere('id', $request->input('branchId'))?->id;
        }

        DB::transaction(function () use ($expense, $data, $items, $amount) {
            $expense->forceFill([
                'title' => trim($data['title']),
                'category' => $data['category'],
                'paymentMethod' => $data['paymentMethod'] ?? null,
                'amount' => $amount,
                'date' => Carbon::parse($data['date'], 'Africa/Lagos')->startOfDay()->utc(),
                'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
            ])->save();

            $expense->items()->delete();
            foreach ($items as $position => $item) {
                $expense->items()->create($item + [
                    'tenantId' => $expense->tenantId,
                    'position' => $position,
                ]);
            }
        });
    }

    private function guardExpense(Expense $expense): Expense
    {
        abort_unless($this->managesFinancials(), 403);
        abort_unless($expense->tenantId === $this->tenantId(), 404);
        abort_if($this->branchLimited() && $expense->branchId !== $this->branchId(), 404);

        return $expense;
    }

    private function managesFinancials(): bool
    {
        $user = $this->user()->loadMissing('role');
        if ($user->isSuperAdmin || $user->role?->name === 'Owner') {
            return true;
        }

        $role = $user->role?->role ?? 'CASHIER';
        if (Permissions::level($role) < Permissions::level('MANAGER')) {
            return false;
        }

        return ! empty(Permissions::normalize($user->role?->permissions ?? [])['canManageFinancials']);
    }

    private function managesTaxFilings(): bool
    {
        $user = $this->user()->loadMissing('role');
        if ($user->isSuperAdmin || $user->role?->name === 'Owner') {
            return true;
        }

        if (($user->role?->role ?? 'CASHIER') !== 'ADMIN') {
            return false;
        }

        return ! empty(Permissions::normalize($user->role?->permissions ?? [])['canManageFinancials']);
    }

    private function guardTaxFiling(TaxFiling $filing): TaxFiling
    {
        abort_unless($this->managesTaxFilings(), 403);
        abort_unless($filing->tenantId === $this->tenantId(), 404);

        return $filing;
    }

    private function ledgerDay(string $value, bool $end = false): ?Carbon
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        $date = Carbon::createFromFormat('Y-m-d', $value);
        if (! $date || $date->format('Y-m-d') !== $value) {
            return null;
        }

        return $end ? $date->endOfDay() : $date->startOfDay();
    }

    private function ledgerChart($query, ?Carbon $from, ?Carbon $to): array
    {
        $end = ($to ?? now())->copy()->startOfDay();
        $start = ($from ?? $end->copy()->subDays(13))->copy()->startOfDay();
        if ($start->gt($end)) {
            $start = $end->copy();
        }

        $rows = (clone $query)
            ->where('createdAt', '>=', $start->copy()->startOfDay())
            ->where('createdAt', '<=', $end->copy()->endOfDay())
            ->toBase()
            ->selectRaw('("createdAt")::date as day, coalesce(sum("grossProfit"), 0) as profit')
            ->groupByRaw('("createdAt")::date')
            ->get();
        $buckets = [];
        foreach ($rows as $row) {
            $buckets[Carbon::parse($row->day)->toDateString()] = (float) $row->profit;
        }

        $days = [];
        $peak = 0.0;
        for ($cursor = $start->copy(); $cursor->lte($end); $cursor->addDay()) {
            $amount = $buckets[$cursor->toDateString()] ?? 0.0;
            $peak = max($peak, $amount);
            $days[] = ['day' => $cursor->copy(), 'amount' => $amount];
        }
        $peak = max($peak, 1);
        $step = count($days) > 24 ? (int) ceil(count($days) / 8) : 1;

        return [
            'range' => $start->format('d M').' – '.$end->format('d M Y'),
            'wide' => count($days) > 16,
            'bars' => collect($days)->map(fn ($day, $index) => [
                'label' => $index % $step === 0 ? $day['day']->format('d M') : '',
                'value' => $this->money($day['amount']),
                'height' => $day['amount'] > 0 ? max(round(($day['amount'] / $peak) * 100, 1), 8) : 0,
            ])->all(),
        ];
    }
}
