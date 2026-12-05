<?php

namespace Modules\Accounting\Http\Controllers;

use Illuminate\Http\Request;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Models\{Retention, SourceDocument};
use Modules\Accounting\Services\{NativeRetentionSource, OperationService, RetentionAccounting};

final class RetentionController extends \App\Http\Controllers\Controller
{
    public function index(Request $request, string $company, RetentionAccounting $service): array
    {
        $input = $request->validate(['invoice_id' => 'nullable|uuid', 'kind' => 'nullable|in:IVA,ISLR',
            'direction' => 'nullable|in:received,issued', 'status' => 'nullable|in:planned,effective,applied,reversed,superseded',
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d']);
        $query = Retention::query();
        foreach (['kind', 'direction', 'status'] as $field) {
            if (!empty($input[$field])) { $query->where($field, $input[$field]); }
        }
        if (!empty($input['invoice_id'])) { $query->where('source_document_id', $input['invoice_id']); }
        if (!empty($input['from'])) { $query->where('event_date', '>=', $input['from']); }
        if (!empty($input['to'])) { $query->where('event_date', '<=', $input['to']); }
        $page = $query->orderByDesc('event_date')->orderByDesc('id')->paginate(25);
        return $page->through(fn($record) => $service->resource($record))->toArray();
    }

    public function show(Request $request, string $company, string $id, RetentionAccounting $service): array
    {
        return ['data' => $service->resource(Retention::findOrFail($id))];
    }

    public function native(Request $request, string $company, string $invoice, NativeRetentionSource $source): array
    {
        return ['data' => $source->candidates(SourceDocument::findOrFail($invoice))];
    }

    public function prepare(Request $request, string $company, RetentionAccounting $service): array
    {
        $input = $request->validate([
            'invoice_id' => 'required|uuid',
            'retention_id' => 'nullable|uuid',
            'stage' => 'required|in:planned,effective',
            'native_id' => 'nullable|string|regex:/^[1-9][0-9]{0,9}$/D',
            'kind' => 'required_without:native_id|nullable|in:IVA,ISLR',
            'number' => 'nullable|string|max:100',
            'event_date' => 'required_without:native_id|nullable|date_format:Y-m-d',
            'accounting_date' => 'required_if:stage,effective|nullable|date_format:Y-m-d',
            'currency' => 'required_without:native_id|nullable|in:VES,USD',
            'exchange_rate' => 'required_without:native_id|nullable|string|max:40',
            'base_amount' => 'required_without:native_id|nullable|string|max:40',
            'rate_percent' => 'required_without:native_id|nullable|string|max:40',
            'amount' => 'required_without:native_id|nullable|string|max:40',
            'subtrahend' => 'nullable|string|max:40',
            'concept' => 'nullable|string|regex:/^[0-9]{3}$/D',
            'rule_id' => 'required_without:native_id|nullable|uuid',
            'authority_reference' => 'required_without:native_id|nullable|string|min:10|max:1000',
            'evidence_reference' => 'required|string|min:5|max:1000',
            'reason' => 'nullable|string|min:10|max:1000',
        ]);
        $header = trim((string) $request->header('If-Match'), '"');
        if ($header !== '' && !preg_match('/^[1-9][0-9]{0,9}$/D', $header)) {
            throw new ApiProblem('VERSION_REQUIRED', 'Revisa la versión de la retención antes de modificar su propuesta.', 428);
        }
        $version = $header === '' ? null : (int) $header;
        $actor = $request->user()->id;
        return ['data' => app(OperationService::class)->execute($actor, 'retention.prepare', $request->header('Idempotency-Key'),
            [...$input, 'version' => $version], fn() => $service->resource($service->prepare($input, $actor, $version)))];
    }
}
