<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Models\User;
use App\Support\OpenShop;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class WorkInOpenShop
{
    private const LOOKUPS = ['settings.bank-account.resolve', 'settings.delivery.test', 'branch.view'];

    public function handle(Request $request, Closure $next): Response
    {
        $admin = $request->user();
        if (! $admin instanceof User || $request->is('admin', 'admin/*', 'profile', 'profile/*')) {
            return $next($request);
        }
        $shopId = OpenShop::shopId($request, $admin);
        if (! $shopId) {
            return $next($request);
        }

        $shop = Tenant::query()->find($shopId);
        if (! $shop) {
            OpenShop::close($request);

            return redirect()->route('admin.tenants')->withErrors(['shop' => 'That shop is no longer available.']);
        }

        $reads = $request->isMethodSafe();
        if ($request->routeIs('support', 'support.*')) {
            return $request->expectsJson() || ! $reads
                ? $this->refuse($request, 'Answer support tickets from the SalesDock admin pages.')
                : redirect()->route('admin.support');
        }
        // Paying for a plan and reading notifications belong to the shop's own people.
        if ($request->routeIs('billing.pay', 'billing.authorization') || (! $reads && $request->routeIs('billing.*', 'notifications.*'))) {
            return $this->refuse($request, 'Only the shop can do this. To change its plan, use the shop\'s page in the SalesDock admin.');
        }

        $request->attributes->set('open_shop', $shop);
        $request->attributes->set('open_shop_admin', $admin);
        Auth::setUser(OpenShop::actor($admin, $shop));

        $response = $next($request);

        if (! $reads && ! $request->routeIs(...self::LOOKUPS) && $this->saved($request, $response)) {
            OpenShop::changed($request, $admin, $shop);
        }

        return $response;
    }

    /**
     * Put the admin back only after the response is sent, because downloads are still being written until then.
     */
    public function terminate(Request $request, Response $response): void
    {
        if ($admin = $request->attributes->get('open_shop_admin')) {
            Auth::setUser($admin);
        }
    }

    private function saved(Request $request, Response $response): bool
    {
        return $response->getStatusCode() < 400
            && ! in_array('errors', $request->session()->get('_flash.new', []), true)
            && ! $response->isRedirect(route('unauthorized'));
    }

    private function refuse(Request $request, string $message): Response
    {
        return $request->expectsJson()
            ? response()->json(['message' => $message], 403)
            : redirect()->route('dashboard')->withErrors(['shop' => $message]);
    }
}
