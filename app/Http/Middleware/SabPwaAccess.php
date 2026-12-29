<?php

namespace App\Http\Middleware;

use App\Models\Tenant\Configuration;
use App\Models\Tenant\User;
use App\Tenancy\Contracts\CurrentHostname;
use Closure;
use Illuminate\Http\Request;

final class SabPwaAccess
{
    public const PERMISSIONS = [
        'productos' => 'items.items',
        'servicios' => 'items.items_services',
        'clientes' => 'persons.clients',
        'proveedores' => 'purchases.purchases_suppliers',
        'marcas' => 'items.items_brands',
        'categorias' => 'items.items_categories',
        'tipos-cliente' => 'persons.clients_types',
        'hotel-pisos' => 'hotels.hotels_floors',
        'hotel-tarifas' => 'hotels.hotels_rates',
        'hotel-categorias' => 'hotels.hotels_cats',
        'tramites-acciones' => 'documentary-procedure.documentary_actions',
        'tramites-documentos' => 'documentary-procedure.documentary_documents',
        'tramites-estados' => 'documentary-procedure.documentary_offices',
        'tramites-requisitos' => 'documentary-procedure.documentary_process',
        'grados' => 'full_suscription_app',
        'secciones' => 'full_suscription_app',
        'bancos' => 'configuration',
        'plataformas' => 'configuration',
        'gastos-tipos' => 'configuration',
        'gastos-motivos' => 'configuration',
        'gastos-metodos' => 'configuration',
        'ingresos-tipos' => 'configuration',
        'ingresos-motivos' => 'configuration',
        'metodos-cobro' => 'configuration',
        'reporte-compras' => 'reports',
        'reporte-activos' => 'reports',
        'reporte-cotizaciones' => 'reports',
        'reporte-notas' => 'reports',
        'conductores' => 'guia.drivers',
        'vehiculos' => 'guia.transports',
        'transportistas' => 'guia.dispatchers',
        'unidades' => 'configuration',
        'monedas' => 'configuration',
        'entregas' => 'guia.dispatches',
        'pedidos' => 'preventa.order-note',
        'cotizaciones' => 'preventa.quotations',
        'notas-venta' => 'documents.sale_notes',
        'facturas' => 'documents.list_document',
        'compras' => 'purchases.purchases_list',
        'panel' => 'dashboard',
        'mi-inicio' => 'dashboard',
        'caja' => 'finance.cash',
    ];

    public static function permissions(User $user): array
    {
        if ($user->type === 'integrator') {
            return [];
        }
        $assigned = $user->modules()->withoutEagerLoads()->pluck('modules.value', 'modules.id');
        $permissions = $user->levels()->withoutEagerLoads()->whereIn('module_id', $assigned->keys())
            ->get(['module_levels.value', 'module_id'])
            ->map(fn ($level) => $assigned[$level->module_id].'.'.$level->value)->all();

        $permissions = array_merge($permissions, $assigned->all());
        if (in_array('hotels', $assigned->all(), true)
            && !\Modules\BusinessTurn\Models\BusinessTurn::where('value', 'hotel')->where('active', true)->exists()) {
            $permissions = array_filter($permissions, fn ($value) => $value !== 'hotels' && !str_starts_with($value, 'hotels.'));
        }
        return array_values($permissions);
    }

    public static function screens(User $user, ?array $permissions = null): array
    {
        $screens = array_intersect(self::PERMISSIONS, $permissions ?? self::permissions($user));
        if ($user->type !== 'admin') {
            unset($screens['metodos-cobro'], $screens['panel']);
        }
        if ($user->type !== 'seller') {
            unset($screens['mi-inicio']);
        }
        return array_keys($screens);
    }

    public static function checkAccount(User $user, Configuration $config): void
    {
        abort_unless(self::available($user, $config), 403);
    }

    public static function available(User $user, Configuration $config): bool
    {
        return $user->isActive() && !$user->locked && !$config->isLockedTenant()
            && (!$config->applyCheckGuestEmail() || !$user->isNotVerifiedUserEmail());
    }

    public static function binding(Request $request, User $user): array
    {
        return [$request->getHost(), app(CurrentHostname::class)->website->uuid,
            $user->getAuthIdentifier(), $user->establishment_id];
    }

    public static function verifyWindow(Request $request): User
    {
        $user = $request->user('web');
        $grant = $request->session()->get('sab_pwa_grant');
        abort_unless($user && is_string($grant) && $grant !== ''
            && hash_equals($grant, (string) $request->header('X-SAB-Grant'))
            && $request->session()->get('sab_pwa_actor') === self::binding($request, $user), 401);
        self::checkAccount($user, Configuration::firstOrFail());
        return $user;
    }

    public function handle(Request $request, Closure $next, string $screen)
    {
        $user = self::verifyWindow($request);
        abort_unless(in_array($screen, self::screens($user), true), 403);

        // Sale codes can contain URL separators. Restore the original value before
        // PaymentMethodTypeRequest compares the route key with the submitted ID.
        if ($screen === 'metodos-cobro' && $request->route('id') !== null) {
            $key = $request->route('id');
            abort_unless(preg_match('/^(?:[a-f0-9]{2}){1,8}$/D', $key), 404);
            $code = hex2bin($key);
            abort_unless(preg_match('/^[^\p{Cc}]{1,2}$/uD', $code), 404);
            $request->route()->setParameter('id', $code);
        }

        return $next($request);
    }
}
