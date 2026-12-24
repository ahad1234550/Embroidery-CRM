<?php

namespace App\Services;

use App\Core\BusinessRuleException;
use App\Core\Dates;
use App\Core\Num;
use App\Core\PaymentRules;
use App\Core\WeekPeriod;
use App\Core\WeeklyRow;
use App\Support\DataVersion;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Saturday–Friday weekly bonus and payments (spec §11).
 * Earned = sum of current finalized daily bonuses in the week; drafts are never counted.
 * Each payment is a separate, unchangeable row and never alters the earned amount.
 */
final class PaymentService
{
    /** @return list<WeeklyRow> four queries, however many employees there are */
    public function weekly(string $anyDateInWeek): array
    {
        return DB::transaction(fn () => $this->loadWeek(WeekPeriod::for($anyDateInWeek)));   // one consistent view of the data
    }

    /** @return list<WeeklyRow> */
    private function loadWeek(WeekPeriod $w): array
    {
        $days = [$w->start, $w->end()];

        /** @var array<int, WeeklyRow> $rows */
        $rows = [];
        $employees = DB::table('employees as e')->where('e.is_active', 1)
            ->orWhereExists(fn ($q) => $q->selectRaw('1')->from('daily_bonus_records as r')->whereColumn('r.employee_id', 'e.id')->whereBetween('r.work_date', $days))
            ->orWhereExists(fn ($q) => $q->selectRaw('1')->from('weekly_payments as p')->whereColumn('p.employee_id', 'e.id')->where('p.week_start', $w->start))
            ->orderBy('e.name')->orderBy('e.id')->get(['e.id', 'e.name']);
        foreach ($employees as $e) {
            $rows[$e->id] = new WeeklyRow((int) $e->id, $e->name);
        }
        foreach (DB::table('daily_bonus_snapshots')->where('superseded', 0)->whereBetween('work_date', $days)
            ->get(['employee_id', 'work_date', 'attendance', 'total_pieces', 'total_points_x100', 'bonus_paisa']) as $s) {
            $row = $rows[$s->employee_id];
            $row->dailyBonus[Dates::daysBetween($w->start, $s->work_date)] = (int) $s->bonus_paisa;
            $row->earned += (int) $s->bonus_paisa;
            $row->totalPieces += (int) $s->total_pieces;
            $row->totalPointsX100 += (int) $s->total_points_x100;
            $row->presentDays += $s->attendance === 'Present' ? 1 : 0;
        }
        foreach (DB::table('daily_bonus_records')->where('status', 'Draft')->whereBetween('work_date', $days)->groupBy('employee_id')
            ->selectRaw('employee_id, COUNT(*) AS n')->get() as $d) {
            $rows[$d->employee_id]->draftDays = (int) $d->n;
        }
        foreach (DB::table('weekly_payments')->where('week_start', $w->start)->orderBy('id')->get(['employee_id', 'amount_paisa', 'payment_date', 'reference']) as $p) {
            $row = $rows[$p->employee_id];
            $row->paid += (int) $p->amount_paisa;
            $row->lastPaymentDate = max($row->lastPaymentDate ?? '', $p->payment_date);
            $row->lastReference = $p->reference;
        }

        return array_values($rows);
    }

    public function weeklyFor(int $employeeId, string $anyDateInWeek): ?WeeklyRow
    {
        foreach ($this->weekly($anyDateInWeek) as $row) {
            if ($row->employeeId === $employeeId) {
                return $row;
            }
        }

        return null;
    }

    /** Records a payment for an employee's week; it may not exceed the outstanding amount. */
    public function recordPayment(int $employeeId, string $anyDateInWeek, int $amount, string $paymentDate, ?string $reference = null, ?string $notes = null): int
    {
        $w = WeekPeriod::for($anyDateInWeek);

        return DataVersion::save(function () use ($employeeId, $w, $amount, $paymentDate, $reference, $notes) {
            // Locking the employee makes two simultaneous payments wait for each other, so the week cannot be overpaid.
            if (! DB::table('employees')->where('id', $employeeId)->lockForUpdate()->exists()) {
                throw new BusinessRuleException('The employee no longer exists.');
            }
            $earned = (int) DB::table('daily_bonus_snapshots')->where('superseded', 0)->where('employee_id', $employeeId)
                ->whereBetween('work_date', [$w->start, $w->end()])->sharedLock()->sum('bonus_paisa');
            $paid = (int) DB::table('weekly_payments')->where('employee_id', $employeeId)->where('week_start', $w->start)->sharedLock()->sum('amount_paisa');
            PaymentRules::validatePayment($amount, $earned, $paid)->throwIfInvalid();

            $id = DB::table('weekly_payments')->insertGetId(['employee_id' => $employeeId, 'week_start' => $w->start, 'amount_paisa' => $amount,
                'payment_date' => $paymentDate, 'reference' => trim((string) $reference) ?: null, 'notes' => trim((string) $notes) ?: null, 'created_at' => Dates::now()]);
            Audit::log('RecordPayment', 'WeeklyPayment', $id, "Employee $employeeId, week {$w->start}: paid ".Num::rupees($amount)." on $paymentDate (earned ".
                Num::rupees($earned).', previously paid '.Num::rupees($paid).')');

            return $id;
        });
    }

    public function payments(int $employeeId, string $anyDateInWeek): Collection
    {
        return DB::table('weekly_payments')->where('employee_id', $employeeId)->where('week_start', WeekPeriod::for($anyDateInWeek)->start)->orderBy('id')->get();
    }

    /**
     * Earned and paid per employee per week over any period, in three queries (no query per week).
     *
     * @return list<object{week: WeekPeriod, employee: string, earned: int, paid: int}>
     */
    public function balances(string $from, string $to): array
    {
        $first = WeekPeriod::for($from)->start;
        $last = WeekPeriod::for($to)->end();
        $totals = [];
        // DAYOFWEEK: Saturday = 7, Sunday = 1 … Friday = 6, so (DAYOFWEEK % 7) is the number of days since Saturday.
        foreach (DB::table('daily_bonus_snapshots')->where('superseded', 0)->whereBetween('work_date', [$first, $last])->groupBy('week', 'employee_id')
            ->selectRaw('DATE_SUB(work_date, INTERVAL (DAYOFWEEK(work_date) % 7) DAY) AS week, employee_id, SUM(bonus_paisa) AS earned')->get() as $r) {
            $totals[$r->week][$r->employee_id]['earned'] = (int) $r->earned;
        }
        foreach (DB::table('weekly_payments')->whereBetween('week_start', [$first, $last])->groupBy('week_start', 'employee_id')
            ->selectRaw('week_start, employee_id, SUM(amount_paisa) AS paid')->get() as $r) {
            $totals[$r->week_start][$r->employee_id]['paid'] = (int) $r->paid;
        }
        if ($totals === []) {
            return [];
        }
        ksort($totals);
        $names = DB::table('employees')->orderBy('name')->orderBy('id')->pluck('name', 'id');
        $list = [];
        foreach ($totals as $week => $byEmployee) {
            $period = WeekPeriod::for($week);
            foreach ($names as $id => $name) {
                $earned = $byEmployee[$id]['earned'] ?? 0;
                $paid = $byEmployee[$id]['paid'] ?? 0;
                if ($earned !== 0 || $paid !== 0) {
                    $list[] = (object) ['week' => $period, 'employee' => $name, 'earned' => $earned, 'paid' => $paid];
                }
            }
        }

        return $list;
    }
}
