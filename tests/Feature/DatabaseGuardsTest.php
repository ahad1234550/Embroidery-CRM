<?php

namespace Tests\Feature;

use App\Support\DatabaseGuards;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The desktop schema checks: the database refuses rule violations even when every service is bypassed. */
class DatabaseGuardsTest extends TestCase
{
    use RefreshDatabase;

    private const AT = ['created_at' => '2026-12-07 10:00:00', 'updated_at' => '2026-12-07 10:00:00'];

    public function test_all_guards_are_installed(): void
    {
        [$installed, $expected] = DatabaseGuards::status();
        $this->assertSame($expected, $installed);
    }

    public function test_rules_cannot_overlap_be_negative_or_be_deleted(): void
    {
        $this->seedRules();
        $this->rules->setPuffy(100);
        $rate = ['name' => 'X', 'effective_from' => '2026-01-01'] + self::AT;
        $slab = ['bonus_paisa' => 1, 'effective_from' => '2026-01-01'] + self::AT;
        $this->databaseRefuses(fn () => DB::table('stitch_rate_rules')->insert($rate + ['min_stitches' => 1999, 'max_stitches' => 2500, 'points_per_piece_x100' => 1]));
        $this->databaseRefuses(fn () => DB::table('stitch_rate_rules')->where('name', 'Fixture B')->update(['max_stitches' => 2000]));
        $this->databaseRefuses(fn () => DB::table('stitch_rate_rules')->insert($rate + ['is_active' => 0, 'min_stitches' => 1, 'max_stitches' => 2, 'points_per_piece_x100' => -1]));
        $this->databaseRefuses(fn () => DB::table('stitch_rate_rules')->delete());
        $this->databaseRefuses(fn () => DB::table('bonus_rules')->insert($slab + ['min_points_x100' => 15000, 'max_points_x100' => 25000]));
        $this->databaseRefuses(fn () => DB::table('bonus_rules')->delete());
        $this->databaseRefuses(fn () => DB::table('puffy_points_history')->update(['puffy_points_x100' => 5]));
        $this->databaseRefuses(fn () => DB::table('puffy_points_history')->delete());
        $this->databaseRefuses(fn () => DB::table('rate_rule_change_history')->delete());
    }

    public function test_quantities_attendance_and_locked_days(): void
    {
        $this->seedRules();
        [$a, $b] = [$this->employee('Ahad'), $this->employee('Bilal')];
        [$lt20, $lt21] = [$this->lt('20', 200, 1000), $this->lt('21', 100, 500)];
        $rec = $this->present($a);
        $absent = $this->daily->setAttendance($b, self::MON, 'Absent');
        $row = fn (int $r, int $lt, int $n) => DB::table('daily_work_entries')->insertGetId(['daily_bonus_record_id' => $r, 'lt_job_id' => $lt, 'pieces' => $n] + self::AT);

        $this->databaseRefuses(fn () => $row($absent, $lt20, 10));
        $row($rec, $lt20, 100);
        $e2 = $row($rec, $lt21, 50);
        $this->databaseRefuses(fn () => $row($rec, $lt20, 101));
        $this->databaseRefuses(fn () => DB::table('daily_work_entries')->where('id', $e2)->update(['pieces' => 101]));
        $this->databaseRefuses(fn () => $row($rec, $lt21, 0));
        $this->databaseRefuses(fn () => $row($rec, 999999, 1));
        $this->databaseRefuses(fn () => DB::table('lt_jobs')->where('id', $lt20)->update(['total_pieces' => 99]));
        $this->databaseRefuses(fn () => DB::table('daily_bonus_records')->where('id', $rec)->update(['attendance' => 'Absent']));
        $this->databaseRefuses(fn () => DB::table('daily_bonus_records')->insert(['employee_id' => $a, 'work_date' => self::MON, 'attendance' => 'Present'] + self::AT));

        $this->daily->finalize($rec);
        $this->databaseRefuses(fn () => $row($rec, $lt21, 1));
        $this->databaseRefuses(fn () => DB::table('daily_work_entries')->where('id', $e2)->update(['pieces' => 40]));
        $this->databaseRefuses(fn () => DB::table('daily_work_entries')->where('id', $e2)->delete());
        $this->databaseRefuses(fn () => DB::table('daily_bonus_records')->where('id', $rec)->delete());
        $this->databaseRefuses(fn () => DB::table('daily_bonus_records')->where('id', $rec)->update(['status' => 'Draft']));
        $this->databaseRefuses(fn () => DB::table('daily_bonus_snapshots')->update(['bonus_paisa' => 1]));
        $this->databaseRefuses(fn () => DB::table('daily_bonus_snapshots')->update(['superseded' => 1, 'bonus_paisa' => 1]));
        $this->databaseRefuses(fn () => DB::table('daily_bonus_snapshots')->delete());
        $this->databaseRefuses(fn () => DB::table('finalized_work_snapshots')->update(['pieces' => 1]));
        $this->databaseRefuses(fn () => DB::table('finalized_work_snapshots')->delete());
        $this->daily->reopen($rec, 'check');
        $this->databaseRefuses(fn () => DB::table('daily_bonus_snapshots')->update(['superseded' => 0]));
    }

    public function test_stock_cannot_be_given_twice_or_vanish(): void
    {
        [$red, $blue] = [DB::table('stock_items')->insertGetId(['name' => 'Red'] + self::AT), DB::table('stock_items')->insertGetId(['name' => 'Blue'] + self::AT)];
        $buy = fn (int $q, int $price = 500) => DB::table('stock_purchases')->insertGetId(['item_id' => $red, 'quantity_x100' => $q, 'price_paisa' => $price, 'purchase_date' => self::MON] + self::AT);
        $give = fn (int $c, int $q) => DB::table('stock_issues')->insertGetId(['item_id' => $c, 'quantity_x100' => $q, 'issue_date' => self::MON] + self::AT);
        $p = $buy(100);
        $this->databaseRefuses(fn () => $buy(0));
        $this->databaseRefuses(fn () => $buy(100, 0));
        $i = $give($red, 60);
        $this->databaseRefuses(fn () => $give($red, 41));
        $this->databaseRefuses(fn () => $give($blue, 1));
        $this->databaseRefuses(fn () => DB::table('stock_issues')->where('id', $i)->update(['quantity_x100' => 101]));
        $this->databaseRefuses(fn () => DB::table('stock_issues')->where('id', $i)->update(['item_id' => $blue]));
        $this->databaseRefuses(fn () => DB::table('stock_purchases')->where('id', $p)->update(['quantity_x100' => 59]));
        $this->databaseRefuses(fn () => DB::table('stock_purchases')->where('id', $p)->update(['item_id' => $blue]));
        $this->databaseRefuses(fn () => DB::table('stock_purchases')->where('id', $p)->delete());
        $this->databaseRefuses(fn () => DB::table('stock_items')->where('id', $red)->delete());
        DB::table('stock_issues')->where('id', $i)->update(['quantity_x100' => 100]);
        DB::table('stock_issues')->where('id', $i)->delete();
        DB::table('stock_purchases')->where('id', $p)->delete();
        $this->assertSame(0, DB::table('stock_purchases')->count());
    }

    public function test_snapshot_formula_payments_and_audit_log(): void
    {
        $this->seedRules();
        $a = $this->employee('Ahad');
        $rec = $this->present($a);
        $this->daily->addEntry($rec, $this->lt('20', 200, 1000), 100, false);
        $this->daily->finalize($rec);
        $snap = (array) DB::table('finalized_work_snapshots')->first();
        unset($snap['id']);
        $this->databaseRefuses(fn () => DB::table('finalized_work_snapshots')->insert(['row_points_x100' => 1] + $snap));
        $this->databaseRefuses(fn () => DB::table('finalized_work_snapshots')->insert(['puffy_points_x100' => 100, 'final_rate_x100' => 300, 'row_points_x100' => 30000] + $snap));

        $this->payments->recordPayment($a, self::MON, 100, self::MON);
        $this->databaseRefuses(fn () => DB::table('weekly_payments')->update(['amount_paisa' => 1]));
        $this->databaseRefuses(fn () => DB::table('weekly_payments')->delete());
        $pay = ['employee_id' => $a, 'payment_date' => self::MON, 'created_at' => '2026-12-07 10:00:00'];
        $this->databaseRefuses(fn () => DB::table('weekly_payments')->insert($pay + ['week_start' => self::MON, 'amount_paisa' => 5]));      // not a Saturday
        $this->databaseRefuses(fn () => DB::table('weekly_payments')->insert($pay + ['week_start' => '2026-12-05', 'amount_paisa' => 0]));
        $this->databaseRefuses(fn () => DB::table('audit_log')->insert(['occurred_at' => '2026-12-07', 'action' => 'Reopen', 'entity_type' => 'x']));
        $this->databaseRefuses(fn () => DB::table('audit_log')->update(['details' => 'x']));
        $this->databaseRefuses(fn () => DB::table('audit_log')->delete());
    }
}
