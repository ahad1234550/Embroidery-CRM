<?php

namespace App\Services;

use App\Core\BonusSlab;
use App\Core\BusinessRuleException;
use App\Core\Dates;
use App\Core\StitchRate;
use App\Core\WeekPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Builds a clearly marked DEMO database for training. Refuses to run on a database that already contains employees.
 * All names, rates, slabs and figures are invented examples, NOT business policy. Same data as the desktop demo.
 */
final class DemoData
{
    public function __construct(private readonly EmployeeService $employees, private readonly LtService $lts, private readonly RulesService $rules,
        private readonly DailyService $daily, private readonly PaymentService $payments) {}

    public function populate(string $today): void
    {
        if (DB::table('employees')->exists()) {
            throw new BusinessRuleException('Demo data can only be created in an empty database.');
        }
        DB::table('app_settings')->updateOrInsert(['key' => 'IsDemo'], ['value' => '1']);
        $thisWeek = WeekPeriod::for($today);
        $start = $thisWeek->previous()->start;
        try {
            Carbon::setTestNow("$start 08:00:00");
            foreach ([['DEMO up to 999', 1, 999, 100], ['DEMO 1,000-2,999', 1000, 2999, 200], ['DEMO 3,000+', 3000, null, 350]] as [$name, $min, $max, $points]) {
                $this->rules->saveStitchRate(new StitchRate(null, $name, $min, $max, $points, $start));
            }
            foreach ([[0, 10000, 0], [10000, 20000, 20000], [20000, 30000, 40000], [30000, null, 60000]] as [$min, $max, $bonus]) {
                $this->rules->saveBonusSlab(new BonusSlab(null, $min, $max, $bonus, $start, notes: 'DEMO'));
            }
            $this->rules->setPuffy(100, 'DEMO value');
            $emp = [];
            foreach (['Demo Employee A', 'Demo Employee B', 'Demo Employee C'] as $i => $name) {
                $emp[] = $this->employees->save(null, $name, 'D'.($i + 1), true, 'Demo record');
            }
            $lt1 = $this->lts->save(null, 'DEMO-20', 'Demo logo', 2000, 1000, true, 'DEMO');
            $lt2 = $this->lts->save(null, 'DEMO-21', 'Demo badge', 1000, 500, true, 'DEMO');
            $lt3 = $this->lts->save(null, 'DEMO-22', 'Demo crest', 600, 3200, true, 'DEMO');

            // Last week (Saturday–Friday) is finalized; this week up to today is left as draft.
            for ($d = $start; $d <= $today; $d = Dates::addDays($d, 1)) {
                Carbon::setTestNow("$d 18:00:00");
                foreach ($emp as $i => $id) {
                    $seed = (int) date('z', strtotime($d)) + 1 + $i * 7;
                    $absent = $seed % 9 === 0;
                    $rec = $this->daily->setAttendance($id, $d, $absent ? 'Absent' : 'Present');
                    if (! $absent) {
                        $this->daily->addEntry($rec, $lt1, 20 + $seed % 25, $seed % 3 === 0);
                        $this->daily->addEntry($rec, $i === 2 ? $lt3 : $lt2, 5 + $seed % 10, false);
                    }
                    if ($d < $thisWeek->start) {
                        $this->daily->finalize($rec);
                    }
                }
            }
            Carbon::setTestNow("{$thisWeek->start} 10:00:00");
            $this->payments->recordPayment($emp[0], $start, $this->payments->weeklyFor($emp[0], $start)->outstanding(), $thisWeek->start, 'DEMO-PAY-1', 'Demo payment');
        } finally {
            Carbon::setTestNow();
        }
    }
}
