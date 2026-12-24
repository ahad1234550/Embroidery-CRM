<?php

namespace App\Core;

/** A stitch-count range and its points-per-piece rate. Both stitch bounds are inclusive (rule D2). */
final class StitchRate
{
    public function __construct(
        public ?int $id,
        public string $name,
        public int $minStitches,
        public ?int $maxStitches,      // inclusive; null = "and above"
        public int $pointsX100,
        public string $effectiveFrom,
        public ?string $effectiveTo = null,   // inclusive last day; null = open-ended
        public bool $isActive = true,
    ) {}

    public static function fromRow(object $r): self
    {
        return new self((int) $r->id, $r->name, (int) $r->min_stitches, $r->max_stitches === null ? null : (int) $r->max_stitches,
            (int) $r->points_per_piece_x100, $r->effective_from, $r->effective_to, (bool) $r->is_active);
    }

    public function covers(int $stitches): bool
    {
        return $stitches >= $this->minStitches && ($this->maxStitches === null || $stitches <= $this->maxStitches);
    }

    public function appliesOn(string $date): bool
    {
        return $this->isActive && Dates::contains($this->effectiveFrom, $this->effectiveTo, $date);
    }

    public function describeRange(): string
    {
        return $this->maxStitches === null
            ? Num::whole($this->minStitches).' stitches and above'
            : Num::whole($this->minStitches).' – '.Num::whole($this->maxStitches).' stitches';
    }
}
