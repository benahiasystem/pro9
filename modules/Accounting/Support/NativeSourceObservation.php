<?php

namespace Modules\Accounting\Support;

use Modules\Accounting\Domain\NativeDocumentAttribution;

/** Keep the historical commercial digest distinct from observation identity. */
final class NativeSourceObservation
{
    public const FORMAT = 'accounting.native-source-observation.v1';

    public static function identity(array $snapshot): string
    {
        unset($snapshot['observation']);
        return ReconciliationHash::content(['format' => self::FORMAT, 'snapshot' => $snapshot]);
    }

    public static function seal(array $commercial, array $attribution): array
    {
        if (!NativeDocumentAttribution::verifiedShape($attribution) || ($commercial['source_kind'] ?? null) !== $attribution['source_kind']) { throw new \InvalidArgumentException('La evidencia nativa no corresponde a la proyección comercial.'); }
        $snapshot = [...$commercial, 'source_attribution' => $attribution];
        $snapshot['observation'] = ['format' => self::FORMAT, 'hash' => self::identity($snapshot), 'commercial_hash_basis' => 'historical_projection_without_attribution'];
        return $snapshot;
    }

    public static function verified(array $snapshot): bool
    {
        try {
            $record = $snapshot['observation'] ?? null;
            return is_array($record) && ($record['format'] ?? null) === self::FORMAT && ($record['commercial_hash_basis'] ?? null) === 'historical_projection_without_attribution'
                && is_string($record['hash'] ?? null) && hash_equals($record['hash'], self::identity($snapshot))
                && NativeDocumentAttribution::verifiedShape($snapshot['source_attribution'] ?? null);
        } catch (\Throwable) { return false; }
    }

    public static function same(array $left, array $right): bool
    {
        // Missing historical evidence is not synthesized from today's company.
        return hash_equals(self::identity($left), self::identity($right));
    }
}
