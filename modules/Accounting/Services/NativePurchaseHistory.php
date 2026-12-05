<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Domain\SourceOrigin;

use App\Models\Tenant\User;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, NativeDocumentAttribution, Permissions};
use Modules\Accounting\Models\{Company, SourceDocument, SourceVersion};
use Modules\Accounting\Support\{NativeSourceObservation, TenantDB as DB};

final class NativePurchaseHistory
{
    public function __construct(
        private NativeChangeStream $stream,
        private SabSourceReader $source,
        private PurchaseClaimLedger $claims,
        private SourceHistoryService $history
    ) {}

    public function listing(string $documentId, int $revision, int $userId, ?string $beforeEvent): array
    {
        return DB::readSnapshot(function () use ($documentId, $revision, $userId, $beforeEvent) {
            $context = app(CompanyContext::class);
            $actor = User::without('establishment')->whereKey($userId)->where('active', true)->where('locked', false)->first();
            if (!$actor) {
                throw new ApiProblem('FORBIDDEN_ACTION', 'La cuenta no puede consultar la evidencia de este libro.', 403);
            }
            app(Permissions::class)->require($actor, 'audit');
            $book = Company::where('id', $context->id())->where('organization_id', $context->organizationId())->where('active', true)->firstOrFail();
            return $context->run($book, function () use ($book, $documentId, $revision, $beforeEvent) {
                $receipt = SourceDocument::whereKey($documentId)->whereIn('origin', [SourceOrigin::LEGACY, SourceOrigin::CURRENT])->where('source_instance_id', SourceOrigin::INSTANCE)->firstOrFail();
                if (!preg_match('/^purchases:([1-9][0-9]{0,9})$/D', (string) $receipt->source_id, $native) || (int) $native[1] > 4294967295) {
                    throw new ApiProblem('NATIVE_PURCHASE_HISTORY_UNAVAILABLE', 'El documento no tiene historial de compras de SAB.', 404);
                }
                $link = $this->source->reconciliationLink();
                $taxId = NativeDocumentAttribution::canonicalTaxId($book->tax_id);
                if ($taxId === null || $taxId !== NativeDocumentAttribution::canonicalTaxId($link['tax_id']) ||
                    (string) $receipt->source_company_id !== $link['id']) {
                    throw new ApiProblem('SOURCE_BINDING_CHANGED', 'El origen del documento no coincide con el vínculo vigente de SAB.', 409);
                }
                $version = SourceVersion::where('source_document_id', $receipt->id)->where('revision', $revision)->firstOrFail();
                $snapshot = $version->snapshot ?? [];
                if ($this->history->integrity($version)['state'] !== 'verified' || !is_array($snapshot) || !NativeSourceObservation::verified($snapshot) ||
                    ($snapshot['source_id'] ?? null) !== $receipt->source_id ||
                    ($snapshot['source_attribution']['assessment']['book_tax_id'] ?? null) !== $taxId) {
                    throw $this->unverified();
                }
                $reference = $snapshot['purchase_review'] ?? [];
                $decision = collect($this->claims->state((int) $native[1])['events'])->first(
                    fn($event) => $event['id'] === ($reference['event_id'] ?? null) && $event['action'] === 'accredit' &&
                        $event['organization_id'] === $book->organization_id && $event['company_id'] === $book->id
                );
                if (!$decision || $decision['integrity_hash'] !== ($reference['event_hash'] ?? null) ||
                    $decision['evidence']['observation_hash'] !== ($reference['observation_hash'] ?? null)) {
                    throw $this->unverified();
                }
                $case = $decision['evidence']['case_snapshot'];
                if ($case['source_identity'] !== $receipt->source_id || $case['source_company_id'] !== $link['id'] || $case['book_tax_id'] !== $taxId) {
                    throw $this->unverified();
                }
                $page = $this->stream->purchaseExcerpt((int) $native[1], $decision, $beforeEvent);
                return ['data' => $page['data'], 'meta' => [...$page['meta'], 'company_id' => $book->id, 'document_id' => $receipt->id, 'revision' => $revision]];
            });
        });
    }

    private function unverified(): ApiProblem
    {
        return new ApiProblem('NATIVE_PURCHASE_HISTORY_IDENTITY', 'La recepción requiere una decisión vinculada a la revisión de SAB.', 409);
    }
}
