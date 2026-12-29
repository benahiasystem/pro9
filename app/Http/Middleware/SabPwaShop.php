<?php

namespace App\Http\Middleware;

use App\Models\Tenant\BankAccount;
use App\Models\Tenant\Catalogs\CurrencyType;
use App\Models\Tenant\Configuration;
use App\Models\Tenant\Series;
use App\Services\SeriesResolver;
use Illuminate\Http\Request;
use Modules\Order\Models\ConfigurationMiTiendaPe;

final class SabPwaShop
{
    public static function save(Request $request, callable $next)
    {
        $branch = $request->user('web')->establishment_id;
        abort_unless($request->isJson() && !$request->query->count() && !$request->allFiles(), 422);
        abort_unless($request->input('establishment_id') === $branch, 403);
        $data = $request->validate([
            'id' => 'nullable|integer|min:1',
            'series_document_ft_id' => 'nullable|integer|min:0',
            'currency_type_id' => 'required|string|size:3',
            'payment_destination_id' => 'nullable|integer|min:0',
            'autogenerate' => 'sometimes|boolean|declined',
        ]);
        return (new ConfigurationMiTiendaPe())->getConnection()->transaction(function () use ($request, $next, $branch, $data) {
            // Serializa también el primer registro de la integración de empresa.
            Configuration::lockForUpdate()->firstOrFail();
            $current = ConfigurationMiTiendaPe::lockForUpdate()->first();
            abort_unless(($data['id'] ?? null) === $current?->id && !$current?->autogenerate
                && (!$current?->establishment_id || $current->establishment_id === $branch), 403);
            CurrencyType::where('active', true)->findOrFail($data['currency_type_id']);
            if (!empty($data['series_document_ft_id'])) {
                app(SeriesResolver::class)->applyContext(Series::where('establishment_id', $branch)
                    ->where('document_type_id', '01'))->findOrFail($data['series_document_ft_id']);
            }
            if (!empty($data['payment_destination_id'])) {
                BankAccount::where('status', 1)->where('establishment_id', $branch)
                    ->where('currency_type_id', $data['currency_type_id'])->findOrFail($data['payment_destination_id']);
            }
            $request->replace([
                'establishment_id' => $branch, 'autogenerate' => false,
                'currency_type_id' => $data['currency_type_id'],
                'series_document_ft_id' => $data['series_document_ft_id'] ?? null,
                'payment_destination_id' => $data['payment_destination_id'] ?? null,
            ]);
            return $next($request);
        });
    }
}
