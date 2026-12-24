<?php

namespace App\Core;

/** Earned / paid / outstanding rules (spec §11). All amounts are paisa. */
final class PaymentRules
{
    public const NOTHING_EARNED = 'Nothing earned';

    public const UNPAID = 'Unpaid';

    public const PARTIALLY_PAID = 'Partially paid';

    public const PAID = 'Paid';

    /** Only possible after a finalized day in an already-paid week was corrected downwards (rule D18). */
    public const OVERPAID = 'OVERPAID (after correction)';

    public static function status(int $earned, int $paid): string
    {
        return match (true) {
            $earned <= 0 && $paid <= 0 => self::NOTHING_EARNED,
            $paid <= 0 => self::UNPAID,
            $paid < $earned => self::PARTIALLY_PAID,
            $paid > $earned => self::OVERPAID,
            default => self::PAID,
        };
    }

    public static function validatePayment(int $amount, int $earned, int $alreadyPaid): ValidationResult
    {
        $r = new ValidationResult;
        $outstanding = $earned - $alreadyPaid;
        if ($amount <= 0) {
            $r->errors[] = 'Payment amount must be greater than zero.';
        } elseif ($amount > $outstanding) {
            $r->errors[] = 'Payment of '.Num::rupees($amount).' is more than the outstanding amount of '.Num::rupees($outstanding).'.';
        }

        return $r;
    }
}
