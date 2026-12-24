<?php

namespace App\Core;

/** One employee's line on the Daily Bonus & Attendance screen for one date. */
final class DaySummary
{
    public ?int $recordId = null;

    public ?string $attendance = null;      // null = not recorded, never treated as Absent

    public int $rowCount = 0;

    public int $totalPieces = 0;

    public int $totalPointsX100 = 0;

    public ?int $bonusPaisa = null;         // null when the bonus cannot be determined (see problems)

    public string $status = 'Not recorded'; // or Draft, Draft (reopened), Finalized, Finalized (corrected)

    public bool $isFinalized = false;

    public bool $wasReopened = false;

    /** @var list<string> */
    public array $problems = [];

    public ?DailyResult $result = null;     // the live calculation of a draft day

    public function __construct(public readonly int $employeeId, public readonly string $employeeName, public readonly bool $employeeActive) {}

    public function attendanceText(): string
    {
        return $this->attendance ?? 'Not recorded';
    }
}
