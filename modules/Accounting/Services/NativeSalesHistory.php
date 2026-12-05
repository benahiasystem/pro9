<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Domain\SourceOrigin;

use App\Models\Tenant\User;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, NativeDocumentAttribution, Permissions};
use Modules\Accounting\Models\{Company, SourceDocument};
use Modules\Accounting\Support\{NativeSourceObservation, TenantDB as DB};

final class NativeSalesHistory
{
    public function __construct(private NativeChangeStream $stream, private SabSourceReader $source)
    {
    }

    public function listing(string $documentId, int $userId, ?string $beforeEvent): array
    {
        return DB::readSnapshot(function () use ($documentId, $userId, $beforeEvent) {
            $context = app(CompanyContext::class);
            $actor = User::without('establishment')->whereKey($userId)->where('active', true)->where('locked', false)->first();
            if (!$actor) {
                throw new ApiProblem('FORBIDDEN_ACTION', 'La cuenta no puede consultar la evidencia de este libro.', 403);
            }
            app(Permissions::class)->require($actor, 'audit');
            $book = Company::where('id', $context->id())->where('organization_id', $context->organizationId())->where('active', true)->firstOrFail();
            return $context->run($book, function () use ($book, $documentId, $beforeEvent) {
                $receipt = SourceDocument::whereKey($documentId)->whereIn('origin', [SourceOrigin::LEGACY, SourceOrigin::CURRENT])->where('source_instance_id', SourceOrigin::INSTANCE)->firstOrFail();
                if (!preg_match('/^documents:([1-9][0-9]{0,9})$/D', (string) $receipt->source_id, $native) || (int) $native[1] > 4294967295) {
                    throw new ApiProblem('NATIVE_SALE_HISTORY_UNAVAILABLE', 'El documento no tiene historial de venta de SAB.', 404);
                }
                $link = $this->source->reconciliationLink();
                $taxId = NativeDocumentAttribution::canonicalTaxId($book->tax_id);
                if ($taxId === null || $taxId !== NativeDocumentAttribution::canonicalTaxId($link['tax_id']) ||
                    (string) $receipt->source_company_id !== $link['id']) {
                    throw new ApiProblem('SOURCE_BINDING_CHANGED', 'El origen del documento no coincide con el vínculo vigente de SAB.', 409);
                }
                $version = app(SourceIncidentService::class)->effectiveObservation($receipt);
                $snapshot = $version->snapshot ?? [];
                $generation = $snapshot['source_generation_hash'] ?? null;
                if ((int) $version->integrity_version !== 2 || !is_array($snapshot) || !NativeSourceObservation::verified($snapshot) ||
                    ($snapshot['source_id'] ?? null) !== $receipt->source_id ||
                    ($snapshot['source_attribution']['assessment']['book_tax_id'] ?? null) !== $taxId ||
                    !NativeDocumentAttribution::matched($snapshot['source_attribution'] ?? null) ||
                    !is_string($generation) || !preg_match('/^[a-f0-9]{64}$/D', $generation)) {
                    throw new ApiProblem('NATIVE_SALE_HISTORY_IDENTITY', 'El antecedente recibido necesita una identidad histórica de venta verificada.', 409);
                }
                $page = $this->stream->saleExcerpt((int) $native[1], $taxId, $generation, $beforeEvent);
                return ['data' => $page['data'], 'meta' => [...$page['meta'], 'company_id' => $book->id, 'document_id' => $receipt->id]];
            });
        });
    }
}
