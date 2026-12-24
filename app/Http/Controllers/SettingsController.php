<?php

namespace App\Http\Controllers;

use App\Core\Num;
use App\Services\RulesService;
use App\Support\DatabaseGuards;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SettingsController extends Controller
{
    public function __construct(private readonly RulesService $rules) {}

    public function show()
    {
        return view('settings', ['puffy' => $this->rules->currentPuffy(), 'history' => $this->rules->puffyHistory(), 'settings' => $this->rules->settings(),
            'guards' => DatabaseGuards::status(), 'mysql' => DB::selectOne('SELECT VERSION() AS v')->v]);
    }

    public function puffy(Request $request)
    {
        $request->validate(['notes' => 'nullable|string|max:1000']);
        $value = Num::requireHundredths($request->input('puffy'), 'Puffy points');
        $this->rules->setPuffy($value, $request->input('notes'));

        return redirect()->route('settings')->with('success', 'Puffy points set to '.Num::points($value).' per piece.');
    }
}
