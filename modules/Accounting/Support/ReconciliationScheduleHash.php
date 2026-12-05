<?php

namespace Modules\Accounting\Support;

/** Typed frozen evidence; mutable schedule projections are verified separately. */
final class ReconciliationScheduleHash
{
    private static function digest(string $format, array $row, array $fields, array $integers, array $json): string
    {
        $data = (object) ['format' => $format];
        foreach (['id', 'organization_id', 'company_id', ...$fields, 'created_at', 'updated_at'] as $field) { $data->{$field} = $row[$field] ?? null; }
        foreach ($integers as $field) { $data->{$field} = (int) $row[$field]; }
        foreach ($json as $field) { $data->{$field} = json_decode($row[$field], false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING); }
        return AuditHash::contentDigest($data);
    }

    public static function authorization(array $row): string
    {
        return self::digest('accounting.reconciliation-schedule-authorization.v1', $row, ['schedule_id', 'action', 'previous_id', 'previous_hash', 'reason', 'authorized_by_name'], ['version_before', 'version_after', 'authorized_by'], ['definition', 'request_payload', 'evidence']);
    }

    public static function day(array $row): string
    {
        // Eloquent serializes a date as midnight before MySQL stores DATE.
        // Compare the same calendar value before and after that conversion.
        $day = (string) $row['slot_date'];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}(?: 00:00:00)?$/D', $day)) { throw new \InvalidArgumentException('La fecha diaria debe conservar su forma de calendario.'); }
        $row['slot_date'] = substr($day, 0, 10);
        return self::digest('accounting.reconciliation-schedule-day.v1', $row, ['schedule_id', 'authorization_id', 'authorization_hash', 'slot_date', 'previous_id', 'previous_hash'], ['sequence'], ['definition']);
    }

    public static function attempt(array $row): string
    {
        return self::digest('accounting.reconciliation-schedule-attempt.v1', $row, ['partition_id', 'action', 'attempt_id', 'previous_id', 'previous_hash'], ['version_before', 'version_after'], ['projection_before', 'projection_after', 'evidence']);
    }
}
