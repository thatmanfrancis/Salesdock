<?php

namespace App\Support;

use App\Models\ActivityLog;
use App\Models\Notification;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Lets a SalesDock admin work inside a shop's own pages. The session remembers which shop is open,
 * and every change is recorded under the admin's own name.
 */
class OpenShop
{
    private const KEY = 'open_shop';

    public static function open(Request $request, User $admin, Tenant $shop): void
    {
        $request->session()->put(self::KEY, ['admin' => $admin->id, 'shop' => $shop->id, 'told' => false]);
        self::reset($request);
        self::record($shop, $admin, 'AUTH', 'SALESDOCK_OPENED_SHOP', 'opened this shop');
    }

    public static function close(Request $request): ?string
    {
        $shopId = $request->session()->pull(self::KEY)['shop'] ?? null;
        self::reset($request);

        return $shopId;
    }

    public static function shopId(Request $request, User $admin): ?string
    {
        $open = $request->session()->get(self::KEY);

        return $admin->isPlatformAdmin() && ($open['admin'] ?? null) === $admin->id ? $open['shop'] : null;
    }

    /**
     * The admin, seen for this request only as an owner of the shop. Saving it never writes the shop or role.
     */
    public static function actor(User $admin, Tenant $shop): User
    {
        $role = (new Role)->forceFill([
            'id' => Role::query()->where('tenantId', $shop->id)->where('name', 'Owner')->value('id'),
            'tenantId' => $shop->id,
            'name' => 'Owner',
            'role' => 'ADMIN',
            'permissions' => Permissions::defaults('Owner'),
        ]);

        $actor = clone $admin;
        $actor->forceFill(['tenantId' => $shop->id, 'roleId' => $role->id, 'branchId' => null, 'isSuperAdmin' => false]);
        $actor->syncOriginal();

        return $actor->setRelation('tenant', $shop)->setRelation('role', $role)->setRelation('branch', null);
    }

    public static function changed(Request $request, User $admin, Tenant $shop): void
    {
        $route = (string) $request->route()?->getName();
        self::record($shop, $admin, self::module($route), 'SALESDOCK_CHANGED_SHOP', 'made a change: '.self::describe($route));

        $open = $request->session()->get(self::KEY);
        if (! $open || $open['told']) {
            return;
        }
        $request->session()->put(self::KEY, ['told' => true] + $open);
        Notification::query()->create([
            'tenantId' => $shop->id,
            'type' => 'AUDIT_ALERT',
            'title' => 'SalesDock is making changes in your shop',
            'message' => $admin->name.' from SalesDock opened your shop and made a change. Your activity log lists each one.',
            'entityId' => $shop->id,
            'createdAt' => now(),
        ]);
    }

    /**
     * Nothing chosen in one shop carries over to the next. Pages left open in other tabs are stopped by
     * BranchAccess::stamp, because browsers can post a form without its old token.
     */
    private static function reset(Request $request): void
    {
        $request->session()->forget(['pos_cart', 'pos_hold']);
        BranchAccess::forget();
        $request->session()->regenerateToken();
    }

    private static function record(Tenant $shop, User $admin, string $module, string $type, string $what): void
    {
        ActivityLog::query()->create([
            'tenantId' => $shop->id,
            'userId' => $admin->id,
            'actionType' => $type,
            'module' => $module,
            'description' => $admin->name.' from SalesDock '.$what,
            'timestamp' => now(),
        ]);
    }

    private static function describe(string $route): string
    {
        if ($route === 'pos.store') {
            return 'Sale recorded';
        }
        $words = explode('.', $route);
        $last = array_pop($words);
        $words[] = [
            'store' => 'added', 'update' => 'updated', 'destroy' => 'deleted', 'stock' => 'stock changed',
            'approve' => 'approved', 'reject' => 'rejected', 'process' => 'processed', 'void' => 'voided',
            'cancel' => 'cancelled', 'book' => 'booked', 'status' => 'status changed', 'pin' => 'PIN reset',
        ][$last] ?? $last;

        return ucfirst(str_replace('-', ' ', implode(' ', $words)));
    }

    private static function module(string $route): string
    {
        return match (strtok($route, '.')) {
            'pos' => 'POS',
            'products', 'inventory', 'promotions' => 'INVENTORY',
            'orders', 'refunds', 'deliveries', 'customers' => 'ORDERS',
            'suppliers' => 'PROCUREMENT',
            'financials', 'tax-filings', 'expenses' => 'FINANCIALS',
            'staff', 'payroll', 'roles' => 'STAFF',
            default => 'SETTINGS',
        };
    }
}
