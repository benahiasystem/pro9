<?php

namespace Modules\Accounting\Http\Controllers;

use Illuminate\Http\Request;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Models\SourceDocument;
use Modules\Accounting\Services\{DocumentService, OperationService, EntryService, SecurityService};
final class DocumentController extends \App\Http\Controllers\Controller
{
    public function __construct(private DocumentService $service)
    {
    }
    private function input(Request $request): array
    {
        return \Modules\Accounting\Support\DocumentInput::fromArray($request->all());
    }
    private function taxFields(): array
    {
        return \Modules\Accounting\Support\DocumentInput::taxFields();
    }

    private function version(Request $request): int
    {
        $version = trim((string) $request->header('If-Match'), '"');
        if (!preg_match('/^[1-9][0-9]{0,9}$/D', $version)) {
            throw new ApiProblem('VERSION_REQUIRED', 'Se requiere la versión actual del documento.', 428);
        }
        return (int) $version;
    }
    public function index(Request $request): mixed
    {
        $input = $request->validate(['q' => 'nullable|string|max:100', 'status' => 'nullable|in:draft,received,validated,proposed,posted,changed,observed,excluded,opening_antecedent', 'kind' => 'nullable|string|max:40', 'third_party_id' => 'nullable|uuid', 'currency' => 'nullable|in:VES,USD,EUR', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d']);
        $query = SourceDocument::query();
        foreach (['status', 'kind', 'third_party_id', 'currency'] as $field) {
            if (!empty($input[$field])) {
                $query->where($field, $input[$field]);
            }
        }
        if (!empty($input['q'])) {
            $query->where('number', 'like', '%' . $input['q'] . '%');
        }
        if (!empty($input['from'])) {
            $query->where('fiscal_date', '>=', $input['from']);
        }
        if (!empty($input['to'])) {
            $query->where('fiscal_date', '<=', $input['to']);
        }
        $page = $query->orderByDesc('issue_date')->orderByDesc('created_at')->paginate(25);
        $page->setCollection($page->getCollection()->map(fn($document) => $this->service->resource($document)));
        return $page;
    }
    public function show(Request $request, string $company, string $id): array
    {
        return ['data' => $this->service->resource(SourceDocument::findOrFail($id))];
    }
    public function store(Request $request): array
    {
        $input = $this->input($request);
        return ['data' => app(OperationService::class)->execute($request->user()->id, 'document.create', $request->header('Idempotency-Key'), $input, fn() => $this->service->resource($this->service->create($input, $request->user()->id)))];
    }
    public function update(Request $request, string $company, string $id): array
    {
        return ['data' => $this->service->resource($this->service->edit($id, $this->input($request), $this->version($request), $request->user()->id))];
    }
    public function validateDocument(Request $request, string $company, string $id): array
    {
        app(SecurityService::class)->requireVerified($request);
        $input = $request->validate(['source_confirmed' => 'sometimes|boolean', 'fiscal_date' => 'sometimes|required|date_format:Y-m-d', 'received_on' => 'nullable|date_format:Y-m-d', 'related_document_id' => 'nullable|uuid', 'related_reference' => 'nullable|string|max:1000', 'exchange_rate' => 'sometimes|required|string|max:40', 'exchange_date' => 'sometimes|required|date_format:Y-m-d', 'exchange_source' => 'nullable|string|max:255', 'rate_evidence_reference' => 'nullable|string|max:1000', 'tax_explanation' => 'nullable|string|max:2000', 'rate_reason' => 'nullable|string|max:2000', ...$this->taxFields()]);
        $input += $request->validate([
            'non_taxed_vat' => 'sometimes|array|max:4',
            'non_taxed_vat.*' => 'required|array:treatment,base,source_reference',
            'non_taxed_vat.*.treatment' => 'required|in:exempt,exonerated,out_of_scope,export',
            'non_taxed_vat.*.base' => 'required|string|max:40',
            'non_taxed_vat.*.source_reference' => 'required|string|min:5|max:500',
        ]);
        return ['data' => $this->service->resource($this->service->validate($id, $this->version($request), $input, $request->user()->id))];
    }
    public function propose(Request $request, string $company, string $id): array
    {
        $input = $request->validate(['accounting_date' => 'required|date_format:Y-m-d', 'accounts' => 'sometimes|array:counterparty,base,vat,other_taxes,rounding', 'accounts.*' => 'nullable|uuid', 'replace_existing' => 'sometimes|boolean', 'reason' => 'nullable|string|min:10|max:2000']);
        return ['data' => app(EntryService::class)->resource($this->service->propose($id, $this->version($request), $input['accounting_date'], array_filter($input['accounts'] ?? []), $request->user()->id, $input))];
    }
}
