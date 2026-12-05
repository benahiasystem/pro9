<?php

namespace Modules\Accounting\Services;

use App\Models\Tenant\User;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, Permissions};
use Modules\Accounting\Models\{ReconciliationTask, ReconciliationRun, ReconciliationTaskReview, OperationResult};
use Modules\Accounting\Support\{TenantDB as DB, ReconciliationHash, ReconciliationTaskReviewHash};

/** Decisions explain evidence; they never receive sources or post financial effects. */
final class ReconciliationTaskService
{
    private const CLASSIFICATIONS = ['investigating', 'pending_action', 'explained_exception'];
    private const MAX_DECISIONS = 100;
    private array $runs = [];
    private ?string $pinnedRun = null;

    private function clearRuns(): void { $this->runs = []; $this->pinnedRun = null; }

    private function run(string $id): array
    {
        if (isset($this->runs[$id])) { return $this->runs[$id]; }
        // A page may contain 100 tasks confirmed in 100 different large cuts.
        // Keep the original and only one other verified dataset in memory.
        if (count($this->runs) >= 2) { foreach (array_keys($this->runs) as $key) { if ($key !== $this->pinnedRun) { unset($this->runs[$key]); break; } } }
        return $this->runs[$id] = app(ReconciliationService::class)->evidence($id);
    }

    private function actor(int $id): User
    {
        $actor = User::without('establishment')->whereKey($id)->where('active', true)->where('locked', false)->first();
        if (!$actor) { throw new ApiProblem('FORBIDDEN_ACTION', 'La cuenta no puede revisar tareas de conciliación.', 403); }
        foreach (['review', 'audit'] as $permission) { app(Permissions::class)->require($actor, $permission); }
        return $actor;
    }

    private function target(string $id, bool $lock = false): array
    {
        $task = ($lock ? ReconciliationTask::lockForUpdate() : ReconciliationTask::query())->findOrFail($id);
        $this->pinnedRun ??= $task->run_id;
        $data = $this->run($task->run_id); $record = collect($data['records'])->firstWhere('identity', $task->source_identity);
        if (!$record || $record['task_id'] !== $task->id || $record['evidence_hash'] !== $task->evidence_hash) { throw $this->invalid(); }
        return [$task, $data['run'], $record];
    }

    private function invalid(): ApiProblem
    {
        return new ApiProblem('RECONCILIATION_TASK_INTEGRITY', 'La tarea o sus decisiones no conservan la evidencia completa. Mantén las identidades de sus envíos y revisa la recuperación.', 409);
    }

    private function basis(ReconciliationTask $task, ReconciliationRun $run): array
    {
        return ['organization_id' => $task->organization_id, 'company_id' => $task->company_id, 'task_id' => $task->id, 'run_id' => $run->id, 'manifest_hash' => $run->manifest_hash, 'source_identity' => $task->source_identity, 'page_number' => $task->page_number, 'evidence_hash' => $task->evidence_hash];
    }

    private function initial(): array
    {
        return ['status' => 'open', 'version' => 1, 'reason' => null, 'reviewed_by' => null, 'reviewed_by_name' => null, 'reviewed_at' => null, 'confirmation_run_id' => null];
    }

    private function projection(ReconciliationTask $task): array
    {
        return [...$task->only(['status', 'version', 'reason', 'reviewed_by', 'reviewed_by_name', 'confirmation_run_id']), 'reviewed_at' => $task->reviewed_at?->format('Y-m-d H:i:s')];
    }

    private function same(mixed $a, mixed $b): bool { return ReconciliationHash::content($a) === ReconciliationHash::content($b); }

    private function payload(string $id, int $version, string $action, array $input): array
    {
        $common = ['task_id' => $id, 'task_version' => $version, 'action' => $action, 'manifest_hash' => $input['manifest_hash'] ?? null, 'evidence_hash' => $input['evidence_hash'] ?? null, 'reason' => trim($input['reason'] ?? '')];
        return $common + ($action === 'review' ? ['classification' => $input['classification'] ?? null] : ['review_id' => $input['review_id'] ?? null, 'confirmation_run_id' => $input['confirmation_run_id'] ?? null, 'confirmation_manifest_hash' => $input['confirmation_manifest_hash'] ?? null]);
    }

    /** Same source and evaluated dimensions; disappearance or unknowns cannot prove correction. */
    private function confirmation(ReconciliationTask $task, ReconciliationRun $original, array $before, ReconciliationRun $next): array
    {
        $problem = fn($code, $message) => ['eligible' => false, 'code' => $code, 'message' => $message];
        $data = $this->run($next->id); $prior = $this->run($original->id);
        $nextCoverage = $data['manifest']['coverage'];
        $priorCoverage = $prior['manifest']['coverage'];
        // Matched reversal counts are results, while their basis defines coverage.
        unset($nextCoverage['payment_reversals']['matched'], $priorCoverage['payment_reversals']['matched']);
        if ($next->source_company_id !== $original->source_company_id || $next->from_date !== $original->from_date || $next->to_date !== $original->to_date || $next->sequence <= $original->sequence || !$this->same($nextCoverage, $priorCoverage) || $data['manifest']['format'] !== $prior['manifest']['format'] || empty($data['manifest']['capture_complete'])) {
            return $problem('RECONCILIATION_SCOPE_DIFFERS', 'El corte no conserva el mismo vínculo, intervalo y cobertura evaluada.');
        }
        $after = collect($data['records'])->firstWhere('identity', $task->source_identity);
        if (!$after || $after['kind'] !== $before['kind'] || $after['source_kind'] !== $before['source_kind'] || $after['issues'] || !$after['metrics']) { return $problem('RECONCILIATION_DIFFERENCES_REMAIN', 'La identidad debe seguir evaluada en el corte posterior, con sus diferencias corregidas y magnitudes comprobables.'); }
        if (isset($before['native_sales_replay']) &&
            (($after['native_sales_replay']['state'] ?? null) !== 'aligned' ||
                ($before['native_sales_replay']['generation'] ?? null) !== ($after['native_sales_replay']['generation'] ?? null) ||
                ($prior['manifest']['native_sales_replay']['baseline_reference'] ?? null) !== ($data['manifest']['native_sales_replay']['baseline_reference'] ?? null))) {
            return $problem('RECONCILIATION_REPLAY_NOT_COMPARABLE', 'La corrección requiere una cabecera comprobada contra la misma línea base de ventas.');
        }
        $oldHeader = $before['current'] ?? $before['received'] ?? null; $newHeader = $after['current'] ?? $after['received'] ?? null;
        if ($before['kind'] === 'document') {
            foreach (['source_id', 'issue_date', 'currency', 'document_type'] as $field) {
                if (!is_string($oldHeader[$field] ?? null) || $oldHeader[$field] === '' || $oldHeader[$field] !== ($newHeader[$field] ?? null)) { return $problem('RECONCILIATION_DIMENSIONS_CHANGED', 'Cambió la fecha, moneda, tipo o identidad evaluada. Documenta el cambio de alcance; no se confirma como una corrección comparable.'); }
            }
        }
        $anchors = [];
        foreach ($after['metrics'] as $metric) {
            if (!in_array($metric['currency'] ?? null, ['VES', 'USD'], true) || in_array(null, $metric['amounts'], true)) { return $problem('RECONCILIATION_AMOUNTS_UNKNOWN', 'El corte posterior conserva magnitudes sin verificar.'); }
            $anchors[ReconciliationHash::content(\Illuminate\Support\Arr::only($metric, ['scope', 'basis', 'date', 'currency', 'source_kind', 'type']))] = true;
        }
        if (!$before['metrics']) { return $problem('RECONCILIATION_NOT_COMPARABLE', 'El antecedente no conserva dimensiones suficientes para confirmar la corrección.'); }
        foreach ($before['metrics'] as $metric) {
            if (!in_array($metric['currency'] ?? null, ['VES', 'USD'], true) || !isset($anchors[ReconciliationHash::content(\Illuminate\Support\Arr::only($metric, ['scope', 'basis', 'date', 'currency', 'source_kind', 'type']))])) { return $problem('RECONCILIATION_DIMENSIONS_CHANGED', 'El corte posterior dejó de evaluar una de las magnitudes o fechas originales.'); }
        }
        return ['eligible' => true, 'run_id' => $next->id, 'manifest_hash' => $next->manifest_hash, 'sequence' => $next->sequence, 'evidence_hash' => $after['evidence_hash'], 'source_identity' => $task->source_identity];
    }

    /** Verify immutable history; optionally require its complete mutable projection. */
    private function chain(ReconciliationTask $task, ReconciliationRun $run, array $record, ?int $through = null, bool $projection = true): array
    {
        try {
            $rows = ReconciliationTaskReview::where('task_id', $task->id)->when($through !== null, fn($q) => $q->where('version_after', '<=', $through))->orderBy('version_after')->limit(self::MAX_DECISIONS + 1)->get();
            if ($rows->count() > self::MAX_DECISIONS) { throw new \RuntimeException(); }
            $state = $this->initial(); $previous = null; $basis = $this->basis($task, $run);
            foreach ($rows as $row) {
                $operation = $row->evidence['operation'] ?? null;
                if (!is_array($operation) || !is_string($operation['key'] ?? null) || !preg_match('/^[a-zA-Z0-9_.:-]{8,100}$/D', $operation['key']) || !$this->same($operation, ['key' => $operation['key'], 'action' => 'source.task.' . $row->action, 'user_id' => $row->reviewed_by])) { throw new \RuntimeException(); }
                if (!hash_equals($row->integrity_hash, ReconciliationTaskReviewHash::digest($row->getRawOriginal())) || $row->run_id !== $run->id || $row->version_before !== $state['version'] || $row->version_after !== $state['version'] + 1 || $row->previous_review_id !== $previous?->id || $row->previous_hash !== $previous?->integrity_hash || $row->review_after_sequence < $run->sequence || !in_array($row->classification, self::CLASSIFICATIONS, true) || $row->reason !== trim($row->reason) || mb_strlen($row->reason) < 10 || mb_strlen($row->reason) > 2000 || !$this->same($basis, $row->evidence['basis']) || !$this->same($state, $row->evidence['before']) || $row->created_at->format('Y-m-d H:i:s') !== $row->updated_at->format('Y-m-d H:i:s')) { throw new \RuntimeException(); }
                if ($row->action === 'review') {
                    if (!in_array($state['status'], ['open', 'reviewed'], true) || $row->confirmation_run_id !== null || $row->evidence['confirmation'] !== null || ($previous && $row->review_after_sequence < $previous->review_after_sequence)) { throw new \RuntimeException(); }
                    $request = $this->payload($task->id, $state['version'], 'review', ['manifest_hash' => $run->manifest_hash, 'evidence_hash' => $task->evidence_hash, 'reason' => $row->reason, 'classification' => $row->classification]);
                } elseif ($row->action === 'confirm') {
                    if ($state['status'] !== 'reviewed' || !$previous || $previous->action !== 'review' || !$row->confirmation_run_id || $row->classification !== $previous->classification || $row->review_after_sequence !== $previous->review_after_sequence) { throw new \RuntimeException(); }
                    $next = $this->run($row->confirmation_run_id)['run']; $confirmation = $this->confirmation($task, $run, $record, $next);
                    if (!$confirmation['eligible'] || $next->sequence <= $previous->review_after_sequence || !$this->same($confirmation, $row->evidence['confirmation'])) { throw new \RuntimeException(); }
                    $request = $this->payload($task->id, $state['version'], 'confirm', ['manifest_hash' => $run->manifest_hash, 'evidence_hash' => $task->evidence_hash, 'reason' => $row->reason, 'review_id' => $previous->id, 'confirmation_run_id' => $next->id, 'confirmation_manifest_hash' => $next->manifest_hash]);
                } else { throw new \RuntimeException(); }
                $state = ['status' => $row->action === 'review' ? 'reviewed' : 'confirmed', 'version' => $row->version_after, 'reason' => $row->reason, 'reviewed_by' => $row->reviewed_by, 'reviewed_by_name' => $row->reviewed_by_name, 'reviewed_at' => $row->created_at->format('Y-m-d H:i:s'), 'confirmation_run_id' => $row->confirmation_run_id];
                if (!$this->same($state, $row->evidence['after']) || !$this->same($request, $row->request_payload)) { throw new \RuntimeException(); }
                $previous = $row;
            }
            if (($through !== null && $state['version'] !== $through) || ($projection && !$this->same($state, $this->projection($task)))) { throw new \RuntimeException(); }
            return ['state' => $state, 'rows' => $rows, 'last' => $previous];
        } catch (\Throwable) { throw $this->invalid(); }
    }

    private function latest(ReconciliationRun $run): ?ReconciliationRun
    {
        return ReconciliationRun::where('source_company_id', $run->source_company_id)->where('from_date', $run->from_date)->where('to_date', $run->to_date)->orderByDesc('sequence')->first();
    }

    private function history(ReconciliationTaskReview $row): array
    {
        return [...$row->only(['id', 'action', 'classification', 'reason', 'version_before', 'version_after', 'review_after_sequence', 'reviewed_by_name', 'confirmation_run_id', 'integrity_hash', 'previous_hash']), 'operation_key' => $row->evidence['operation']['key'], 'confirmation_manifest_hash' => $row->evidence['confirmation']['manifest_hash'] ?? null, 'created_at' => $row->created_at->setTimezone('America/Caracas')->toIso8601String()];
    }

    public function show(string $id): array
    {
        $this->clearRuns();
        try {
            return DB::readSnapshot(function () use ($id) {
                [$task, $run, $record] = $this->target($id); $chain = $this->chain($task, $run, $record); $candidate = null;
                if ($chain['state']['status'] === 'reviewed') {
                    $latest = $this->latest($run);
                    $candidate = !$latest || $latest->sequence <= $chain['last']->review_after_sequence ? ['eligible' => false, 'code' => 'RECONCILIATION_NEW_CUT_REQUIRED', 'message' => 'Conserva un corte del mismo intervalo después de esta revisión.'] : [...$this->confirmation($task, $run, $record, $latest), 'run_id' => $latest->id, 'manifest_hash' => $latest->manifest_hash, 'sequence' => $latest->sequence];
                }
                return ['company_id' => $task->company_id, 'task' => [...$task->only(['id', 'run_id', 'source_identity', 'page_number', 'evidence_hash', 'title']), ...$chain['state'], 'reviewed_at' => $task->reviewed_at?->setTimezone('America/Caracas')->toIso8601String()], 'manifest_hash' => $run->manifest_hash, 'record' => $record, 'integrity' => 'verified', 'decisions' => $chain['rows']->map(fn($row) => $this->history($row))->all(), 'confirmation_candidate' => $candidate, 'comparison_complete' => false];
            });
        } finally { $this->clearRuns(); }
    }

    /** A manifest's original differences stay frozen while task treatment evolves. */
    public function summaries($tasks, ReconciliationRun $run, array $records): array
    {
        $this->pinnedRun = $run->id;
        $this->runs = [$run->id => ['run' => $run, 'manifest' => $run->manifest, 'records' => $records]];
        try {
            $byIdentity = collect($records)->keyBy('identity');
            return $tasks->map(function ($task) use ($run, $byIdentity) { $chain = $this->chain($task, $run, $byIdentity[$task->source_identity]); return [...$task->only(['id', 'source_identity', 'page_number', 'evidence_hash']), ...$chain['state'], 'reviewed_at' => $task->reviewed_at?->setTimezone('America/Caracas')->toIso8601String(), 'classification' => $chain['last']?->classification, 'integrity' => 'verified']; })->all();
        } finally { $this->clearRuns(); }
    }

    public function decide(string $id, int $version, string $action, array $input, int $user, ?string $key): array
    {
        if (DB::transactionLevel() !== 0) { throw new ApiProblem('RECONCILIATION_ROOT_TRANSACTION_REQUIRED', 'La revisión debe bloquear el libro antes de establecer su vista consistente.', 409); }
        if (!in_array($action, ['review', 'confirm'], true) || $version < 1) { throw new ApiProblem('RECONCILIATION_TASK_INPUT', 'Selecciona una acción y versión válidas.'); }
        $payload = $this->payload($id, $version, $action, $input);
        if (mb_strlen($payload['reason']) < 10 || mb_strlen($payload['reason']) > 2000 || ($action === 'review' && !in_array($payload['classification'], self::CLASSIFICATIONS, true))) { throw new ApiProblem('RECONCILIATION_TASK_INPUT', 'Clasifica el tratamiento y explica un motivo entre 10 y 2000 caracteres.'); }
        $this->clearRuns();
        try {
            return DB::readSnapshot(function () use ($id, $version, $action, $payload, $user, $key) {
                $book = DB::table('accounting_companies')->where('organization_id', app(CompanyContext::class)->organizationId())->where('id', app(CompanyContext::class)->id())->lockForUpdate()->first();
                if (!$book) { throw new ApiProblem('RECONCILIATION_BOOK_UNAVAILABLE', 'El libro ya no está disponible.', 404); }
                $actor = $this->actor($user);
                return app(OperationService::class)->execute($user, 'source.task.' . $action, $key, $payload, function () use ($id, $version, $action, $payload, $user, $actor, $key) {
                    [$task, $run, $record] = $this->target($id, true); $chain = $this->chain($task, $run, $record);
                    if ($task->version !== $version) { throw new ApiProblem('VERSION_CONFLICT', 'La tarea cambió. Conserva el motivo y revisa sus decisiones actuales.', 412); }
                    if ($payload['manifest_hash'] !== $run->manifest_hash || $payload['evidence_hash'] !== $task->evidence_hash) { throw new ApiProblem('RECONCILIATION_TASK_BASIS_CHANGED', 'La solicitud no corresponde a la evidencia revisada.', 409); }
                    if ($chain['rows']->count() >= self::MAX_DECISIONS) { throw new ApiProblem('RECONCILIATION_TASK_HISTORY_LIMIT', 'La tarea conserva 100 decisiones. Continúa el tratamiento en una tarea de un corte posterior, sin eliminar su historia.', 409); }
                    if ($task->status === 'confirmed' || ($action === 'confirm' && $task->status !== 'reviewed')) { throw new ApiProblem('RECONCILIATION_TASK_TRANSITION', 'Documenta primero la revisión; una confirmación histórica no se sobrescribe.', 409); }
                    $confirmation = null; $classification = $payload['classification'] ?? $chain['last']?->classification; $sequence = (int) ReconciliationRun::max('sequence');
                    if ($action === 'confirm') {
                        $latest = $this->latest($run);
                        if ($payload['review_id'] !== $chain['last']->id || !$latest || $payload['confirmation_run_id'] !== $latest->id || $payload['confirmation_manifest_hash'] !== $latest->manifest_hash || $latest->sequence <= $chain['last']->review_after_sequence) { throw new ApiProblem('RECONCILIATION_NEW_CUT_REQUIRED', 'Selecciona el último corte del mismo intervalo conservado después de esta revisión.', 409); }
                        $confirmation = $this->confirmation($task, $run, $record, $latest);
                        if (!$confirmation['eligible']) { throw new ApiProblem($confirmation['code'], $confirmation['message'], 409); }
                        $sequence = $chain['last']->review_after_sequence;
                    }
                    $time = now('America/Caracas')->toDateTimeString(); $after = ['status' => $action === 'review' ? 'reviewed' : 'confirmed', 'version' => $version + 1, 'reason' => $payload['reason'], 'reviewed_by' => $user, 'reviewed_by_name' => $actor->name, 'reviewed_at' => $time, 'confirmation_run_id' => $confirmation['run_id'] ?? null];
                    $row = new ReconciliationTaskReview(['id' => (string) Str::uuid(), 'task_id' => $task->id, 'run_id' => $run->id, 'previous_review_id' => $chain['last']?->id, 'version_before' => $version, 'version_after' => $version + 1, 'review_after_sequence' => $sequence, 'action' => $action, 'classification' => $classification, 'reason' => $payload['reason'], 'reviewed_by' => $user, 'reviewed_by_name' => $actor->name, 'confirmation_run_id' => $confirmation['run_id'] ?? null, 'request_payload' => $payload, 'evidence' => ['basis' => $this->basis($task, $run), 'operation' => ['key' => $key, 'action' => 'source.task.' . $action, 'user_id' => $user], 'before' => $chain['state'], 'after' => $after, 'confirmation' => $confirmation], 'previous_hash' => $chain['last']?->integrity_hash, 'created_at' => $time, 'updated_at' => $time]);
                    $row->forceFill(['organization_id' => $task->organization_id, 'company_id' => $task->company_id]); $row->integrity_hash = ReconciliationTaskReviewHash::digest($row->getAttributes()); $row->save(); $task->fill($after); $task->save();
                    $this->chain($task->fresh(), $run, $record);
                    app(AuditService::class)->record($user, 'source.reconciliation_task_' . $action, 'reconciliation_task', $id, ['decision_id' => $row->id, 'integrity_hash' => $row->integrity_hash, 'run_id' => $run->id, 'evidence_hash' => $task->evidence_hash, 'classification' => $classification, 'reason' => $payload['reason'], 'confirmation' => $confirmation, 'no_financial_posting' => true]);
                    return $this->receipt($row);
                });
            });
        } finally { $this->clearRuns(); }
    }

    private function receipt(ReconciliationTaskReview $row): array
    {
        return ['company_id' => $row->company_id, 'task_id' => $row->task_id, 'run_id' => $row->run_id, 'manifest_hash' => $row->evidence['basis']['manifest_hash'], 'evidence_hash' => $row->evidence['basis']['evidence_hash'], 'operation_key' => $row->evidence['operation']['key'], 'decision_id' => $row->id, 'integrity_hash' => $row->integrity_hash, 'action' => $row->action, 'version_before' => $row->version_before, 'version_after' => $row->version_after, 'status' => $row->evidence['after']['status'], 'confirmation_run_id' => $row->confirmation_run_id, 'confirmation_manifest_hash' => $row->evidence['confirmation']['manifest_hash'] ?? null];
    }

    public function confirmedOperationResult(OperationResult $operation): array
    {
        $this->clearRuns();
        try {
            $row = is_string($operation->result['decision_id'] ?? null) ? ReconciliationTaskReview::find($operation->result['decision_id']) : null;
            if (!$row || $operation->state !== 'confirmed' || $operation->action !== 'source.task.' . $row->action || (int) $operation->user_id !== $row->reviewed_by) { throw $this->invalid(); }
            [$task, $run, $record] = $this->target($row->task_id);
            $chain = $this->chain($task, $run, $record, $row->version_after, false);
            $request = $this->payload($row->task_id, $row->version_before, $row->action, $row->request_payload);
            $requestHash = hash('sha256', json_encode($request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            if ($chain['last']?->id !== $row->id || $operation->operation_key !== $row->evidence['operation']['key'] || !is_string($operation->content_hash) || !hash_equals($requestHash, $operation->content_hash) || !$this->same($operation->request_payload, $row->request_payload) || !$this->same($operation->result, $this->receipt($row))) { throw $this->invalid(); }
            return $this->receipt($row);
        } catch (ApiProblem $problem) { throw $problem; }
        catch (\Throwable) { throw $this->invalid(); }
        finally { $this->clearRuns(); }
    }
}
