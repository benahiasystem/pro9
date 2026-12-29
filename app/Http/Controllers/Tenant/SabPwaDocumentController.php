<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\Dispatch;
use App\Models\Tenant\Document;
use App\Models\Tenant\Purchase;
use App\Models\Tenant\Quotation;
use App\Models\Tenant\SaleNote;
use App\Services\Fiscal\DeliveryOrderInput;
use App\Support\Exact\Decimal;
use Illuminate\Http\Request;
use Modules\Order\Models\OrderNote;

final class SabPwaDocumentController
{
    public const DOCUMENTS = [
        'entregas' => Dispatch::class,
        'pedidos' => OrderNote::class,
        'cotizaciones' => Quotation::class,
        'notas-venta' => SaleNote::class,
        'facturas' => Document::class,
        'compras' => Purchase::class,
    ];

    public function records(Request $request, string $document)
    {
        $data = $request->validate([
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from',
            'number' => ['nullable', 'string', 'regex:/^[0-9]{1,15}$/D'],
            'page' => 'required|integer|min:1|max:100000',
            'detail' => 'nullable|integer|min:1',
        ]);
        $user = $request->user();
        abort_unless($user->establishment_id, 403);
        $delivery = $document === 'entregas';
        $model = self::DOCUMENTS[$document];
        $query = $model::query()->withoutEagerLoads()
            ->where('establishment_id', $user->establishment_id)
            ->whereBetween('date_of_issue', [$data['from'], $data['to']]);
        if ($delivery) {
            DeliveryOrderInput::authorize((int) $user->establishment_id);
            $query->where('document_type_id', '09');
        } else {
            $query->whereTypeUser();
            if ($document === 'facturas') {
                $query->whereIn('document_type_id', ['01', '07', '08']);
            }
        }

        // Resolve details through the same tenant, branch and seller restrictions.
        if (isset($data['detail'])) {
            $record = $query->findOrFail($data['detail']);
            $lines = $record->items()->withoutEagerLoads()->orderBy('id')
                ->simplePaginate(30, ['*'], 'page', $data['page']);
            return response()->json([
                'rows' => $lines->getCollection()->map(static fn ($line) => [
                    'name' => $line->item->description ?? '',
                    'unit' => $line->item->unit_type_id ?? '',
                    'quantity' => Decimal::format(Decimal::read($line, 'quantity'), 12, '.', ''),
                ]),
                'more' => $lines->hasMorePages(),
            ]);
        }
        if (isset($data['number'])) {
            $column = in_array($document, ['pedidos', 'cotizaciones'], true) ? 'id' : 'number';
            if ($delivery || $document === 'facturas') {
                $query->whereFiscalIdentifiers(null, $data['number']);
            } else {
                $query->where($column, (int) $data['number']);
            }
        }
        $page = $query->with('state_type:id,description')->orderByDesc('date_of_issue')->orderByDesc('id')
            ->simplePaginate(20, ['*'], 'page', $data['page']);

        return response()->json([
            'rows' => $page->getCollection()->map(static fn ($row) => [
                'id' => $row->id,
                'date' => $row->date_of_issue->format('Y-m-d'),
                'number' => $row->number_full,
                'name' => $document === 'compras' ? ($row->supplier->name ?? '') : ($row->customer->name ?? ''),
                'type' => $document === 'facturas' ? match ($row->document_type_id) {
                    '01' => 'Factura', '07' => 'Nota de crédito', '08' => 'Nota de débito',
                } : null,
                'state' => $row->state_type?->description,
                'currency' => $delivery ? null : $row->currency_type_id,
                'total' => $delivery ? null : Decimal::format(Decimal::read($row, 'total'), 2, '.', ''),
            ]),
            'more' => $page->hasMorePages(),
            'lifetime' => max(1, (int) config('session.lifetime')) * 60,
        ]);
    }
}
