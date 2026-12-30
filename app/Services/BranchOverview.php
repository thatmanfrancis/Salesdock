<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Support\BranchAccess;

/**
 * How each branch is doing today, side by side for the owner.
 */
class BranchOverview
{
    public function __construct(private BranchInventory $stock) {}

    /** @return list<array{id: string, name: string, main: bool, open: bool, selling: bool, online: bool, sales: float, orders: int, low: int, staff: int}> */
    public function today(string $tenantId): array
    {
        $selling = BranchAccess::selling($tenantId);
        $online = BranchAccess::online($tenantId);

        return BranchAccess::all($tenantId)->map(function ($branch) use ($tenantId, $selling, $online): array {
            $today = BranchAccess::orders(Order::query()->where('tenantId', $tenantId), $tenantId, $branch->id)
                ->where('status', 'COMPLETED')->whereBetween('createdAt', [now()->startOfDay(), now()->endOfDay()]);

            return [
                'id' => $branch->id,
                'name' => $branch->name,
                'main' => (bool) $branch->isMain,
                'open' => (bool) $branch->isActive,
                'selling' => in_array($branch->id, $selling, true),
                'online' => $branch->id === $online,
                'sales' => (float) (clone $today)->sum('netAmount'),
                'orders' => (clone $today)->count(),
                'low' => $this->stock->low(Product::query()->where('tenantId', $tenantId)->where('isActive', true), $tenantId, $branch->id)->count(),
                'staff' => BranchAccess::staff(User::query()->where('tenantId', $tenantId), $tenantId, $branch->id)->where('isActive', true)->count(),
            ];
        })->values()->all();
    }
}
