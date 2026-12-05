<?php

namespace Modules\Accounting\Http\Controllers;

use Illuminate\Http\Request;
use Modules\Accounting\Services\{SabBookLink, SabSourceReader};
use Modules\Accounting\Models\SourceDocument;
final class SabController extends \App\Http\Controllers\Controller
{
    public function __construct(private SabSourceReader $reader)
    {
    }
    public function status(): array
    {
        return ['data' => $this->reader->status()];
    }
    public function connection(Request $request, SabBookLink $link): array
    {
        return ['data' => $link->show($request->user())];
    }

    public function changeConnection(Request $request, SabBookLink $link): array
    {
        $input = $request->validate([
            'source_id' => ['present', 'nullable', 'string', 'integer', 'max:' . PHP_INT_MAX, 'regex:/^[1-9][0-9]{0,18}$/D'],
            'review_token' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        return ['data' => $link->change($request->user()->id, $input['source_id'], $input['review_token'], $input['reason'])];
    }

    public function index(Request $r, string $company, string $kind): array
    {
        $v = $r->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d', 'page' => 'nullable|integer|min:1|max:100000']);
        return $this->reader->listing($kind, $v);
    }
    public function show(Request $r, string $company, string $kind, int $id): array
    {
        $snapshot = $kind === 'purchases' ? $this->reader->visiblePurchase($id) : $this->reader->snapshot($kind, $id);
        if ($snapshot === null) { throw new \Modules\Accounting\Domain\ApiProblem('SOURCE_NOT_FOUND', 'El documento no está disponible para este libro.', 404); }
        if (in_array($kind, ['sales', 'sale_notes'], true) && !\Modules\Accounting\Domain\NativeDocumentAttribution::matched($snapshot['source_attribution'] ?? null)) { throw new \Modules\Accounting\Domain\ApiProblem('SOURCE_NOT_FOUND', 'El documento no está disponible para este libro.', 404); }
        return ['data' => $snapshot];
    }
    public function receive(Request $r, string $company, string $kind, int $id): array
    {
        return $this->reader->receive($kind, $id, $r->user()->id);
    }
    public function documents(): mixed
    {
        return SourceDocument::orderByDesc('created_at')->paginate(25);
    }
}
