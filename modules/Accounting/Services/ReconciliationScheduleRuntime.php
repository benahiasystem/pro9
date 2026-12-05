<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Domain\{ApiProblem, CompanyContext, ReconciliationSchedulePlan as Plan};
use Modules\Accounting\Models\Company;
use Modules\Accounting\Support\{TenantDB as DB, ReconciliationHash as H, ReconciliationScheduleClock as Clock, ReconciliationScheduleTenant as Tenant};

/** The native command selects the tenant; every mutation owns its book lock. */
final class ReconciliationScheduleRuntime
{
    public function locked(callable $work): mixed
    {
        if (DB::transactionLevel() !== 0) { throw new ApiProblem('RECONCILIATION_ROOT_TRANSACTION_REQUIRED', 'La ejecución debe iniciar su propia transacción y bloquear el libro.', 409); }
        $context = app(CompanyContext::class);
        return DB::transaction(function () use ($context, $work) {
            $book = Company::where('organization_id', $context->organizationId())->whereKey($context->id())->lockForUpdate()->first();
            if (!$book) { throw new ApiProblem('RECONCILIATION_BOOK_UNAVAILABLE', 'El libro no está disponible.', 404); }
            // Capture the observation boundary before the first ordinary read
            // establishes RR, not after processing previous capture evidence.
            $observed = Clock::now();
            return $context->run($book, fn() => $work($observed));
        }, 5);
    }

    public function authority(array $state): array
    {
        DB::assertReadSnapshot();
        if ($state['state'] !== 'active' || !$state['configuration'] || $state['latest']?->id !== $state['configuration']->id) { throw new ApiProblem('RECONCILIATION_SCHEDULE_INACTIVE', 'La programación no tiene una autorización vigente.', 409); }
        $grant = $state['configuration']; $definition = $grant->definition;
        if (!app(CompanyContext::class)->company()->active) { throw new ApiProblem('RECONCILIATION_BOOK_UNAVAILABLE', 'El libro no está activo.', 409); }
        if (!hash_equals($definition['tenant_key'], Tenant::identity())) { throw new ApiProblem('RECONCILIATION_SCHEDULE_TENANT', 'La autorización pertenece a otra conexión del tenant.', 409); }
        $actor = app(ReconciliationScheduleGrantService::class)->actor($definition['delegated_user']['id'], true, true);
        $source = app(SabSourceReader::class)->reconciliationLink();
        $tax = fn(string $value) => preg_replace('/[^A-Z0-9]/', '', strtoupper($value));
        if (H::content($source) !== H::content($definition['source']) || $tax($definition['book_tax_id']) !== $tax(app(CompanyContext::class)->company()->tax_id)) { throw new ApiProblem('SOURCE_BINDING_CHANGED', 'El vínculo de SAB cambió después de autorizar el plan.', 409); }
        return compact('grant', 'definition', 'actor', 'source');
    }
}
