<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;

/** Keep the report, its selector and both downloads on the same authenticated branch. */
final class SabPwaReports
{
    public static function prepare(Request $request, array $pages): bool
    {
        $uri = $request->route()->uri();
        if ($request->isMethod('GET') && in_array($uri, [
            'reports/order-notes-consolidated/totals-by-item', 'reports/order-notes-consolidated/pdf',
            'reports/order-notes-consolidated/pdf-totals', 'reports/order-notes-consolidated/excel-totals',
        ], true)) {
            // El consolidado de pedidos agrupa todos los locales, incluso en la bandeja de descargas.
            $user = $request->user('web');
            abort_unless(in_array('reports/order-notes-consolidated', $pages, true)
                && $user->type === 'admin' && $user->establishment_id
                && \App\Models\Tenant\Establishment::query()->count() === 1
                && \App\Models\Tenant\Establishment::whereKey($user->establishment_id)->exists(), 403);
            abort_if($request->getContent() !== '' || array_diff(array_keys($request->query()), [
                'person_id', 'seller_id', 'date_range_type_id', 'order_state_type_id', 'date_start', 'date_end',
                'type_person', 'document_type_id', 'page',
            ]), 403);
            return true;
        }
        if ($request->isMethod('GET') && $uri === 'accounting_ledger/excel') {
            // El mayor consolida toda la empresa. Evitar exponer otros locales.
            $user = $request->user('web');
            abort_unless(in_array('accounting_ledger', $pages, true) && $user->type === 'admin'
                && $user->establishment_id && \App\Models\Tenant\Establishment::query()->count() === 1
                && \App\Models\Tenant\Establishment::whereKey($user->establishment_id)->exists(), 403);
            $request->validate(['month_end' => 'required|date_format:Y-m']);
            $request->replace($request->only('month_end'));
            return true;
        }
        $reload = $request->isMethod('POST') && $request->path() === 'documentary-procedure/file/reload';
        $stats = $request->isMethod('POST') && $uri === 'documentary-procedure/stadistic';
        if ($reload || $stats || ($request->isMethod('GET') && in_array($uri, [
            'documentary-procedure/files', 'documentary-procedure/files_simplify', 'documentary-procedure/files_simplify/create',
        ], true))) {
            $branch = $request->user('web')->establishment_id;
            abort_unless($branch && in_array($reload ? 'documentary-procedure/files' : $uri, $pages, true), 403);
            abort_if($request->hasAny(['establishment_id', 'session_user_id']) || !in_array($request->input('user_id'), [null, []], true), 403);
            $request->attributes->set('sabReportBranch', $branch);
            if ($stats) {
                self::validatePeriod($request);
            } else {
                $request->validate([
                    'invoice' => 'nullable|string|max:100', 'guide' => 'nullable|string|max:100',
                    'subject' => 'nullable|string|max:250', 'person_id' => 'nullable|integer|min:1',
                    'documentary_office_id' => 'nullable|integer|min:0', 'documentary_guides_number_status_id' => 'nullable|integer|min:0',
                    'date_start' => 'nullable|date_format:Y-m-d', 'date_end' => 'nullable|date_format:Y-m-d',
                    'archived' => 'nullable|boolean', 'expired' => 'nullable|boolean',
                ]);
                $start = $request->input('date_start') ?: now()->toDateString();
                $end = $request->input('date_end') ?: $start;
                abort_if($start > $end, 422);
                $request->merge(['date_start' => $start, 'date_end' => $end]);
            }
            return true;
        }
        if ($request->isMethod('GET') && in_array($uri, ['account/download', 'account/format/download'], true)) {
            $format = $uri === 'account/format/download';
            $branch = $request->user('web')->establishment_id;
            abort_unless($branch && in_array($format ? 'account/format' : 'account', $pages, true), 403);
            $rules = [
                'month' => 'required|date_format:Y-m',
                'type' => $format ? 'required|in:sale,purchase,garage-gll'
                    : 'required|in:concar,concar_simple,siscont,siscont_excel,foxcont,contasis,adsoft,sumerius,ejb_excel',
            ];
            if ($format) {
                $rules['add_state_type'] = 'sometimes|in:true,false';
            }
            abort_if($request->getContent() !== '' || array_diff_key($request->query(), $rules), 403);
            $request->validate($rules);
            $request->attributes->set('sabReportBranch', $branch);
            return true;
        }
        if ($request->isMethod('GET') && in_array($uri, ['account/summary-report/records', 'account/summary-report/format/download'], true)) {
            $branch = $request->user('web')->establishment_id;
            abort_unless($branch && in_array('account/summary-report', $pages, true), 403);
            abort_if($request->getContent() !== '' || array_diff(array_keys($request->query()), ['date_start', 'date_end']), 403);
            $request->validate([
                'date_start' => 'required|date_format:Y-m-d',
                'date_end' => 'required|date_format:Y-m-d|after_or_equal:date_start',
            ]);
            $request->attributes->set('sabReportBranch', $branch);
            return true;
        }
        // Both variants of the general items view use the same Vue data source.
        if ($request->isMethod('GET') && in_array($uri, ['reports/purchases/general_items/records', 'reports/purchases/general_items/filter'], true)) {
            abort(403);
        }
        if ($request->isMethod('GET') && $uri === 'reports/general-items/records') {
            $branch = $request->user('web')->establishment_id;
            abort_unless($branch && in_array('reports/general-items', $pages, true), 403);
            abort_if($request->has('session_user_id') || $request->getContent() !== '', 403);
            abort_if($request->filled('establishment_id') && $request->input('establishment_id') !== (string) $branch, 403);
            self::validatePeriod($request);
            $request->validate(['type' => 'required|in:sale,purchase', 'item_id' => 'nullable|integer|min:1']);
            $request->attributes->set('sabReportBranch', $branch);
            return true;
        }
        if ($request->isMethod('GET') && preg_match('~^reports/kardex(?:_lots|_series)?/(filter|filter_by_warehouse/\{warehouse\}|records)$~D', $uri)) {
            $branch = $request->user('web')->establishment_id;
            abort_unless($branch && in_array('reports/kardex', $pages, true), 403);
            $request->attributes->set('sabReportBranch', $branch);
            $warehouse = $request->route('warehouse', 'all');
            if (str_ends_with($uri, '/records')) {
                abort_unless($uri === 'reports/kardex/records', 403);
                $request->validate([
                    'warehouse_id' => 'required|string',
                    'item_id' => 'required|integer|min:1',
                    'date_start' => 'nullable|date_format:Y-m-d',
                    'date_end' => 'nullable|date_format:Y-m-d',
                    'page' => 'nullable|integer|min:1|max:100000',
                ]);
                $warehouse = $request->input('warehouse_id');
            }
            self::verifyWarehouse($warehouse, $branch);
            return true;
        }
        if ($request->isMethod('GET') && in_array($request->route()->uri(), ['inventory/report/tables', 'inventory/report/records'], true)) {
            $branch = $request->user('web')->establishment_id;
            abort_unless($branch && in_array('reports/inventory', $pages, true), 403);
            $request->attributes->set('sabReportBranch', $branch);
            if ($request->route()->uri() === 'inventory/report/records') {
                $request->validate([
                    'warehouse_id' => ['required', 'string', 'regex:/^(all|[1-9][0-9]{0,17})$/D'],
                    'filter' => 'required|in:01,02,03,04,05,06',
                    'page' => 'nullable|integer|min:1|max:100000',
                    'brand_id' => 'nullable|integer|min:1',
                    'category_id' => 'nullable|integer|min:1',
                    'date_start' => 'nullable|date_format:Y-m-d',
                    'date_end' => 'nullable|date_format:Y-m-d',
                ]);
                self::verifyWarehouse($request->input('warehouse_id'), $branch);
            }
            return true;
        }
        if ($request->isMethod('GET') && $request->route()->uri() === 'reports/download-tray/records') {
            abort_unless(in_array('reports/download-tray', $pages, true), 403);
            $request->validate(['page' => 'nullable|integer|min:1|max:100000']);
            $request->attributes->set('sabTrayOwner', $request->user('web')->getAuthIdentifier());
            return true;
        }
        if ($request->isMethod('GET') && $request->route()->uri() === 'reports/data-table/items') {
            $sources = ['reports/items', 'reports/purchases/items', 'reports/extra-general-items/items', 'reports/general-items'];
            abort_unless(array_intersect($sources, $pages) && $request->user('web')->establishment_id, 403);
            $request->validate(['input' => 'required|string|max:150']);
            return true;
        }
        $page = match ($request->method().' '.$request->route()->uri()) {
            'POST reports/guides/filter', 'GET reports/guides/records' => 'reports/guides/general-items',
            'GET reports/extra-general-items/items/records',
            'POST reports/extra-general-items/items/records' => 'reports/extra-general-items/items',
            default => null,
        };
        if ($page) {
            $user = $request->user('web');
            $branch = $user->establishment_id;
            abort_unless($branch && in_array($page, $pages, true), 403);
            abort_if($request->has('session_user_id') || ($request->isMethod('GET') && $request->getContent() !== ''), 403);
            abort_if($request->filled('establishment_id')
                && !in_array($request->input('establishment_id'), [$branch, (string) $branch], true), 403);
            $request->attributes->set('sabReportBranch', $branch);
            if ($request->route()->uri() === 'reports/guides/filter') {
                return true;
            }
            self::validatePeriod($request);
            $request->validate([
                'user_id' => 'nullable|integer|min:1',
                'customer_id' => 'nullable|integer|min:1',
                'item_id' => ($page === 'reports/guides/general-items' ? 'nullable' : 'required').'|integer|min:1',
                'web_platform_id' => 'nullable|integer|min:1',
                'extra' => 'nullable|array',
            ]);
            if ($user->type !== 'admin') {
                abort_if($request->filled('user_id') && (int) $request->input('user_id') !== $user->id, 403);
                $request->merge(['user_id' => $user->id]);
            }
            $request->merge(['establishment_id' => $branch]);
            $request->mergeIfMissing(array_fill_keys(['document_type_id','date_start','date_end','month_start','month_end'], null));
            return true;
        }
        if ($request->isMethod('GET') && $request->route()->uri() === 'reports/data-table/persons/{type}') {
            $page = match ($request->route('type')) {
                'customers' => 'reports/sales',
                'suppliers' => 'reports/purchases',
                default => null,
            };
            $supplierForm = $request->route('type') === 'suppliers'
                && array_intersect(['purchases/create', 'purchase-orders/create', 'purchase-quotations/create', 'expenses/create', 'fixed-asset/purchases/create'], $pages)
                && $request->user('web')->canAccessSuppliers(true);
            abort_unless((in_array($page, $pages, true) || $supplierForm) && $request->user('web')->establishment_id, 403);
            $request->validate(['input' => 'required|string|max:150']);
            return true;
        }
        if (!$request->isMethod('GET') || !preg_match(
            '~^(reports/(sales|purchases|fixed-asset-purchases|quotations|sale-notes))/(records|filter|excel|pdf|pdf-simple)$~D',
            $request->route()->uri(), $parts
        )) {
            return false;
        }
        abort_if($parts[3] === 'pdf-simple' && $parts[2] !== 'sales', 403);
        $user = $request->user('web');
        $branch = $user->establishment_id;
        abort_unless($branch && in_array($parts[1], $pages, true), 403);
        // session_user_id is reserved for server-side jobs. ReportTrait reads the
        // global request too, so do not pass through user-controlled job inputs.
        abort_if($request->has('session_user_id') || $request->getContent() !== '', 403);
        abort_if($request->filled('establishment_id') && $request->input('establishment_id') !== (string) $branch, 403);
        if ($parts[3] === 'filter') {
            return true;
        }

        self::validatePeriod($request);
        $ids = $request->input('user_id');
        if (is_string($ids) && str_starts_with($ids, '[')) {
            $ids = json_decode($ids, true);
            abort_unless(is_array($ids) && array_is_list($ids), 422);
        }
        if ($ids !== null) {
            $ids = (array) $ids;
            foreach ($ids as $id) {
                abort_unless((is_int($id) || is_string($id)) && preg_match('/^[1-9][0-9]{0,17}$/D', $id), 422);
                abort_if($user->type === 'seller' && (int) $id !== $user->id, 403);
            }
        }
        abort_if($user->type === 'seller' && $request->filled('seller_id')
            && (int) $request->input('seller_id') !== $user->id, 403);
        $request->merge([
            'establishment_id' => $branch,
            'user_id' => $ids ? json_encode(array_values($ids)) : null,
            'type_person' => in_array($parts[2], ['sales', 'quotations', 'sale-notes'], true) ? 'customers' : 'suppliers',
        ]);
        return true;
    }

    private static function verifyWarehouse(string $warehouse, int $branch): void
    {
        abort_unless($warehouse === 'all' || (preg_match('/^[1-9][0-9]{0,17}$/D', $warehouse)
            && \Modules\Inventory\Models\Warehouse::where('establishment_id', $branch)->whereKey($warehouse)->exists()), 403);
    }

    private static function validatePeriod(Request $request): void
    {
        $request->validate([
            'period' => 'required|in:date,between_dates,month,between_months',
            'date_start' => 'required_if:period,date,between_dates|nullable|date_format:Y-m-d',
            'date_end' => 'required_if:period,between_dates|nullable|date_format:Y-m-d',
            'month_start' => 'required_if:period,month,between_months|nullable|date_format:Y-m',
            'month_end' => 'required_if:period,between_months|nullable|date_format:Y-m',
            'page' => 'nullable|integer|min:1|max:100000',
            'user_type' => 'nullable|in:CREADOR,VENDEDOR',
            'seller_id' => 'nullable|integer|min:1',
            'person_id' => 'nullable|integer|min:1',
            'state_type_id' => 'nullable|string|max:10',
            'document_type_id' => 'nullable|string|max:32',
        ]);
        $period = $request->input('period');
        $key = str_contains($period, 'month') ? 'month' : 'date';
        $from = $request->input($key.'_start');
        if (str_starts_with($period, 'between_')) {
            abort_if($request->input($key.'_end') < $from, 422);
        }
    }
}
