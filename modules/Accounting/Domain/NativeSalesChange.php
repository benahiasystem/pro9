<?php

namespace Modules\Accounting\Domain;

use Illuminate\Support\Str;

/** Project only the historical images that identify this book as issuer. */
final class NativeSalesChange
{
    private const AMOUNTS = ['total_value', 'total_igv', 'total_taxes', 'total', 'exchange_rate_sale'];

    public static function generation(mixed $externalId): ?string
    {
        return is_string($externalId) && Str::isUuid($externalId) ? hash('sha256', strtolower($externalId)) : null;
    }

    public static function forBook(?object $before, ?object $after, string $bookTaxId, string $generation): ?array
    {
        $taxId = NativeDocumentAttribution::canonicalTaxId($bookTaxId);
        if ($taxId === null) { return null; }
        $left = self::image($before, $taxId, $generation);
        $right = self::image($after, $taxId, $generation);
        if ($left['state'] !== 'attributed' && $right['state'] !== 'attributed') { return null; }
        return ['before' => $left, 'after' => $right];
    }

    private static function image(?object $image, string $taxId, string $generation): array
    {
        if ($image === null) { return ['state' => 'absent']; }
        if (NativeDocumentAttribution::canonicalTaxId($image->issuer_number ?? null) !== $taxId ||
            self::generation($image->external_id ?? null) !== $generation) {
            return ['state' => 'redacted'];
        }
        $text = fn(string $field): ?string => is_string($image->{$field} ?? null) ? $image->{$field} : null;
        return [
            'state' => 'attributed',
            'document_type' => $text('document_type_id'),
            'series' => $text('series'),
            'number' => $text('number'),
            'issue_date' => $text('date_of_issue'),
            'source_state' => $text('state_type_id'),
            'currency' => $text('currency_type_id'),
            'amounts' => self::capturedAmounts($image, self::AMOUNTS),
        ];
    }

    public static function capturedAmounts(object $image, array $fields): array
    {
        $amounts = [];
        foreach ($fields as $field) {
            $value = $image->{$field} ?? null;
            $fraction = $image->calculation_snapshot_values->{$field} ?? null;
            $amounts[$field] = ['recorded' => is_string($value) ? $value : null, 'exact' => self::fraction($fraction)];
        }
        return $amounts;
    }

    private static function fraction(mixed $value): ?array
    {
        if (!$value instanceof \stdClass || !is_string($value->n ?? null) || !is_string($value->d ?? null) ||
            !preg_match('/^-?[0-9]{1,120}$/D', $value->n) || !preg_match('/^[1-9][0-9]{0,119}$/D', $value->d)) {
            return null;
        }
        return ['n' => $value->n, 'd' => $value->d];
    }
}
