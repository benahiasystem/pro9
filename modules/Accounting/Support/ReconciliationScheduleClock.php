<?php

namespace Modules\Accounting\Support;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/** Absolute operational times; calendar plans independently use Caracas. */
final class ReconciliationScheduleClock
{
    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::instance(now('UTC'));
    }

    public static function raw(DateTimeInterface $time): string
    {
        return DateTimeImmutable::createFromInterface($time)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public static function parse(string $raw): DateTimeImmutable
    {
        $time = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $raw, new DateTimeZone('UTC'));
        if (!$time || $time->format('Y-m-d H:i:s') !== $raw) { throw new \InvalidArgumentException('La hora operacional debe conservar su valor UTC completo.'); }
        return $time;
    }

    public static function iso(string $raw): string
    {
        return self::parse($raw)->format(DateTimeInterface::ATOM);
    }
}
