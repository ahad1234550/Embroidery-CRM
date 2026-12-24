<?php

namespace App\Http\Controllers;

use App\Core\BonusSlab;
use App\Core\Dates;
use App\Core\Num;
use App\Core\RuleValidator;
use App\Core\StitchRate;
use App\Services\RulesService;
use Illuminate\Http\Request;

/** Stitch Rate System and Bonus Rules. Everyone may look; only administrators may change. */
class RuleController extends Controller
{
    public function __construct(private readonly RulesService $rules) {}

    // ------------------------------------------------------------ stitch rates

    public function rates()
    {
        $rates = $this->rules->stitchRates();

        return view('rules.rates', ['rates' => $rates, 'gaps' => RuleValidator::stitchGaps($rates, Dates::today())]);
    }

    public function rateForm(?int $id = null)
    {
        return view('rules.rate-form', ['rate' => $id ? $this->pick($this->rules->stitchRates(), $id) : null]);
    }

    public function saveRate(Request $request, ?int $id = null)
    {
        $request->validate(['name' => 'nullable|string|max:255']);
        $warnings = $this->rules->saveStitchRate(new StitchRate($id, (string) $request->input('name'),
            Num::requireWhole($request->input('min_stitches'), 'From stitches'), Num::optionalWhole($request->input('max_stitches'), 'To stitches'),
            Num::requireHundredths($request->input('points'), 'Points per piece'), $this->requireDate($request, 'effective_from', 'Effective from'),
            $this->optionalDate($request, 'effective_to', 'Effective to'), $request->boolean('is_active')));

        return $this->saved('rates.index', 'Stitch rate range saved.', $warnings);
    }

    // ------------------------------------------------------------ bonus slabs

    public function slabs()
    {
        $slabs = $this->rules->bonusSlabs();

        return view('rules.slabs', ['slabs' => $slabs, 'gaps' => RuleValidator::slabGaps($slabs, Dates::today())]);
    }

    public function slabForm(?int $id = null)
    {
        return view('rules.slab-form', ['slab' => $id ? $this->pick($this->rules->bonusSlabs(), $id) : null]);
    }

    public function saveSlab(Request $request, ?int $id = null)
    {
        $request->validate(['notes' => 'nullable|string|max:5000']);
        $warnings = $this->rules->saveBonusSlab(new BonusSlab($id, Num::requireHundredths($request->input('min_points'), 'From points'),
            Num::optionalHundredths($request->input('max_points'), 'Up to points'), Num::requireHundredths($request->input('bonus'), 'Bonus amount'),
            $this->requireDate($request, 'effective_from', 'Effective from'), $this->optionalDate($request, 'effective_to', 'Effective to'),
            $request->boolean('is_active'), $request->input('notes')));

        return $this->saved('slabs.index', 'Bonus slab saved.', $warnings);
    }

    private function pick(array $rules, int $id): object
    {
        return collect($rules)->firstWhere('id', $id) ?? abort(404);
    }

    private function saved(string $route, string $message, array $warnings)
    {
        $redirect = redirect()->route($route)->with('success', $message);

        return $warnings === [] ? $redirect : $redirect->with('warning', array_merge(['Please note:'], $warnings,
            ['Work that falls into a gap will show an error and cannot be finalized until the rules are completed.']));
    }
}
