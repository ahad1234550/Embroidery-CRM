<?php

namespace App\Services;

use App\Core\BonusSlab;
use App\Core\StitchRate;

/** Everything a calculation needs, loaded once and reused for every employee and row. */
final class RuleSet
{
    /**
     * @param  list<StitchRate>  $rates
     * @param  list<BonusSlab>  $slabs
     */
    public function __construct(public readonly array $rates, public readonly array $slabs, public readonly ?int $puffyX100) {}
}
