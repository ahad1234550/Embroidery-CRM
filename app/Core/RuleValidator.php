<?php

namespace App\Core;

/** Validates rates, slabs and Puffy points before saving. Overlaps are errors; gaps are warnings (rule D8). */
final class RuleValidator
{
    /** 1,000,000.00 points per piece: keeps every possible row total inside a 64-bit integer. */
    private const MAX_RATE_X100 = 100_000_000;

    /** @param list<StitchRate> $existing */
    public static function stitchRate(StitchRate $rule, array $existing = []): ValidationResult
    {
        $r = new ValidationResult;
        if (trim($rule->name) === '') {
            $r->errors[] = 'Enter a name for the stitch rate range.';
        }
        if ($rule->minStitches < 0) {
            $r->errors[] = 'The lowest stitch count cannot be negative.';
        }
        if ($rule->maxStitches !== null && $rule->maxStitches < $rule->minStitches) {
            $r->errors[] = 'The highest stitch count must be the same as or greater than the lowest stitch count.';
        }
        if ($rule->pointsX100 < 0) {
            $r->errors[] = 'Points per piece cannot be negative.';
        }
        if ($rule->pointsX100 > self::MAX_RATE_X100) {
            $r->errors[] = 'Points per piece cannot be more than '.Num::points(self::MAX_RATE_X100).'.';
        }
        self::checkDates($r, $rule->effectiveFrom, $rule->effectiveTo);

        if ($rule->isActive && $r->isValid()) {
            foreach ($existing as $other) {
                if ($other->isActive && $other->id !== $rule->id
                    && Dates::overlap($rule->effectiveFrom, $rule->effectiveTo, $other->effectiveFrom, $other->effectiveTo)
                    && $rule->minStitches <= ($other->maxStitches ?? PHP_INT_MAX) && $other->minStitches <= ($rule->maxStitches ?? PHP_INT_MAX)) {
                    $r->errors[] = "This range overlaps the existing range '{$other->name}' (".$other->describeRange().
                        ') during the same effective dates. Adjust the stitch counts or dates.';
                }
            }
        }

        return $r;
    }

    /** @param list<BonusSlab> $existing */
    public static function bonusSlab(BonusSlab $slab, array $existing = []): ValidationResult
    {
        $r = new ValidationResult;
        if ($slab->minX100 < 0) {
            $r->errors[] = 'The lowest points value cannot be negative.';
        }
        if ($slab->maxX100 !== null && $slab->maxX100 <= $slab->minX100) {
            $r->errors[] = "The 'up to (not including)' points value must be greater than the 'from' points value.";
        }
        if ($slab->bonusPaisa < 0) {
            $r->errors[] = 'The bonus amount cannot be negative.';
        }
        self::checkDates($r, $slab->effectiveFrom, $slab->effectiveTo);

        if ($slab->isActive && $r->isValid()) {
            foreach ($existing as $other) {
                if ($other->isActive && $other->id !== $slab->id
                    && Dates::overlap($slab->effectiveFrom, $slab->effectiveTo, $other->effectiveFrom, $other->effectiveTo)
                    && $slab->minX100 < ($other->maxX100 ?? PHP_INT_MAX) && $other->minX100 < ($slab->maxX100 ?? PHP_INT_MAX)) {
                    $r->errors[] = 'This slab overlaps the existing slab '.$other->describeRange().
                        ' during the same effective dates. Adjust the points limits or dates.';
                }
            }
        }

        return $r;
    }

    public static function puffyPoints(int $x100): ValidationResult
    {
        $r = new ValidationResult;
        if ($x100 < 0) {
            $r->errors[] = 'Puffy points cannot be negative.';
        } elseif ($x100 > self::MAX_RATE_X100) {
            $r->errors[] = 'Puffy points cannot be more than '.Num::points(self::MAX_RATE_X100).'.';
        }

        return $r;
    }

    /**
     * Warnings about gaps in the stitch ranges effective on a date.
     *
     * @param  list<StitchRate>  $rates
     * @return list<string>
     */
    public static function stitchGaps(array $rates, string $date): array
    {
        $list = array_values(array_filter($rates, fn (StitchRate $r) => $r->appliesOn($date)));
        usort($list, fn ($a, $b) => $a->minStitches <=> $b->minStitches);
        if ($list === []) {
            return ['No stitch rate ranges are in effect on '.Dates::show($date).'.'];
        }
        $w = [];
        if ($list[0]->minStitches > 1) {
            $w[] = 'Stitch counts below '.Num::whole($list[0]->minStitches).' have no rate.';
        }
        for ($i = 1; $i < count($list); $i++) {
            $prevMax = $list[$i - 1]->maxStitches;
            if ($prevMax !== null && $list[$i]->minStitches > $prevMax + 1) {
                $w[] = 'Stitch counts '.Num::whole($prevMax + 1).' – '.Num::whole($list[$i]->minStitches - 1).' have no rate.';
            }
        }
        $last = end($list);
        if ($last->maxStitches !== null) {
            $w[] = 'Stitch counts above '.Num::whole($last->maxStitches).' have no rate.';
        }

        return $w;
    }

    /**
     * Warnings about gaps in the bonus slabs effective on a date.
     *
     * @param  list<BonusSlab>  $slabs
     * @return list<string>
     */
    public static function slabGaps(array $slabs, string $date): array
    {
        $list = array_values(array_filter($slabs, fn (BonusSlab $s) => $s->appliesOn($date)));
        usort($list, fn ($a, $b) => $a->minX100 <=> $b->minX100);
        if ($list === []) {
            return ['No bonus slabs are in effect on '.Dates::show($date).'.'];
        }
        $w = [];
        if ($list[0]->minX100 > 0) {
            $w[] = 'Daily totals below '.Num::points($list[0]->minX100).' points have no slab.';
        }
        for ($i = 1; $i < count($list); $i++) {
            $prevMax = $list[$i - 1]->maxX100;
            if ($prevMax !== null && $list[$i]->minX100 > $prevMax) {
                $w[] = 'Daily totals from '.Num::points($prevMax).' to under '.Num::points($list[$i]->minX100).' points have no slab.';
            }
        }
        $last = end($list);
        if ($last->maxX100 !== null) {
            $w[] = 'Daily totals of '.Num::points($last->maxX100).' points and above have no slab.';
        }

        return $w;
    }

    private static function checkDates(ValidationResult $r, string $from, ?string $to): void
    {
        if ($to !== null && $to < $from) {
            $r->errors[] = "The 'effective to' date cannot be earlier than the 'effective from' date.";
        }
    }
}
