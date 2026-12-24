<?php

namespace App\Core;

use DateTimeImmutable;

/** Work dates are handled as ISO 'Y-m-d' strings everywhere: they sort and compare correctly as text. */
final class Dates
{
    public static function today(): string
    {
        return now()->format('Y-m-d');
    }

    public static function now(): string
    {
        return now()->format('Y-m-d H:i:s');
    }

    /** True for a real calendar date written as Y-m-d within a sane range. */
    public static function isValid(mixed $value): bool
    {
        if (! is_string($value) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m)) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && $value >= '2000-01-01' && $value <= '2099-12-31';
    }

    /** 2026-12-07 -> 07-Dec-2026 */
    public static function show(string $date): string
    {
        return (new DateTimeImmutable($date))->format('d-M-Y');
    }

    public static function addDays(string $date, int $days): string
    {
        return (new DateTimeImmutable($date))->modify(sprintf('%+d days', $days))->format('Y-m-d');
    }

    public static function daysBetween(string $from, string $to): int
    {
        return (int) (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->format('%r%a');
    }

    /** Inclusive containment; a null end means open-ended. */
    public static function contains(string $from, ?string $to, string $date): bool
    {
        return $date >= $from && ($to === null || $date <= $to);
    }

    /** True when two inclusive date ranges share at least one day. */
    public static function overlap(string $aFrom, ?string $aTo, string $bFrom, ?string $bTo): bool
    {
        return $aFrom <= ($bTo ?? '9999-12-31') && $bFrom <= ($aTo ?? '9999-12-31');
    }

    public static function range(string $from, string $to): string
    {
        return self::show($from).' to '.self::show($to);
    }
}
