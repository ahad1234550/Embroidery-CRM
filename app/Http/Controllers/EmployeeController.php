<?php

namespace App\Http\Controllers;

use App\Services\EmployeeService;
use App\Services\LtService;
use Illuminate\Http\Request;

class EmployeeController extends Controller
{
    public function __construct(private readonly EmployeeService $employees) {}

    public function index(Request $request)
    {
        $search = $request->string('q')->limit(100, '')->toString();
        $inactive = $request->boolean('inactive');

        return view('employees.index', ['employees' => $this->employees->list($inactive, $search), 'search' => $search, 'inactive' => $inactive]);
    }

    public function create()
    {
        return view('employees.form', ['employee' => null]);
    }

    public function edit(int $id)
    {
        return view('employees.form', ['employee' => $this->employees->find($id) ?? abort(404)]);
    }

    public function store(Request $request)
    {
        return $this->save($request, null);
    }

    public function update(Request $request, int $id)
    {
        return $this->save($request, $id);
    }

    /** Every LT this employee has worked on. */
    public function work(int $id, LtService $lts)
    {
        return view('employees.work', ['employee' => $this->employees->find($id) ?? abort(404), 'lts' => $lts->ltsByEmployee($id)]);
    }

    private function save(Request $request, ?int $id)
    {
        $data = $request->validate(['name' => 'required|string|max:255', 'code' => 'nullable|string|max:100', 'notes' => 'nullable|string|max:5000'],
            ['name.required' => "Enter the employee's name."]);

        // Similar names are shown once; saving again with the same name confirms it.
        if ($request->input('confirmed_name') !== $data['name']) {
            $similar = $this->employees->similar($data['name'], $id ?? 0);
            if ($similar->isNotEmpty()) {
                return back()->withInput()->with('similar', $similar->map(fn ($e) => $e->name.($e->code ? " ({$e->code})" : '').($e->is_active ? '' : ' [inactive]'))->all());
            }
        }
        $this->employees->save($id, $data['name'], $data['code'] ?? null, $request->boolean('is_active'), $data['notes'] ?? null);

        return redirect()->route('employees.index')->with('success', trim($data['name']).' saved.');
    }
}
