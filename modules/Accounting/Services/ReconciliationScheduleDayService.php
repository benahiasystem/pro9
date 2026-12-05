<?php

namespace Modules\Accounting\Services;

use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, ReconciliationSchedulePlan as Plan};
use Modules\Accounting\Models\{ReconciliationScheduleAuthorization as Grant, ReconciliationScheduleDay as Day, ReconciliationSchedulePartition as Part};
use Modules\Accounting\Support\{TenantDB as DB, ReconciliationHash as H, ReconciliationScheduleHash as SH, ReconciliationScheduleClock as Clock};

/** A sealed day defines the entire expected set, including partition identities. */
final class ReconciliationScheduleDayService
{
    public const FORMAT = 'accounting.reconciliation-schedule-day-definition.v1';
    public const MAX_DAYS = 4000;
    private static ?\WeakMap $prefixes = null;

    /** Only immutable definitions, never mutable attempts or current authority. */
    private function prefixCache(Grant $grant): ?object
    {
        // A savepoint can disappear while its parent snapshot remains alive.
        // Do not retain proofs of rows read/inserted inside nested transactions.
        if (DB::transactionLevel() !== 1) { return null; }
        self::$prefixes ??= new \WeakMap(); $snapshot = DB::snapshotIdentity();
        $context = app(CompanyContext::class);
        $key = implode(':', [$context->organizationId(), $context->id(), $grant->id, $grant->integrity_hash]);
        $cache = self::$prefixes[$snapshot] ?? [];
        $cache[$key] ??= (object) ['days' => []]; self::$prefixes[$snapshot] = $cache;
        return $cache[$key];
    }

    public function invalid(): ApiProblem { return new ApiProblem('RECONCILIATION_SCHEDULE_DAY_INTEGRITY', 'La fecha programada o sus intervalos no conservan la definición completa.', 409); }

    public function grant(string $id, string $hash): Grant
    {
        DB::assertReadSnapshot();
        $grant = Grant::find($id); $history = app(ReconciliationScheduleHistory::class);
        if (!$grant || $grant->action !== 'configure' || !hash_equals($grant->integrity_hash, $hash)) { throw $this->invalid(); }
        $history->validateAuthorization($grant);
        $prefix = $history->chain($grant->schedule_id, $grant->version_after);
        if ($prefix['latest']?->id !== $grant->id) { throw $this->invalid(); }
        return $grant;
    }

    private function definition(Grant $grant, string $slot, array $ids): array
    {
        $context = app(CompanyContext::class); $parts = [];
        foreach (Plan::partitions($grant->definition['plan'], $slot) as $index => $scope) {
            $id = $ids[$index] ?? null;
            if (!is_string($id) || !Str::isUuid($id) || strtolower($id) !== $id) { throw $this->invalid(); }
            $parts[] = ['id' => $id, ...$scope, 'operation_key' => Plan::operationKey($grant->definition['tenant_key'], $context->organizationId(), $context->id(), $grant->id, $grant->integrity_hash, $slot, $scope['key'])];
        }
        if (count($ids) !== count($parts) || count(array_unique($ids)) !== count($ids)) { throw $this->invalid(); }
        return ['format' => self::FORMAT, 'schedule_id' => $grant->schedule_id, 'authorization_id' => $grant->id, 'authorization_hash' => $grant->integrity_hash, 'tenant_key' => $grant->definition['tenant_key'], 'slot_date' => $slot, 'scheduled_for' => Plan::scheduledAt($grant->definition['plan'], $slot)->format(\DateTimeInterface::ATOM), 'state_basis' => 'current_state_at_observed_at', 'independent_partition_snapshots' => true, 'parts' => $parts];
    }

    public function validate(Day $day, Grant $grant): array
    {
        try {
            $slot = $day->getRawOriginal('slot_date'); $definition = $day->definition; $parts = $definition['parts'] ?? null;
            if ($day->schedule_id !== $grant->schedule_id || $day->authorization_id !== $grant->id || $day->authorization_hash !== $grant->integrity_hash || !hash_equals($day->integrity_hash, SH::day($day->getRawOriginal())) || $day->getRawOriginal('created_at') !== $day->getRawOriginal('updated_at') || !is_array($parts) || !array_is_list($parts) || H::content($definition) !== H::content($this->definition($grant, $slot, array_column($parts, 'id')))) { throw new \RuntimeException(); }
            $rows = Part::where('day_id', $day->id)->get()->keyBy('id');
            if ($rows->count() !== count($parts)) { throw new \RuntimeException(); }
            foreach ($parts as $part) {
                $row = $rows->get($part['id']);
                if (!$row || $row->authorization_id !== $grant->id || $row->scope_key !== $part['key'] || $row->getRawOriginal('from_date') !== $part['from'] || $row->getRawOriginal('to_date') !== $part['to'] || $row->operation_key !== $part['operation_key'] || $row->definition_hash !== H::content($part)) { throw new \RuntimeException(); }
            }
            return ['day' => $day, 'grant' => $grant, 'parts' => $rows, 'definition' => $definition];
        } catch (\Throwable) { throw $this->invalid(); }
    }

    private function verifiedPrefix(Grant $grant, ?int $through = null): array
    {
        DB::assertReadSnapshot();
        $context = app(CompanyContext::class);
        if ($grant->organization_id !== $context->organizationId() || $grant->company_id !== $context->id() || $through !== null && $through < 0) { throw $this->invalid(); }
        $cache = $this->prefixCache($grant); $days = $cache?->days ?? [];
        if ($through !== null && count($days) >= $through) { return $days; }
        // Extend only as far as this historical proof needs. A damaged later
        // day must not invalidate an earlier, independently recoverable receipt.
        $query = Day::where('authorization_id', $grant->id)->where('sequence', '>', count($days))->when($through !== null, fn($q) => $q->where('sequence', '<=', $through));
        if (count($days) + (clone $query)->count() > self::MAX_DAYS) { throw new ApiProblem('RECONCILIATION_SCHEDULE_DAY_LIMIT', 'La autorización conserva cuatro mil fechas y requiere un nuevo plan. No se omitió historia.', 413); }
        $previous = $days ? $days[count($days) - 1] : null;
        foreach ($query->orderBy('sequence')->get() as $day) {
            $slot = Plan::date($grant->definition['effective_date'])->modify('+' . count($days) . ' days')->format('Y-m-d');
            if ($day->sequence !== count($days) + 1 || $day->getRawOriginal('slot_date') !== $slot || $day->previous_id !== $previous?->id || $day->previous_hash !== $previous?->integrity_hash) { throw $this->invalid(); }
            $this->validate($day, $grant); $days[] = $day; $previous = $day;
        }
        if ($through !== null && count($days) !== $through) { throw $this->invalid(); }
        if ($cache) { $cache->days = $days; }
        return $days;
    }

    public function prefix(Grant $grant, ?int $through = null): array
    {
        $days = $this->verifiedPrefix($grant, $through);
        // Callers receive their own models; changing one cannot alter a proof
        // reused by another partition within the same read snapshot.
        return array_map(fn($day) => clone $day, $through === null ? $days : array_slice($days, 0, $through));
    }

    public function cursor(array $state): array
    {
        $grant = $state['configuration'];
        if (!$grant) { return []; }
        $days = $this->prefix($grant); $last = $days ? $days[count($days) - 1] : null;
        if ($state['model']->last_day_id !== $last?->id || $state['model']->last_day_hash !== $last?->integrity_hash) { throw $this->invalid(); }
        return $days;
    }

    public function partition(string $id): array
    {
        DB::assertReadSnapshot();
        $part = Part::find($id); $day = $part ? Day::find($part->day_id) : null;
        if (!$part || !$day) { throw $this->invalid(); }
        $grant = $this->grant($day->authorization_id, $day->authorization_hash); $prefix = $this->verifiedPrefix($grant, $day->sequence);
        if (($prefix[$day->sequence - 1] ?? null)?->id !== $day->id) { throw $this->invalid(); }
        $verified = $this->validate($day, $grant);
        $definition = collect($verified['definition']['parts'])->firstWhere('id', $id);
        if (!$definition) { throw $this->invalid(); }
        return [...$verified, 'part' => $verified['parts']->get($id), 'part_definition' => $definition];
    }

    /** Caller owns the book lock and has checked current delegated authority. */
    public function plan(array $state, \DateTimeInterface $observed, int $limit = 3): array
    {
        DB::assertReadSnapshot();
        $grant = $state['configuration']; $days = $this->cursor($state); $previous = $days ? $days[count($days) - 1] : null;
        $due = Plan::dueDates($grant->definition['plan'], $grant->definition['effective_date'], $previous?->getRawOriginal('slot_date'), $observed, $limit);
        if (count($days) + count($due) > self::MAX_DAYS) { throw new ApiProblem('RECONCILIATION_SCHEDULE_DAY_LIMIT', 'La autorización conserva cuatro mil fechas. Autoriza un nuevo plan antes de continuar.', 413); }
        if ($due && ($cache = $this->prefixCache($grant))) { $cache->days = []; }
        $created = [];
        foreach ($due as $slot) {
            $scopes = Plan::partitions($grant->definition['plan'], $slot); $definition = $this->definition($grant, $slot, array_map(fn() => (string) Str::uuid(), $scopes));
            $raw = Clock::raw(Clock::now()); $context = app(CompanyContext::class);
            $day = new Day(['id' => (string) Str::uuid(), 'schedule_id' => $grant->schedule_id, 'authorization_id' => $grant->id, 'authorization_hash' => $grant->integrity_hash, 'sequence' => count($days) + count($created) + 1, 'slot_date' => $slot, 'previous_id' => $previous?->id, 'previous_hash' => $previous?->integrity_hash, 'definition' => $definition, 'created_at' => $raw, 'updated_at' => $raw]);
            $day->forceFill(['organization_id' => $context->organizationId(), 'company_id' => $context->id()]); $day->integrity_hash = SH::day($day->getAttributes()); $day->save();
            foreach ($definition['parts'] as $part) { Part::create(['id' => $part['id'], 'day_id' => $day->id, 'authorization_id' => $grant->id, 'scope_key' => $part['key'], 'from_date' => $part['from'], 'to_date' => $part['to'], 'operation_key' => $part['operation_key'], 'definition_hash' => H::content($part)]); }
            $this->validate($day, $grant); $created[] = $day; $previous = $day;
        }
        if ($created) { $head = $state['model']; $head->last_day_id = $previous->id; $head->last_day_hash = $previous->integrity_hash; $head->save(); }
        return $created;
    }

    public function payload(array $part): array
    {
        $day = $part['day']; $grant = $part['grant']; $row = $part['part'];
        return ['from' => $row->getRawOriginal('from_date'), 'to' => $row->getRawOriginal('to_date'), 'source_company_id' => $grant->definition['source']['id'], 'execution' => ['kind' => 'delegated_schedule', 'initiated_by' => 'system', 'tenant_key' => $grant->definition['tenant_key'], 'schedule_id' => $grant->schedule_id, 'authorization_id' => $grant->id, 'authorization_hash' => $grant->integrity_hash, 'day_id' => $day->id, 'day_hash' => $day->integrity_hash, 'slot_date' => $day->getRawOriginal('slot_date'), 'partition_id' => $row->id, 'scope_key' => $row->scope_key, 'definition_hash' => $row->definition_hash]];
    }
}
