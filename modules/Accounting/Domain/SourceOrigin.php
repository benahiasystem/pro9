<?php

namespace Modules\Accounting\Domain;

/**
 * SAB is the current product name. Keep recognizing the legacy `pro9` value
 * because it is already stored in source documents and their hashed history.
 */
final class SourceOrigin
{
    public const LEGACY = 'pro9';
    public const CURRENT = 'sab';
    public const INSTANCE = 'pro9';

    public static function isNative(?string $origin): bool
    {
        return in_array($origin, [self::LEGACY, self::CURRENT], true);
    }
}
