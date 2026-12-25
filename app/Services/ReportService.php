<?php

namespace App\Services;

use App\Core\AttendanceStats;
use App\Core\BusinessRuleException;
use App\Core\Dates;
use App\Core\DaySummary;
use App\Core\Num;
use App\Core\PaymentRules;
use App\Core\Report;
use App\Core\StockLedger;
use App\Core\WeekPeriod;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * All reports (spec §13). Every report runs a fixed number of queries.
 * Finalized figures come from immutable snapshots; drafts are marked as provisional where shown.
 */
final class ReportService
{
    /** Report list in the same order as the desktop application, plus the website's stock report: key => [label, inputs used]. */
    public const KINDS = [
        'daily' => ['Daily bonus report', ['to']],
        'detail' => ['Finalized work detail (Puffy / final rate)', ['from', 'to']],
        'weekly' => ['Weekly bonus / payment report', ['to']],
        'stock' => ['Weekly embroidery stock report', ['to']],
        'attendance' => ['Attendance report', ['from', 'to']],
        'lt' => ['LT production report', []],
        'employee-lt' => ['Employee-by-LT report', ['from', 'to', 'employee']],
        'performance' => ['Employee performance report', ['from', 'to']],
        'expense' => ['Bonus expense report', ['from', 'to', 'group']],
        'outstanding' => ['Payment outstanding report', ['from', 'to']],
        'rules' => ['Rate / rule change history', []],
        'audit' => ['Finalization / correction audit', ['from', 'to']],
        'backups' => ['Backup history', []],
    ];

    public function __construct(private readonly DailyService $daily, private readonly PaymentService $payments, private readonly LtService $lts,
        private readonly StockService $stock) {}

    public function make(string $kind, string $from, string $to, string $group = 'Day', ?int $employeeId = null): Report
    {
        if (in_array('from', self::KINDS[$kind][1], true) && $to < $from) {
            throw new BusinessRuleException("The 'to' date cannot be earlier than the 'from' date.");
        }

        return match ($kind) {
            'daily' => $this->daily($to),
            'detail' => $this->workDetail($from, $to),
            'weekly' => $this->weeklyWithStock($to),
            'stock' => $this->stock($to),
            'attendance' => $this->attendance($from, $to),
            'lt' => $this->ltProduction(),
            'employee-lt' => $this->employeeByLt($from, $to, $employeeId),
            'performance' => $this->performance($from, $to),
            'expense' => $this->expense($from, $to, $group),
            'outstanding' => $this->outstanding($from, $to),
            'rules' => $this->ruleHistory(),
            'audit' => $this->audit($from, $to),
            'backups' => $this->backupHistory(),
        };
    }

    // 1. Daily bonus report
    public function daily(string $date): Report
    {
        return $this->dailyFrom($date, $this->daily->day($date));
    }

    /** @param list<DaySummary> $day */
    private function dailyFrom(string $date, array $day): Report
    {
        $r = new Report('Daily Bonus Report', Dates::show($date), ['Employee', 'Attendance', 'LT rows', 'Pieces', 'Points', 'Daily bonus (Rs.)', 'Status', 'Problems'], [2, 3, 4, 5]);
        $r->note = 'Draft days are provisional and may change; finalized days use their saved snapshot.';
        $pieces = $points = $bonus = 0;
        foreach ($day as $s) {
            $r->add($s->employeeName, $s->attendanceText(), Num::whole($s->rowCount), Num::whole($s->totalPieces), Num::points($s->totalPointsX100),
                $s->bonusPaisa === null ? '—' : Num::points($s->bonusPaisa), $s->status, implode(' ', $s->problems));
            $pieces += $s->totalPieces;
            $points += $s->totalPointsX100;
            $bonus += $s->isFinalized ? $s->bonusPaisa : 0;
        }
        $r->total('TOTAL', '', '', Num::whole($pieces), Num::points($points), Num::points($bonus).' (finalized)', '', '');

        return $r;
    }

    // 1b. Finalized work detail (per row, with Puffy and final rate)
    public function workDetail(string $from, string $to): Report
    {
        $r = new Report('Finalized Work Detail', Dates::range($from, $to), ['Date', 'Employee', 'LT', 'Stitches/pc', 'Pieces', 'Stitch rate', 'Puffy used',
            'Puffy points', 'Final rate', 'Row points', 'Finalized at'], [3, 4, 5, 7, 8, 9]);
        $r->note = 'Final rate = stitch rate + Puffy points (only when Puffy used). Row points = final rate × pieces. Values are the saved snapshots.';
        $pieces = $points = 0;
        foreach (DB::table('finalized_work_snapshots as w')->join('daily_bonus_snapshots as s', 's.id', '=', 'w.daily_bonus_snapshot_id')
            ->where('s.superseded', 0)->whereBetween('w.work_date', [$from, $to])->orderBy('w.work_date')->orderBy('w.employee_name')->orderBy('w.id')->get('w.*') as $w) {
            $r->add($w->work_date, $w->employee_name, $w->lt_number, Num::whole((int) $w->stitches_per_piece), Num::whole((int) $w->pieces),
                Num::points((int) $w->stitch_rate_x100), $w->puffy_used ? 'Yes' : 'No', Num::points((int) $w->puffy_points_x100),
                Num::points((int) $w->final_rate_x100), Num::points((int) $w->row_points_x100), $w->finalized_at);
            $pieces += (int) $w->pieces;
            $points += (int) $w->row_points_x100;
        }
        $r->total('TOTAL', '', '', '', Num::whole($pieces), '', '', '', '', Num::points($points), '');

        return $r;
    }

    // 2. Weekly bonus/payment report
    public function weekly(string $anyDate): Report
    {
        $w = WeekPeriod::for($anyDate);
        $r = new Report('Weekly Bonus & Payment Report', "$w; usual payment day ".Dates::show($w->usualPaymentDay()), ['Employee', 'Present days', 'Pieces', 'Points',
            'Sat', 'Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Earned (Rs.)', 'Paid (Rs.)', 'Outstanding (Rs.)', 'Status', 'Last payment', 'Reference', 'Draft days'],
            [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 17]);
        $r->note = 'Earned = sum of finalized daily bonuses only. Draft days are not included until finalized. '.
            'TOTAL outstanding adds only amounts still owed; overpayments are totalled separately and never offset other employees.';
        $earned = $paid = $owed = $over = 0;
        foreach ($this->payments->weekly($anyDate) as $e) {
            $r->add($e->employeeName, Num::whole($e->presentDays), Num::whole($e->totalPieces), Num::points($e->totalPointsX100),
                ...array_map(fn ($b) => $b === null ? '' : Num::points($b), $e->dailyBonus),
                ...[Num::points($e->earned), Num::points($e->paid), Num::points($e->outstanding()), $e->status(), $e->lastPaymentDate, $e->lastReference,
                    $e->draftDays > 0 ? Num::whole($e->draftDays) : '']);
            $earned += $e->earned;
            $paid += $e->paid;
            $owed += max(0, $e->outstanding());
            $over += max(0, -$e->outstanding());
        }
        $r->total('TOTAL', '', '', '', '', '', '', '', '', '', '', Num::points($earned), Num::points($paid), Num::points($owed),
            $over > 0 ? 'Overpaid total '.Num::points($over) : '', '', '', '');

        return $r;
    }

    /** The weekly report as shown and exported: bonus and payments, then the stock week that starts on the Sunday of that bonus week. */
    private function weeklyWithStock(string $anyDate): Report
    {
        $r = $this->weekly($anyDate);
        // Not $anyDate itself: a Saturday starts a bonus week but ends a stock week, and one bonus week must always show the same stock.
        $stock = $this->stock(Dates::addDays(WeekPeriod::for($anyDate)->start, 1));
        if (! $stock->isEmpty() || ! $stock->sections[0]->isEmpty()) {   // nothing extra for a factory that does not use the stock system
            $r->sections = [$stock, ...$stock->sections];
            $stock->sections = [];
        }

        return $r;
    }

    // 2b. Weekly embroidery stock report (website only): stock given with its price, then pending stock without prices
    public function stock(string $anyDate): Report
    {
        $w = WeekPeriod::forStock($anyDate);
        $r = new Report('Weekly Embroidery Stock Report', (string) $w, ['Date', 'Item', 'Stock given', 'Price (Rs.)', 'Total price (Rs.)'], [2, 3, 4]);
        $r->note = 'Stock weeks run Sunday to Saturday. Stock added first is given first, at the price it was bought for.';
        $issues = $this->stock->issues($w->start, $w->end());
        foreach ($issues->groupBy(fn ($g) => $g->date.' '.$g->item_id) as $same) {   // one row per item and date
            $r->add(Dates::show($same[0]->date), $same[0]->item, Num::quantity((int) $same->sum('quantity_x100')),
                StockService::priceText(StockLedger::merge($same->pluck('parts')->flatten(1)->all())), Num::points($same->sum('total')));
        }
        $r->total('TOTAL', '', '', '', Num::points($issues->sum('total')));

        $pending = new Report('Pending Stock', 'At the end of '.Dates::show(min($w->end(), Dates::today())), ['Item', 'Pending stock'], [1]);
        foreach ($this->stock->pending($w->end()) as $i) {
            $pending->add($i->name, Num::quantity($i->pending));
        }
        $r->sections = [$pending];

        return $r;
    }

    // 3. Attendance report
    public function attendance(string $from, string $to): Report
    {
        $days = Dates::daysBetween($from, $to) + 1;
        $r = new Report('Attendance Report', Dates::range($from, $to).' ('.Num::whole($days).' calendar days)',
            ['Employee', 'Present days', 'Absent days', 'Not recorded', 'Attendance %'], [1, 2, 3, 4]);
        $r->note = 'Attendance % = '.AttendanceStats::DENOMINATOR." 'Not recorded' = calendar days in the period with no attendance entry.";
        foreach (DB::table('employees as e')->leftJoin('daily_bonus_records as r', fn ($j) => $j->on('r.employee_id', '=', 'e.id')->whereBetween('r.work_date', [$from, $to]))
            ->where(fn ($q) => $q->where('e.is_active', 1)->orWhereNotNull('r.id'))->groupBy('e.id', 'e.name')->orderBy('e.name')->orderBy('e.id')
            ->selectRaw("e.name, COALESCE(SUM(r.attendance = 'Present'), 0) AS present, COALESCE(SUM(r.attendance = 'Absent'), 0) AS absent")->get() as $e) {
            $p = (int) $e->present;
            $a = (int) $e->absent;
            $pct = AttendanceStats::percentageX100($p, $a);
            $r->add($e->name, Num::whole($p), Num::whole($a), Num::whole($days - $p - $a), $pct === null ? '—' : Num::points($pct).'%');
        }

        return $r;
    }

    // 4. LT production report
    public function ltProduction(): Report
    {
        $r = new Report('LT Production Report', 'All LT jobs', ['LT number', 'Description', 'Stitches/pc', 'Assigned', 'Completed', 'Remaining', 'Completion %', 'Status'], [2, 3, 4, 5, 6]);
        $r->note = 'Completed = all accepted work entries (draft and finalized).';
        foreach ($this->lts->all(includeClosed: true) as $l) {
            $r->add($l->lt_number, $l->description, Num::whole($l->stitches_per_piece), Num::whole($l->total_pieces), Num::whole($l->completed),
                Num::whole($l->remaining), Num::points($l->progress_x100).'%', $l->status);
        }

        return $r;
    }

    // 5. Employee-by-LT report
    public function employeeByLt(string $from, string $to, ?int $employeeId): Report
    {
        $r = new Report('Employee-by-LT Report', Dates::range($from, $to), ['Employee', 'LT number', 'Pieces (all entries)', 'Pieces (finalized)', 'Points (finalized)'], [2, 3, 4]);
        $r->note = 'Points come from finalized snapshots only.';
        $final = DB::table('finalized_work_snapshots as f')->join('daily_bonus_snapshots as s', 's.id', '=', 'f.daily_bonus_snapshot_id')
            ->where('s.superseded', 0)->whereBetween('f.work_date', [$from, $to])->groupBy('f.employee_id', 'f.lt_job_id')
            ->selectRaw('f.employee_id, f.lt_job_id, SUM(f.pieces) AS pieces, SUM(f.row_points_x100) AS points');
        foreach (DB::table('daily_work_entries as w')->join('daily_bonus_records as d', 'd.id', '=', 'w.daily_bonus_record_id')
            ->join('employees as e', 'e.id', '=', 'd.employee_id')->join('lt_jobs as l', 'l.id', '=', 'w.lt_job_id')
            ->leftJoinSub($final, 'f', fn ($j) => $j->on('f.employee_id', '=', 'e.id')->on('f.lt_job_id', '=', 'l.id'))
            ->whereBetween('d.work_date', [$from, $to])->when($employeeId, fn ($q) => $q->where('e.id', $employeeId))
            ->groupBy('e.id', 'e.name', 'l.id', 'l.lt_number', 'f.pieces', 'f.points')->orderBy('e.name')->orderBy('e.id')->orderBy('l.lt_number')
            ->selectRaw('e.name, l.lt_number, SUM(w.pieces) AS pieces, COALESCE(f.pieces, 0) AS f_pieces, COALESCE(f.points, 0) AS f_points')->get() as $x) {
            $r->add($x->name, $x->lt_number, Num::whole((int) $x->pieces), Num::whole((int) $x->f_pieces), Num::points((int) $x->f_points));
        }

        return $r;
    }

    // 6. Employee performance report
    public function performance(string $from, string $to): Report
    {
        $r = new Report('Employee Performance Report', Dates::range($from, $to), ['Employee', 'Present days', 'Absent days', 'Pieces', 'Points', 'Bonus earned (Rs.)',
            'Average bonus / present day (Rs.)', 'Draft days (not counted)'], [1, 2, 3, 4, 5, 6, 7]);
        $r->note = 'Pieces, points and bonus come from finalized days only.';
        foreach ($this->performanceRows($from, $to) as $e) {
            $r->add($e->name, Num::whole((int) $e->present), Num::whole((int) $e->absent), Num::whole((int) $e->pieces), Num::points((int) $e->points), Num::points((int) $e->bonus),
                $e->final_present > 0 ? Num::points(Num::divideRounded((int) $e->bonus, (int) $e->final_present)) : '—', Num::whole((int) $e->drafts));
        }

        return $r;
    }

    private function performanceRows(string $from, string $to): iterable
    {
        $days = DB::table('daily_bonus_records')->whereBetween('work_date', [$from, $to])->groupBy('employee_id')
            ->selectRaw("employee_id, SUM(attendance = 'Present') AS present, SUM(attendance = 'Absent') AS absent, SUM(status = 'Draft') AS drafts");
        $final = DB::table('daily_bonus_snapshots')->where('superseded', 0)->whereBetween('work_date', [$from, $to])->groupBy('employee_id')
            ->selectRaw("employee_id, SUM(total_pieces) AS pieces, SUM(total_points_x100) AS points, SUM(bonus_paisa) AS bonus, SUM(attendance = 'Present') AS final_present");

        return DB::table('employees as e')->leftJoinSub($days, 'd', 'd.employee_id', '=', 'e.id')->leftJoinSub($final, 's', 's.employee_id', '=', 'e.id')
            ->where(fn ($q) => $q->where('e.is_active', 1)->orWhereNotNull('d.employee_id'))
            ->selectRaw('e.id, e.name, COALESCE(d.present, 0) AS present, COALESCE(d.absent, 0) AS absent, COALESCE(d.drafts, 0) AS drafts,
                COALESCE(s.pieces, 0) AS pieces, COALESCE(s.points, 0) AS points, COALESCE(s.bonus, 0) AS bonus, COALESCE(s.final_present, 0) AS final_present')
            ->orderByDesc('bonus')->orderBy('e.name')->orderBy('e.id')->get();
    }

    // 7. Bonus expense report
    public function expense(string $from, string $to, string $group): Report
    {
        $r = new Report("Bonus Expense Report ($group)", Dates::range($from, $to), ['Period', 'Finalized days', 'Total bonus (Rs.)'], [1, 2]);
        $r->note = 'Finalized bonuses only. Weeks run Saturday to Friday.';
        $totals = [];
        $count = $grand = 0;
        foreach (DB::table('daily_bonus_snapshots')->where('superseded', 0)->whereBetween('work_date', [$from, $to])->groupBy('work_date')->orderBy('work_date')
            ->selectRaw('work_date, COUNT(*) AS days, SUM(bonus_paisa) AS bonus')->get() as $d) {
            $key = match ($group) {
                'Week' => (string) WeekPeriod::for($d->work_date),
                'Month' => date('F Y', strtotime($d->work_date)),
                default => Dates::show($d->work_date),
            };
            $totals[$key] ??= [0, 0];
            $totals[$key][0] += (int) $d->days;
            $totals[$key][1] += (int) $d->bonus;
            $count += (int) $d->days;
            $grand += (int) $d->bonus;
        }
        foreach ($totals as $key => [$days, $bonus]) {
            $r->add($key, Num::whole($days), Num::points($bonus));
        }
        $r->total('TOTAL', Num::whole($count), Num::points($grand));

        return $r;
    }

    // 8. Payment outstanding report
    public function outstanding(string $from, string $to): Report
    {
        $r = new Report('Payment Outstanding Report', Dates::range($from, $to), ['Week (Sat–Fri)', 'Employee', 'Earned (Rs.)', 'Paid (Rs.)', 'Outstanding (Rs.)', 'Status'], [2, 3, 4]);
        $r->note = 'One row per employee per week that has earned bonus or payments. TOTAL outstanding adds only amounts still owed; '.
            'overpayments (possible only after a correction) are totalled separately.';
        $earned = $paid = $owed = $over = 0;
        foreach ($this->payments->balances($from, $to) as $b) {
            $out = $b->earned - $b->paid;
            $r->add((string) $b->week, $b->employee, Num::points($b->earned), Num::points($b->paid), Num::points($out), PaymentRules::status($b->earned, $b->paid));
            $earned += $b->earned;
            $paid += $b->paid;
            $owed += max(0, $out);
            $over += max(0, -$out);
        }
        $r->total('TOTAL', '', Num::points($earned), Num::points($paid), Num::points($owed), $over > 0 ? 'Overpaid total '.Num::points($over) : '');

        return $r;
    }

    // 9. Rate / rule change history
    public function ruleHistory(): Report
    {
        $r = new Report('Rate & Rule Change History', 'All changes', ['Changed at', 'Rule type', 'Rule ID', 'Action', 'Previous values', 'New values', 'User']);
        $r->note = 'x100 values are hundredths (e.g. ppp_x100=250 means 2.50 points per piece; bonus_paisa=20000 means Rs. 200.00).';
        $rates = DB::table('rate_rule_change_history')->selectRaw("changed_at, 'Stitch rate' AS kind, rule_id, action, old_values, new_values, user_name, id");
        $slabs = DB::table('bonus_rule_change_history')->selectRaw("changed_at, 'Bonus slab', rule_id, action, old_values, new_values, user_name, id");
        $puffy = DB::table('puffy_points_history')->selectRaw("changed_at, 'Puffy points', id, 'Set', NULL, CONCAT('puffy_x100=', puffy_points_x100, COALESCE(CONCAT('; ', notes), '')), user_name, id");
        foreach ($rates->unionAll($slabs)->unionAll($puffy)->orderByDesc('changed_at')->orderBy('kind')->orderByDesc('id')->get() as $h) {
            $r->add($h->changed_at, $h->kind, $h->rule_id, $h->action, $h->old_values, $h->new_values, $h->user_name);
        }

        return $r;
    }

    // 10. Finalization / correction audit report
    public function audit(string $from, string $to): Report
    {
        $r = new Report('Finalization & Correction Audit', Dates::range($from, $to), ['When (local time)', 'Action', 'Record type', 'Record ID', 'Details', 'Reason', 'User']);
        $r->note = 'Entries without a user came from the desktop application or an automatic task.';
        foreach (DB::table('audit_log')->whereBetween('occurred_at', [$from.' 00:00:00', $to.' 23:59:59'])
            // Account changes (email addresses, password resets) are for administrators only.
            ->when(Auth::user()?->isAdmin() === false, fn ($q) => $q->where('entity_type', '<>', 'User'))->orderByDesc('id')->get() as $a) {
            $r->add($a->occurred_at, $a->action, $a->entity_type, $a->entity_id, $a->details, $a->reason, $a->user_name === null ? '' : $a->user_name.($a->user_id ? " (#{$a->user_id})" : ''));
        }

        return $r;
    }

    // 11. Backup history
    public function backupHistory(int $limit = 500): Report
    {
        $r = new Report('Backup & Restore History', 'All', ['When', 'Operation', 'File', 'Result', 'Verified', 'Message', 'User']);
        foreach (DB::table('backup_history')->orderByDesc('id')->limit($limit)->get() as $b) {
            $r->add($b->occurred_at, $b->operation, $b->file_path, $b->succeeded ? 'Succeeded' : 'FAILED', $b->verified ? 'Yes' : 'No', $b->message, $b->user_name);
        }

        return $r;
    }

    // ------------------------------------------------------------ dashboard

    /** Everything on the dashboard for one date. Only real figures; zeros and empty tables when there is no data. */
    public function dashboard(string $date): array
    {
        $day = collect($this->daily->day($date));
        $week = WeekPeriod::for($date);
        $weekly = collect($this->payments->weekly($date));
        $lts = DB::query()->fromSub(DB::table('lt_jobs as l')->select('l.lt_number', 'l.status', 'l.total_pieces')
            ->selectRaw('COALESCE((SELECT SUM(w.pieces) FROM daily_work_entries w WHERE w.lt_job_id = l.id), 0) AS completed'), 'x');
        $ltTotals = (clone $lts)->selectRaw("COUNT(*) AS n, COALESCE(SUM(status = 'Active'), 0) AS active, COALESCE(SUM(completed >= total_pieces), 0) AS done")->first();
        $backup = DB::table('backup_history')->where(['operation' => 'Backup', 'succeeded' => 1, 'verified' => 1])->orderByDesc('id')->first(['occurred_at', 'file_path']);

        return [
            'date' => $date,
            'week' => $week,
            'employeesActive' => $day->where('employeeActive', true)->count(),
            'present' => $day->where('attendance', 'Present')->count(),
            'absent' => $day->where('attendance', 'Absent')->count(),
            'notRecorded' => $day->where('employeeActive', true)->whereNull('attendance')->count(),
            'pieces' => $day->sum('totalPieces'),
            'points' => $day->sum('totalPointsX100'),
            'bonus' => $day->where('isFinalized', true)->sum('bonusPaisa'),
            'draftDays' => $day->filter(fn ($s) => $s->recordId !== null && ! $s->isFinalized)->count(),
            'weekEarned' => $weekly->sum('earned'),
            'weekPaid' => $weekly->sum('paid'),
            'weekOutstanding' => $weekly->sum(fn ($w) => max(0, $w->outstanding())),   // overpayments never offset other employees
            'ltActive' => (int) $ltTotals->active,
            'ltCompleted' => (int) $ltTotals->done,
            'ltRemaining' => (int) $ltTotals->n - (int) $ltTotals->done,
            'lastBackup' => $backup,
            'today' => $this->dailyFrom($date, $day->all()),
            'weeklyBonus' => $weekly->filter(fn ($w) => $w->earned > 0)->sortByDesc('earned')->take(10)->values(),
            'top' => collect($this->performanceRows($week->start, $week->end()))->filter(fn ($e) => $e->points > 0)->take(10)->values(),
            'mostRemaining' => $lts->where('status', 'Active')->whereColumn('completed', '<', 'total_pieces')
                ->orderByRaw('total_pieces - completed DESC')->orderBy('lt_number')->limit(10)->get(),
        ];
    }
}
