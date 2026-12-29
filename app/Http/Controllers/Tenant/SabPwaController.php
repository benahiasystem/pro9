<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SabPwaOrigin;
use App\Http\Middleware\SabPwaPages;
use App\Models\Tenant\Configuration;
use App\Models\Tenant\Item;
use App\Models\Tenant\Person;
use App\Models\Tenant\User;
use App\Support\Exact\Decimal;
use App\Http\Middleware\SabPwaAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Inventory\Models\Warehouse;

final class SabPwaController extends Controller
{
    public function context(Request $request)
    {
        return response()->json([
            'company' => SabPwaOrigin::company($request->getHost()),
            'csrf' => $request->session()->token(),
        ]);
    }

    public function accessForm()
    {
        return response()->view('tenant.auth.login', \App\Support\TenantLoginView::data())
            ->header('X-SAB-View', 'tenant');
    }

    public function login(Request $request)
    {
        $input = $request->validate([
            'company' => ['required', 'string'],
            'email' => ['required', 'email', 'max:254'],
            'password' => ['required', 'string', 'max:1024'],
        ]);
        abort_unless($input['company'] === SabPwaOrigin::company($request->getHost()), 403);
        $key = 'sab-pwa:'.hash('sha256', $request->getHost().'|'.strtolower($input['email']).'|'.$request->ip());
        abort_if(RateLimiter::tooManyAttempts($key, 3), 429);

        $guard = Auth::guard('web');
        $ok = $guard->attemptWhen($request->only('email', 'password'), function (User $user) {
            SabPwaAccess::checkAccount($user, Configuration::firstOrFail());
            abort_unless(SabPwaPages::allowed($user, SabPwaAccess::permissions($user)), 403);
            return true;
        });
        if (!$ok) {
            RateLimiter::hit($key, 300);
            abort(401);
        }
        // MultiUser can refresh the assignments in a login listener.
        $permissions = SabPwaAccess::permissions($guard->user());
        $screens = SabPwaAccess::screens($guard->user(), $permissions);
        $pages = SabPwaPages::allowed($guard->user(), $permissions);
        if (!$pages) {
            $guard->logoutCurrentDevice();
            $request->session()->invalidate();
            abort(403);
        }
        RateLimiter::clear($key);
        $request->session()->regenerate(true);
        $request->session()->put('sab_pwa_actor', SabPwaAccess::binding($request, $guard->user()));
        // Kept only in the open window. A cookie alone cannot reopen Products.
        $grant = bin2hex(random_bytes(32));
        $request->session()->put('sab_pwa_grant', $grant);
        return response()->json(['screens' => $screens, 'start' => '/'.$pages[0], 'lifetime' => max(1, (int) config('session.lifetime')) * 60, 'grant' => $grant, 'csrf' => $request->session()->token()]);
    }

    // The public gateway URL omits the web stack. Keep this lookup inside
    // the tenant session and force tenant settings for the plan preview.
    public function enabledCheckouts(Request $request)
    {
        $user = SabPwaAccess::verifyWindow($request);
        abort_unless(in_array('suscription_app.suscription_app_plans', SabPwaAccess::permissions($user), true), 403);
        $request->merge(['isTenant' => true]);
        return app(\Modules\Payment\Http\Controllers\PaymentGatewayController::class)->enabledCheckouts($request);
    }

    public function logout(Request $request)
    {
        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return response()->noContent();
    }

    public function people(Request $request)
    {
        $user = $request->user('web');
        $type = $request->route('personType');
        abort_unless(in_array($type, ['customers', 'suppliers'], true), 404);
        abort_if($type === 'suppliers' && !$user->canAccessSuppliers(), 403);
        $input = $request->validate(['q' => ['nullable', 'string', 'max:80'], 'page' => ['integer', 'min:1', 'max:10000']]);
        $query = Person::query()->withoutEagerLoads()->where('type', $type)->whereFilterCustomerBySeller($type);
        if (($input['q'] ?? '') !== '') {
            $pattern = '%'.addcslashes($input['q'], '\\%_').'%';
            $query->where(fn ($q) => $q->where('name', 'like', $pattern)->orWhere('number', 'like', $pattern));
        }
        $page = $query->orderBy('name')->orderBy('id')->simplePaginate(20, ['id', 'name', 'number', 'enabled'], 'page', $input['page'] ?? 1);
        return response()->json([
            'rows' => $page->getCollection()->map(fn ($person) => $person->only(['id', 'name', 'number', 'enabled'])),
            'more' => $page->hasMorePages(),
            'lifetime' => max(1, (int) config('session.lifetime')) * 60,
        ]);
    }

    public function products(Request $request)
    {
        $user = $request->user('web');
        $config = Configuration::firstOrFail();

        $input = $request->validate(['q' => ['nullable', 'string', 'max:80'], 'page' => ['integer', 'min:1', 'max:10000']]);
        $items = Item::query()->withoutEagerLoads()->whereNotIsSet()->whereIsActive()->whereNotHiddenSearch();
        if ($request->route('kind') === 'service') {
            $items->whereService();
        } else {
            $warehouse = $user->establishment ? Warehouse::forEstablishment($user->establishment_id) : null;
            abort_unless($warehouse, 403);
            $items->whereIsNotService()->whereHas('warehouses', fn ($query) => $query->where('warehouse_id', $warehouse->id));
        }
        if (($input['q'] ?? '') !== '') {
            $pattern = '%'.addcslashes($input['q'], '\\%_').'%';
            $items->where(fn ($query) => $query->where('description', 'like', $pattern)
                ->orWhere('internal_id', 'like', $pattern));
        }
        $page = $items->orderBy('description')->orderBy('id')->simplePaginate(20, [
            'id', 'internal_id', 'description', 'unit_type_id', 'currency_type_id', 'sale_unit_price', 'calculation_snapshot',
        ], 'page', $input['page'] ?? 1);

        return response()->json([
            'rows' => $page->getCollection()->map(fn (Item $item) => [
                'id' => $item->id, 'code' => $item->internal_id, 'description' => $item->description,
                'unit' => $item->unit_type_id, 'currency' => $item->currency_type_id,
                'price' => Decimal::format(Decimal::readRequired($item, 'sale_unit_price'), $config->priceDisplayDecimals(), '.', ''),
            ]),
            'more' => $page->hasMorePages(),
            'lifetime' => max(1, (int) config('session.lifetime')) * 60,
        ]);
    }
}
