<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\OpenShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class OpenShopController extends Controller
{
    public function store(Request $request, Tenant $tenant): RedirectResponse
    {
        $data = $request->validate([
            'to' => ['nullable', 'string', 'max:255', 'regex:#^/(dashboard|orders|customers|products|refunds|settings|staff|pos)(/[A-Za-z0-9_-]+)?$#'],
        ]);
        OpenShop::open($request, $this->user(), $tenant);

        return redirect($data['to'] ?? route('dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $shopId = OpenShop::close($request);

        return $shopId && Tenant::query()->whereKey($shopId)->exists()
            ? redirect()->route('admin.tenants.show', $shopId)->with('status', 'You left the shop.')
            : redirect()->route('admin.tenants');
    }
}
