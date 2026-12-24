<?php

namespace App\Core;

/**
 * A daily bonus slab. The lower limit is inclusive and the upper limit EXCLUSIVE (rule D1),
 * so 0–100, 100–200, 200–300, 300+ meet exactly with no gaps for two-decimal points.
 */
final class BonusSlab
{
    public function __construct(
        public ?int $id,
        public int $minX100,
        public ?int $maxX100,          // exclusive; null = "and above"
        public int $bonusPaisa,
        public string $effectiveFrom,
        public ?string $effectiveTo = null,
        public bool $isActive = true,
        public ?string $notes = null,
    ) {}

    public static function fromRow(object $r): self
    {
        return new self((int) $r->id, (int) $r->min_points_x100, $r->max_points_x100 === null ? null : (int) $r->max_points_x100,
            (int) $r->bonus_paisa, $r->effective_from, $r->effective_to, (bool) $r->is_active, $r->notes);
    }

    public function covers(int $pointsX100): bool
    {
        return $pointsX100 >= $this->minX100 && ($this->maxX100 === null || $pointsX100 < $this->maxX100);
    }

    public function appliesOn(string $date): bool
    {
        return $this->isActive && Dates::contains($this->effectiveFrom, $this->effectiveTo, $date);
    }

    public function describeRange(): string
    {
        return $this->maxX100 === null
            ? Num::points($this->minX100).' points and above'
            : Num::points($this->minX100).' to under '.Num::points($this->maxX100).' points';
    }
}
