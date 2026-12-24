<?php

namespace App\Core;

/** A finalized day as stored in one immutable snapshot version. */
final class DaySnapshot
{
    /** @param list<object> $rows rows of finalized_work_snapshots, oldest first */
    public function __construct(
        public readonly int $id,
        public readonly int $version,
        public readonly string $employeeName,
        public readonly string $workDate,
        public readonly string $attendance,
        public readonly int $totalPieces,
        public readonly int $totalPointsX100,
        public readonly ?int $bonusRuleId,
        public readonly ?int $bonusMinX100,
        public readonly ?int $bonusMaxX100,
        public readonly int $bonusPaisa,
        public readonly string $finalizedAt,
        public readonly bool $isCorrection,
        public readonly array $rows,
    ) {}

    /** @param list<object> $rows */
    public static function fromRow(object $s, array $rows): self
    {
        $int = fn ($v) => $v === null ? null : (int) $v;

        return new self((int) $s->id, (int) $s->version, $s->employee_name, $s->work_date, $s->attendance, (int) $s->total_pieces,
            (int) $s->total_points_x100, $int($s->bonus_rule_id), $int($s->bonus_min_points_x100), $int($s->bonus_max_points_x100),
            (int) $s->bonus_paisa, $s->finalized_at, (bool) $s->is_correction, $rows);
    }
}
