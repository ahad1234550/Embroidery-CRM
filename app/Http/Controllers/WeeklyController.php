<?php

namespace App\Http\Controllers;

use App\Core\Num;
use App\Core\WeekPeriod;
use App\Services\PaymentService;
use Illuminate\Http\Request;

/** Weekly Bonus Payments (spec §11): Saturday–Friday; earned / paid / outstanding. */
class WeeklyController extends Controller
{
    public function __construct(private readonly PaymentService $payments) {}

    public function index(Request $request)
    {
        $date = $this->filterDate($request);
        $rows = $this->payments->weekly($date);
        $selected = collect($rows)->firstWhere('employeeId', $this->id($request, 'employee'));

        return view('weekly', ['date' => $date, 'week' => WeekPeriod::for($date), 'rows' => $rows, 'selected' => $selected,
            'payments' => $selected ? $this->payments->payments($selected->employeeId, $date) : collect()]);
    }

    public function pay(Request $request)
    {
        $request->validate(['reference' => 'nullable|string|max:255', 'notes' => 'nullable|string|max:5000']);
        $date = $this->requireDate($request, 'week', 'Week');
        $employee = $this->id($request, 'employee');
        $amount = Num::requireHundredths($request->input('amount'), 'Amount paid');
        $this->payments->recordPayment($employee, $date, $amount, $this->requireDate($request, 'payment_date', 'Payment date'), $request->input('reference'), $request->input('notes'));

        return redirect()->route('weekly', ['date' => $date, 'employee' => $employee])->with('success', 'Payment of '.Num::rupees($amount).' recorded.');
    }
}
