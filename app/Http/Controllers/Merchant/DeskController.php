<?php

namespace App\Http\Controllers\Merchant;

use App\Models\Branch;
use App\Models\CatalogueProduct;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Hold;
use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Refund;
use App\Models\SalesLedger;
use App\Models\SalesLedgerItem;
use App\Models\StockMovement;
use App\Models\Subscription;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\TenantRegistration;
use App\Models\Transaction;
use App\Models\User;
use App\Models\VatSettings;
use App\Services\BranchInventory;
use App\Services\BranchOverview;
use App\Services\OnlineReservations;
use App\Services\PosPayments;
use App\Services\PromotionPricing;
use App\Services\SaleRecorder;
use App\Services\SupplierMessenger;
use App\Support\Approval;
use App\Support\BranchAccess;
use App\Support\Permissions;
use App\Support\ProductCsv;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DeskController extends MerchantController
{
    public function dashboard(Request $request)
    {
        $user = $this->user()->loadMissing('role', 'tenant');
        $tenantId = $user->tenantId;
        if (! $tenantId) {
            return redirect()->route('admin.home');
        }

        $role = $user->isSuperAdmin ? 'SUPER_ADMIN' : ($user->role?->role ?? 'CASHIER');
        $permissions = Permissions::normalize($user->role?->permissions ?? []);
        $owner = $user->role?->name === 'Owner' || $user->isSuperAdmin;
        $can = fn (string $key): bool => $owner || ! empty($permissions[$key]);
        $storewide = $role !== 'CASHIER';
        $branchId = $this->branchId();
        [$start, $end, $period, $periodLabel] = $this->salesWindow($request);
        $sales = $this->orderQuery()->where('status', 'COMPLETED')->whereBetween('createdAt', [$start, $end])->get();

        $stats = [];
        if ($can('canManageOrders') || $role === 'CASHIER') {
            $whose = $storewide ? 'Sales' : 'Your sales';
            $ordersLabel = $storewide ? 'Orders' : 'Your orders';
            $stats[] = ['label' => $whose.' · '.$periodLabel, 'value' => $this->short($sales->sum('netAmount'), true)];
            $stats[] = ['label' => $ordersLabel.' · '.$periodLabel, 'value' => $this->short($sales->count())];
        }
        if ($storewide && ($can('canManageProducts') || $can('canManageInventory'))) {
            $stats[] = ['label' => 'Products', 'value' => $this->short(Product::query()->where('tenantId', $tenantId)->count())];
            $stats[] = ['label' => 'Low stock', 'value' => $this->short($this->branchStock()->low(Product::query()->where('tenantId', $tenantId), $tenantId, $branchId)->count())];
        }
        if ($storewide && $can('canProcessRefunds')) {
            $stats[] = ['label' => 'Open refunds', 'value' => $this->short($this->refundQuery()->where('status', 'PENDING')->count())];
        }
        if ($storewide && $can('canManageStaff')) {
            $stats[] = ['label' => 'Active staff', 'value' => $this->short(BranchAccess::staff(User::query()->where('tenantId', $tenantId), $tenantId, $branchId)->where('isActive', true)->count())];
        }

        $chart = $this->hourChart($sales);

        $orders = ($can('canManageOrders') || $role === 'CASHIER')
            ? $this->orderQuery()->whereBetween('createdAt', [$start, $end])->latest('createdAt')->limit(10)->get()->map(fn ($order) => [
                'when' => $order->createdAt?->format('d M H:i'),
                'status' => $order->status,
                'customer' => $order->customerName ?: 'Walk-in',
                'href' => $can('canManageOrders') ? route('orders.show', $order) : null,
                'net' => $this->short($order->netAmount, true),
            ])
            : collect();
        $top = $storewide && $can('canManageOrders')
            ? $this->topProducts($sales->pluck('id'))->map(fn ($item) => [
                'name' => $item['name'],
                'qty' => $this->short($item['qty']),
                'total' => $this->short($item['total'], true),
            ])
            : null;

        return view('merchant.dashboard', [
            'stats' => $stats,
            'chart' => $chart,
            'orders' => $orders,
            'ordersLink' => $can('canManageOrders'),
            'top' => $top,
            'pos' => $can('canUsePOS') && ! $owner,
            'branchCards' => $owner && ! $branchId && BranchAccess::multi($tenantId) ? app(BranchOverview::class)->today($tenantId) : [],
            'period' => $period,
            'periodLabel' => $periodLabel,
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
        ]);
    }

    public function pos(BranchInventory $stock, PromotionPricing $promotions)
    {
        $tenantId = $this->tenantId();

        $branchId = BranchAccess::register($this->user());
        if (! $branchId && BranchAccess::multi($tenantId)) {
            return view('merchant.pos-branch', ['branches' => BranchAccess::all($tenantId)->whereIn('id', BranchAccess::selling($tenantId))]);
        }
        if ($closed = $this->closedBranch($branchId)) {
            return view('merchant.pos-branch', ['branches' => collect(), 'closed' => $closed]);
        }

        $holds = $this->holdQuery()->where('status', 'ACTIVE')->when($this->cashierOnly(), fn ($query) => $query->where('cashierId', $this->user()->id))->latest()->limit(12)->get();
        $items = OrderItem::query()->whereIn('orderId', $holds->pluck('orderId'))->get()->groupBy('orderId');
        $vat = VatSettings::query()->where('tenantId', $tenantId)->first();
        $products = Product::query()->where('tenantId', $tenantId)->where('isActive', true)->orderBy('name')->get();

        return view('merchant.pos', [
            'awaitingPayments' => $this->awaitingPosPayments(),
            'checkoutPolicy' => Tenant::query()->findOrFail($tenantId),
            'products' => $products,
            'prices' => $promotions->prices($tenantId, $products),
            'branchStock' => $branchId ? $stock->availableQuantitiesAt($tenantId, $branchId, $products->pluck('id')->all()) : null,
            'holds' => $holds->map(fn ($hold) => [
                'id' => $hold->id,
                'reference' => $hold->reference ?: 'Unnamed hold',
                'count' => $items->get($hold->orderId, collect())->count(),
                'total' => $this->money($items->get($hold->orderId, collect())->sum('lineTotal')),
                'expires' => $hold->expiresAt?->format('d M, H:i'),
            ]),
            'resume' => session('pos_cart', []),
            'resumeHold' => session('pos_hold'),
            'vatRate' => (float) ($vat->globalVatRate ?? 7.5),
            'vatInclusive' => (bool) ($vat->isInclusive ?? false),
            'needsPin' => ! Approval::canAuthorize($this->user()),
        ]);
    }

    public function posStock(BranchInventory $stock, PromotionPricing $promotions): JsonResponse
    {
        $tenantId = $this->tenantId();
        $branchId = BranchAccess::register($this->user());
        $products = Product::query()->where('tenantId', $tenantId)->where('isActive', true)->get(['id', 'price', 'currentStock', 'reservedQty']);
        $quantities = $branchId ? $stock->availableQuantitiesAt($tenantId, $branchId, $products->pluck('id')->all()) : [];

        return response()->json(['prices' => (object) $promotions->prices($tenantId, $products), 'awaitingPayments' => $this->awaitingPosPayments(), 'paymentMethods' => Tenant::query()->findOrFail($tenantId)->enabledPosPaymentMethods(), 'stock' => $products->mapWithKeys(fn (Product $product): array => [
            $product->id => max(0, min($product->currentStock - $product->reservedQty, $quantities[$product->id] ?? $product->currentStock)),
        ])])->header('Cache-Control', 'no-store');
    }

    public function sell(Request $request, SaleRecorder $sales, PosPayments $payments)
    {
        $data = $request->validate([
            'qty' => ['required', 'array'],
            'qty.*' => ['nullable', 'integer', 'min:0'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'method' => ['required', 'in:CASH,TRANSFER,CARD,POS_TERMINAL'],
            'checkoutRequestId' => ['nullable', 'uuid'],
            'customerName' => ['nullable', 'string', 'max:255'],
            'customerPhone' => ['nullable', 'string', 'max:50'],
            'hold_label' => ['nullable', 'string', 'max:120'],
            'shown' => ['nullable', 'array'],
            'shown.*' => ['nullable', 'numeric', 'min:0'],
            'soldOfflineAt' => ['nullable', 'date'],
        ]);

        $account = $this->user()->loadMissing('role');
        $permissions = Permissions::normalize($account->role?->permissions ?? []);
        if (($data['discount'] ?? 0) > 0 && empty($permissions['canApplyDiscounts']) && $account->role?->name !== 'Owner') {
            return back()->withErrors(['discount' => 'You cannot apply discounts.']);
        }

        $branchId = BranchAccess::stampedBranch($request, $account) ?? BranchAccess::register($account);
        if (! $branchId && BranchAccess::multi($this->tenantId())) {
            throw ValidationException::withMessages(['cart' => 'Choose the branch you are selling from first.']);
        }
        if ($closed = $this->closedBranch($branchId)) {
            throw ValidationException::withMessages(['cart' => $closed]);
        }

        $lines = [];
        foreach ($data['qty'] as $productId => $qty) {
            if ((int) $qty > 0) {
                $lines[] = ['productId' => $productId, 'qty' => (int) $qty];
            }
        }

        $hold = $request->filled('hold_label');
        $soldOfflineAt = null;
        if (! $hold) {
            $lines = array_map(fn (array $line): array => $line + ['shownPrice' => $data['shown'][$line['productId']] ?? null], $lines);
            if (! empty($data['soldOfflineAt'])) {
                $soldOfflineAt = Carbon::parse($data['soldOfflineAt'])->utc()->min(now())->max(now()->subDays(PromotionPricing::OFFLINE_DAYS));
            }
        }
        if (! $hold && Tenant::query()->whereKey($this->tenantId())->value('requireVerifiedPayments')) {
            $payments->assertReady($this->tenantId());
        }
        $order = $sales->sell($this->tenantId(), $lines, [
            'branchId' => $branchId,
            'cashierId' => $this->user()->id,
            'channel' => 'POS',
            'method' => $data['method'],
            'checkoutRequestId' => $data['checkoutRequestId'] ?? null,
            'discount' => $data['discount'] ?? 0,
            'customerName' => $data['customerName'] ?? null,
            'customerPhone' => $data['customerPhone'] ?? null,
            'complete' => ! $hold,
            'soldOfflineAt' => $soldOfflineAt,
            'notes' => $request->input('hold_label'),
            'resumeHoldId' => $this->resumeHoldId($request),
        ]);

        session()->forget(['pos_cart', 'pos_hold']);

        if ($hold) {
            Hold::query()->firstOrCreate(['orderId' => $order->id], [
                'tenantId' => $this->tenantId(),
                'orderId' => $order->id,
                'cashierId' => $this->user()->id,
                'reference' => $request->input('hold_label') ?: 'Held sale',
                'status' => 'ACTIVE',
                'expiresAt' => now()->addHours(4),
            ]);

            return redirect()->route('pos')->with('status', 'Sale held. The items are set aside for 4 hours.');
        }

        $ref = strtoupper(substr((string) ($order->paymentRef ?: $order->id), -8));
        $total = number_format((float) $order->netAmount, 2);
        $orderUrl = route('orders.show', $order);
        if ($order->paymentVerificationRequired) {
            $paymentUrl = route('pos.payments.show', $order);

            return $request->expectsJson()
                ? response()->json(['success' => false, 'pending' => true, 'paymentUrl' => $paymentUrl, 'orderId' => $order->id])
                : redirect($paymentUrl)->with('status', 'Sale saved. Awaiting payment confirmation.');
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'orderId' => $order->id,
                'ref' => $ref,
                'total' => '₦'.$total,
                'method' => $data['method'],
                'orderUrl' => $orderUrl,
            ]);
        }

        return redirect($orderUrl)->with('status', 'Sale completed.');
    }

    public function restoreHold(Hold $hold)
    {
        $this->guardHold($hold);
        $lines = OrderItem::query()->where('orderId', $hold->orderId)->get()->map(fn ($item) => [
            'id' => $item->productId,
            'qty' => (int) $item->quantity,
        ])->values();

        session([
            'pos_cart' => $lines,
            'pos_hold' => $hold->id,
        ]);

        return redirect()->route('pos')->with('status', 'Hold is back in the cart.');
    }

    public function dropHold(Hold $hold, SaleRecorder $sales)
    {
        $this->guardHold($hold, requireActive: false);
        if ($hold->status !== 'ACTIVE') {
            if (session('pos_hold') === $hold->id) {
                session()->forget(['pos_cart', 'pos_hold']);
            }

            return redirect()->route('pos')->with('status', 'This hold has already been processed. The holds list has been refreshed.');
        }
        $sales->releaseHold($hold, 'CANCELLED', 'Hold dropped at POS');
        if (session('pos_hold') === $hold->id) {
            session()->forget(['pos_cart', 'pos_hold']);
        }

        return redirect()->route('pos')->with('status', 'Hold dropped. Those items are available again.');
    }

    public function voidRegister(Request $request, SaleRecorder $sales)
    {
        $holds = $this->holdQuery()->where('status', 'ACTIVE')->get();
        $actor = $this->user();
        $approver = $actor;

        if ($holds->isNotEmpty()) {
            $reason = $request->validate(['reason' => ['required', 'string', 'max:255']])['reason'];
            if (! Approval::canAuthorize($actor)) {
                $approver = Approval::authorize($request, $this->tenantId(), $actor->branchId);
            }

            foreach ($holds as $hold) {
                $sales->releaseHold($hold, 'CANCELLED', $reason);
            }

            Approval::log($request, $this->tenantId(), $actor->id, $approver->id, 'CASHIER_VOID', [
                'reason' => $reason,
                'holdIds' => $holds->pluck('id')->all(),
                'authorizedBy' => $approver->name,
                'authorizedRole' => $approver->role?->name ?: $approver->role?->role,
            ]);
        }

        session()->forget(['pos_cart', 'pos_hold']);

        return redirect()->route('pos')->with('status', $holds->isEmpty()
            ? 'Cart cleared.'
            : 'Cart cleared and parked sales cancelled.');
    }

    public function products(Request $request)
    {
        abort_unless($this->managesProducts(), 403);

        $tenantId = $this->tenantId();
        $q = trim((string) $request->query('q', ''));
        $category = trim((string) $request->query('category', ''));
        [$used, $limit] = $this->productAllowance();
        $perPage = 20;

        $query = Product::query()->where('tenantId', $tenantId)->where('isActive', true);
        if ($q !== '') {
            $query->where(function ($inner) use ($q) {
                $inner->where('name', 'ilike', '%'.$q.'%')
                    ->orWhere('sku', 'ilike', '%'.$q.'%')
                    ->orWhere('barcode', 'ilike', '%'.$q.'%');
            });
        }
        if ($category !== '') {
            $query->where('category', $category);
        }

        $total = (clone $query)->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, (int) $request->query('page', 1)));
        $categories = Product::query()->where('tenantId', $tenantId)->where('isActive', true)->distinct()->orderBy('category')->pluck('category');
        $catalogue = trim((string) $request->query('catalogue', ''));
        $catalogueCat = trim((string) $request->query('catalogue_cat', ''));

        // Build catalogue category list for the select
        $catalogueCategories = CatalogueProduct::query()
            ->where('isActive', true)
            ->whereNotNull('category')
            ->where('category', '!=', '')
            ->distinct()
            ->orderBy('category')
            ->pluck('category');

        $shown = $query->orderBy('name')->forPage($page, $perPage)->get();
        $branchId = $this->branchId();

        return view('merchant.products', [
            'products' => $shown,
            'q' => $q,
            'category' => $category,
            'categories' => $categories,
            'page' => $page,
            'pages' => $pages,
            'filtered' => $q !== '' || $category !== '',
            'used' => $used,
            'limit' => $limit,
            'full' => $used >= $limit,
            'costs' => $this->seesCosts(),
            'suppliers' => Supplier::query()->where('tenantId', $tenantId)->orderBy('name')->pluck('name', 'id'),
            'branches' => $this->branchChoices($tenantId),
            'canEdit' => $this->editsCatalogue(),
            'branchQty' => $branchId ? $this->branchStock()->quantitiesAt($tenantId, $branchId, $shown->pluck('id')->all()) : null,
            'panel' => $this->editsCatalogue() ? (string) $request->query('panel', '') : '',
            'catalogueCat' => $catalogueCat,
            'catalogueCategories' => $catalogueCategories,
            'catalogue' => $catalogueCat === ''
                ? collect()
                : CatalogueProduct::query()
                    ->where('isActive', true)
                    ->whereRaw('lower(category) = ?', [mb_strtolower($catalogueCat)])
                    ->orderBy('name')
                    ->limit(200)
                    ->get(),
            'catalogueQuery' => $catalogue, // kept for back-compat
        ]);
    }

    public function suggestSku(Request $request)
    {
        abort_unless($this->editsCatalogue(), 403);
        $name = mb_substr(trim((string) $request->query('name', '')), 0, 255);
        $except = (string) $request->query('except', '');

        return response()->json([
            'sku' => $this->skuFromName($name !== '' ? $name : 'ITEM', $except !== '' ? $except : null),
        ]);
    }

    public function storeProduct(Request $request)
    {
        abort_unless($this->editsCatalogue(), 403);
        $data = $this->validatedProduct($request);
        $data['imageUrl'] = $this->storedImage($request);
        $this->saveNewProduct($data);

        return redirect()->route('products')->with('status', 'Product saved.');
    }

    public function bulkProducts(Request $request)
    {
        abort_unless($this->editsCatalogue(), 403);
        $rows = $request->validate([
            'rows' => ['required', 'array'],
            'rows.*.name' => ['nullable', 'string', 'max:255'],
            'rows.*.sku' => ['nullable', 'string', 'max:120'],
            'rows.*.price' => ['nullable', 'numeric', 'min:0'],
            'rows.*.currentStock' => ['nullable', 'integer', 'min:0'],
            'rows.*.category' => ['nullable', 'string', 'max:120'],
        ])['rows'];
        $branchId = $this->pickedBranch($request);

        [$saved, $skipped] = $this->saveMany(collect($rows)->filter(fn ($row) => trim((string) ($row['name'] ?? '')) !== '')->map(fn ($row) => [
            'name' => $row['name'],
            'sku' => $row['sku'] ?: $this->skuFromName($row['name']),
            'price' => $row['price'] ?? 0,
            'currentStock' => $row['currentStock'] ?? 0,
            'branchId' => $branchId,
            'category' => $row['category'] ?: 'General',
            'availabilityMode' => 'BOTH',
        ])->values()->all());

        return redirect()->route('products')->with('status', $this->importStatus($saved, $skipped, 'saved'));
    }

    public function productTemplate()
    {
        abort_unless($this->editsCatalogue(), 403);
        $columns = ['name', 'sku', 'barcode', 'category', 'price'];
        $sample = ['Indomie Chicken', 'INDOMIE', '1234567890123', 'Food', '250'];
        if ($this->seesCosts()) {
            $columns[] = 'cost price';
            $columns[] = 'wholesale price';
            $sample[] = '180';
            $sample[] = '';
        }
        array_push($columns, 'stock', 'min threshold', 'expiry');
        array_push($sample, '40', '5', '');
        $branches = $this->branchStock()->branches($this->tenantId());
        if ($branches->count() > 1) {
            $columns[] = 'branch';
            $sample[] = '"'.str_replace('"', '""', (string) $branches->first()->name).'"';
        }
        $csv = implode(',', $columns)."\n".implode(',', $sample)."\n";

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="salesdock-products.csv"',
        ]);
    }

    public function importProducts(Request $request)
    {
        abort_unless($this->editsCatalogue(), 403);
        $file = $request->validate([
            'file' => ['required', 'file', 'extensions:csv', 'max:2048'],
        ])['file'];
        $parsed = ProductCsv::parse($file->get());
        $pickedBranch = $this->pickedBranch($request);
        $branchesByName = Branch::query()->where('tenantId', $this->tenantId())->pluck('id', 'name')->mapWithKeys(fn ($id, $name) => [mb_strtolower(trim($name)) => $id]);
        [$saved, $skipped] = $this->saveMany(collect($parsed)->filter(fn ($row) => ($row['name'] ?? '') !== '')->map(fn ($row) => [
            'branchId' => $branchesByName[mb_strtolower(trim((string) ($row['branch'] ?? '')))] ?? $pickedBranch,
            'name' => $row['name'],
            'sku' => $row['sku'] ?: $this->skuFromName($row['name']),
            'barcode' => $row['barcode'],
            'category' => $row['category'] ?: 'General',
            'price' => $this->amount($row['price'] ?? 0),
            'costPrice' => $this->seesCosts() ? $this->amount($row['costPrice'] ?? 0) : 0,
            'wholesalePrice' => $this->seesCosts() && ($row['wholesalePrice'] ?? '') !== '' ? $this->amount($row['wholesalePrice']) : null,
            'currentStock' => (int) $this->amount($row['currentStock'] ?? 0),
            'minThreshold' => (int) $this->amount($row['minThreshold'] ?? 5),
            'expiresAt' => $row['expiresAt'],
            'availabilityMode' => 'BOTH',
        ])->values()->all());

        return redirect()->route('products')->with('status', $this->importStatus($saved, $skipped, 'imported'));
    }

    public function importCatalogue(Request $request)
    {
        abort_unless($this->editsCatalogue(), 403);
        $data = $request->validate([
            'catalogueId' => ['required', 'string'],
            'price' => ['required', 'numeric', 'min:0.01'],
            'currentStock' => ['required', 'integer', 'min:0'],
        ]);
        $item = CatalogueProduct::query()->where('isActive', true)->findOrFail($data['catalogueId']);
        if (Product::query()->where('tenantId', $this->tenantId())->where('isActive', true)->where('name', $item->name)->exists()) {
            throw ValidationException::withMessages(['catalogueId' => $item->name.' is already in this shop.']);
        }
        $this->saveNewProduct([
            'name' => $item->name,
            'sku' => $item->sku ?? $this->skuFromName($item->name),
            'barcode' => $item->barcode,
            'category' => $item->category ?: 'General',
            'description' => $item->description,
            'price' => $data['price'],
            'currentStock' => $data['currentStock'],
            'branchId' => $this->pickedBranch($request),
            'availabilityMode' => 'BOTH',
        ]);

        return redirect()->route('products')->with('status', $item->name.' added from the catalogue.');
    }

    public function starterCatalogue(Request $request)
    {
        abort_unless($this->editsCatalogue(), 403);

        [$used, $limit] = $this->productAllowance();
        $remaining = max(0, $limit - $used);
        $businessType = $this->tenantBusinessType();
        $suggested = $this->starterCategoriesFor($businessType);

        $availableCategories = CatalogueProduct::query()
            ->where('isActive', true)
            ->whereNotNull('category')
            ->where('category', '!=', '')
            ->distinct()
            ->orderBy('category')
            ->pluck('category')
            ->map(fn ($name) => trim((string) $name))
            ->filter()
            ->unique(fn ($name) => mb_strtolower($name))
            ->values();

        $picked = trim((string) $request->query('category', ''));
        if ($picked !== '' && ! $availableCategories->contains(fn ($name) => mb_strtolower($name) === mb_strtolower($picked))) {
            $picked = '';
        }

        $suggestedCategories = $availableCategories->filter(fn (string $category): bool => in_array(
            mb_strtolower(trim(explode('>', $category, 2)[0])),
            array_map(mb_strtolower(...), $suggested),
            true,
        ))->all();

        $query = CatalogueProduct::query()->where('isActive', true)->orderBy('category')->orderBy('name');
        if ($picked !== '') {
            $query->whereRaw('lower(category) = ?', [mb_strtolower($picked)]);
        } elseif ($suggestedCategories !== []) {
            $query->whereIn('category', $suggestedCategories);
        }

        $items = $query->limit(max(1, $remaining + 80))->get();

        $existingNames = Product::query()
            ->where('tenantId', $this->tenantId())
            ->where('isActive', true)
            ->pluck('name')
            ->map(fn ($n) => mb_strtolower($n))
            ->all();

        $categoryOptions = ['' => $suggestedCategories !== [] ? 'Suggested for '.$businessType : 'All categories'];
        foreach ($availableCategories as $name) {
            $categoryOptions[$name] = $name;
        }

        return view('merchant.products-starter', [
            'items' => $items,
            'used' => $used,
            'limit' => $limit,
            'remaining' => $remaining,
            'businessType' => $businessType,
            'suggested' => $suggested,
            'pickedCategory' => $picked,
            'categoryOptions' => $categoryOptions,
            'existingNames' => $existingNames,
            'branches' => $this->branchChoices($this->tenantId()),
        ]);
    }

    public function importStarter(Request $request)
    {
        abort_unless($this->editsCatalogue(), 403);

        if (is_array($request->input('items'))) {
            $request->merge(['items' => array_filter(
                $request->input('items'),
                fn (mixed $row): bool => ! is_array($row) || trim((string) ($row['id'] ?? '')) !== '',
            )]);
        }

        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'string'],
            'items.*.price' => ['required', 'numeric', 'min:0.01'],
            'items.*.stock' => ['nullable', 'integer', 'min:0'],
        ]);

        [$used, $limit] = $this->productAllowance();
        $remaining = max(0, $limit - $used);

        if ($remaining < 1) {
            return back()->withErrors(['items' => 'Your plan limit of '.$limit.' products has been reached.']);
        }

        $rows = collect($data['items'])->take($remaining);
        $branchId = $this->pickedBranch($request);
        $saved = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            $item = CatalogueProduct::query()->where('isActive', true)->find($row['id']);
            if (! $item) {
                $skipped++;

                continue;
            }

            if (Product::query()->where('tenantId', $this->tenantId())->where('isActive', true)->where('name', $item->name)->exists()) {
                $skipped++;

                continue;
            }

            try {
                $this->saveNewProduct([
                    'name' => $item->name,
                    'sku' => $item->sku,
                    'barcode' => $item->barcode,
                    'category' => $item->category ?: 'General',
                    'description' => $item->description,
                    'price' => (float) $row['price'],
                    'currentStock' => (int) ($row['stock'] ?? 0),
                    'branchId' => $branchId,
                    'availabilityMode' => 'BOTH',
                ]);
                $saved++;
            } catch (ValidationException $exception) {
                $skipped++;
                if (str_contains((string) collect($exception->errors())->flatten()->first(), 'product limit')) {
                    break;
                }
            }
        }

        $ignored = max(0, count($data['items']) - $remaining);
        $msg = $this->importStatus($saved, $skipped, 'imported');
        if ($ignored > 0) {
            $msg .= ' '.$ignored.' item'.($ignored === 1 ? '' : 's').' skipped — plan limit reached.';
        }

        return redirect()->route('products')->with('status', $msg);
    }

    /** Map a business type string to catalogue category names. */
    private function starterCategoriesFor(?string $businessType): array
    {
        if (! $businessType) {
            return [];
        }

        $map = [
            'Supermarket' => ['Food', 'Grocery', 'Beverages', 'General', 'Household', 'Food Cupboard', 'Dairy', 'Breakfast', 'Cooking Oils', 'Seasoning & Spices', 'Snacks & Confectionery', 'Canned & Packaged Foods', 'Fresh Produce', 'Frozen & Fresh Protein', 'Grains, Legumes & Seeds', 'Market Staples', 'Baby Food'],
            'Fashion' => ['Fashion', 'Clothing', 'Accessories', 'Footwear', 'Apparel', "Men's Clothing", "Women's Clothing", "Kids' Clothing", 'Baby Clothing', "Men's Footwear", "Women's Footwear", "Kids' Footwear", 'Fabrics', 'Bags'],
            'Electronics' => ['Electronics', 'Gadgets', 'Accessories', 'Cables', 'Mobile Phones', 'Computing', 'Tablets', 'Wearables', 'TVs & Audio', 'Audio', 'Power', 'Solar Energy', 'Kitchen Appliances', 'Cooling'],
            'Pharmacy' => ['Pharmacy', 'Medicine', 'Health', 'Personal Care', 'Wellness', 'Pain & Fever', 'Antimalarials', 'Anti-Infectives (Rx)', 'Chronic Care (Rx)', 'Cough, Cold & Allergy', 'Digestive Health', 'Eye & Ear Care', 'First Aid', 'Medical Devices', 'Vitamins & Supplements', 'Sexual & Reproductive Health'],
            'Restaurant' => ['Food', 'Beverages', 'Drinks', 'Snacks', 'Bulk Ingredients', 'Cooking Oils', 'Seasoning & Spices', 'Fresh Produce', 'Frozen & Fresh Protein', 'Grains, Legumes & Seeds', 'Commercial Cookware', 'Cooking Equipment', 'Disposables & Packaging'],
            'Grocery' => ['Grocery', 'Food', 'Beverages', 'Household', 'Food Cupboard', 'Dairy', 'Breakfast', 'Cooking Oils', 'Seasoning & Spices', 'Snacks & Confectionery', 'Canned & Packaged Foods', 'Fresh Produce', 'Frozen & Fresh Protein', 'Grains, Legumes & Seeds', 'Market Staples'],
            'Beauty' => ['Beauty', 'Cosmetics', 'Skincare', 'Hair Care', 'Personal Care', 'Skin Care', 'Makeup', 'Fragrance', 'Barbing', 'Hair Salon', 'Nail & Beauty Services', 'Salon Equipment'],
            'Hardware' => ['Hardware', 'Tools', 'Building', 'Electrical', 'Cement & Aggregates', 'Roofing', 'Steel & Metal', 'Wood', 'Plumbing', 'Paints', 'Doors & Windows', 'Tiles & Flooring', 'Lighting & Electricals', 'Safety'],
            'General' => ['General'],
        ];

        return $map[$businessType] ?? ['General'];
    }

    /** Retrieve the business type for the current user's registration. */
    private function tenantBusinessType(): ?string
    {
        $email = $this->user()->email;

        return TenantRegistration::query()
            ->whereRaw('lower(email) = ?', [mb_strtolower($email)])
            ->value('businessType');
    }

    public function showProduct(Request $request, Product $product)
    {
        abort_unless($this->managesProducts(), 403);
        abort_unless($product->tenantId === $this->tenantId(), 404);

        return view('merchant.product', [
            'product' => $product,
            'tab' => in_array($request->query('tab'), $this->editsCatalogue() ? ['info', 'variants', 'stock', 'promo'] : ['variants', 'stock'], true) ? $request->query('tab') : ($this->editsCatalogue() ? 'info' : 'stock'),
            'costs' => $this->seesCosts(),
            'suppliers' => Supplier::query()->where('tenantId', $product->tenantId)->orderBy('name')->pluck('name', 'id'),
            'variants' => ProductVariant::query()->where('productId', $product->id)->orderBy('name')->get(),
            'movements' => StockMovement::query()->where('productId', $product->id)
                ->when($this->branchId(), fn ($query, $branchId) => $query->where('branchId', $branchId))->latest('createdAt')->limit(40)->get(),
            'branches' => $this->branchChoices($product->tenantId),
            'canEdit' => $this->editsCatalogue(),
            'here' => $this->branchId(),
            'onlyHere' => $this->branchLimited(),
            'branchQty' => $this->branchStock()->quantities($product),
            'promos' => Promotion::query()->with('products:id')->where('tenantId', $product->tenantId)->where('isActive', true)->where('endDatetime', '>=', now())->orderBy('name')->get(),
            'selling' => app(PromotionPricing::class)->price($product),
            'categories' => Product::query()->where('tenantId', $product->tenantId)->where('isActive', true)->distinct()->orderBy('category')->pluck('category'),
        ]);
    }

    public function updateProduct(Request $request, Product $product)
    {
        abort_unless($this->editsCatalogue(), 403);
        abort_unless($product->tenantId === $this->tenantId(), 404);
        $data = $this->validatedProduct($request);
        if (! $this->seesCosts()) {
            unset($data['costPrice'], $data['wholesalePrice']);
        }
        unset($data['currentStock'], $data['branchStock']);
        $image = $this->storedImage($request);
        if ($image) {
            $data['imageUrl'] = $image;
        }
        $this->guardSku($product->tenantId, $data['sku'], $product->id);
        $this->guardBarcode($product->tenantId, $data['barcode'] ?? null, $product->id);
        $product->update($data);
        Approval::log($request, $product->tenantId, $this->user()->id, $this->user()->id, 'PRODUCT_UPDATED', [
            'productId' => $product->id,
            'sku' => $product->sku,
            'name' => $product->name,
        ]);

        return back()->with('status', 'Product updated.');
    }

    public function deactivateProduct(Request $request, Product $product)
    {
        abort_unless($this->editsCatalogue(), 403);
        abort_unless($product->tenantId === $this->tenantId(), 404);
        $product->forceFill(['isActive' => false, 'availabilityMode' => 'DISABLED'])->save();
        Approval::log($request, $product->tenantId, $this->user()->id, $this->user()->id, 'PRODUCT_DELETED', [
            'productId' => $product->id,
            'sku' => $product->sku,
            'name' => $product->name,
        ]);

        return redirect()->route('products')->with('status', $product->name.' is no longer for sale.');
    }

    public function adjustProductStock(Request $request, Product $product)
    {
        abort_unless($this->managesProducts(), 403);
        abort_unless($product->tenantId === $this->tenantId(), 404);
        $data = $request->validate([
            'type' => ['required', 'in:ADJUSTMENT_IN,ADJUSTMENT_OUT'],
            'quantity' => ['required', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);
        $branchId = $this->branchStock()->resolveBranch($product->tenantId, $this->pickedBranch($request));
        DB::transaction(function () use ($product, $data, $branchId) {
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->first();
            $qty = (int) $data['quantity'];
            if ($data['type'] === 'ADJUSTMENT_IN') {
                $this->branchStock()->add($locked, $qty, $branchId, 'ADJUSTMENT_IN', ['notes' => $data['notes'] ?? null]);
            } else {
                $qty = min($qty, max(0, $this->branchStock()->quantityAt($locked, $branchId)));
                $this->branchStock()->take($locked, $qty, $branchId, 'ADJUSTMENT_OUT', ['notes' => $data['notes'] ?? null]);
            }
        });

        return back()->with('status', 'Stock updated.');
    }

    public function transferProductStock(Request $request, Product $product)
    {
        abort_unless($this->managesProducts(), 403);
        abort_unless($product->tenantId === $this->tenantId(), 404);
        $data = $request->validate([
            'fromBranchId' => ['required', 'string'],
            'toBranchId' => ['required', 'string'],
            'quantity' => ['required', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);
        $branchIds = $this->branchStock()->branches($product->tenantId)->pluck('id')->all();
        if (! in_array($data['fromBranchId'], $branchIds, true) || ! in_array($data['toBranchId'], $branchIds, true)) {
            throw ValidationException::withMessages(['toBranchId' => 'Pick branches from this shop.']);
        }
        if ($this->branchLimited() && $data['fromBranchId'] !== $this->branchId()) {
            throw ValidationException::withMessages(['fromBranchId' => 'You can only send stock from your own branch.']);
        }
        DB::transaction(function () use ($product, $data) {
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->first();
            $this->branchStock()->transfer($locked, $data['fromBranchId'], $data['toBranchId'], (int) $data['quantity'], $data['notes'] ?? null);
        });

        return back()->with('status', 'Stock moved.');
    }

    public function attachProductPromo(Request $request, Product $product)
    {
        abort_unless($this->editsCatalogue(), 403);
        abort_unless($product->tenantId === $this->tenantId(), 404);
        $picked = $request->validate(['promotionIds' => ['nullable', 'array'], 'promotionIds.*' => ['string']])['promotionIds'] ?? [];
        // Only the promotions the page listed change, so ones that are off or ended keep their products.
        $listed = Promotion::query()->where('tenantId', $product->tenantId)->where('coversAllProducts', false)
            ->where('isActive', true)->where('endDatetime', '>=', now())->get();
        abort_if(array_diff($picked, $listed->pluck('id')->all()) !== [], 404);
        foreach ($listed as $promotion) {
            in_array($promotion->id, $picked, true)
                ? $promotion->products()->syncWithoutDetaching([$product->id])
                : $promotion->products()->detach($product->id);
        }

        return back()->with('status', 'Promotions updated for '.$product->name.'.');
    }

    public function storeVariant(Request $request, Product $product)
    {
        abort_unless($this->editsCatalogue(), 403);
        abort_unless($product->tenantId === $this->tenantId(), 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'sku' => ['required', 'string', 'max:120'],
            'barcode' => ['nullable', 'string', 'max:120'],
            'price' => ['required', 'numeric', 'min:0'],
            'costPrice' => ['nullable', 'numeric', 'min:0'],
            'currentStock' => ['nullable', 'integer', 'min:0'],
        ]);
        $this->guardBarcode($product->tenantId, $data['barcode'] ?? null);
        ProductVariant::query()->create($data + [
            'productId' => $product->id,
            'tenantId' => $product->tenantId,
            'attributes' => [],
            'costPrice' => $this->seesCosts() ? ($data['costPrice'] ?? 0) : 0,
            'currentStock' => $data['currentStock'] ?? 0,
        ]);

        return back()->with('status', 'Variant added.');
    }

    public function orders(Request $request)
    {
        abort_unless($this->managesOrders(), 403);

        $shop = ! $this->cashierOnly();
        $q = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', '');
        $channel = $shop ? (string) $request->query('channel', '') : '';
        $cashier = $shop ? (string) $request->query('cashier', '') : '';
        $branches = $shop && ! $this->branchId()
            ? Branch::query()->where('tenantId', $this->tenantId())->orderByDesc('isMain')->orderBy('name')->pluck('name', 'id')
            : collect();
        $branch = (string) $request->query('branch', '');
        if (! $branches->has($branch)) {
            $branch = '';
        }
        $from = (string) $request->query('from', '');
        $to = (string) $request->query('to', '');
        $perPage = 20;

        $query = $this->orderQuery();
        if ($branch !== '') {
            BranchAccess::orders($query, $this->tenantId(), $branch);
        }
        if ($q !== '') {
            $query->where(function ($inner) use ($q) {
                $inner->where('customerName', 'ilike', '%'.$q.'%')
                    ->orWhere('customerPhone', 'ilike', '%'.$q.'%')
                    ->orWhere('paymentRef', 'ilike', '%'.$q.'%');
            });
        }
        if (in_array($status, ['PENDING', 'RESERVED', 'COMPLETED', 'CANCELLED', 'RETURNED'], true)) {
            $query->where('status', $status);
        }
        if (in_array($channel, ['POS', 'ONLINE', 'WHATSAPP', 'INSTAGRAM', 'LINK'], true)) {
            $query->where('channel', $channel);
        }
        if ($cashier !== '') {
            $query->where('cashierId', $cashier);
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            $query->where('createdAt', '>=', Carbon::parse($from)->startOfDay());
        } else {
            $from = '';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $query->where('createdAt', '<=', Carbon::parse($to)->endOfDay());
        } else {
            $to = '';
        }

        $total = (clone $query)->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, (int) $request->query('page', 1)));
        $orders = $query->latest('createdAt')->forPage($page, $perPage)->get();
        $cashiers = $shop
            ? BranchAccess::staff(User::query()->where('tenantId', $this->tenantId()), $this->tenantId(), $this->branchId())->orderBy('name')->pluck('name', 'id')
            : collect();

        return view('merchant.orders', [
            'orders' => $orders,
            'shop' => $shop,
            'names' => $cashiers,
            'q' => $q,
            'status' => $status,
            'channel' => $channel,
            'cashier' => $cashier,
            'branches' => $branches,
            'branch' => $branch,
            'from' => $from,
            'to' => $to,
            'page' => $page,
            'pages' => $pages,
            'filtered' => $q !== '' || $status !== '' || $channel !== '' || $cashier !== '' || $branch !== '' || $from !== '' || $to !== '',
        ]);
    }

    public function showOrder(Request $request, Order $order)
    {
        $this->guardOrder($order);
        $ownPosReceipt = $request->boolean('receipt') && $order->channel === 'POS' && $order->cashierId === $this->user()->id
            && ! empty(Permissions::normalize($this->user()->loadMissing('role')->role?->permissions ?? [])['canUsePOS']);
        abort_unless($this->managesOrders() || $ownPosReceipt, 403);

        $items = OrderItem::query()->where('orderId', $order->id)->get();
        $names = Product::query()->whereIn('id', $items->pluck('productId'))->pluck('name', 'id');
        if ($request->boolean('receipt')) {
            $transactions = Transaction::query()->where('orderId', $order->id)->get();
            abort_unless($order->status === 'COMPLETED' && ! $transactions->contains(fn (Transaction $transaction): bool => (bool) ($transaction->metadata['needsReview'] ?? false)), 409, 'A paid receipt is available only after payment is confirmed and reconciled.');

            return response()->view('merchant.receipt', [
                'order' => $order, 'items' => $items, 'names' => $names,
                'tenant' => Tenant::query()->findOrFail($order->tenantId),
                'transactions' => $transactions,
                'branchName' => $order->branchId ? Branch::query()->whereKey($order->branchId)->value('name') : null,
            ])->header('Cache-Control', 'no-store');
        }
        $shop = ! $this->cashierOnly();
        $choices = collect($this->orderTransitions($order->status))
            ->reject(fn ($status) => $status === 'CANCELLED')
            ->reject(fn ($status) => $this->requiresPaymentVerification($order) && in_array($status, ['RESERVED', 'COMPLETED'], true))
            ->mapWithKeys(fn ($status) => [$status => ucfirst(strtolower($status))])
            ->all();

        return view('merchant.order', [
            'order' => $order,
            'items' => $items,
            'names' => $names,
            'transactions' => Transaction::query()->where('orderId', $order->id)->latest('createdAt')->get(),
            'cashier' => $order->cashierId ? User::query()->whereKey($order->cashierId)->value('name') : null,
            'branchName' => $order->branchId ? Branch::query()->whereKey($order->branchId)->value('name') : null,
            'ref' => strtoupper(substr((string) ($order->paymentRef ?: $order->id), -8)),
            'shop' => $shop,
            'open' => $shop && ! in_array($order->status, ['COMPLETED', 'CANCELLED', 'RETURNED'], true),
            'choices' => ['' => 'Select status…'] + $choices,
            'needsPin' => ! Approval::canAuthorize($this->user()),
            'canRequestRefund' => $this->canRequestRefund($order),
            'canReopen' => $shop && OnlineReservations::wasReleased($order, Transaction::query()->where('orderId', $order->id)->first()),
            'delivery' => Delivery::query()->with('events')->where('orderId', $order->id)->first(),
            'deliveryPortalUrl' => PlatformSetting::delivery()['portal_url'],
        ]);
    }

    public function completeOrder(Order $order, SaleRecorder $sales)
    {
        abort_unless($this->managesOrders() && ! $this->cashierOnly(), 403);
        $this->guardOrder($order);
        abort_unless($order->status === 'PENDING', 422);
        $this->finishPending($order, $sales, 'HOLD-'.$order->id);

        return back()->with('status', 'Held sale completed.');
    }

    public function reopenOrder(Order $order, OnlineReservations $reservations)
    {
        abort_unless($this->managesOrders() && ! $this->cashierOnly(), 403);
        $this->guardOrder($order);
        $reservations->reopen($order);

        return back()->with('status', 'Order reopened. Set it to Completed once you have confirmed the payment.');
    }

    /** Customers' payment screenshots are private, so they are only served to staff who manage orders. */
    public function paymentProof(Order $order): StreamedResponse
    {
        abort_unless($this->managesOrders() && ! $this->cashierOnly(), 403);
        $this->guardOrder($order);
        $path = Transaction::query()->where('orderId', $order->id)->first()?->metadata['paymentProof']['path'] ?? null;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, 'payment-'.$order->paymentRef.'.'.pathinfo($path, PATHINFO_EXTENSION), [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function orderStatus(Request $request, Order $order, SaleRecorder $sales)
    {
        abort_unless($this->managesOrders() && ! $this->cashierOnly(), 403);
        $this->guardOrder($order);
        $data = $request->validate([
            'status' => ['required', 'in:RESERVED,COMPLETED,CANCELLED,RETURNED'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        if ($this->requiresPaymentVerification($order) && in_array($data['status'], ['RESERVED', 'COMPLETED'], true)) {
            throw ValidationException::withMessages(['payment' => 'This sale requires payment provider confirmation.']);
        }
        if ($order->channel === 'POS' && in_array($data['status'], ['RESERVED', 'COMPLETED'], true)
            && Tenant::query()->whereKey($order->tenantId)->value('cashlessOnly')
            && Transaction::query()->where('orderId', $order->id)->where('method', 'CASH')->exists()) {
            throw ValidationException::withMessages(['payment' => 'Cash payments are disabled. Restore this held sale to the register and select a cashless payment method.']);
        }
        if (! in_array($data['status'], $this->orderTransitions($order->status), true)) {
            throw ValidationException::withMessages([
                'status' => 'That status change is not allowed from '.$order->status.'.',
            ]);
        }

        if (in_array($order->status, ['PENDING', 'RESERVED'], true) && $data['status'] === 'COMPLETED') {
            $this->finishPending($order, $sales, 'ORDER-'.$order->id);

            return back()->with('status', 'Order completed.');
        }

        $reason = trim((string) ($data['reason'] ?? ''));
        DB::transaction(function () use ($request, $order, $data, $reason) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            if (! in_array($data['status'], $this->orderTransitions($order->status), true)) {
                throw ValidationException::withMessages(['status' => 'This order has changed. Refresh before updating it.']);
            }
            $this->applyOrderStock($order, $data['status']);
            $order->forceFill([
                'status' => $data['status'],
                'cancelReason' => $data['status'] === 'CANCELLED' ? ($reason !== '' ? $reason : null) : $order->cancelReason,
                'cancelledAt' => $data['status'] === 'CANCELLED' ? now() : $order->cancelledAt,
                'cancelRequested' => $data['status'] === 'CANCELLED' ? false : $order->cancelRequested,
                'returnReason' => $data['status'] === 'RETURNED' ? ($reason !== '' ? $reason : null) : $order->returnReason,
                'returnedAt' => $data['status'] === 'RETURNED' ? now() : $order->returnedAt,
            ])->save();

            if ($data['status'] === 'CANCELLED') {
                Hold::query()->where('orderId', $order->id)->where('status', 'ACTIVE')->update([
                    'status' => 'CANCELLED',
                    'expiredAt' => now(),
                ]);
                Transaction::query()->where('orderId', $order->id)->where('status', 'PENDING')->update(['status' => 'FAILED']);
                $this->orderNotice($request, $order, 'ORDER_CANCELLED', 'Order cancelled', 'Order #'.strtoupper(substr($order->id, -8)).' was cancelled'.($reason !== '' ? ': '.$reason : ''), [
                    'reason' => $reason,
                    'amount' => (float) $order->totalAmount,
                ]);
            }
        });

        return back()->with('status', 'Order updated.');
    }

    public function voidOrder(Request $request, Order $order)
    {
        abort_unless($this->managesOrders() && ! $this->cashierOnly(), 403);
        $this->guardOrder($order);
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);
        if ($order->status !== 'COMPLETED') {
            throw ValidationException::withMessages([
                'reason' => 'Only a completed sale can be voided.',
            ]);
        }

        $actor = $this->user();
        $approver = Approval::canAuthorize($actor)
            ? $actor
            : Approval::authorize($request, $this->tenantId(), $actor->branchId);
        $reason = trim($data['reason']);

        DB::transaction(function () use ($request, $order, $actor, $approver, $reason) {
            $items = OrderItem::query()->where('orderId', $order->id)->get();
            foreach ($items as $item) {
                $product = Product::query()->where('tenantId', $order->tenantId)->lockForUpdate()->find($item->productId);
                if (! $product) {
                    continue;
                }
                $this->branchStock()->add($product, (int) $item->quantity, $order->branchId, 'RETURN', [
                    'reference' => $order->id,
                    'notes' => 'Void invoice: '.$reason,
                ]);
            }

            Transaction::query()->where('orderId', $order->id)->where('tenantId', $order->tenantId)->update(['status' => 'REFUNDED']);
            $order->forceFill([
                'status' => 'CANCELLED',
                'cancelReason' => 'VOID: '.$reason,
                'cancelledAt' => now(),
            ])->save();

            $ledgerIds = SalesLedger::query()->where('tenantId', $order->tenantId)->where('orderId', $order->id)->pluck('id');
            if ($ledgerIds->isNotEmpty()) {
                SalesLedgerItem::query()->whereIn('ledgerId', $ledgerIds)->delete();
                SalesLedger::query()->whereIn('id', $ledgerIds)->delete();
            }

            Approval::log($request, $order->tenantId, $actor->id, $approver->id, 'CASHIER_VOID', [
                'orderId' => $order->id,
                'reason' => $reason,
                'totalAmount' => (float) $order->totalAmount,
                'itemCount' => $items->count(),
                'authorizedBy' => $approver->name,
            ]);
            Notification::query()->create([
                'tenantId' => $order->tenantId,
                'type' => 'AUDIT_ALERT',
                'title' => 'Invoice voided',
                'message' => 'Invoice #'.strtoupper(substr($order->id, -8)).' ('.$this->money($order->totalAmount).') was voided — '.$reason,
                'entityId' => $order->id,
                'createdAt' => now(),
            ]);
        });

        return back()->with('status', 'Invoice voided.');
    }

    public function customers(Request $request)
    {
        abort_unless($this->managesCustomers(), 403);

        $q = trim((string) $request->query('q', ''));
        $perPage = 20;
        $query = Customer::query()->where('tenantId', $this->tenantId())->where('isActive', true);
        if ($q !== '') {
            $query->where(function ($inner) use ($q) {
                $inner->where('name', 'ilike', '%'.$q.'%')
                    ->orWhere('phone', 'ilike', '%'.$q.'%')
                    ->orWhere('email', 'ilike', '%'.$q.'%')
                    ->orWhere('whatsapp', 'ilike', '%'.$q.'%');
            });
        }

        $total = (clone $query)->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, (int) $request->query('page', 1)));

        return view('merchant.customers', [
            'customers' => $query->latest('createdAt')->forPage($page, $perPage)->get(),
            'q' => $q,
            'page' => $page,
            'pages' => $pages,
            'filtered' => $q !== '',
        ]);
    }

    public function storeCustomer(Request $request)
    {
        abort_unless($this->managesCustomers(), 403);
        $data = $this->customerData($request);
        $this->guardCustomerPhone($this->tenantId(), $data['phone']);
        Customer::query()->create($data + ['tenantId' => $this->tenantId(), 'firstChannel' => 'POS']);

        return redirect()->route('customers')->with('status', 'Customer saved.');
    }

    public function showCustomer(Customer $customer)
    {
        abort_unless($this->managesCustomers(), 403);
        abort_unless($customer->tenantId === $this->tenantId(), 404);

        return $this->screen($customer->name, [
            'intro' => $customer->totalOrders.' orders · '.$this->money($customer->totalSpend).' · '.$customer->loyaltyPoints.' points',
            'form' => [
                'action' => route('customers.update', $customer),
                'method' => 'PUT',
                'submit' => 'Update customer',
                'fields' => [
                    ['name' => 'name', 'label' => 'Name', 'required' => true, 'value' => $customer->name],
                    ['name' => 'phone', 'label' => 'Phone', 'value' => $customer->phone],
                    ['name' => 'email', 'label' => 'Email', 'type' => 'email', 'value' => $customer->email],
                    ['name' => 'whatsapp', 'label' => 'WhatsApp', 'value' => $customer->whatsapp],
                    ['name' => 'address', 'label' => 'Address', 'value' => $customer->address],
                    ['name' => 'notes', 'label' => 'Notes', 'type' => 'textarea', 'value' => $customer->notes],
                    ['name' => 'isActive', 'label' => 'Active', 'type' => 'select', 'value' => $customer->isActive ? '1' : '0', 'options' => ['1' => 'Yes', '0' => 'No']],
                ],
            ],
            'columns' => ['When', 'Status', 'Channel', 'Net'],
            'rows' => BranchAccess::orders(Order::query()->where('customerId', $customer->id), $customer->tenantId, $this->branchId())->latest()->limit(30)->get()->map(fn ($order) => [
                optional($order->createdAt)->format('d M H:i'),
                e($order->status),
                e($order->channel),
                $this->link(route('orders.show', $order), $this->money($order->netAmount)),
            ]),
        ]);
    }

    public function updateCustomer(Request $request, Customer $customer)
    {
        abort_unless($this->managesCustomers(), 403);
        abort_unless($customer->tenantId === $this->tenantId(), 404);
        $data = $this->customerData($request);
        if ($request->exists('isActive')) {
            $data['isActive'] = $request->validate(['isActive' => ['required', 'in:0,1']])['isActive'] === '1';
        }
        $this->guardCustomerPhone($customer->tenantId, $data['phone'], $customer->id);
        $customer->update($data);

        return back()->with('status', 'Customer updated.');
    }

    public function destroyCustomer(Customer $customer)
    {
        abort_unless($this->managesCustomers(), 403);
        abort_unless($customer->tenantId === $this->tenantId(), 404);
        $customer->forceFill(['isActive' => false])->save();

        return redirect()->route('customers')->with('status', $customer->name.' was deleted.');
    }

    public function refunds(Request $request)
    {
        abort_unless($this->managesRefunds(), 403);

        $tenantId = $this->tenantId();
        $q = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', '');
        $perPage = 20;
        $query = $this->refundQuery();
        if (in_array($status, ['PENDING', 'APPROVED', 'REJECTED', 'PROCESSED'], true)) {
            $query->where('status', $status);
        } else {
            $status = '';
        }
        if ($q !== '') {
            $query->where(function ($inner) use ($q, $tenantId) {
                $inner->where('reason', 'ilike', '%'.$q.'%')
                    ->orWhereIn('orderId', Order::query()->where('tenantId', $tenantId)->where(function ($orders) use ($q) {
                        $orders->where('paymentRef', 'ilike', '%'.$q.'%')
                            ->orWhere('id', 'ilike', '%'.$q.'%');
                    })->select('id'));
            });
        }

        $total = (clone $query)->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, (int) $request->query('page', 1)));
        $refunds = $query->latest('createdAt')->forPage($page, $perPage)->get();
        $sales = Order::query()->whereIn('id', $refunds->pluck('orderId'))->get()->keyBy('id');

        return view('merchant.refunds', [
            'refunds' => $refunds,
            'sales' => $sales,
            'q' => $q,
            'status' => $status,
            'page' => $page,
            'pages' => $pages,
            'filtered' => $q !== '' || $status !== '',
            'canDecide' => Approval::canAuthorize($this->user()),
            'orderOptions' => $this->refundableOrders(),
        ]);
    }

    public function storeRefund(Request $request)
    {
        $data = $request->validate([
            'orderId' => ['required', 'string'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'reason' => ['required', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
            'form' => ['nullable', 'string'],
        ]);
        $order = Order::query()->where('tenantId', $this->tenantId())->findOrFail($data['orderId']);
        $this->guardOrder($order);
        abort_unless($this->canRequestRefund($order), 403);
        $this->guardRefundAmount($order, (float) $data['amount']);

        $refund = Refund::query()->create([
            'tenantId' => $order->tenantId,
            'orderId' => $order->id,
            'amount' => $data['amount'],
            'reason' => $data['reason'],
            'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
            'status' => 'PENDING',
        ]);
        $actor = $this->user();
        Approval::log($request, $this->tenantId(), $actor->id, $actor->id, 'REFUND_ISSUED', [
            'refundId' => $refund->id,
            'orderId' => $order->id,
            'amount' => (float) $refund->amount,
            'reason' => $refund->reason,
            'status' => 'PENDING',
        ]);

        $back = $this->managesRefunds()
            ? redirect()->route('refunds')
            : back();

        return $back->with('status', 'Refund requested.');
    }

    public function approveRefund(Request $request, Refund $refund)
    {
        return $this->decideRefund($request, $refund, 'APPROVED', 'Refund approved.');
    }

    public function rejectRefund(Request $request, Refund $refund)
    {
        return $this->decideRefund($request, $refund, 'REJECTED', 'Refund rejected.');
    }

    public function processRefund(Request $request, Refund $refund)
    {
        return $this->decideRefund($request, $refund, 'PROCESSED', 'Refund processed.');
    }

    public function inventory(Request $request)
    {
        abort_unless($this->managesInventory(), 403);

        $q = trim((string) $request->query('q', ''));
        $stock = (string) $request->query('stock', '');
        $perPage = 20;
        $query = Product::query()->where('tenantId', $this->tenantId())->where('isActive', true);
        if ($q !== '') {
            $query->where(function ($inner) use ($q) {
                $inner->where('name', 'ilike', '%'.$q.'%')
                    ->orWhere('sku', 'ilike', '%'.$q.'%')
                    ->orWhere('barcode', 'ilike', '%'.$q.'%');
            });
        }
        $branches = $this->branchStock()->branches($this->tenantId());
        $viewing = $this->branchId();
        $branch = $viewing ?? (string) $request->query('branch', '');
        if (! $viewing && ($branches->count() < 2 || ! $branches->contains('id', $branch))) {
            $branch = '';
        }
        [$level, $bindings] = $branch !== ''
            ? $this->branchStock()->levelSql($this->tenantId(), $branch)
            : ['"currentStock"', []];
        if ($stock === 'low') {
            $query->whereRaw($level.' > 0', $bindings)->whereRaw($level.' <= "minThreshold"', $bindings);
        } elseif ($stock === 'out') {
            $query->whereRaw($level.' <= 0', $bindings);
        } else {
            $stock = '';
        }

        $total = (clone $query)->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, (int) $request->query('page', 1)));
        $products = $query->orderBy('name')->forPage($page, $perPage)->get();

        return view('merchant.inventory', [
            'products' => $products,
            'branches' => $branches->count() > 1 && ! $viewing ? $branches : collect(),
            'viewing' => $viewing,
            'viewingName' => $viewing ? Branch::query()->whereKey($viewing)->value('name') : null,
            'onlyHere' => $this->branchLimited(),
            'branch' => $branch,
            'branchQty' => $branch !== '' ? $this->branchStock()->quantitiesAt($this->tenantId(), $branch, $products->pluck('id')->all()) : null,
            'q' => $q,
            'stock' => $stock,
            'page' => $page,
            'pages' => $pages,
            'filtered' => $q !== '' || $stock !== '' || (! $viewing && $branch !== ''),
            'seesCosts' => $this->seesCosts(),
        ]);
    }

    public function adjustStock(Request $request)
    {
        abort_unless($this->managesInventory(), 403);
        $data = $request->validate([
            'productId' => ['required', 'string'],
            'type' => ['required', 'in:ADJUSTMENT_IN,ADJUSTMENT_OUT'],
            'quantity' => ['required', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:255'],
            'form' => ['nullable', 'string'],
        ]);
        $product = Product::query()->where('tenantId', $this->tenantId())->where('isActive', true)->findOrFail($data['productId']);
        $actor = $this->user();
        $branchId = $this->branchStock()->resolveBranch($product->tenantId, $this->pickedBranch($request));

        DB::transaction(function () use ($product, $data, $request, $actor, $branchId) {
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->first();
            $before = $this->branchStock()->quantityAt($locked, $branchId);
            $qty = (int) $data['quantity'];
            if ($data['type'] === 'ADJUSTMENT_OUT' && $qty > $before) {
                throw ValidationException::withMessages([
                    'quantity' => 'Only '.$before.' on hand'.($this->branchStock()->branches($locked->tenantId)->count() > 1 ? ' at that branch.' : '.'),
                ]);
            }
            $notes = ['notes' => trim((string) ($data['notes'] ?? '')) ?: null];
            if ($data['type'] === 'ADJUSTMENT_IN') {
                $this->branchStock()->add($locked, $qty, $branchId, 'ADJUSTMENT_IN', $notes);
            } else {
                $this->branchStock()->take($locked, $qty, $branchId, 'ADJUSTMENT_OUT', $notes);
            }
            Approval::log($request, $locked->tenantId, $actor->id, $actor->id, 'STOCK_ADJUST', [
                'productId' => $locked->id,
                'sku' => $locked->sku,
                'branchId' => $branchId,
                'type' => $data['type'],
                'beforeQty' => $before,
                'afterQty' => $data['type'] === 'ADJUSTMENT_IN' ? $before + $qty : $before - $qty,
            ]);
        });

        return back()->with('status', 'Stock updated.');
    }

    public function suppliers(Request $request)
    {
        abort_unless($this->managesSuppliers(), 403);

        $q = trim((string) $request->query('q', ''));
        $perPage = 20;
        $query = Supplier::query()->where('tenantId', $this->tenantId())->where('isActive', true);
        if ($q !== '') {
            $query->where(function ($inner) use ($q) {
                $inner->where('name', 'ilike', '%'.$q.'%')
                    ->orWhere('contactEmail', 'ilike', '%'.$q.'%')
                    ->orWhere('contactPhone', 'ilike', '%'.$q.'%')
                    ->orWhere('contactWhatsapp', 'ilike', '%'.$q.'%');
            });
        }

        $total = (clone $query)->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, (int) $request->query('page', 1)));

        return view('merchant.suppliers', [
            'suppliers' => $query->orderBy('name')->forPage($page, $perPage)->get(),
            'q' => $q,
            'page' => $page,
            'pages' => $pages,
            'filtered' => $q !== '',
            'shopRestock' => (bool) Tenant::query()->whereKey($this->tenantId())->value('restockDrafts'),
        ]);
    }

    public function storeSupplier(Request $request)
    {
        abort_unless($this->managesSuppliers(), 403);
        Supplier::query()->create($this->supplierData($request) + ['tenantId' => $this->tenantId(), 'isActive' => true]);

        return redirect()->route('suppliers')->with('status', 'Supplier saved.');
    }

    public function purchaseOrders(Request $request)
    {
        abort_unless($this->managesInventory(), 403);

        $tenantId = $this->tenantId();
        $q = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', '');
        $perPage = 20;
        $query = PurchaseOrder::query()->where('tenantId', $tenantId)->when($this->branchId(), fn ($inner, $branchId) => $inner->where('branchId', $branchId));
        if (in_array($status, ['DRAFT', 'SENT', 'RECEIVED', 'CANCELLED'], true)) {
            $query->where('status', $status);
        } else {
            $status = '';
        }
        if ($q !== '') {
            $query->whereIn('supplierId', Supplier::query()->where('tenantId', $tenantId)->where('name', 'ilike', '%'.$q.'%')->select('id'));
        }

        $total = (clone $query)->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, (int) $request->query('page', 1)));
        $orders = $query->latest('createdAt')->forPage($page, $perPage)->get();
        $names = Supplier::query()->whereIn('id', $orders->pluck('supplierId'))->pluck('name', 'id');

        return view('merchant.purchase-orders', [
            'branchNames' => BranchAccess::multi($tenantId) ? BranchAccess::all($tenantId)->pluck('name', 'id') : collect(),
            'pickBranch' => $this->branchId() ? [] : $this->branchChoices($tenantId),
            'orders' => $orders,
            'names' => $names,
            'q' => $q,
            'status' => $status,
            'page' => $page,
            'pages' => $pages,
            'filtered' => $q !== '' || $status !== '',
            'suppliers' => Supplier::query()->where('tenantId', $tenantId)->where('isActive', true)->orderBy('name')->pluck('name', 'id'),
            'products' => Product::query()->where('tenantId', $tenantId)->where('isActive', true)->orderBy('name')->get(['id', 'name', 'sku']),
        ]);
    }

    public function storePurchaseOrder(Request $request)
    {
        abort_unless($this->managesInventory(), 403);
        $items = collect($request->input('items', []))
            ->filter(fn ($row) => trim((string) ($row['productId'] ?? '')) !== '')
            ->values()
            ->all();
        $request->merge(['items' => $items]);
        $data = $request->validate([
            'supplierId' => ['required', 'string'],
            'urgency' => ['required', 'in:LOW,MEDIUM,HIGH,CRITICAL,OUT_OF_STOCK'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.productId' => ['required', 'string'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unitCost' => ['required', 'numeric', 'min:0'],
            'form' => ['nullable', 'string'],
        ], [
            'items.required' => 'Add at least one product.',
            'items.min' => 'Add at least one product.',
        ]);
        $tenantId = $this->tenantId();
        $supplier = Supplier::query()->where('tenantId', $tenantId)->findOrFail($data['supplierId']);
        $productIds = collect($data['items'])->pluck('productId')->unique();
        $known = Product::query()->where('tenantId', $tenantId)->where('isActive', true)->whereIn('id', $productIds)->pluck('id');
        if ($known->count() !== $productIds->count()) {
            throw ValidationException::withMessages(['items' => 'Choose products from this shop.']);
        }

        $actor = $this->user();
        $branchId = BranchAccess::multi($tenantId) ? ($this->branchId() ?? $this->pickedBranch($request)) : null;
        $po = DB::transaction(function () use ($data, $tenantId, $supplier, $request, $actor, $branchId) {
            $lines = collect($data['items'])->map(function ($row) {
                $qty = (int) $row['quantity'];
                $cost = round((float) $row['unitCost'], 2);

                return [
                    'productId' => $row['productId'],
                    'quantityOrdered' => $qty,
                    'unitCost' => $cost,
                    'lineTotal' => round($cost * $qty, 2),
                ];
            });
            $po = PurchaseOrder::query()->create([
                'tenantId' => $tenantId,
                'supplierId' => $supplier->id,
                'branchId' => $branchId,
                'urgency' => $data['urgency'],
                'totalCost' => round($lines->sum('lineTotal'), 2),
                'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
                'status' => 'DRAFT',
            ]);
            foreach ($lines as $line) {
                PurchaseOrderItem::query()->create($line + [
                    'purchaseOrderId' => $po->id,
                    'quantityReceived' => 0,
                    'createdAt' => now(),
                ]);
            }
            Approval::log($request, $tenantId, $actor->id, $actor->id, 'PO_CREATED', [
                'poId' => $po->id,
                'supplierId' => $supplier->id,
                'totalCost' => (float) $po->totalCost,
            ]);

            return $po;
        });

        return redirect()->route('inventory.orders.show', $po)->with('status', 'Purchase order drafted.');
    }

    public function showPurchaseOrder(PurchaseOrder $purchaseOrder)
    {
        $this->guardPurchaseOrder($purchaseOrder);
        $items = PurchaseOrderItem::query()->where('purchaseOrderId', $purchaseOrder->id)->orderBy('createdAt')->get();
        $supplier = Supplier::query()->whereKey($purchaseOrder->supplierId)->first();
        $catalogue = $purchaseOrder->status === 'DRAFT'
            ? Product::query()
                ->where('tenantId', $purchaseOrder->tenantId)
                ->where(fn ($query) => $query->where('isActive', true)->orWhereIn('id', $items->pluck('productId')))
                ->orderBy('name')
                ->get(['id', 'name', 'sku', 'currentStock', 'minThreshold', 'reorderQty', 'costPrice', 'supplierId'])
            : Product::query()->whereIn('id', $items->pluck('productId'))->get(['id', 'name', 'sku', 'currentStock', 'minThreshold', 'reorderQty', 'costPrice', 'supplierId']);

        return view('merchant.purchase-order', [
            'order' => $purchaseOrder,
            'items' => $items,
            'names' => $catalogue->pluck('name', 'id'),
            'catalogue' => $catalogue->keyBy('id'),
            'supplier' => $supplier,
            'canEmail' => SupplierMessenger::channels($supplier) !== [],
            'ref' => strtoupper(substr($purchaseOrder->id, -8)),
            'branches' => $this->branchLimited() ? [] : $this->branchChoices($purchaseOrder->tenantId),
            'defaultBranch' => $this->branchStock()->resolveBranch($purchaseOrder->tenantId, $purchaseOrder->branchId ?: $this->user()->branchId),
            'branchName' => $purchaseOrder->branchId ? Branch::query()->whereKey($purchaseOrder->branchId)->value('name') : null,
        ]);
    }

    public function sendPurchaseOrder(Request $request, PurchaseOrder $purchaseOrder)
    {
        $this->guardPurchaseOrder($purchaseOrder);

        return $this->deliverPurchaseOrder($request, $purchaseOrder, $request->boolean('manual'));
    }

    private function deliverPurchaseOrder(Request $request, PurchaseOrder $purchaseOrder, bool $manual)
    {
        if ($purchaseOrder->status !== 'DRAFT') {
            return back()->withErrors(['po' => 'Only a draft can be sent.']);
        }
        if (! PurchaseOrderItem::query()->where('purchaseOrderId', $purchaseOrder->id)->exists()) {
            return back()->withErrors(['po' => 'Add at least one product before sending.']);
        }

        $supplier = Supplier::query()->where('tenantId', $purchaseOrder->tenantId)->whereKey($purchaseOrder->supplierId)->first();
        $channel = null;
        if (! $manual) {
            if (SupplierMessenger::channels($supplier) === []) {
                return back()->withErrors(['po' => 'Add an email or WhatsApp number for this supplier to send the order, or mark it as sent.']);
            }
            $tenant = Tenant::query()->findOrFail($purchaseOrder->tenantId);
            $channel = app(SupplierMessenger::class)->sendPurchaseOrder($purchaseOrder, $supplier, $tenant);
            if (! $channel) {
                return back()->withErrors(['po' => 'We could not reach '.$supplier->name.' by email or WhatsApp. Try again, or mark it as sent if you shared it another way.']);
            }
        }

        $purchaseOrder->forceFill(['status' => 'SENT', 'sentAt' => now()])->save();
        $actor = $this->user();
        Approval::log($request, $purchaseOrder->tenantId, $actor->id, $actor->id, 'PO_SENT', [
            'poId' => $purchaseOrder->id,
            'status' => 'SENT',
            'channel' => $channel ?? 'manual',
        ]);

        $status = match ($channel) {
            'email' => 'Purchase order emailed to '.$supplier->contactEmail.'.',
            'whatsapp' => 'Purchase order sent on WhatsApp to '.$supplier->name.'.',
            'email+whatsapp', 'whatsapp+email' => 'Purchase order emailed and sent on WhatsApp to '.$supplier->name.'.',
            default => 'Purchase order marked as sent.',
        };
        if ($channel === 'email' && in_array('whatsapp', SupplierMessenger::channels($supplier), true)) {
            $status .= ' It did not go out on WhatsApp.';
        }

        return back()->with('status', $status);
    }

    public function updatePurchaseOrder(Request $request, PurchaseOrder $purchaseOrder)
    {
        $this->guardPurchaseOrder($purchaseOrder);
        if ($purchaseOrder->status !== 'DRAFT') {
            return back()->withErrors(['po' => 'Only a draft can be edited.']);
        }
        $items = collect($request->input('items', []))
            ->filter(fn ($row) => trim((string) ($row['productId'] ?? '')) !== '')
            ->values()
            ->all();
        $request->merge(['items' => $items]);
        $data = $request->validate([
            'urgency' => ['required', 'in:LOW,MEDIUM,HIGH,CRITICAL,OUT_OF_STOCK'],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.productId' => ['required', 'string', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unitCost' => ['required', 'numeric', 'min:0'],
            'form' => ['nullable', 'string'],
            'then' => ['nullable', 'in:save,send,mark'],
        ], [
            'items.required' => 'Keep at least one product on the order.',
            'items.min' => 'Keep at least one product on the order.',
            'items.*.productId.distinct' => 'Each product can only appear once.',
        ]);
        $tenantId = $purchaseOrder->tenantId;
        $productIds = collect($data['items'])->pluck('productId')->unique();
        $known = Product::query()->where('tenantId', $tenantId)->whereIn('id', $productIds)->pluck('id');
        if ($known->count() !== $productIds->count()) {
            throw ValidationException::withMessages(['items' => 'Choose products from this shop.']);
        }

        $actor = $this->user();
        DB::transaction(function () use ($data, $purchaseOrder, $request, $actor) {
            PurchaseOrderItem::query()->where('purchaseOrderId', $purchaseOrder->id)->delete();
            $total = 0.0;
            foreach ($data['items'] as $row) {
                $quantity = (int) $row['quantity'];
                $cost = round((float) $row['unitCost'], 2);
                $lineTotal = round($cost * $quantity, 2);
                $total += $lineTotal;
                PurchaseOrderItem::query()->create([
                    'purchaseOrderId' => $purchaseOrder->id,
                    'productId' => $row['productId'],
                    'quantityOrdered' => $quantity,
                    'quantityReceived' => 0,
                    'unitCost' => $cost,
                    'lineTotal' => $lineTotal,
                    'createdAt' => now(),
                ]);
            }
            $purchaseOrder->forceFill([
                'urgency' => $data['urgency'],
                'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
                'totalCost' => round($total, 2),
            ])->save();
            Approval::log($request, $purchaseOrder->tenantId, $actor->id, $actor->id, 'PO_CREATED', [
                'poId' => $purchaseOrder->id,
                'status' => 'EDITED',
                'totalCost' => round($total, 2),
            ]);
        });

        return match ($data['then'] ?? 'save') {
            'send' => $this->deliverPurchaseOrder($request, $purchaseOrder->fresh(), false),
            'mark' => $this->deliverPurchaseOrder($request, $purchaseOrder->fresh(), true),
            default => back()->with('status', 'Draft saved.'),
        };
    }

    public function toggleSupplierRestock(Request $request, Supplier $supplier)
    {
        abort_unless($this->managesSuppliers(), 403);
        abort_unless($supplier->tenantId === $this->tenantId(), 404);
        $on = $request->boolean('restockDrafts');
        $supplier->forceFill(['restockDrafts' => $on])->save();

        return back()->with('status', $on
            ? 'Restock drafts are on for '.$supplier->name.'.'
            : 'Restock drafts are off for '.$supplier->name.'.');
    }

    public function cancelPurchaseOrder(Request $request, PurchaseOrder $purchaseOrder)
    {
        $this->guardPurchaseOrder($purchaseOrder);
        if (! in_array($purchaseOrder->status, ['DRAFT', 'SENT'], true)) {
            return back()->withErrors(['po' => 'That purchase order can no longer be cancelled.']);
        }
        $purchaseOrder->forceFill(['status' => 'CANCELLED'])->save();
        $actor = $this->user();
        Approval::log($request, $purchaseOrder->tenantId, $actor->id, $actor->id, 'PO_CREATED', [
            'poId' => $purchaseOrder->id,
            'status' => 'CANCELLED',
        ]);

        return back()->with('status', 'Purchase order cancelled.');
    }

    public function receivePurchaseOrder(Request $request, PurchaseOrder $purchaseOrder)
    {
        $this->guardPurchaseOrder($purchaseOrder);
        if ($purchaseOrder->status !== 'SENT') {
            return back()->withErrors(['po' => 'Only a sent purchase order can be received.']);
        }
        $items = PurchaseOrderItem::query()->where('purchaseOrderId', $purchaseOrder->id)->get();
        $received = $request->input('received', []);
        foreach ($items as $item) {
            $qty = $received[$item->id] ?? 0;
            if (! is_numeric($qty) || (int) $qty < 0 || (int) $qty > (int) $item->quantityOrdered - (int) $item->quantityReceived) {
                throw ValidationException::withMessages([
                    'received.'.$item->id => 'Receive no more than what is still outstanding.',
                ]);
            }
        }

        $actor = $this->user();
        $branchId = $this->branchStock()->resolveBranch($purchaseOrder->tenantId, $this->pickedBranch($request));
        DB::transaction(function () use ($purchaseOrder, $items, $received, $request, $actor, $branchId) {
            foreach ($items as $item) {
                $qty = (int) ($received[$item->id] ?? 0);
                if ($qty < 1) {
                    continue;
                }
                $product = Product::query()->whereKey($item->productId)->lockForUpdate()->first();
                if (! $product) {
                    continue;
                }
                $item->forceFill(['quantityReceived' => (int) $item->quantityReceived + $qty])->save();
                $this->branchStock()->add($product, $qty, $branchId, 'PURCHASE_RECEIVED', [
                    'reference' => $purchaseOrder->id,
                    'notes' => 'PO received: '.$purchaseOrder->id,
                ]);
            }
            $purchaseOrder->forceFill(['status' => 'RECEIVED', 'receivedAt' => now()])->save();
            Approval::log($request, $purchaseOrder->tenantId, $actor->id, $actor->id, 'PO_RECEIVED', [
                'poId' => $purchaseOrder->id,
                'branchId' => $branchId,
            ]);
        });

        return back()->with('status', 'Stock received.');
    }

    public function showSupplier(Supplier $supplier)
    {
        abort_unless($this->managesSuppliers(), 403);
        abort_unless($supplier->tenantId === $this->tenantId() && $supplier->isActive, 404);

        $products = Product::query()
            ->where('tenantId', $supplier->tenantId)
            ->where('supplierId', $supplier->id)
            ->where('isActive', true)
            ->orderByRaw('"currentStock" - "minThreshold"')
            ->get(['id', 'name', 'sku', 'currentStock', 'minThreshold', 'reorderQty']);

        return view('merchant.supplier', [
            'supplier' => $supplier,
            'products' => $products,
            'shopRestock' => (bool) Tenant::query()->whereKey($supplier->tenantId)->value('restockDrafts'),
            'openDraft' => PurchaseOrder::query()
                ->where('tenantId', $supplier->tenantId)
                ->where('supplierId', $supplier->id)
                ->where('status', 'DRAFT')
                ->where('isAutomatic', true)
                ->when($this->branchId(), fn ($query, $branchId) => $query->where('branchId', $branchId))
                ->latest('createdAt')
                ->first(),
        ]);
    }

    public function updateSupplier(Request $request, Supplier $supplier)
    {
        abort_unless($this->managesSuppliers(), 403);
        abort_unless($supplier->tenantId === $this->tenantId(), 404);
        $supplier->update($this->supplierData($request));

        return back()->with('status', 'Supplier updated.');
    }

    public function destroySupplier(Supplier $supplier)
    {
        abort_unless($this->managesSuppliers(), 403);
        abort_unless($supplier->tenantId === $this->tenantId(), 404);
        $supplier->forceFill(['isActive' => false])->save();

        return redirect()->route('suppliers')->with('status', $supplier->name.' was deactivated.');
    }

    public function promotions(Request $request)
    {
        abort_unless($this->managesPromotions(), 403);

        $tenantId = $this->tenantId();
        $q = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', '');
        $perPage = 20;
        $query = Promotion::query()->with('products:id,name')->where('tenantId', $tenantId);
        if ($status === 'active') {
            $query->where('isActive', true);
        } elseif ($status === 'inactive') {
            $query->where('isActive', false);
        } else {
            $status = '';
        }
        if ($q !== '') {
            $query->where(function ($inner) use ($q) {
                $inner->where('name', 'ilike', '%'.$q.'%')
                    ->orWhereHas('products', fn ($products) => $products->where('name', 'ilike', '%'.$q.'%'));
            });
        }

        $total = (clone $query)->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, (int) $request->query('page', 1)));
        $promotions = $query->latest('createdAt')->forPage($page, $perPage)->get();

        return view('merchant.promotions', [
            'promotions' => $promotions,
            'canEdit' => $this->editsPromotions(),
            'catalog' => Product::query()->where('tenantId', $tenantId)->where('isActive', true)->orderBy('name')->get(['id', 'name', 'sku']),
            'q' => $q,
            'status' => $status,
            'page' => $page,
            'pages' => $pages,
            'filtered' => $q !== '' || $status !== '',
        ]);
    }

    public function storePromotion(Request $request)
    {
        abort_unless($this->editsPromotions(), 403);
        $data = $this->promotionData($request);
        $productIds = $data['productIds'];
        unset($data['productIds']);
        $promo = DB::transaction(function () use ($data, $productIds): Promotion {
            $promo = Promotion::query()->create($data + [
                'tenantId' => $this->tenantId(),
                'isActive' => true,
                'createdBy' => $this->user()->id,
            ]);
            $promo->products()->sync($productIds);

            return $promo;
        });
        $actor = $this->user();
        Approval::log($request, $promo->tenantId, $actor->id, $actor->id, 'PROMO_CREATED', [
            'promoId' => $promo->id,
            'name' => $promo->name,
            'productIds' => $productIds,
        ]);

        return redirect()->route('promotions')->with('status', match ($promo->status()) {
            'Active' => 'Promotion saved. The new prices are live.',
            'Scheduled' => 'Promotion saved. It starts on '.$promo->startDatetime->timezone('Africa/Lagos')->format('d M Y').'.',
            default => 'Promotion saved, but its dates have already passed.',
        });
    }

    public function updatePromotion(Request $request, Promotion $promotion)
    {
        $this->guardPromotion($promotion);
        $data = $this->promotionData($request);
        $productIds = $data['productIds'];
        unset($data['productIds']);
        DB::transaction(function () use ($promotion, $data, $productIds): void {
            $promotion->update($data);
            $promotion->products()->sync($productIds);
        });

        return back()->with('status', 'Promotion updated.');
    }

    public function togglePromotion(Request $request, Promotion $promotion)
    {
        $this->guardPromotion($promotion);
        $active = ! $promotion->isActive;
        $promotion->forceFill(['isActive' => $active])->save();
        if (! $active) {
            $actor = $this->user();
            Approval::log($request, $promotion->tenantId, $actor->id, $actor->id, 'PROMO_EXPIRED', [
                'promoId' => $promotion->id,
            ]);
        }

        return back()->with('status', $active ? 'Promotion activated.' : 'Promotion turned off.');
    }

    public function destroyPromotion(Request $request, Promotion $promotion)
    {
        $this->guardPromotion($promotion);
        $this->clearPromotionProducts($promotion);
        $actor = $this->user();
        Approval::log($request, $promotion->tenantId, $actor->id, $actor->id, 'PROMO_EXPIRED', [
            'promoId' => $promotion->id,
            'deleted' => true,
        ]);
        $name = $promotion->name;
        $promotion->delete();

        return redirect()->route('promotions')->with('status', $name.' was deleted.');
    }

    private function validatedProduct(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'sku' => ['required', 'string', 'max:120'],
            'barcode' => ['nullable', 'string', 'max:120'],
            'category' => ['nullable', 'string', 'max:120'],
            'subCategory' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string'],
            'categoryNew' => ['nullable', 'string', 'max:120'],
            'price' => ['required', 'numeric', 'min:0'],
            'weightKg' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'originalPrice' => ['nullable', 'numeric', 'min:0'],
            'costPrice' => ['nullable', 'numeric', 'min:0'],
            'wholesalePrice' => ['nullable', 'numeric', 'min:0'],
            'vatRateOverride' => ['nullable', 'numeric', 'min:0'],
            'currentStock' => ['nullable', 'integer', 'min:0'],
            'branchStock' => ['nullable', 'array'],
            'branchStock.*' => ['nullable', 'integer', 'min:0'],
            'minThreshold' => ['nullable', 'integer', 'min:0'],
            'reorderQty' => ['nullable', 'integer', 'min:0'],
            'leadTimeDays' => ['nullable', 'integer', 'min:0'],
            'availabilityMode' => ['required', 'in:BOTH,POS_ONLY,ONLINE_ONLY,DISABLED'],
            'supplierId' => ['nullable', 'string'],
            'expiresAt' => ['nullable', 'date'],
        ]);
        $data['supplierId'] = ($data['supplierId'] ?? '') !== '' ? $data['supplierId'] : null;
        $data['barcode'] = ($data['barcode'] ?? '') !== '' ? $data['barcode'] : null;
        $data['expiresAt'] = ($data['expiresAt'] ?? '') !== '' ? $data['expiresAt'] : null;
        $category = trim((string) ($data['category'] ?? ''));
        if ($category === '__new__') {
            $category = trim((string) ($data['categoryNew'] ?? ''));
            if ($category === '') {
                throw ValidationException::withMessages(['categoryNew' => 'Enter a category name.']);
            }
        }
        unset($data['categoryNew']);
        $data['category'] = $category !== '' ? $category : 'General';
        $data['costPrice'] = $data['costPrice'] ?? 0;
        $data['wholesalePrice'] = ($data['wholesalePrice'] ?? '') !== '' ? $data['wholesalePrice'] : null;
        $data['originalPrice'] = ($data['originalPrice'] ?? '') !== '' ? $data['originalPrice'] : $data['price'];
        $data['vatRateOverride'] = ($data['vatRateOverride'] ?? '') !== '' ? $data['vatRateOverride'] : null;
        $data['weightKg'] = ($data['weightKg'] ?? '') !== '' ? $data['weightKg'] : null;

        return $data;
    }

    private function importStatus(int $saved, int $skipped, string $verb): string
    {
        if ($saved === 0) {
            return 'No products were '.$verb.'.';
        }

        $line = $saved.' '.($saved === 1 ? 'product' : 'products').' '.$verb.'.';

        return $skipped > 0 ? $line.' '.$skipped.' rows were skipped.' : $line;
    }

    private function amount(mixed $value): float
    {
        return (float) preg_replace('/[^0-9.]/', '', (string) $value);
    }

    private function saveMany(array $rows): array
    {
        $saved = 0;
        $skipped = 0;
        foreach ($rows as $row) {
            try {
                $this->saveNewProduct($row);
                $saved++;
            } catch (ValidationException $exception) {
                $skipped++;
                $message = (string) collect($exception->errors())->flatten()->first();
                if (str_contains($message, 'product limit')) {
                    break;
                }
            }
        }

        return [$saved, $skipped];
    }

    private function saveNewProduct(array $data): Product
    {
        $tenantId = $this->tenantId();
        [$used, $limit] = $this->productAllowance();
        if ($used >= $limit) {
            throw ValidationException::withMessages(['name' => 'This shop has reached its '.$limit.' product limit.']);
        }

        $sku = trim((string) ($data['sku'] ?? ''));
        if ($sku === '') {
            $sku = $this->skuFromName((string) $data['name']);
        }
        $this->guardSku($tenantId, $sku);
        $barcode = ($data['barcode'] ?? null) ?: null;
        $this->guardBarcode($tenantId, $barcode);
        $openings = $this->openingStock($tenantId, $data);

        return DB::transaction(function () use ($data, $tenantId, $sku, $barcode, $openings) {
            $product = Product::query()->create([
                'tenantId' => $tenantId,
                'name' => $data['name'],
                'sku' => $sku,
                'barcode' => $barcode,
                'category' => $data['category'] ?? 'General',
                'subCategory' => $data['subCategory'] ?? null,
                'description' => $data['description'] ?? null,
                'imageUrl' => $data['imageUrl'] ?? null,
                'price' => $data['price'] ?? 0,
                'originalPrice' => $data['originalPrice'] ?? ($data['price'] ?? 0),
                'costPrice' => $data['costPrice'] ?? 0,
                'wholesalePrice' => $data['wholesalePrice'] ?? null,
                'vatRateOverride' => $data['vatRateOverride'] ?? null,
                'currentStock' => 0,
                'minThreshold' => $data['minThreshold'] ?? 5,
                'reorderQty' => $data['reorderQty'] ?? 0,
                'leadTimeDays' => $data['leadTimeDays'] ?? 0,
                'availabilityMode' => $data['availabilityMode'] ?? 'BOTH',
                'supplierId' => ($data['supplierId'] ?? null) ?: null,
                'expiresAt' => ($data['expiresAt'] ?? null) ?: null,
                'isActive' => true,
            ]);

            foreach ($openings as $branchId => $qty) {
                $this->branchStock()->add($product, $qty, $branchId ?: null, 'ADJUSTMENT_IN', ['notes' => 'Initial stock']);
            }

            Approval::log(request(), $tenantId, $this->user()->id, $this->user()->id, 'PRODUCT_CREATED', [
                'productId' => $product->id,
                'sku' => $sku,
                'name' => $product->name,
            ]);

            return $product;
        });
    }

    private function branchStock(): BranchInventory
    {
        return app(BranchInventory::class);
    }

    /**
     * Active branches as id => name, empty when the shop has a single branch so branch pickers stay hidden.
     *
     * @return array<string, string>
     */
    private function branchChoices(string $tenantId): array
    {
        $viewing = $this->branchId();
        $branches = $this->branchStock()->branches($tenantId)->sortByDesc(fn ($branch): bool => $branch->id === $viewing);

        return $branches->count() > 1
            ? $branches->mapWithKeys(fn ($branch) => [$branch->id => $branch->name.($branch->isMain ? ' (main)' : '')])->all()
            : [];
    }

    /**
     * Opening stock per branch from either a branchStock map (single product form) or a total plus a branchId.
     *
     * @return array<string, int> branchId => quantity
     */
    private function openingStock(string $tenantId, array $data): array
    {
        $branchIds = $this->branchStock()->branches($tenantId)->pluck('id')->all();

        if (is_array($data['branchStock'] ?? null)) {
            $openings = [];
            foreach ($data['branchStock'] as $branchId => $qty) {
                if (in_array($branchId, $branchIds, true) && (int) $qty > 0) {
                    $openings[$branchId] = (int) $qty;
                }
            }

            return $openings;
        }

        $qty = (int) ($data['currentStock'] ?? 0);
        if ($qty <= 0) {
            return [];
        }
        $branchId = in_array($data['branchId'] ?? null, $branchIds, true) ? $data['branchId'] : $this->branchStock()->mainBranchId($tenantId);

        return [(string) $branchId => $qty];
    }

    /**
     * The branch picked on the form, else the one being viewed, or null for the main branch. Staff always get their own.
     */
    private function pickedBranch(Request $request): ?string
    {
        if ($this->branchLimited()) {
            return $this->branchId();
        }
        $branchId = (string) $request->input('branchId', '');

        return $branchId !== '' && Branch::query()->where('tenantId', $this->tenantId())->whereKey($branchId)->exists() ? $branchId : $this->branchId();
    }

    private function productAllowance(): array
    {
        $tenantId = $this->tenantId();
        $used = Product::query()->where('tenantId', $tenantId)->count();
        $subscription = Subscription::query()->where('tenantId', $tenantId)->first();
        $planId = $subscription?->hasPlanAccess() ? $subscription->planId : null;
        $limit = (int) ($planId ? (Plan::query()->whereKey($planId)->value('maxProducts') ?? 500) : 500);

        return [$used, max(1, $limit)];
    }

    private function customerData(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email'],
            'whatsapp' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string'],
        ]);
        foreach (['phone', 'email', 'whatsapp', 'address', 'notes'] as $field) {
            $data[$field] = trim((string) ($data[$field] ?? '')) ?: null;
        }

        return $data;
    }

    private function guardCustomerPhone(string $tenantId, ?string $phone, ?string $ignoreId = null): void
    {
        if (! $phone) {
            return;
        }
        $query = Customer::query()->where('tenantId', $tenantId)->where('phone', $phone);
        if ($ignoreId) {
            $query->where('id', '!=', $ignoreId);
        }
        if ($query->exists()) {
            throw ValidationException::withMessages([
                'phone' => 'A customer with this phone number already exists.',
            ]);
        }
    }

    private function managesCustomers(): bool
    {
        $user = $this->user()->loadMissing('role');
        if ($user->isSuperAdmin || $user->role?->name === 'Owner') {
            return true;
        }

        return ! empty(Permissions::normalize($user->role?->permissions ?? [])['canManageCustomers']);
    }

    /** The product list is shared by every branch, so in a shop with several only the owner changes it. */
    private function editsCatalogue(): bool
    {
        return $this->managesProducts() && ! $this->branchLimited();
    }

    private function managesProducts(): bool
    {
        $user = $this->user()->loadMissing('role');
        if ($user->isSuperAdmin || $user->role?->name === 'Owner') {
            return true;
        }

        return ! empty(Permissions::normalize($user->role?->permissions ?? [])['canManageProducts']);
    }

    private function seesCosts(): bool
    {
        $user = $this->user()->loadMissing('role');
        if ($user->isSuperAdmin || $user->role?->name === 'Owner') {
            return true;
        }

        return ! empty(Permissions::normalize($user->role?->permissions ?? [])['canManageFinancials']);
    }

    private function skuFromName(string $name, ?string $ignoreId = null): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $sku = count($parts) <= 1
            ? strtoupper(substr((string) preg_replace('/[^A-Za-z0-9]/', '', $parts[0] ?? 'ITEM'), 0, 8))
            : collect($parts)->map(fn ($part) => strtoupper(substr((string) preg_replace('/[^A-Za-z0-9]/', '', $part), 0, 3)))->filter()->implode('-');
        $base = $sku !== '' ? $sku : 'ITEM';
        $candidate = $base;
        $suffix = 1;
        while ($this->skuTaken($candidate, $ignoreId)) {
            $candidate = $base.'-'.$suffix;
            $suffix++;
        }

        return $candidate;
    }

    private function skuTaken(string $sku, ?string $ignoreId): bool
    {
        $query = Product::query()->where('tenantId', $this->tenantId())->where('sku', $sku);
        if ($ignoreId) {
            $query->where('id', '!=', $ignoreId);
        }

        return $query->exists();
    }

    private function storedImage(Request $request): ?string
    {
        if (! $request->hasFile('image')) {
            return null;
        }
        $request->validate([
            'image' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:500'],
        ], [
            'image.mimes' => 'The photo must be a JPG, PNG, or WebP under 500KB.',
            'image.max' => 'The photo must be a JPG, PNG, or WebP under 500KB.',
        ]);

        return $this->publicUrl($request->file('image')->store('products/'.$this->tenantId(), 'public'));
    }

    private function publicUrl(string $path): string
    {
        $disk = Storage::disk('public');
        if (! $disk instanceof FilesystemAdapter) {
            throw new \RuntimeException('Public disk is not available.');
        }

        return $disk->url($path);
    }

    private function guardSku(string $tenantId, string $sku, ?string $ignoreId = null): void
    {
        $query = Product::query()->where('tenantId', $tenantId)->where('sku', $sku);
        if ($ignoreId) {
            $query->where('id', '!=', $ignoreId);
        }
        if ($query->exists()) {
            throw ValidationException::withMessages(['sku' => 'That SKU is already in use.']);
        }
    }

    private function guardBarcode(string $tenantId, ?string $barcode, ?string $ignoreProductId = null): void
    {
        if (! $barcode) {
            return;
        }
        $products = Product::query()->where('tenantId', $tenantId)->where('barcode', $barcode);
        if ($ignoreProductId) {
            $products->where('id', '!=', $ignoreProductId);
        }
        $variants = ProductVariant::query()->where('tenantId', $tenantId)->where('barcode', $barcode);
        if ($products->exists() || $variants->exists()) {
            throw ValidationException::withMessages(['barcode' => 'That barcode is already in use.']);
        }
    }

    private function salesWindow(Request $request): array
    {
        $period = (string) $request->query('period', 'today');
        $from = $request->query('from');
        $to = $request->query('to');

        [$start, $end, $label] = match ($period) {
            'yesterday' => [now()->subDay()->startOfDay(), now()->subDay()->endOfDay(), 'Yesterday'],
            '7' => [now()->subDays(6)->startOfDay(), now()->endOfDay(), 'Last 7 days'],
            '30' => [now()->subDays(29)->startOfDay(), now()->endOfDay(), 'Last 30 days'],
            'custom' => [
                $from ? Carbon::parse($from)->startOfDay() : now()->startOfDay(),
                ($to ?: $from) ? Carbon::parse($to ?: $from)->endOfDay() : now()->endOfDay(),
                'Custom',
            ],
            default => [now()->startOfDay(), now()->endOfDay(), 'Today'],
        };

        if ($end->lt($start)) {
            [$start, $end] = [$end->copy()->startOfDay(), $start->copy()->endOfDay()];
        }

        if ($period === 'custom') {
            $label = $start->isSameDay($end)
                ? $start->format('d M Y')
                : $start->format('d M').' – '.$end->format('d M Y');
        }

        return [$start, $end, $period === 'custom' ? 'custom' : ($period === 'yesterday' || $period === '7' || $period === '30' ? $period : 'today'), $label];
    }

    private function hourChart($sales)
    {
        $byHour = $sales->groupBy(fn ($order) => (int) $order->createdAt?->format('G'));
        $peak = max(1, (float) ($byHour->map(fn ($hour) => (float) $hour->sum('netAmount'))->max() ?? 0));

        return collect(range(8, 23))->map(function (int $hour) use ($byHour, $peak) {
            $amount = (float) ($byHour->get($hour)?->sum('netAmount') ?? 0);

            return [
                'label' => $hour < 12 ? $hour.'am' : ($hour === 12 ? '12pm' : ($hour - 12).'pm'),
                'value' => $this->short($amount, true),
                'height' => round(($amount / $peak) * 100, 1),
            ];
        });
    }

    private function topProducts($orderIds)
    {
        if ($orderIds->isEmpty()) {
            return collect();
        }

        $names = Product::query()->where('tenantId', $this->tenantId())->pluck('name', 'id');

        return OrderItem::query()
            ->whereIn('orderId', $orderIds)
            ->get()
            ->groupBy('productId')
            ->map(fn ($items, $productId) => [
                'name' => $names[$productId] ?? 'Product',
                'qty' => (int) $items->sum('quantity'),
                'total' => (float) $items->sum('lineTotal'),
            ])
            ->sortByDesc('qty')
            ->take(5)
            ->values();
    }

    private function finishPending(Order $order, SaleRecorder $sales, string $gatewayRef): void
    {
        $sales->completePending($order, $gatewayRef);
    }

    private function requiresPaymentVerification(Order $order): bool
    {
        return $order->paymentVerificationRequired || ($order->channel === 'POS'
            && (bool) Tenant::query()->whereKey($order->tenantId)->value('requireVerifiedPayments'));
    }

    private function applyOrderStock(Order $order, string $next): void
    {
        $paid = Transaction::query()->where('orderId', $order->id)->where('status', 'SUCCESS')->exists();
        foreach (OrderItem::query()->where('orderId', $order->id)->get() as $item) {
            $product = Product::query()->where('tenantId', $order->tenantId)->lockForUpdate()->find($item->productId);
            if (! $product) {
                continue;
            }
            $qty = (int) $item->quantity;
            $before = (int) $product->currentStock;
            $reserved = (int) $product->reservedQty;

            if ($order->status === 'PENDING' && $next === 'RESERVED') {
                if (! $paid) {
                    $this->branchStock()->take($product, min($qty, max(0, $before)), $order->branchId, null);
                }

                continue;
            }

            if ($order->status === 'RESERVED' && $next === 'COMPLETED') {
                $product->forceFill(['reservedQty' => max(0, $reserved - $qty)])->save();
                $this->stockMove($product, $order, 'SALE', -$qty, $before + $qty, $before);

                continue;
            }

            if ($order->status === 'PENDING' && $next === 'CANCELLED') {
                $product->forceFill(['reservedQty' => max(0, $reserved - $qty)])->save();

                continue;
            }

            if ($order->status === 'RESERVED' && $next === 'CANCELLED') {
                $product->forceFill(['reservedQty' => max(0, $reserved - $qty)])->save();
                $this->branchStock()->add($product, $qty, $order->branchId, 'RETURN', ['reference' => $order->id]);

                continue;
            }

            if ($order->status === 'COMPLETED' && $next === 'RETURNED') {
                $this->branchStock()->add($product, $qty, $order->branchId, 'RETURN', ['reference' => $order->id]);
            }
        }
    }

    private function stockMove(Product $product, Order $order, string $type, int $quantity, int $before, int $after): void
    {
        StockMovement::query()->create([
            'productId' => $product->id,
            'tenantId' => $order->tenantId,
            'branchId' => $order->branchId ?: $this->branchStock()->mainBranchId($order->tenantId),
            'type' => $type,
            'quantity' => $quantity,
            'beforeQty' => $before,
            'afterQty' => $after,
            'reference' => $order->id,
            'createdAt' => now(),
        ]);
    }

    /** @return list<string> */
    private function orderTransitions(string $status): array
    {
        return match ($status) {
            'PENDING' => ['RESERVED', 'COMPLETED', 'CANCELLED'],
            'RESERVED' => ['COMPLETED', 'CANCELLED'],
            'COMPLETED' => ['RETURNED'],
            default => [],
        };
    }

    private function orderNotice(Request $request, Order $order, string $action, string $title, string $message, array $details): void
    {
        $actor = $this->user();
        Approval::log($request, $order->tenantId, $actor->id, $actor->id, $action, ['orderId' => $order->id] + $details);
        Notification::query()->create([
            'tenantId' => $order->tenantId,
            'type' => 'AUDIT_ALERT',
            'title' => $title,
            'message' => $message,
            'entityId' => $order->id,
            'createdAt' => now(),
        ]);
    }

    private function managesOrders(): bool
    {
        $user = $this->user()->loadMissing('role');
        if ($user->isSuperAdmin || $user->role?->name === 'Owner') {
            return true;
        }

        return ! empty(Permissions::normalize($user->role?->permissions ?? [])['canManageOrders']);
    }

    private function orderQuery()
    {
        $query = BranchAccess::orders(Order::query()->where('tenantId', $this->tenantId()), $this->tenantId(), $this->branchId());
        if ($this->cashierOnly()) {
            $query->where('cashierId', $this->user()->id);
        }

        return $query;
    }

    private function refundQuery()
    {
        $branchId = $this->branchId();

        return Refund::query()->where('tenantId', $this->tenantId())->when($branchId, fn ($query) => $query->whereIn('orderId',
            BranchAccess::orders(Order::query()->where('tenantId', $this->tenantId()), $this->tenantId(), $branchId)->select('id')));
    }

    private function holdQuery()
    {
        $branchId = $this->branchId();

        return Hold::query()->where('tenantId', $this->tenantId())->when($branchId, fn ($query) => $query->whereIn('orderId',
            BranchAccess::orders(Order::query()->where('tenantId', $this->tenantId()), $this->tenantId(), $branchId)->select('id')));
    }

    /** Why this branch cannot sell, or null when it can. */
    private function closedBranch(?string $branchId): ?string
    {
        if (! $branchId || ! BranchAccess::multi($this->tenantId()) || in_array($branchId, BranchAccess::selling($this->tenantId()), true)) {
            return null;
        }
        $branch = BranchAccess::all($this->tenantId())->firstWhere('id', $branchId);

        return $branch->isActive
            ? $branch->name.' cannot sell because the plan covers fewer branches. The owner can upgrade, or choose which branches stay open.'
            : $branch->name.' is closed, so it cannot sell.';
    }

    private function resumeHoldId(Request $request): ?string
    {
        $id = $request->input('resume_hold');
        if (! $id) {
            return null;
        }

        $hold = $this->holdQuery()->whereKey($id)->where('status', 'ACTIVE')->first();
        if (! $hold || ($this->cashierOnly() && $hold->cashierId !== $this->user()->id)) {
            return null;
        }

        return $hold->id;
    }

    private function guardHold(Hold $hold, bool $requireActive = true): void
    {
        abort_unless($hold->tenantId === $this->tenantId() && (! $requireActive || $hold->status === 'ACTIVE'), 404);
        abort_unless($this->holdQuery()->whereKey($hold->id)->exists(), 404);
        if ($this->cashierOnly()) {
            abort_unless($hold->cashierId === $this->user()->id, 404);
        }
    }

    private function guardOrder(Order $order): void
    {
        abort_unless($order->tenantId === $this->tenantId(), 404);
        abort_unless(BranchAccess::seesOrder($this->user(), $order), 404);
        if ($this->cashierOnly()) {
            abort_unless($order->cashierId === $this->user()->id, 404);
        }
    }

    private function managesRefunds(): bool
    {
        if ($this->cashierOnly()) {
            return false;
        }
        $user = $this->user()->loadMissing('role');
        if ($user->isSuperAdmin || $user->role?->name === 'Owner') {
            return true;
        }

        return ! empty(Permissions::normalize($user->role?->permissions ?? [])['canProcessRefunds']);
    }

    private function canRequestRefund(Order $order): bool
    {
        if ($order->tenantId !== $this->tenantId() || $order->status !== 'COMPLETED') {
            return false;
        }
        if ($this->cashierOnly()) {
            return $this->managesOrders() && $order->cashierId === $this->user()->id;
        }

        return $this->managesRefunds();
    }

    private function refundableOrders(): array
    {
        $tenantId = $this->tenantId();
        $taken = $this->refundsTaken($tenantId);
        $options = ['' => 'Choose a sale'];
        $caps = [];
        $sales = BranchAccess::orders(Order::query()->where('tenantId', $tenantId), $tenantId, $this->branchId())
            ->where('status', 'COMPLETED')
            ->latest('createdAt')
            ->get(['id', 'paymentRef', 'customerName', 'netAmount', 'totalAmount']);

        foreach ($sales as $sale) {
            $left = $this->refundableLeft($sale, (float) ($taken[$sale->id] ?? 0));
            if ($left < 0.01) {
                continue;
            }
            $ref = strtoupper(substr((string) ($sale->paymentRef ?: $sale->id), -8));
            $options[$sale->id] = $ref.' · '.($sale->customerName ?: 'Walk-in').' · ₦'.number_format($left, 2);
            $caps[$sale->id] = number_format($left, 2, '.', '');
        }

        return ['options' => $options, 'caps' => $caps];
    }

    private function guardRefundAmount(Order $order, float $amount): void
    {
        if ($order->status !== 'COMPLETED') {
            throw ValidationException::withMessages([
                'orderId' => 'Only a completed sale can be refunded.',
            ]);
        }
        $left = $this->refundableLeft($order, (float) ($this->refundsTaken($order->tenantId)[$order->id] ?? 0));
        if ($left < 0.01) {
            throw ValidationException::withMessages([
                'orderId' => 'This sale has already been fully refunded.',
            ]);
        }
        if (round($amount, 2) > $left + 0.001) {
            throw ValidationException::withMessages([
                'amount' => 'That is more than the ₦'.number_format($left, 2).' still refundable on this sale.',
            ]);
        }
    }

    private function refundableLeft(Order $order, float $taken): float
    {
        $net = round((float) ($order->netAmount ?? $order->totalAmount), 2);

        return round($net - $taken, 2);
    }

    private function refundsTaken(string $tenantId)
    {
        return Refund::query()
            ->where('tenantId', $tenantId)
            ->whereIn('status', ['PENDING', 'APPROVED', 'PROCESSED'])
            ->get(['orderId', 'amount'])
            ->groupBy('orderId')
            ->map(fn ($rows) => round($rows->sum(fn ($row) => (float) $row->amount), 2));
    }

    private function decideRefund(Request $request, Refund $refund, string $status, string $message)
    {
        abort_unless($this->managesRefunds() && Approval::canAuthorize($this->user()), 403);
        abort_unless($refund->tenantId === $this->tenantId(), 404);
        $this->guardOrder(Order::query()->findOrFail($refund->orderId));
        $expected = $status === 'PROCESSED' ? 'APPROVED' : 'PENDING';
        if ($refund->status !== $expected) {
            return back()->withErrors(['refund' => 'That refund can no longer be updated.']);
        }

        $actor = $this->user();
        $fill = ['status' => $status, 'approvedBy' => $actor->id];
        if ($status === 'PROCESSED') {
            $fill['processedAt'] = now();
        }
        $refund->forceFill($fill)->save();
        Approval::log($request, $this->tenantId(), $actor->id, $actor->id, 'REFUND_ISSUED', [
            'refundId' => $refund->id,
            'orderId' => $refund->orderId,
            'amount' => (float) $refund->amount,
            'reason' => $refund->reason,
            'status' => $status,
        ]);

        if ($status !== 'REJECTED') {
            $reminder = Delivery::query()->where('tenantId', $refund->tenantId)->where('orderId', $refund->orderId)->first()?->refundReminder();
            $message .= $reminder ? ' '.$reminder : '';
        }

        return back()->with('status', $message);
    }

    private function supplierData(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'contactEmail' => ['nullable', 'email', 'max:255'],
            'contactPhone' => ['nullable', 'string', 'max:50'],
            'contactWhatsapp' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string'],
            'bankName' => ['nullable', 'string', 'max:120'],
            'bankAccount' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string'],
            'form' => ['nullable', 'string'],
        ]);
        unset($data['form']);
        foreach (['contactEmail', 'contactPhone', 'contactWhatsapp', 'address', 'bankName', 'bankAccount', 'notes'] as $field) {
            $data[$field] = trim((string) ($data[$field] ?? '')) ?: null;
        }

        return $data;
    }

    private function promotionData(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'discountType' => ['required', 'in:PERCENTAGE,FIXED'],
            'discountValue' => ['required', 'numeric', 'gt:0'],
            'coverage' => ['required', 'in:ALL,PRODUCTS'],
            'productIds' => ['required_if:coverage,PRODUCTS', 'array'],
            'productIds.*' => ['string', 'distinct'],
            'startDate' => ['required', 'date_format:Y-m-d'],
            'endDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:startDate'],
            'form' => ['nullable', 'string'],
        ], [
            'productIds.required_if' => 'Choose at least one product, or set the promotion to cover every product.',
        ]);
        if ($data['discountType'] === 'PERCENTAGE' && (float) $data['discountValue'] > 100) {
            throw ValidationException::withMessages([
                'discountValue' => 'A percentage cannot be more than 100.',
            ]);
        }
        $everything = $data['coverage'] === 'ALL';
        $productIds = $everything ? [] : array_values($data['productIds']);
        if (Product::query()->where('tenantId', $this->tenantId())->whereKey($productIds)->count() !== count($productIds)) {
            throw ValidationException::withMessages([
                'productIds' => 'Choose products from this shop.',
            ]);
        }
        $start = Carbon::parse($data['startDate'], 'Africa/Lagos')->startOfDay()->utc();
        $end = Carbon::parse($data['endDate'], 'Africa/Lagos')->endOfDay()->utc();

        return [
            'name' => $data['name'],
            'discountType' => $data['discountType'],
            'discountValue' => $data['discountValue'],
            'productId' => null,
            'coversAllProducts' => $everything,
            'productIds' => $productIds,
            'startDatetime' => $start,
            'endDatetime' => $end,
        ];
    }

    /** Prices and promotions are shared by every branch, so in a shop with several only the owner changes them. */
    private function editsPromotions(): bool
    {
        return $this->managesPromotions() && ! $this->branchLimited();
    }

    private function managesPromotions(): bool
    {
        if ($this->cashierOnly()) {
            return false;
        }
        $user = $this->user()->loadMissing('role');
        if ($user->isSuperAdmin || $user->role?->name === 'Owner') {
            return true;
        }

        return ! empty(Permissions::normalize($user->role?->permissions ?? [])['canManagePromotions']);
    }

    private function guardPromotion(Promotion $promotion): void
    {
        abort_unless($this->editsPromotions(), 403);
        abort_unless($promotion->tenantId === $this->tenantId(), 404);
    }

    private function clearPromotionProducts(Promotion $promotion): void
    {
        Product::query()->where('tenantId', $promotion->tenantId)->where('activePromoId', $promotion->id)->update([
            'activePromoId' => null,
            'isDiscounted' => false,
        ]);
    }

    private function managesSuppliers(): bool
    {
        if ($this->cashierOnly()) {
            return false;
        }
        $user = $this->user()->loadMissing('role');
        if ($user->isSuperAdmin || $user->role?->name === 'Owner') {
            return true;
        }

        return ! empty(Permissions::normalize($user->role?->permissions ?? [])['canManageSuppliers']);
    }

    private function managesInventory(): bool
    {
        if ($this->cashierOnly()) {
            return false;
        }
        $user = $this->user()->loadMissing('role');
        if ($user->isSuperAdmin || $user->role?->name === 'Owner') {
            return true;
        }

        return ! empty(Permissions::normalize($user->role?->permissions ?? [])['canManageInventory']);
    }

    private function guardPurchaseOrder(PurchaseOrder $purchaseOrder): void
    {
        abort_unless($this->managesInventory(), 403);
        abort_unless($purchaseOrder->tenantId === $this->tenantId(), 404);
        abort_if($this->branchLimited() && $purchaseOrder->branchId !== $this->branchId(), 404);
    }

    /** @return array<int, array{reference: string, status: string, amount: string, url: string}> */
    private function awaitingPosPayments(): array
    {
        $orders = BranchAccess::orders(Order::query()->where('tenantId', $this->tenantId()), $this->tenantId(), $this->branchId())->where('cashierId', $this->user()->id)
            ->where('channel', 'POS')->where('paymentVerificationRequired', true)
            ->where('createdAt', '>=', now()->subHours(8))->latest('createdAt')->limit(12)->get();
        $transactions = Transaction::query()->whereIn('orderId', $orders->pluck('id'))->get()->keyBy('orderId');

        return $orders->map(fn (Order $order): array => [
            'reference' => $order->paymentRef,
            'status' => match (true) {
                (bool) ($transactions->get($order->id)?->metadata['needsReview'] ?? false) => 'PAYMENT NEEDS REVIEW',
                ! empty($transactions->get($order->id)?->metadata['collectedAt']) => 'COLLECTED',
                $order->status === 'COMPLETED' => 'PAID — AWAITING COLLECTION',
                ! empty($transactions->get($order->id)?->metadata['reservationExpiredAt']) => 'RESERVATION EXPIRED',
                default => $order->status,
            },
            'amount' => $this->money($order->netAmount),
            'url' => route('pos.payments.show', $order),
        ])->all();
    }

    private function cashierOnly(): bool
    {
        $user = $this->user()->loadMissing('role');
        $role = $user->isSuperAdmin ? 'SUPER_ADMIN' : ($user->role?->role ?? 'CASHIER');

        return $role === 'CASHIER';
    }
}
