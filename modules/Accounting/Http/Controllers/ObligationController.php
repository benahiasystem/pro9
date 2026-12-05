<?php

namespace Modules\Accounting\Http\Controllers;

use Illuminate\Http\Request;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, Exact};
use Modules\Accounting\Models\{Account, JournalEntry, JournalLine, Obligation};
use Modules\Accounting\Services\{AuditService, OperationService};
use Modules\Accounting\Support\TenantDB as DB;

final class ObligationController extends \App\Http\Controllers\Controller
{
    public function index(Request $request)
    {
        $input = $request->validate([
            'status' => 'nullable|in:external_determination,determined,reconciled',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|required_with:from|after_or_equal:from',
        ]);
        return Obligation::query()
            ->when($input['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($input['from'] ?? null, fn ($query, $date) => $query->where('due_date', '>=', $date))
            ->when($input['to'] ?? null, fn ($query, $date) => $query->where('due_date', '<=', $date))
            ->orderByRaw('due_date IS NULL')->orderBy('due_date')->orderBy('id')->paginate(25);
    }

    public function show(string $company, string $id): array
    {
        return DB::readSnapshot(function () use ($id) {
            $obligation = Obligation::findOrFail($id);
            $reversal = $obligation->journal_entry_id
                ? JournalEntry::where('reversal_of', $obligation->journal_entry_id)->whereNotNull('posted_at')->value('id')
                : null;
            return ['data' => [...$obligation->toArray(), 'journal_entry_reversal_id' => $reversal]];
        });
    }

    public function store(Request $request): array
    {
        $input = $this->input($request);
        $actor = $request->user()->id;
        return ['data' => app(OperationService::class)->execute($actor, 'obligation.create',
            $request->header('Idempotency-Key'), $input, function () use ($input, $actor) {
                $this->validateLinks($input);
                $obligation = Obligation::create([...$input, 'status' => $this->determinationStatus($input)]);
                app(AuditService::class)->record($actor, 'obligation.created', 'obligation', $obligation->id, $obligation->getAttributes());
                return $obligation->toArray();
            })];
    }

    public function update(Request $request, string $company, string $id): array
    {
        $input = $this->input($request);
        return ['data' => DB::transaction(function () use ($request, $id, $input) {
            $obligation = $this->forUpdate($request, $id);
            $before = $obligation->getAttributes();
            $this->validateLinks($input);
            $obligation->update([...$input, 'status' => $this->determinationStatus($input),
                'version' => $obligation->version + 1, 'reconciled_by' => null,
                'reconciled_at' => null, 'reconciliation_reason' => null]);
            $this->auditChange($request, 'obligation.updated', $obligation, $before);
            return $obligation;
        }, 5)];
    }

    public function reconcile(Request $request, string $company, string $id): array
    {
        $input = $request->validate(['reason' => 'required|string|min:10|max:2000']);
        return ['data' => DB::transaction(function () use ($request, $id, $input) {
            $obligation = $this->forUpdate($request, $id);
            if ($obligation->status !== 'determined' || !$obligation->journal_entry_id || $obligation->amount === null) {
                throw new ApiProblem('OBLIGATION_NOT_READY', 'Registra la determinación externa y vincula su comprobante antes de conciliar.', 409);
            }
            $entry = JournalEntry::whereKey($obligation->journal_entry_id)->lockForUpdate()->firstOrFail();
            if (!$entry->posted_at || $entry->reversal_of || JournalEntry::where('reversal_of', $entry->id)->whereNotNull('posted_at')->exists()) {
                throw new ApiProblem('OBLIGATION_ENTRY_INACTIVE', 'Vincula un comprobante contabilizado y vigente.', 409);
            }
            $before = $obligation->getAttributes();
            $obligation->update(['status' => 'reconciled', 'version' => $obligation->version + 1,
                'reconciled_by' => $request->user()->id, 'reconciled_at' => now(),
                'reconciliation_reason' => $input['reason']]);
            $this->auditChange($request, 'obligation.reconciled', $obligation, $before);
            return $obligation;
        }, 5)];
    }

    private function determinationStatus(array $input): string
    {
        return $input['amount'] === null ? 'external_determination' : 'determined';
    }

    private function input(Request $request): array
    {
        $input = $request->validate([
            'name' => 'required|string|max:255',
            'kind' => 'required|string|max:40',
            'source_reference' => 'required|string|max:255',
            'due_date' => 'nullable|date_format:Y-m-d',
            'amount' => 'nullable|string|max:29',
            'notes' => 'nullable|string|max:4000',
            'account_id' => 'nullable|uuid',
            'journal_entry_id' => 'nullable|uuid',
        ]);
        $input += array_fill_keys(['due_date', 'amount', 'notes', 'account_id', 'journal_entry_id'], null);
        if ($input['amount'] !== null) {
            $amount = Exact::of($input['amount']);
            if ($amount->isNegative()) {
                throw new ApiProblem('INVALID_OBLIGATION_AMOUNT', 'El importe determinado no puede ser negativo.');
            }
            $input['amount'] = (string) $amount;
        }
        return $input;
    }

    private function validateLinks(array $input): void
    {
        if ($input['account_id']) {
            Account::where('posting', true)->findOrFail($input['account_id']);
        }
        if ($input['journal_entry_id']) {
            $entry = JournalEntry::findOrFail($input['journal_entry_id']);
            if ($input['account_id'] && !JournalLine::where('journal_entry_id', $entry->id)
                ->where('account_id', $input['account_id'])->exists()) {
                throw new ApiProblem('OBLIGATION_ACCOUNT_MISMATCH', 'La cuenta seleccionada debe formar parte del comprobante vinculado.');
            }
        }
    }

    private function forUpdate(Request $request, string $id): Obligation
    {
        $version = trim((string) $request->header('If-Match'), '"');
        if (!preg_match('/^[1-9][0-9]{0,9}$/D', $version)) {
            throw new ApiProblem('VERSION_REQUIRED', 'Se requiere la versión de la obligación.', 428);
        }
        $company = app(CompanyContext::class);
        DB::table('accounting_companies')->where('id', $company->id())
            ->where('organization_id', $company->organizationId())->lockForUpdate()->first();
        $obligation = Obligation::whereKey($id)->lockForUpdate()->firstOrFail();
        if ((int) $version !== (int) $obligation->version) {
            throw new ApiProblem('VERSION_CONFLICT', 'La obligación cambió. Consulta la versión actual.', 409);
        }
        return $obligation;
    }

    private function auditChange(Request $request, string $action, Obligation $obligation, array $before): void
    {
        app(AuditService::class)->record($request->user()->id, $action, 'obligation', $obligation->id,
            ['before' => $before, 'after' => $obligation->getAttributes()]);
    }
}
