<?php

namespace App\Http\Controllers;

use App\Core\BusinessRuleException;
use App\Core\Dates;
use App\Core\Report;
use App\Core\WeekPeriod;
use App\Services\CsvExporter;
use App\Services\EmployeeService;
use App\Services\ReportService;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    public function __construct(private readonly ReportService $reports) {}

    public function index(Request $request, EmployeeService $employees)
    {
        $filters = $this->filters($request);
        $report = $error = null;
        if ($request->has('report')) {
            try {
                $report = $this->build($filters);
            } catch (BusinessRuleException $e) {
                $error = $e->getMessage();
            }
        }
        $today = Dates::today();
        $week = WeekPeriod::for($today);
        $ranges = [
            'This week' => [$week->start, $today],
            'Last week' => [$week->previous()->start, $week->previous()->end()],
            'This month' => [substr($today, 0, 8).'01', $today],
            'Last month' => [now()->subMonthNoOverflow()->startOfMonth()->format('Y-m-d'), now()->subMonthNoOverflow()->endOfMonth()->format('Y-m-d')],
        ];

        return view('reports', $filters + ['built' => $report, 'error' => $error, 'employees' => $employees->options(), 'kinds' => $this->kinds($request), 'ranges' => $ranges]);
    }

    public function export(Request $request)
    {
        $report = $this->build($this->filters($request));

        return response(CsvExporter::toCsv($report), 200, ['Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.CsvExporter::fileName($report).'"']);
    }

    /** The backup history belongs to Backup & Restore, which is for administrators. */
    private function kinds(Request $request): array
    {
        return $request->user()->isAdmin() ? ReportService::KINDS : array_diff_key(ReportService::KINDS, ['backups' => 0]);
    }

    private function filters(Request $request): array
    {
        $today = Dates::today();
        $kind = $request->query('report');

        return [
            'report' => is_string($kind) && isset($this->kinds($request)[$kind]) ? $kind : 'daily',
            'from' => $this->filterDate($request, 'from', WeekPeriod::for($today)->start),
            'to' => $this->filterDate($request, 'to', $today),
            'group' => in_array($request->query('group'), ['Day', 'Week', 'Month'], true) ? $request->query('group') : 'Day',
            'employee' => $this->id($request, 'employee') ?: null,
        ];
    }

    private function build(array $f): Report
    {
        return $this->reports->make($f['report'], $f['from'], $f['to'], $f['group'], $f['employee']);
    }
}
