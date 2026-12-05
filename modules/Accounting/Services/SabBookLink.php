<?php

namespace Modules\Accounting\Services;

use App\Models\Tenant\User;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, NativeDocumentAttribution, Permissions};
use Modules\Accounting\Models\Company;
use Modules\Accounting\Support\TenantDB as DB;

final class SabBookLink
{
    public const SETTINGS = ['source_company_id', 'source_link_revision'];

    public function __construct(private AuditService $audit)
    {
    }

    private function authorize(User $user): void
    {
        if (!$user->active || $user->locked || !$user->isAdmin()) {
            throw new ApiProblem('SAB_LINK_FORBIDDEN', 'La conexión requiere un administrador de SAB.', 403);
        }

        app(Permissions::class)->require($user, 'company');
    }

    private function matches(Company $book, object $source): bool
    {
        $bookRif = NativeDocumentAttribution::canonicalTaxId($book->tax_id);

        return $bookRif !== null && $bookRif === NativeDocumentAttribution::canonicalTaxId($source->number);
    }

    private function describe(Company $book): array
    {
        $sourceId = isset($book->settings['source_company_id']) ? (string) $book->settings['source_company_id'] : null;
        $sources = DB::table('companies')->orderBy('id')->get(['id', 'name', 'number'])
            ->filter(fn(object $source) => $this->matches($book, $source))
            ->map(fn(object $source) => ['id' => (string) $source->id, 'name' => $source->name, 'tax_id' => $source->number])
            ->values()->all();

        return [
            'company_id' => $book->id,
            'source_id' => $sourceId,
            'candidates' => $sources,
            'review_token' => hash('sha256', json_encode([
                $book->id, $book->tax_id, $sourceId, $book->settings['source_link_revision'] ?? null,
            ], JSON_THROW_ON_ERROR)),
        ];
    }

    public function show(User $user): array
    {
        $this->authorize($user);

        return $this->describe(app(CompanyContext::class)->company());
    }

    public function change(int $userId, ?string $sourceId, string $reviewToken, string $reason): array
    {
        return DB::transaction(function () use ($userId, $sourceId, $reviewToken, $reason) {
            $context = app(CompanyContext::class);
            $book = Company::whereKey($context->id())->where('organization_id', $context->organizationId())
                ->where('active', true)->lockForUpdate()->firstOrFail();
            $user = User::without('establishment')->whereKey($userId)->lockForUpdate()->firstOrFail();
            $this->authorize($user);

            $current = $this->describe($book);
            if (!hash_equals($current['review_token'], $reviewToken)) {
                throw new ApiProblem('SAB_LINK_CHANGED', 'El vínculo cambió. Consulta de nuevo la conexión de esta empresa.', 409);
            }
            if ($sourceId === $current['source_id']) {
                return $current;
            }

            if ($sourceId !== null) {
                if ($current['source_id'] !== null) {
                    throw new ApiProblem('SAB_LINK_ALREADY_AUTHORIZED', 'Revoca el vínculo anterior antes de autorizar otro.', 409);
                }
                $source = DB::table('companies')->where('id', $sourceId)->lockForUpdate()->first(['id', 'name', 'number']);
                if (!$source || !$this->matches($book, $source)) {
                    throw new ApiProblem('SAB_LINK_SOURCE_MISMATCH', 'La empresa seleccionada no está disponible con el RIF de este libro.', 422);
                }
            }

            $settings = $book->settings ?? [];
            if ($sourceId === null) {
                unset($settings['source_company_id']);
            } else {
                $settings['source_company_id'] = $sourceId;
            }
            $settings['source_link_revision'] = (string) Str::uuid();
            $book->settings = $settings;
            $book->save();

            $this->audit->record($userId, $sourceId === null ? 'sab.link_revoked' : 'sab.link_authorized', 'company', $book->id, [
                'previous_source_company_id' => $current['source_id'],
                'source_company_id' => $sourceId,
                'revision' => $settings['source_link_revision'],
                'reason' => $reason,
            ]);
            $context->company()->setRawAttributes($book->getAttributes(), true);

            return $this->describe($book);
        }, 5);
    }
}
