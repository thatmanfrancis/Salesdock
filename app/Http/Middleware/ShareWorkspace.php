<?php

namespace App\Http\Middleware;

use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Support\BranchAccess;
use App\Support\Nav;
use App\Support\Notices;
use App\Support\Permissions;
use App\Support\PlanFeatures;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class ShareWorkspace
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $user?->loadMissing('role', 'tenant');
        if ($user && $user->tenantId && ! $user->isSuperAdmin && ! $user->tenant) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors(['email' => Tenant::CLOSED_MESSAGE]);
        }
        if ($user && $refused = $this->refuseOldPage($request, $user)) {
            return $refused;
        }
        $branchView = $user?->tenantId ? BranchAccess::share($user) : null;
        $limited = (bool) ($branchView['limited'] ?? false);
        view()->share('branchView', $branchView);
        $role = $user?->isSuperAdmin ? 'SUPER_ADMIN' : ($user?->role?->role ?? 'CASHIER');
        $roleName = $user?->role?->name;
        $permissions = Permissions::normalize($user?->role?->permissions ?? []);
        $subscription = $user?->tenantId
            ? Subscription::query()->with('plan')->where('tenantId', $user->tenantId)->first()
            : null;
        $features = $subscription?->features() ?? [];
        $openShop = $request->attributes->get('open_shop');
        $status = $subscription?->status;
        $ended = (bool) $subscription?->hasEnded();
        $blocked = ! $openShop && ! ($subscription?->usesBasicAccess() ?? false) && ($ended || in_array($status, ['SUSPENDED', 'CANCELLED'], true));
        $allowedWhileBlocked = $request->routeIs('suspended', 'logout') || $request->is('billing', 'billing/*', 'support', 'support/*');

        if ($user && $role !== 'SUPER_ADMIN' && $blocked && ! $allowedWhileBlocked) {
            if ($role === 'ADMIN' && ! $limited) {
                return redirect()->route('billing')->withErrors(['plan' => $ended
                    ? 'Your subscription has ended. Choose a plan to keep using SalesDock.'
                    : 'This subscription is not active. Choose a plan to continue.']);
            }

            return redirect()->route('suspended');
        }

        $path = '/'.ltrim($request->path(), '/');
        if ($role === 'SUPER_ADMIN' && $request->isMethod('GET') && ! $request->expectsJson() && ! Nav::allows($role, $path)) {
            // Shop pages have nothing to show a SalesDock admin, so send them to their own home page instead of refusing.
            return redirect()->route('admin.home');
        }
        if ($limited && BranchAccess::ownerPage($path)) {
            return redirect()->route('unauthorized');
        }
        $outsidePlan = false;
        if ($openShop) {
            // A SalesDock admin can use every page of an open shop, even ones its plan leaves out.
            $outsidePlan = ! PlanFeatures::covers($path, $features)
                || (bool) $subscription?->usesBasicAccess() && ! PlanFeatures::basicPath($path);
            $features = PlanFeatures::everything();
        }
        view()->share(['openShop' => $openShop, 'outsidePlan' => $outsidePlan]);
        $bell = $user && $user->tenantId && $role !== 'CLIENT' ? Notices::preview($user) : null;

        if ($request->routeIs('suspended', 'unauthorized', 'not-eligible', 'logout')) {
            view()->share($this->shared($role, $roleName ?? $role, $permissions, $subscription, false, $bell, $features, $limited));

            return $next($request);
        }

        if ($user && ! Nav::allows($role, $path, $permissions, $roleName, $features, false)) {
            return redirect()->route('unauthorized');
        }

        if ($user && ! in_array($role, ['SUPER_ADMIN', 'CLIENT'], true) && ! PlanFeatures::covers($path, $features)) {
            return redirect()->route('not-eligible');
        }
        if ($user && ! in_array($role, ['SUPER_ADMIN', 'CLIENT'], true) && ! $openShop && $subscription?->usesBasicAccess() && ! PlanFeatures::basicPath($path)) {
            return redirect()->route('not-eligible');
        }

        $needsPlan = ! $openShop && $role !== 'SUPER_ADMIN' && $status === null;
        $onBilling = $request->is('billing', 'billing/*');
        if ($needsPlan && ! $onBilling && ! $request->is('logout') && ! $request->isMethod('GET')) {
            return redirect()->route('billing')->withErrors(['plan' => 'Choose a plan before using the registers.']);
        }

        view()->share($this->shared(
            $role,
            $roleName ?? $role,
            $permissions,
            $subscription,
            $needsPlan && ! $onBilling,
            $bell,
            $features,
            $limited
        ));

        return $next($request);
    }

    /**
     * Stop a form from a page that was opened for another shop or branch, before it saves anything.
     */
    private function refuseOldPage(Request $request, User $user): ?Response
    {
        if ($request->isMethodSafe() || ! $user->tenantId
            || $request->routeIs('admin.*', 'profile', 'profile.*', 'logout', 'branch.view')) {
            return null;
        }
        $page = BranchAccess::readStamp($request);
        if (! $page) {
            return null;
        }
        if ($page['shop'] !== $user->tenantId) {
            $message = 'Nothing was saved. That page was opened for a different shop. Open it again from here first.';

            return $request->expectsJson()
                ? response()->json(['message' => $message], 409)
                : redirect($user->homePath())->withErrors(['shop' => $message]);
        }
        // A sale goes to the branch its page was opened for, and these pages are the same in every branch.
        if ($request->routeIs('pos.store', 'support.*', 'notifications.*', 'billing.*', 'settings.*', 'roles.*', 'branches.*')
            || $page['branch'] === BranchAccess::id($user)) {
            return null;
        }
        $message = 'Nothing was saved. You changed branch after opening that page. Check the page, then try again.';

        return $request->expectsJson()
            ? response()->json(['message' => $message], 409)
            : back()->withErrors(['branch' => $message]);
    }

    private function shared(string $role, string $roleName, array $permissions, $subscription, bool $paywallLocked, ?array $bell, array $features, bool $limited = false): array
    {
        $nav = Nav::items($role, $permissions, $roleName, $features);
        if ($limited) {
            $nav = array_values(array_filter($nav, fn (array $item): bool => ! BranchAccess::ownerPage($item['path'])));
        }
        if (request()->attributes->has('open_shop')) {
            $nav = array_values(array_filter($nav, fn (array $item): bool => ! in_array($item['path'], ['/support', '/profile'], true)));
        } elseif ($subscription && ! $subscription->hasPlanAccess() && ! in_array($role, ['SUPER_ADMIN', 'CLIENT'], true)) {
            $nav = array_values(array_filter($nav, fn (array $item): bool => $subscription->usesBasicAccess()
                ? PlanFeatures::basicPath($item['path']) : in_array($item['path'], ['/billing', '/support'], true)));
        }

        return [
            'role' => $role,
            'roleName' => $roleName,
            'permissions' => $permissions,
            'subscription' => $subscription,
            'paywallLocked' => $paywallLocked,
            'nav' => $nav,
            'opensStorefront' => PlanFeatures::includes($features, ['Storefront / Online Store', 'White-label Storefront']),
            'bell' => $bell,
        ];
    }
}
