<?php

namespace Tests\Unit;

use App\Support\Nav;
use App\Support\Permissions;
use App\Support\PlanFeatures;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NavGroupsTest extends TestCase
{
    private const EVERYONE = ['/dashboard', '/billing', '/notifications', '/support', '/profile'];

    /**
     * @return array<string, array{string, string, list<string>}>
     */
    public static function roles(): array
    {
        $register = ['/pos', '/orders', '/customers', '/refunds', '/promotions', '/products', '/inventory', '/suppliers'];
        $supervisor = [...$register, '/analytics', '/staff', '/payroll', '/activity-logs'];
        $admin = [...$supervisor, '/financials/ledger', '/financials/tax-filings', '/expenses', '/roles', '/branches', '/settings', '/audit-logs'];

        return [
            'owner' => ['ADMIN', 'Owner', $admin],
            'manager' => ['MANAGER', 'Manager', array_values(array_diff($admin, ['/financials/tax-filings']))],
            'staff admin' => ['ADMIN', 'Staff Admin', array_values(array_diff($admin, ['/branches', '/settings', '/roles', '/audit-logs']))],
            'supervisor' => ['SUPERVISOR', 'Supervisor', $supervisor],
            'cashier' => ['CASHIER', 'Cashier', $register],
        ];
    }

    /**
     * @param  list<string>  $pages
     */
    #[DataProvider('roles')]
    public function test_each_role_keeps_every_page_it_is_allowed_to_open(string $role, string $roleName, array $pages): void
    {
        $items = Nav::items($role, array_fill_keys(Permissions::KEYS, true), $roleName, PlanFeatures::everything());

        $this->assertEqualsCanonicalizing([...self::EVERYONE, ...$pages], array_column($items, 'path'));
        $this->assertGroupsStayTogether($items);
    }

    public function test_shop_groups_run_from_daily_work_to_rarely_opened_pages(): void
    {
        $items = Nav::items('ADMIN', [], 'Owner', PlanFeatures::everything());

        $this->assertSame([null, 'Sell', 'Stock', 'Money', 'Team', 'Account'], $this->groupNames($items));
        $this->assertSame('/dashboard', $items[0]['path']);
        $this->assertSame('/audit-logs', end($items)['path']);
    }

    public function test_a_group_with_no_visible_pages_is_left_out(): void
    {
        $items = Nav::items('CASHIER', ['canUsePOS' => true], 'Cashier', PlanFeatures::everything());

        $this->assertSame([null, 'Sell', 'Account'], $this->groupNames($items));
    }

    public function test_platform_admin_keeps_all_pages_in_groups(): void
    {
        $items = Nav::items('SUPER_ADMIN', []);

        $this->assertCount(19, array_unique(array_column($items, 'path')));
        $this->assertSame([null, 'Businesses', 'Money', 'People', 'System'], $this->groupNames($items));
        $this->assertGroupsStayTogether($items);
    }

    public function test_customer_menu_has_no_groups(): void
    {
        $items = Nav::items('CLIENT', []);

        $this->assertSame(['/account', '/account/loyalty', '/profile'], array_column($items, 'path'));
        $this->assertSame([null], $this->groupNames($items));
    }

    private function groupNames(array $items): array
    {
        return array_values(array_unique(array_column($items, 'group')));
    }

    private function assertGroupsStayTogether(array $items): void
    {
        $runs = [];
        foreach ($items as $item) {
            if ($runs === [] || end($runs) !== $item['group']) {
                $runs[] = $item['group'];
            }
        }

        $this->assertSame($this->groupNames($items), $runs);
    }
}
