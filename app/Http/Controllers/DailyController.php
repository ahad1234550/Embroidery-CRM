<?php

namespace App\Http\Controllers;

use App\Core\BusinessRuleException;
use App\Core\Dates;
use App\Core\Num;
use App\Services\DailyService;
use App\Services\LtService;
use App\Services\PaymentService;
use Illuminate\Http\Request;

/** Daily Bonus & Attendance (spec §9). */
class DailyController extends Controller
{
    public function __construct(private readonly DailyService $daily, private readonly LtService $lts, private readonly PaymentService $payments) {}

    public function index(Request $request)
    {
        $date = $this->filterDate($request);
        $inactive = $request->boolean('inactive');
        $day = $this->daily->day($date, $inactive);
        $selected = collect($day)->firstWhere('employeeId', $this->id($request, 'employee'));
        $editable = $selected?->attendance === 'Present' && ! $selected->isFinalized;

        return view('daily.index', [
            'date' => $date, 'inactive' => $inactive, 'day' => $day, 'selected' => $selected, 'editable' => $editable,
            'snapshot' => $selected?->isFinalized ? $this->daily->currentSnapshot($selected->recordId) : null,
            'lts' => $editable ? $this->lts->all(includeClosed: false) : collect(),
            'editRow' => $editable ? collect($selected->result->rows)->firstWhere('entryId', $this->id($request, 'row')) : null,
            'unrecorded' => collect($day)->where('employeeActive', true)->whereNull('attendance')->count(),
        ]);
    }

    // ------------------------------------------------------------ attendance

    public function attendance(Request $request)
    {
        $date = $this->requireDate($request, 'date', 'Date');
        $employee = $this->id($request, 'employee');
        $this->daily->setAttendance($employee, $date, (string) $request->input('status'));

        return $this->toDay($request, $date, $employee);
    }

    public function markPresent(Request $request)
    {
        $date = $this->requireDate($request, 'date', 'Date');
        $n = $this->daily->markUnrecordedPresent($date);

        return $this->toDay($request, $date, $this->id($request, 'employee'))->with('success', "$n employee(s) marked Present.");
    }

    public function clearAttendance(Request $request, int $record)
    {
        $rec = $this->record($record);
        $this->daily->clearAttendance($record);

        return $this->toDay($request, $rec->work_date, $rec->employee_id)->with('success', "{$rec->employee_name} is 'Not recorded' again for this date.");
    }

    // ------------------------------------------------------------ work rows

    public function addEntry(Request $request, int $record)
    {
        $rec = $this->record($record);
        $this->daily->addEntry($record, $this->chosenLt($request, allowClosed: false)->id, Num::requireWhole($request->input('pieces'), 'Pieces completed'), $request->boolean('puffy'));

        return $this->toDay($request, $rec->work_date, $rec->employee_id)->with('success', 'Work row added.');
    }

    public function updateEntry(Request $request, int $record, int $entry)
    {
        $rec = $this->record($record);
        // The service decides what is allowed for an existing row whose LT has been closed since.
        $this->daily->updateEntry($entry, $this->chosenLt($request, allowClosed: true)->id, Num::requireWhole($request->input('pieces'), 'Pieces completed'), $request->boolean('puffy'));

        return $this->toDay($request, $rec->work_date, $rec->employee_id)->with('success', 'Work row updated.');
    }

    public function deleteEntry(Request $request, int $record, int $entry)
    {
        $rec = $this->record($record);
        $this->daily->deleteEntry($entry);

        return $this->toDay($request, $rec->work_date, $rec->employee_id)->with('success', 'Work row removed.');
    }

    // ------------------------------------------------------------ finalize

    public function finalize(Request $request, int $record)
    {
        $rec = $this->record($record);
        $this->daily->finalize($record, $request->boolean('confirm_recalculation'), $this->expected($request));

        return $this->toDay($request, $rec->work_date, $rec->employee_id)->with('success', "{$rec->employee_name} is finalized for ".Dates::show($rec->work_date).'.');
    }

    /** A reopened day: previous and recalculated values side by side, to be confirmed explicitly (rule D14). */
    public function confirm(Request $request, int $record)
    {
        $rec = $this->record($record);
        $preview = $rec->status === 'Draft' ? $this->daily->previewCorrection($record) : null;
        if ($preview === null) {
            return $this->toDay($request, $rec->work_date, $rec->employee_id);
        }
        // The reopened day is not part of "earned" while it is a draft.
        $week = $this->payments->weeklyFor((int) $rec->employee_id, $rec->work_date);

        return view('daily.confirm', $preview + ['rec' => $rec, 'paid' => $week->paid, 'earnedAfter' => $week->earned + $preview['recalculated']->bonusPaisa]);
    }

    public function finalizeDay(Request $request)
    {
        $date = $this->requireDate($request, 'date', 'Date');
        $problems = $this->daily->finalizeDate($date, $this->expected($request));
        $redirect = $this->toDay($request, $date, $this->id($request, 'employee'));

        return $problems === []
            ? $redirect->with('success', 'All employee days for '.Dates::show($date).' are finalized. Reminder: make a backup after the day\'s work (Backup & Restore).')
            : $redirect->with('warning', array_merge(['These could not be finalized and remain Draft:'], $problems));
    }

    // ------------------------------------------------------------ correction workflow

    public function reopenForm(Request $request, int $record)
    {
        $rec = $this->record($record);
        if ($rec->status !== 'Finalized') {
            return $this->toDay($request, $rec->work_date, $rec->employee_id);
        }

        return view('daily.reopen', ['rec' => $rec, 'snapshot' => $this->daily->currentSnapshot($record),
            'paid' => $this->payments->weeklyFor((int) $rec->employee_id, $rec->work_date)->paid]);
    }

    public function reopen(Request $request, int $record)
    {
        $rec = $this->record($record);
        $request->validate(['reason' => 'nullable|string|max:2000']);
        $paid = $this->payments->weeklyFor((int) $rec->employee_id, $rec->work_date)->paid;
        if ($paid > 0 && ! $request->boolean('accept_paid')) {
            throw new BusinessRuleException(Num::rupees($paid).' has already been paid for this week. Tick the box to confirm that you want to reopen it anyway.');
        }
        $this->daily->reopen($record, $request->input('reason'));

        return $this->toDay($request, $rec->work_date, $rec->employee_id)->with('warning', "{$rec->employee_name}'s day is reopened. Correct it, then use 'Finalize selected'.");
    }

    public function history(int $record)
    {
        return view('daily.history', ['rec' => $this->record($record), 'versions' => $this->daily->snapshotHistory($record)]);
    }

    // ------------------------------------------------------------ helpers

    private function record(int $id): object
    {
        return $this->daily->record($id) ?? throw new BusinessRuleException('The daily record no longer exists.');
    }

    private function chosenLt(Request $request, bool $allowClosed): object
    {
        $typed = trim((string) $request->input('lt'));
        if ($typed === '') {
            throw new BusinessRuleException('Enter or choose an LT number.');
        }
        $lt = $this->lts->findByNumber($typed) ?? throw new BusinessRuleException("LT number '$typed' does not exist.");
        if (! $lt->active && ! $allowClosed) {
            throw new BusinessRuleException("LT {$lt->lt_number} is closed. Reopen it in LT Number System before adding work.");
        }

        return $lt;
    }

    private function expected(Request $request): string
    {
        $value = $request->input('expected');

        return is_string($value) && $value !== '' ? $value : throw new BusinessRuleException('Open the day again and check the figures before finalizing.');
    }

    private function toDay(Request $request, string $date, ?int $employee)
    {
        return redirect()->route('daily', array_filter(['date' => $date, 'employee' => $employee, 'inactive' => $request->boolean('inactive') ? 1 : null]));
    }
}
