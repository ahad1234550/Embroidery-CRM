<?php

namespace App\Http\Controllers;

use App\Core\Num;
use App\Services\LtService;
use Illuminate\Http\Request;

class LtController extends Controller
{
    public function __construct(private readonly LtService $lts) {}

    public function index(Request $request)
    {
        $search = $request->string('q')->limit(100, '')->toString();
        $closed = $request->boolean('closed');

        return view('lts.index', ['lts' => $this->lts->list($closed, $search), 'search' => $search, 'closed' => $closed]);
    }

    public function create()
    {
        return view('lts.form', ['lt' => null]);
    }

    public function edit(int $id)
    {
        return view('lts.form', ['lt' => $this->lts->find($id) ?? abort(404)]);
    }

    public function store(Request $request)
    {
        return $this->save($request, null);
    }

    public function update(Request $request, int $id)
    {
        return $this->save($request, $id);
    }

    /** Who worked on this LT, on which dates, and how many pieces. */
    public function work(int $id)
    {
        return view('lts.work', ['lt' => $this->lts->find($id) ?? abort(404), 'work' => $this->lts->workByLt($id)]);
    }

    private function save(Request $request, ?int $id)
    {
        $data = $request->validate(['lt_number' => 'required|string|max:100', 'description' => 'nullable|string|max:255', 'notes' => 'nullable|string|max:5000'],
            ['lt_number.required' => 'Enter the LT number.']);
        $this->lts->save($id, $data['lt_number'], $data['description'] ?? null, Num::requireWhole($request->input('total_pieces'), 'Total assigned pieces'),
            Num::requireWhole($request->input('stitches_per_piece'), 'Stitches per piece'), $request->boolean('is_active'), $data['notes'] ?? null);

        return redirect()->route('lts.index')->with('success', 'LT '.trim($data['lt_number']).' saved.');
    }
}
