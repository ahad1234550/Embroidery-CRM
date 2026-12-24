<?php

namespace App\Core;

final class DailyResult
{
    /** @var list<WorkRow> */
    public array $rows = [];

    public int $totalPieces = 0;

    public int $totalPointsX100 = 0;

    public ?BonusSlab $slab = null;

    public int $bonusPaisa = 0;

    /** @var list<string> */
    public array $errors = [];

    public function __construct(public readonly string $workDate, public readonly ?string $attendance) {}

    public function canFinalize(): bool
    {
        return $this->errors === [];
    }
}
