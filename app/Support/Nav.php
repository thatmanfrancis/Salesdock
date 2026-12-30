<?php

namespace App\Support;

class Nav
{
    public static function items(string $role, array $permissions, ?string $roleName = null, array $features = []): array
    {
        if ($role === 'SUPER_ADMIN') {
            return self::map(self::platform());
        }

        if ($role === 'CLIENT') {
            return self::map([
                ['/account', 'My Orders'],
                ['/account/loyalty', 'Loyalty'],
                ['/profile', 'Profile'],
            ]);
        }

        $permissions = self::granted($roleName, $permissions);
        $visible = [];
        foreach (self::store() as $item) {
            if (self::visible($role, $item, $permissions, $roleName) && PlanFeatures::covers($item['href'], $features)) {
                $visible[] = [$item['href'], $item['label'], $item['group']];
            }
        }

        return self::map($visible);
    }

    public static function allows(string $role, string $path, array $permissions = [], ?string $roleName = null, array $features = [], bool $checkPlan = true): bool
    {
        $path = '/'.ltrim($path, '/');
        if ($path === '/') {
            return true;
        }
        if (str_starts_with($path, '/deliveries/')) {
            // Refreshing or cancelling a delivery is part of handling its order.
            $path = '/orders';
        }

        if ($role === 'CLIENT' || $role === 'SUPER_ADMIN') {
            return self::matchesPrefix($role, $path);
        }

        $permissions = self::granted($roleName, $permissions);
        $match = null;
        $length = 0;
        foreach (self::store() as $item) {
            $href = $item['href'];
            if (($path === $href || str_starts_with($path, $href.'/')) && strlen($href) >= $length) {
                $length = strlen($href);
                $match = $item;
            }
        }

        $open = ! $checkPlan || PlanFeatures::covers($path, $features);
        if ($match) {
            return self::visible($role, $match, $permissions, $roleName) && $open;
        }

        return self::matchesPrefix($role, $path) && $open;
    }

    private static function granted(?string $roleName, array $permissions): array
    {
        if ($roleName === 'Owner') {
            return array_fill_keys(Permissions::KEYS, true);
        }

        return $permissions;
    }

    private static function visible(string $role, array $item, array $permissions, ?string $roleName = null): bool
    {
        if ($item['href'] === '/audit-logs' && $roleName === 'Staff Admin') {
            return false;
        }

        if ($item['permission']) {
            if (empty($permissions[$item['permission']])) {
                return false;
            }

            if (in_array($item['href'], ['/branches', '/settings', '/roles'], true) && $roleName === 'Staff Admin') {
                return false;
            }

            if (in_array($item['href'], ['/financials/ledger', '/financials/tax-filings', '/expenses', '/analytics', '/staff', '/payroll', '/branches', '/settings', '/roles'], true) && ! in_array($role, $item['roles'], true)) {
                return false;
            }

            return true;
        }

        return in_array($role, $item['roles'], true);
    }

    private static function matchesPrefix(string $role, string $path): bool
    {
        $prefixes = [
            'CLIENT' => ['/account', '/profile'],
            'CASHIER' => ['/dashboard', '/pos', '/products', '/orders', '/notifications', '/support', '/profile', '/billing'],
            'SUPERVISOR' => ['/pos', '/dashboard', '/orders', '/products', '/customers', '/refunds', '/inventory', '/suppliers', '/promotions', '/staff', '/payroll', '/activity-logs', '/notifications', '/support', '/profile', '/billing'],
            'MANAGER' => ['/dashboard', '/orders', '/products', '/customers', '/inventory', '/suppliers', '/promotions', '/refunds', '/analytics', '/staff', '/branches', '/payroll', '/roles', '/settings', '/audit-logs', '/activity-logs', '/financials', '/expenses', '/notifications', '/support', '/profile', '/billing'],
            'ADMIN' => ['/pos', '/dashboard', '/orders', '/products', '/customers', '/inventory', '/suppliers', '/promotions', '/refunds', '/analytics', '/staff', '/payroll', '/branches', '/roles', '/settings', '/audit-logs', '/activity-logs', '/financials', '/expenses', '/notifications', '/support', '/profile', '/billing'],
            'SUPER_ADMIN' => ['/admin', '/profile', '/notifications', '/dashboard', '/analytics', '/billing'],
        ][$role] ?? [];

        foreach ($prefixes as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                return true;
            }
        }

        return false;
    }

    private static function map(array $pairs): array
    {
        return array_map(fn ($pair) => [
            'href' => url($pair[0]),
            'path' => $pair[0],
            'label' => $pair[1],
            'icon' => $pair[0],
            'group' => $pair[2] ?? null,
        ], $pairs);
    }

    /**
     * The sidebar order: daily work first, rarely opened pages last. Keep each group's items together.
     */
    private static function store(): array
    {
        $all = ['CASHIER', 'SUPERVISOR', 'MANAGER', 'ADMIN', 'SUPER_ADMIN'];
        $supervisor = ['SUPERVISOR', 'MANAGER', 'ADMIN', 'SUPER_ADMIN'];
        $manager = ['MANAGER', 'ADMIN', 'SUPER_ADMIN'];

        return [
            ['href' => '/dashboard', 'label' => 'Dashboard', 'group' => null, 'roles' => $all, 'permission' => null],
            ['href' => '/pos', 'label' => 'POS Terminal', 'group' => 'Sell', 'roles' => ['CASHIER', 'SUPERVISOR', 'ADMIN'], 'permission' => 'canUsePOS'],
            ['href' => '/orders', 'label' => 'Orders', 'group' => 'Sell', 'roles' => $all, 'permission' => 'canManageOrders'],
            ['href' => '/customers', 'label' => 'Customers', 'group' => 'Sell', 'roles' => $supervisor, 'permission' => 'canManageCustomers'],
            ['href' => '/refunds', 'label' => 'Refunds', 'group' => 'Sell', 'roles' => $supervisor, 'permission' => 'canProcessRefunds'],
            ['href' => '/promotions', 'label' => 'Promotions', 'group' => 'Sell', 'roles' => $supervisor, 'permission' => 'canManagePromotions'],
            ['href' => '/products', 'label' => 'Products', 'group' => 'Stock', 'roles' => $all, 'permission' => 'canManageProducts'],
            ['href' => '/inventory', 'label' => 'Inventory', 'group' => 'Stock', 'roles' => $supervisor, 'permission' => 'canManageInventory'],
            ['href' => '/suppliers', 'label' => 'Suppliers', 'group' => 'Stock', 'roles' => $supervisor, 'permission' => 'canManageSuppliers'],
            ['href' => '/financials/ledger', 'label' => 'Financials', 'group' => 'Money', 'roles' => $manager, 'permission' => 'canManageFinancials'],
            ['href' => '/expenses', 'label' => 'Expenses', 'group' => 'Money', 'roles' => $manager, 'permission' => 'canManageFinancials'],
            ['href' => '/analytics', 'label' => 'Analytics', 'group' => 'Money', 'roles' => $supervisor, 'permission' => 'canViewAnalytics'],
            ['href' => '/financials/tax-filings', 'label' => 'Tax Filings', 'group' => 'Money', 'roles' => ['ADMIN'], 'permission' => 'canManageFinancials'],
            ['href' => '/staff', 'label' => 'Staff', 'group' => 'Team', 'roles' => $supervisor, 'permission' => 'canManageStaff'],
            ['href' => '/payroll', 'label' => 'Payroll', 'group' => 'Team', 'roles' => $supervisor, 'permission' => 'canManagePayroll'],
            ['href' => '/roles', 'label' => 'Roles', 'group' => 'Team', 'roles' => $manager, 'permission' => 'canManageRoles'],
            ['href' => '/branches', 'label' => 'Branches', 'group' => 'Team', 'roles' => $manager, 'permission' => 'canManageBranches'],
            ['href' => '/settings', 'label' => 'Settings', 'group' => 'Account', 'roles' => $manager, 'permission' => 'canManageSettings'],
            ['href' => '/billing', 'label' => 'Billing', 'group' => 'Account', 'roles' => $all, 'permission' => null],
            ['href' => '/notifications', 'label' => 'Notifications', 'group' => 'Account', 'roles' => $all, 'permission' => null],
            ['href' => '/support', 'label' => 'Support', 'group' => 'Account', 'roles' => $all, 'permission' => null],
            ['href' => '/profile', 'label' => 'Profile', 'group' => 'Account', 'roles' => $all, 'permission' => null],
            ['href' => '/activity-logs', 'label' => 'Activity Logs', 'group' => 'Account', 'roles' => $supervisor, 'permission' => null],
            ['href' => '/audit-logs', 'label' => 'Audit Logs', 'group' => 'Account', 'roles' => $manager, 'permission' => null],
        ];
    }

    private static function platform(): array
    {
        return [
            ['/admin', 'Overview'],
            ['/admin/tenants', 'Tenants', 'Businesses'],
            ['/admin/orders', 'Orders', 'Businesses'],
            ['/admin/registrations', 'Registrations', 'Businesses'],
            ['/admin/subscriptions', 'Subscriptions', 'Businesses'],
            ['/admin/support', 'Support', 'Businesses'],
            ['/admin/billing', 'Billing', 'Money'],
            ['/admin/revenue', 'Revenue', 'Money'],
            ['/admin/deliveries', 'Deliveries', 'Money'],
            ['/admin/analytics', 'Analytics', 'Money'],
            ['/admin/tax-filings', 'Tax Filings', 'Money'],
            ['/admin/users', 'Users', 'People'],
            ['/admin/customers', 'Customers', 'People'],
            ['/admin/check-ins', 'Check-ins', 'People'],
            ['/admin/catalogue', 'Catalogue', 'System'],
            ['/admin/settings', 'Settings', 'System'],
            ['/admin/webhooks', 'Webhooks', 'System'],
            ['/admin/activity-logs', 'Activity Logs', 'System'],
            ['/admin/audit-logs', 'Audit Logs', 'System'],
            ['/profile', 'Profile', 'System'],
        ];
    }
}
