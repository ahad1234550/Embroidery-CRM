<?php

namespace App\Core;

/** LT production figures and quantity validation (spec §6). */
final class LtProduction
{
    public static function remaining(int $total, int $completed): int
    {
        return max(0, $total - $completed);
    }

    /** Completion percentage in hundredths (5000 = 50.00%); 0 when nothing is assigned. */
    public static function progressX100(int $total, int $completed): int
    {
        return $total <= 0 ? 0 : Num::divideRounded($completed * 10000, $total);
    }

    /** $completedByOthers must EXCLUDE the entry being edited. */
    public static function validateQuantity(string $ltNumber, bool $exists, bool $active, int $total, int $completedByOthers, int $pieces): ValidationResult
    {
        $r = new ValidationResult;
        $lt = trim($ltNumber);
        $remaining = self::remaining($total, $completedByOthers);
        $error = match (true) {
            $lt === '' => 'Enter an LT number.',
            ! $exists => "LT number '$lt' does not exist.",
            ! $active => "LT $lt is closed. Reopen it before adding work.",
            $pieces <= 0 => 'Pieces completed must be greater than zero.',
            $pieces > $remaining => "LT $lt has only ".Num::whole($remaining).' piece(s) remaining. You entered '.Num::whole($pieces).'.',
            default => null,
        };
        if ($error !== null) {
            $r->errors[] = $error;
        }

        return $r;
    }
}
