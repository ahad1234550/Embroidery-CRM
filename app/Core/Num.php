<?php

namespace App\Core;

/**
 * Exact number handling. Points and money are ALWAYS whole-number hundredths in PHP and in the
 * database (200.50 -> 20050, see business rule D9). No float is ever used in a calculation.
 */
final class Num
{
    /** 12 digits before the decimal point: far above any real value and safely inside a 64-bit integer. */
    private const MAX_DIGITS = 12;

    private const DECIMAL = '/^(-?)(\d+|\d{1,3}(?:,\d{3})+)(?:\.(\d+))?$/D';

    private const WHOLE = '/^(-?)(\d+|\d{1,3}(?:,\d{3})+)$/D';

    /**
     * Strict parsing of typed decimals into hundredths; null when refused (rule D20).
     * '.' is the only decimal point and ',' only a real thousands separator, so "2,5" is refused, not read as 25.
     */
    public static function parseHundredths(?string $text): ?int
    {
        $t = trim((string) $text);
        if (stripos($t, 'Rs.') === 0) {
            $t = trim(substr($t, 3));
        }
        if (! preg_match(self::DECIMAL, $t, $m)) {
            return null;
        }
        $whole = ltrim(str_replace(',', '', $m[2]), '0');
        $fraction = rtrim($m[3] ?? '', '0');
        if (strlen($whole) > self::MAX_DIGITS || strlen($fraction) > 2) {
            return null;
        }
        $value = (int) ($whole === '' ? '0' : $whole) * 100 + (int) str_pad($fraction, 2, '0');

        return $m[1] === '-' ? -$value : $value;
    }

    /** Strict whole number in the 32-bit range the desktop application uses; null when refused. */
    public static function parseWhole(?string $text): ?int
    {
        if (! preg_match(self::WHOLE, trim((string) $text), $m)) {
            return null;
        }
        $digits = ltrim(str_replace(',', '', $m[2]), '0');
        if (strlen($digits) > 10) {
            return null;
        }
        $value = (int) $digits;
        if ($value > 2147483647) {
            return null;
        }

        return $m[1] === '-' ? -$value : $value;
    }

    /** Parses a required decimal field or explains what to type. */
    public static function requireHundredths(?string $text, string $field): int
    {
        return self::parseHundredths($text) ?? throw new BusinessRuleException(
            $field.': enter a number with at most two decimal places, using a full stop for decimals (for example 2.50).');
    }

    public static function optionalHundredths(?string $text, string $field): ?int
    {
        return trim((string) $text) === '' ? null : self::requireHundredths($text, $field);
    }

    public static function requireWhole(?string $text, string $field): int
    {
        return self::parseWhole($text) ?? throw new BusinessRuleException(
            $field.': enter a whole number (for example 1500 or 1,500).');
    }

    public static function optionalWhole(?string $text, string $field): ?int
    {
        return trim((string) $text) === '' ? null : self::requireWhole($text, $field);
    }

    /** 125050 -> "1,250.50" */
    public static function points(int $hundredths): string
    {
        $abs = abs($hundredths);

        return ($hundredths < 0 ? '-' : '').self::whole(intdiv($abs, 100)).'.'.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Stock quantity without needless decimals: 125000 -> "1,250", 1250 -> "12.50" */
    public static function quantity(int $hundredths): string
    {
        return $hundredths % 100 === 0 ? self::whole(intdiv($hundredths, 100)) : self::points($hundredths);
    }

    /** 120050 -> "Rs. 1,200.50" */
    public static function rupees(int $paisa): string
    {
        return 'Rs. '.self::points($paisa);
    }

    /** 120050 -> "1200.50" (for input fields) */
    public static function plain(int $hundredths): string
    {
        return str_replace(',', '', self::points($hundredths));
    }

    /** 1500 -> "1,500" */
    public static function whole(int $value): string
    {
        return ($value < 0 ? '-' : '').strrev(implode(',', str_split(strrev((string) abs($value)), 3)));
    }

    /** Integer division rounded half away from zero (rule D4); the numerator may be negative. */
    public static function divideRounded(int $numerator, int $denominator): int
    {
        $q = intdiv(2 * abs($numerator) + $denominator, 2 * $denominator);

        return $numerator < 0 ? -$q : $q;
    }
}
