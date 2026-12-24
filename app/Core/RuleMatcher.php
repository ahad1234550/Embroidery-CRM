<?php

namespace App\Core;

/**
 * Finds the single applicable stitch rate or bonus slab. Never guesses:
 * no match, or more than one match, is reported as an error text.
 */
final class RuleMatcher
{
    /**
     * @param  list<StitchRate>  $rates
     * @return array{?StitchRate, ?string} [rule, error]
     */
    public static function stitchRate(array $rates, int $stitches, string $date): array
    {
        if ($stitches <= 0) {
            return [null, 'Stitches per piece must be greater than zero.'];
        }
        $matches = array_values(array_filter($rates, fn (StitchRate $r) => $r->appliesOn($date) && $r->covers($stitches)));
        if ($matches === []) {
            return [null, 'No stitch rate range covers '.Num::whole($stitches).' stitches per piece on '.Dates::show($date).
                '. Add or correct a range in Stitch Rate System.'];
        }
        if (count($matches) > 1) {
            return [null, Num::whole($stitches).' stitches per piece matches more than one range ('.
                implode(', ', array_map(fn ($r) => $r->name, $matches)).'). Correct the overlapping ranges.'];
        }

        return [$matches[0], null];
    }

    /**
     * @param  list<BonusSlab>  $slabs
     * @return array{?BonusSlab, ?string} [slab, error]
     */
    public static function bonusSlab(array $slabs, int $pointsX100, string $date): array
    {
        if ($pointsX100 < 0) {
            return [null, 'Daily points cannot be negative.'];
        }
        $matches = array_values(array_filter($slabs, fn (BonusSlab $s) => $s->appliesOn($date) && $s->covers($pointsX100)));
        if ($matches === []) {
            return [null, 'No bonus slab covers '.Num::points($pointsX100).' points on '.Dates::show($date).
                '. Correct the slabs in Bonus Rules before finalizing.'];
        }
        if (count($matches) > 1) {
            return [null, Num::points($pointsX100).' points matches more than one bonus slab. Correct the overlapping slabs.'];
        }

        return [$matches[0], null];
    }
}
