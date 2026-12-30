<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Order;
use App\Models\StorefrontConfig;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Who sees which branch. The owner looks at every branch or picks one; everyone else stays in the branch
 * they were added to. A shop with a single branch behaves as if none of this exists.
 */
class BranchAccess
{
    private const KEY = 'branch_view';

    private const KEPT = 'shop_branches';

    /** How long a page printed for one branch may still record sales made there, such as sales saved offline. */
    private const LATE_SALE_DAYS = 7;

    /** Pages about the whole business, so only the owner opens them once there are several branches. */
    private const OWNER_PAGES = ['/settings', '/roles', '/branches', '/billing', '/financials/tax-filings', '/financials/goals', '/audit-logs'];

    public static function owner(User $user): bool
    {
        return $user->isSuperAdmin || $user->loadMissing('role')->role?->name === 'Owner';
    }

    /** @return Collection<int, Branch> Every branch of the shop, main branch first, closed ones included. */
    public static function all(string $tenantId): Collection
    {
        $load = fn (): Collection => Branch::query()->where('tenantId', $tenantId)->orderByDesc('isMain')->orderBy('createdAt')->orderBy('id')->get();
        $request = request();
        if (! $request->route()) {
            return $load();
        }
        $kept = $request->attributes->get(self::KEPT, []);
        $kept[$tenantId] ??= $load();
        $request->attributes->set(self::KEPT, $kept);

        return $kept[$tenantId];
    }

    /** Read the branches again, after one changes. */
    public static function changed(): void
    {
        request()->attributes->remove(self::KEPT);
    }

    public static function multi(?string $tenantId): bool
    {
        return $tenantId && self::all($tenantId)->count() > 1;
    }

    /** Staff who must stay in one branch. */
    public static function limited(User $user): bool
    {
        return ! self::owner($user) && self::multi($user->tenantId);
    }

    /** The branch a person works in. Staff who were never given one belong to the main branch. */
    public static function home(User $user): ?string
    {
        $branches = self::all($user->tenantId);

        return ($branches->firstWhere('id', $user->branchId) ?? $branches->first())?->id;
    }

    /** The branch this person is looking at, or null for the whole shop. */
    public static function id(User $user): ?string
    {
        if (! self::multi($user->tenantId)) {
            return null;
        }
        if (! self::owner($user)) {
            return self::home($user);
        }
        $picked = session(self::KEY);
        if (($picked['tenant'] ?? null) !== $user->tenantId || ($picked['user'] ?? null) !== $user->id) {
            return null;
        }

        return self::all($user->tenantId)->firstWhere('id', $picked['branch'])?->id;
    }

    /** The branch a sale rung up by this person comes from. Null when the owner still has to pick one. */
    public static function register(User $user): ?string
    {
        return self::multi($user->tenantId) ? self::id($user) : self::home($user);
    }

    public static function pick(User $user, ?string $branchId): void
    {
        $branchId
            ? session([self::KEY => ['user' => $user->id, 'tenant' => $user->tenantId, 'branch' => $branchId]])
            : self::forget();
    }

    public static function forget(): void
    {
        session()->forget(self::KEY);
    }

    public static function ownerPage(string $path): bool
    {
        $path = '/'.ltrim($path, '/');
        foreach (self::OWNER_PAGES as $page) {
            if ($path === $page || str_starts_with($path, $page.'/')) {
                return true;
            }
        }

        return false;
    }

    /** How many branches the plan keeps open. Null means no limit. */
    public static function planLimit(string $tenantId): ?int
    {
        $subscription = Subscription::query()->with('plan')->where('tenantId', $tenantId)->first();
        if ($subscription?->onTrial() || PlanFeatures::includes($subscription?->features() ?? [], ['Unlimited Branches'])) {
            return null;
        }

        return $subscription?->hasPlanAccess() ? max(1, (int) ($subscription->plan?->maxBranches ?? 1)) : 1;
    }

    /** @return list<string> Branches allowed to sell: open, and within the plan. The main branch always comes first. */
    public static function selling(string $tenantId): array
    {
        $open = self::all($tenantId)->where('isActive', true)->pluck('id')->values();
        $limit = $open->count() > 1 ? self::planLimit($tenantId) : null;

        return ($limit === null ? $open : $open->take($limit))->all();
    }

    /** The branch that packs online orders: the owner's choice, or the main branch. */
    public static function online(string $tenantId): ?string
    {
        $selling = self::selling($tenantId);
        $picked = StorefrontConfig::query()->where('tenantId', $tenantId)->value('branchId');

        return in_array($picked, $selling, true) ? $picked : ($selling[0] ?? null);
    }

    /**
     * Keep only a branch's orders. Online orders from before branches had their own belong to the online branch.
     *
     * @template TQuery
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function orders($query, string $tenantId, ?string $branchId, string $column = 'branchId')
    {
        if (! $branchId) {
            return $query;
        }

        return $query->where(function ($inner) use ($tenantId, $branchId, $column): void {
            $inner->where($column, $branchId);
            if (self::online($tenantId) === $branchId) {
                $inner->orWhereNull($column);
            }
        });
    }

    /**
     * Keep only a branch's staff. The owner, and people never given a branch, count at the main branch.
     *
     * @template TQuery
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function staff($query, string $tenantId, ?string $branchId, string $column = 'branchId')
    {
        if (! $branchId) {
            return $query;
        }

        return $query->where(function ($inner) use ($tenantId, $branchId, $column): void {
            $inner->where($column, $branchId);
            if (self::all($tenantId)->first()?->id === $branchId) {
                $inner->orWhereNull($column);
            }
        });
    }

    /** Whether this person may open an order. */
    public static function seesOrder(User $user, Order $order): bool
    {
        if (! self::limited($user)) {
            return true;
        }

        return ($order->branchId ?: self::online($order->tenantId)) === self::home($user);
    }

    /** What the top bar and the forms on every page need. */
    public static function share(User $user): array
    {
        $multi = self::multi($user->tenantId);
        $owner = self::owner($user);
        $id = $multi ? self::id($user) : null;
        $branches = $multi ? self::all($user->tenantId) : collect();

        return [
            'multi' => $multi,
            'owner' => $owner,
            'limited' => $multi && ! $owner,
            'id' => $id,
            'name' => $id ? $branches->firstWhere('id', $id)?->name : null,
            'choices' => $multi && $owner ? $branches->mapWithKeys(fn (Branch $branch): array => [
                $branch->id => $branch->name.($branch->isActive ? '' : ' (closed)'),
            ])->all() : [],
            'stamp' => self::stamp($user->tenantId, $id),
        ];
    }

    /** Printed into every form, so a page left open in another tab cannot save into the wrong shop or branch. */
    public static function stamp(string $tenantId, ?string $branchId): string
    {
        $body = $tenantId.'|'.$branchId.'|'.now()->getTimestamp();

        return $body.'|'.hash_hmac('sha256', $body, (string) config('app.key'));
    }

    /** @return ?array{shop: string, branch: ?string, at: int} The page the request came from, when it says so truthfully. */
    public static function readStamp(Request $request): ?array
    {
        $stamp = $request->input('workspace') ?: $request->header('X-Workspace');
        if (! is_string($stamp) || substr_count($stamp, '|') !== 3) {
            return null;
        }
        [$shop, $branch, $at, $signature] = explode('|', $stamp);
        if (! hash_equals(hash_hmac('sha256', "$shop|$branch|$at", (string) config('app.key')), $signature)) {
            return null;
        }

        return ['shop' => $shop, 'branch' => $branch ?: null, 'at' => (int) $at];
    }

    /** Whether a sale may still go to the branch its page was printed for, after the person moved on. */
    public static function stampedBranch(Request $request, User $user): ?string
    {
        $stamp = self::readStamp($request);
        if (! $stamp || ! $stamp['branch'] || $stamp['shop'] !== $user->tenantId
            || $stamp['at'] < now()->subDays(self::LATE_SALE_DAYS)->getTimestamp()) {
            return null;
        }

        return self::all($user->tenantId)->firstWhere('id', $stamp['branch'])?->id;
    }
}
