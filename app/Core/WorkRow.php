<?php

namespace App\Core;

/** One work row: what was entered, plus the calculated rate and points. */
final class WorkRow
{
    public ?StitchRate $rule = null;

    public int $stitchRateX100 = 0;

    public int $puffyX100 = 0;        // Puffy points applied per piece; 0 when not ticked

    public int $finalRateX100 = 0;    // stitch rate + Puffy points applied

    public int $rowPointsX100 = 0;    // final rate × pieces

    public ?string $error = null;

    public function __construct(
        public readonly int $entryId,
        public readonly int $ltId,
        public readonly string $ltNumber,
        public readonly int $stitchesPerPiece,   // from the LT record, never typed
        public readonly int $pieces,
        public readonly bool $puffyUsed,
        public readonly string $ltDescription = '',
    ) {}

    public function isValid(): bool
    {
        return $this->error === null;
    }

    /** Information only; never used for the rate lookup (rule 2). */
    public function totalStitches(): int
    {
        return $this->stitchesPerPiece * $this->pieces;
    }
}
