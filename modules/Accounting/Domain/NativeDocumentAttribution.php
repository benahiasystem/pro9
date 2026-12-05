<?php

namespace Modules\Accounting\Domain;

use App\Support\System\Rif;
use Modules\Accounting\Support\ReconciliationHash;

/** Native facts and an explicit assessment, never an inferred buyer. */
final class NativeDocumentAttribution
{
    public const FORMAT = 'accounting.native-document-attribution.v1';

    public static function canonicalTaxId(mixed $value): ?string
    {
        return is_string($value) && mb_strlen($value) <= 128 && !str_contains($value, "\0") && Rif::isValid($value) ? Rif::normalize($value) : null;
    }

    public static function observe(string $kind, object $row, string $bookTaxId): array
    {
        if (!in_array($kind, ['sales', 'purchases', 'sale_notes'], true)) { throw new \InvalidArgumentException('Origen no admitido para atribución.'); }
        $book = self::canonicalTaxId($bookTaxId);
        $isSaleNote = $kind === 'sale_notes';
        $native = ['role' => $kind !== 'purchases' ? 'issuer' : 'buyer', 'field' => match ($kind) { 'sales' => 'documents.issuer.number', 'sale_notes' => 'sale_notes.issuer_rif', default => null }, 'tax_id' => null, 'canonical_tax_id' => null, 'state' => $kind !== 'purchases' ? 'missing' : 'not_recorded'];
        if ($kind === 'sales' && isset($row->issuer)) {
            try {
                $issuer = is_string($row->issuer) ? json_decode($row->issuer, false, 512, JSON_THROW_ON_ERROR) : null;
                if (!$issuer instanceof \stdClass) { throw new \RuntimeException(); }
                if (isset($issuer->number)) {
                    if (!is_string($issuer->number) || mb_strlen($issuer->number) > 128) { throw new \RuntimeException(); }
                    $native['tax_id'] = $issuer->number;
                    $native['canonical_tax_id'] = self::canonicalTaxId($issuer->number);
                    $native['state'] = $native['canonical_tax_id'] ? 'recorded' : 'invalid';
                }
            } catch (\Throwable) { $native['state'] = 'invalid'; }
        }
        if ($isSaleNote && isset($row->issuer_rif)) {
            $rif = $row->issuer_rif;
            if (is_string($rif) && mb_strlen($rif) <= 128) {
                $native['tax_id'] = $rif;
                $native['canonical_tax_id'] = self::canonicalTaxId($rif);
            }
            $native['state'] = $native['canonical_tax_id'] ? 'recorded' : 'invalid';
        }
        $state = $book && $native['canonical_tax_id'] ? ($book === $native['canonical_tax_id'] ? 'native_match' : 'native_mismatch') : 'unverifiable';
        return ['format' => self::FORMAT, 'source_kind' => $kind, 'native' => $native, 'assessment' => ['state' => $state, 'book_tax_id' => $book, 'basis' => $state === 'unverifiable' ? 'historical_identity_not_proven' : 'historical_issuer_tax_id']];
    }

    public static function verifiedShape(mixed $value): bool
    {
        if (!is_array($value) || ($value['format'] ?? null) !== self::FORMAT || !in_array($value['source_kind'] ?? '', ['sales', 'purchases', 'sale_notes'], true)) { return false; }
        $native = $value['native'] ?? null; $assessment = $value['assessment'] ?? null;
        if (!is_array($native) || !is_array($assessment)) { return false; }
        // Rebuild the bounded identity-only evidence. No arbitrary source JSON,
        // current Company row, customer or supplier can become a native owner.
        try {
            $row = (object) [];
            if (($value['source_kind'] ?? '') === 'sales') {
                $state = $native['state'] ?? null;
                if ($state === 'recorded' || $state === 'invalid' && is_string($native['tax_id'] ?? null)) { $row->issuer = json_encode(['number' => $native['tax_id']], JSON_THROW_ON_ERROR); }
                elseif ($state === 'invalid') { $row->issuer = '[]'; }
            }
            if ($value['source_kind'] === 'sale_notes') {
                $row->issuer_rif = $native['tax_id'] ?? (($native['state'] ?? null) === 'invalid' ? false : null);
            }
            $expected = self::observe($value['source_kind'], $row, is_string($assessment['book_tax_id'] ?? null) ? $assessment['book_tax_id'] : '');
            return ReconciliationHash::content($value) === ReconciliationHash::content($expected);
        }
        catch (\Throwable) { return false; }
    }

    public static function matched(mixed $value): bool
    {
        return self::verifiedShape($value) && $value['assessment']['state'] === 'native_match';
    }

    /** Equal assessments do not turn two unknown buyers into a proven owner. */
    public static function sameAssessment(mixed $left, mixed $right): bool
    {
        if (!self::verifiedShape($left) || !self::verifiedShape($right)) { return false; }
        if ($left['native']['canonical_tax_id'] !== null) { $left['native']['tax_id'] = $left['native']['canonical_tax_id']; }
        if ($right['native']['canonical_tax_id'] !== null) { $right['native']['tax_id'] = $right['native']['canonical_tax_id']; }
        return ReconciliationHash::content($left) === ReconciliationHash::content($right);
    }
}
