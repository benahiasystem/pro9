<?php

namespace Modules\Accounting\Domain;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Modules\Accounting\Support\ReconciliationHash;

/** A daily observation plan. It never reconstructs an unobserved past state. */
final class ReconciliationSchedulePlan
{
    public const FORMAT = 'accounting.reconciliation-schedule-plan.v1';
    public const TIMEZONE = 'America/Caracas';
    public const MAX_PARTITIONS = 17;

    private static function invalid(): ApiProblem
    {
        return new ApiProblem('RECONCILIATION_SCHEDULE_PLAN', 'Selecciona una hora y al menos un alcance: día anterior, hasta doce meses recientes o cuatro meses adicionales.');
    }

    public static function normalize(array $input): array
    {
        $time = $input['daily_time'] ?? null;
        $recent = $input['recent_months'] ?? null;
        $fixed = $input['historical_months'] ?? [];
        $daily = $input['include_previous_day'] ?? true;
        if (!is_string($time) || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time) || !is_bool($daily) || !is_int($recent) || $recent < 0 || $recent > 12 || !is_array($fixed) || !array_is_list($fixed) || count($fixed) > 4 || (!$daily && !$recent && !$fixed)) { throw self::invalid(); }
        foreach ($fixed as $month) {
            if (!is_string($month) || !preg_match('/^(?:20[0-9]{2}|2100)-(?:0[1-9]|1[0-2])$/D', $month)) { throw self::invalid(); }
        }
        if (count(array_unique($fixed)) !== count($fixed)) { throw self::invalid(); }
        sort($fixed, SORT_STRING);
        return ['format' => self::FORMAT, 'timezone' => self::TIMEZONE, 'daily_time' => $time, 'include_previous_day' => $daily, 'recent_months' => $recent, 'historical_months' => $fixed];
    }

    public static function verify(array $plan): void
    {
        try { if (ReconciliationHash::content($plan) === ReconciliationHash::content(self::normalize($plan))) { return; } } catch (\Throwable) {}
        throw new ApiProblem('RECONCILIATION_SCHEDULE_INTEGRITY', 'El plan diario no conserva su definición completa.', 409);
    }

    public static function date(string $day): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $day, new DateTimeZone(self::TIMEZONE));
        if (!$date || $date->format('Y-m-d') !== $day || $day < '2000-01-01' || $day > '2100-12-31') { throw new ApiProblem('RECONCILIATION_SCHEDULE_DATE', 'La fecha del corte programado no es válida.'); }
        return $date;
    }

    /** Additional months are earlier or current; never silently drop a authorized scope. */
    public static function validateAt(array $plan, string $effectiveDate): void
    {
        self::verify($plan); self::date($effectiveDate);
        foreach ($plan['historical_months'] as $month) {
            if ($month > substr($effectiveDate, 0, 7)) { throw new ApiProblem('RECONCILIATION_SCHEDULE_FUTURE_MONTH', 'Los meses adicionales deben ser anteriores o iguales al mes de ejecución. No se cambió el alcance del plan.'); }
        }
    }

    /** Calendar boundaries remain identical on every recapture of a month. */
    public static function partitions(array $plan, string $slotDate): array
    {
        self::validateAt($plan, $slotDate);
        $month = self::date($slotDate)->modify('first day of this month'); $months = [];
        for ($i = 0; $i < $plan['recent_months']; $i++) {
            $value = $month->modify('-' . $i . ' months')->format('Y-m');
            if ($value >= '2000-01') { $months[$value] = true; }
        }
        foreach ($plan['historical_months'] as $value) { $months[$value] = true; }
        ksort($months, SORT_STRING); $partitions = [];
        $previous = self::date($slotDate)->modify('-1 day')->format('Y-m-d');
        if ($plan['include_previous_day'] && $previous >= '2000-01-01') { $partitions[] = ['key' => 'day:' . $previous, 'from' => $previous, 'to' => $previous]; }
        foreach (array_keys($months) as $value) {
            $start = self::date($value . '-01');
            $partitions[] = ['key' => 'month:' . $value, 'from' => $start->format('Y-m-d'), 'to' => $start->modify('last day of this month')->format('Y-m-d')];
        }
        if (!$partitions || count($partitions) > self::MAX_PARTITIONS) { throw self::invalid(); }
        return $partitions;
    }

    public static function scheduledAt(array $plan, string $slotDate): DateTimeImmutable
    {
        self::verify($plan); self::date($slotDate);
        return new DateTimeImmutable($slotDate . ' ' . $plan['daily_time'] . ':00', new DateTimeZone(self::TIMEZONE));
    }

    public static function latestDue(array $plan, DateTimeInterface $observedAt): string
    {
        self::verify($plan);
        $local = DateTimeImmutable::createFromInterface($observedAt)->setTimezone(new DateTimeZone(self::TIMEZONE));
        $day = self::date($local->format('Y-m-d'));
        return ($local < self::scheduledAt($plan, $day->format('Y-m-d')) ? $day->modify('-1 day') : $day)->format('Y-m-d');
    }

    /** Bounded catch-up never skips an unplanned date or changes its scope. */
    public static function dueDates(array $plan, string $effectiveDate, ?string $lastPlanned, DateTimeInterface $observedAt, int $limit = 3): array
    {
        self::date($effectiveDate);
        if ($limit < 1 || $limit > 7) { throw self::invalid(); }
        if ($lastPlanned !== null && self::date($lastPlanned) < self::date($effectiveDate)) { throw new ApiProblem('RECONCILIATION_SCHEDULE_INTEGRITY', 'La secuencia diaria precede a su autorización.', 409); }
        $next = $lastPlanned === null ? self::date($effectiveDate) : self::date($lastPlanned)->modify('+1 day');
        $lastDue = self::latestDue($plan, $observedAt); $days = [];
        while (count($days) < $limit && $next->format('Y-m-d') <= $lastDue) {
            $days[] = $next->format('Y-m-d'); $next = $next->modify('+1 day');
        }
        return $days;
    }

    public static function observation(array $plan, string $slotDate, DateTimeInterface $observedAt): array
    {
        $scheduled = self::scheduledAt($plan, $slotDate);
        $observed = DateTimeImmutable::createFromInterface($observedAt)->setTimezone(new DateTimeZone(self::TIMEZONE));
        if ($observed < $scheduled) { throw new ApiProblem('RECONCILIATION_SCHEDULE_NOT_DUE', 'Aún no corresponde ejecutar este corte.', 409); }
        $seconds = $observed->getTimestamp() - $scheduled->getTimestamp();
        return ['scheduled_for' => $scheduled->format(DateTimeInterface::ATOM), 'observed_at' => $observed->format(DateTimeInterface::ATOM), 'delay_seconds' => $seconds, 'delayed' => $seconds > 300, 'state_basis' => 'current_state_at_observed_at'];
    }

    /** A retry/fencing change cannot assign another identity to the same part. */
    public static function operationKey(string $tenant, string $organization, string $company, string $authorization, string $authorizationHash, string $day, string $partition): string
    {
        self::date($day);
        if ($tenant === '' || $organization === '' || $company === '' || $authorization === '' || !preg_match('/^[a-f0-9]{64}$/D', $authorizationHash) || !preg_match('/^(?:month:(?:20[0-9]{2}|2100)-(?:0[1-9]|1[0-2])|day:(?:20[0-9]{2}|2100)-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12][0-9]|3[01]))$/D', $partition)) { throw self::invalid(); }
        if (str_starts_with($partition, 'day:')) { self::date(substr($partition, 4)); }
        if ((str_starts_with($partition, 'month:') && substr($partition, 6) > substr($day, 0, 7)) || (str_starts_with($partition, 'day:') && substr($partition, 4) !== self::date($day)->modify('-1 day')->format('Y-m-d'))) { throw self::invalid(); }
        return 'sched1:' . ReconciliationHash::content(['format' => 'accounting.reconciliation-schedule-operation.v1', 'tenant' => $tenant, 'organization' => $organization, 'company' => $company, 'authorization' => $authorization, 'authorization_hash' => $authorizationHash, 'slot_date' => $day, 'partition' => $partition]);
    }
}
