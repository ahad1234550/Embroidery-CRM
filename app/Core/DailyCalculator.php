<?php

namespace App\Core;

/**
 * Calculates one employee's day. Formula PPP-RANGE-PUFFY-v1 (docs/BUSINESS-RULES.md):
 *   stitch rate = range matching the LT's stitches per piece on the work date
 *   final rate  = stitch rate + Puffy points (only when the row's Puffy Used is ticked)
 *   row points  = final rate × pieces
 *   day points  = sum of row points
 *   bonus       = the single slab covering the day points
 */
final class DailyCalculator
{
    public const FORMULA_VERSION = 'PPP-RANGE-PUFFY-v1';

    public const PRESENT = 'Present';

    public const ABSENT = 'Absent';

    /**
     * @param  list<StitchRate>  $rates
     * @param  ?int  $puffyX100  the current Puffy Points setting; null when not configured
     */
    public static function calculateRow(WorkRow $row, array $rates, ?int $puffyX100, string $date): WorkRow
    {
        $lt = 'LT '.($row->ltNumber === '' ? '(no LT)' : $row->ltNumber).': ';
        if ($row->pieces <= 0) {
            $row->error = $lt.'pieces completed must be greater than zero.';

            return $row;
        }
        [$rule, $error] = RuleMatcher::stitchRate($rates, $row->stitchesPerPiece, $date);
        if ($rule === null) {
            $row->error = $lt.$error;

            return $row;
        }
        $row->rule = $rule;
        $row->stitchRateX100 = $rule->pointsX100;

        if ($row->puffyUsed) {
            if ($puffyX100 === null) {
                $row->error = $lt.'Puffy Used is ticked but no Puffy points value is set. Enter it in Settings or untick Puffy Used.';

                return $row;
            }
            $check = RuleValidator::puffyPoints($puffyX100);
            if (! $check->isValid()) {
                $row->error = $lt.$check->errors[0];

                return $row;
            }
            $row->puffyX100 = $puffyX100;
        }
        $row->finalRateX100 = $row->stitchRateX100 + $row->puffyX100;
        $row->rowPointsX100 = $row->finalRateX100 * $row->pieces;   // whole hundredths × whole pieces: always exact

        return $row;
    }

    /**
     * @param  ?string  $attendance  'Present', 'Absent' or null when not recorded
     * @param  list<WorkRow>  $rows
     * @param  list<StitchRate>  $rates
     * @param  list<BonusSlab>  $slabs
     */
    public static function calculate(string $date, ?string $attendance, array $rows, array $rates, ?int $puffyX100, array $slabs): DailyResult
    {
        $day = new DailyResult($date, $attendance);
        $allValid = true;
        foreach ($rows as $row) {
            $day->rows[] = self::calculateRow($row, $rates, $puffyX100, $date);
            if ($row->isValid()) {
                $day->totalPointsX100 += $row->rowPointsX100;
                $day->totalPieces += $row->pieces;
            } else {
                $allValid = false;
                $day->errors[] = $row->error;
            }
        }

        if ($attendance === null) {
            $day->errors[] = 'Attendance has not been recorded. Mark the employee Present or Absent.';

            return $day;
        }
        if ($attendance === self::ABSENT) {
            // Rule D5: absent employees earn no daily bonus; work rows must be resolved first.
            if ($rows !== []) {
                $day->errors[] = 'Employee is marked Absent but has '.count($rows).' work row(s). Remove the rows or change attendance to Present.';
            }

            return $day;
        }
        if (! $allValid) {
            $day->errors[] = 'Daily bonus cannot be calculated until every work row is valid.';

            return $day;
        }
        [$slab, $error] = RuleMatcher::bonusSlab($slabs, $day->totalPointsX100, $date);
        if ($slab === null) {
            $day->errors[] = $error;

            return $day;
        }
        $day->slab = $slab;
        $day->bonusPaisa = $slab->bonusPaisa;

        return $day;
    }
}
