<?php

namespace App\Core;

/** Attendance percentage = present / (present + absent). Unrecorded days are excluded (spec §13.3). */
final class AttendanceStats
{
    public const DENOMINATOR = 'Present days ÷ recorded days (Present + Absent). Days with no attendance recorded are not counted.';

    /** In hundredths of a percent; null when no attendance has been recorded. */
    public static function percentageX100(int $present, int $absent): ?int
    {
        $recorded = $present + $absent;

        return $recorded <= 0 ? null : Num::divideRounded($present * 10000, $recorded);
    }
}
