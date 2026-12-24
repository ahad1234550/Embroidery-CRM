<?php

namespace App\Core;

/** One employee's week: finalized bonus per day, earned, paid and outstanding (paisa). */
final class WeeklyRow
{
    public int $presentDays = 0;

    public int $totalPieces = 0;

    public int $totalPointsX100 = 0;

    /** @var array<int, ?int> Saturday (0) to Friday (6); null = no finalized record */
    public array $dailyBonus = [null, null, null, null, null, null, null];

    public int $earned = 0;

    public int $paid = 0;

    public ?string $lastPaymentDate = null;

    public ?string $lastReference = null;

    /** Days with records that are not finalized, and so not counted as earned. */
    public int $draftDays = 0;

    public function __construct(public readonly int $employeeId, public readonly string $employeeName) {}

    public function outstanding(): int
    {
        return $this->earned - $this->paid;
    }

    public function status(): string
    {
        return PaymentRules::status($this->earned, $this->paid);
    }
}
