<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DailyService;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Drives the real screens over HTTP, exactly as a browser would. */
class ScreensTest extends TestCase
{
    use RefreshDatabase;

    public function test_complete_week_through_the_screens(): void
    {
        $this->actingAs($admin = $this->user());
        $this->post('/settings/puffy', ['puffy' => '1.00'])->assertSessionHasNoErrors();
        $this->post('/settings/puffy', ['puffy' => '2,5'])->assertSessionHasErrors();
        $rate = fn ($n, $min, $max, $p) => $this->post('/stitch-rates', ['name' => $n, 'min_stitches' => $min, 'max_stitches' => $max, 'points' => $p, 'effective_from' => '2026-01-01', 'is_active' => 1]);
        $rate('A', '1', '999', '1.00')->assertRedirect('/stitch-rates')->assertSessionHas('warning');   // gap above 999
        $rate('B', '1,000', '', '2.00')->assertSessionMissing('warning');
        $rate('C', '500', '1500', '2.00')->assertSessionHasErrors();
        $slab = fn ($min, $max, $b) => $this->post('/bonus-rules', ['min_points' => $min, 'max_points' => $max, 'bonus' => $b, 'effective_from' => '2026-01-01', 'is_active' => 1]);
        $slab('0', '100', '0')->assertSessionHasNoErrors();
        $slab('100', '300', '200.50')->assertSessionHasNoErrors();
        $slab('300', '', '600')->assertSessionHasNoErrors();

        $this->post('/employees', ['name' => 'Ahad', 'is_active' => 1])->assertRedirect('/employees');
        $this->from('/employees/new')->post('/employees', ['name' => 'ahad', 'is_active' => 1])->assertRedirect('/employees/new')->assertSessionHas('similar');   // asks first
        $this->assertSame(1, DB::table('employees')->count());
        $this->post('/employees', ['name' => 'ahad', 'is_active' => 1, 'confirmed_name' => 'ahad'])->assertRedirect('/employees');
        [$emp, $second] = DB::table('employees')->orderBy('id')->pluck('id')->all();
        $this->put("/employees/$second", ['name' => 'Bilal', 'is_active' => 1])->assertRedirect('/employees');
        $this->post('/lts', ['lt_number' => '20', 'total_pieces' => '200', 'stitches_per_piece' => '1,000', 'is_active' => 1])->assertRedirect('/lts');
        $this->post('/lts', ['lt_number' => '21', 'total_pieces' => '10.5', 'stitches_per_piece' => '500', 'is_active' => 1])->assertSessionHasErrors();

        // Attendance and work rows.
        $this->get('/daily')->assertOk()->assertSee('Not recorded')->assertSee('Select an employee above');
        $this->post('/daily/attendance', ['date' => self::MON, 'employee' => $emp, 'status' => 'Present'])->assertRedirect();
        $this->post('/daily/attendance', ['date' => self::MON, 'employee' => $second, 'status' => 'Absent'])->assertRedirect();
        $rec = (int) DB::table('daily_bonus_records')->where('employee_id', $emp)->value('id');
        $page = "/daily?date=2026-12-07&employee=$emp";
        $this->post("/daily/$rec/entries", ['lt' => ' 20 ', 'pieces' => '100', 'puffy' => 1])->assertRedirect();
        $this->from($page)->post("/daily/$rec/entries", ['lt' => '20', 'pieces' => '101'])->assertRedirect($page)->assertSessionHasErrors();
        $this->get($page)->assertSee('only 100 piece(s) remaining')->assertSee('value="101"', false);    // what was typed is kept
        $this->from($page)->post("/daily/$rec/entries", ['lt' => 'nope', 'pieces' => '1'])->assertSessionHasErrors();
        $row = (int) DB::table('daily_work_entries')->value('id');
        $this->get("$page&row=$row")->assertOk()->assertSee('Update selected row')->assertSeeInOrder(['Stitch rate', '2.00', '1.00', '3.00', '300.00', 'OK']);
        $this->put("/daily/$rec/entries/$row", ['lt' => '20', 'pieces' => '90', 'puffy' => 1])->assertSessionHasNoErrors();
        $this->get($page)->assertSee('270.00')->assertSee('Rs. 200.50');

        // Finalize: figures must be the ones shown.
        $this->post("/daily/$rec/finalize")->assertSessionHasErrors();
        $expected = DailyService::fingerprint($this->daily->calculateDraft($rec));
        $this->post("/daily/$rec/finalize", compact('expected'))->assertSessionHasNoErrors();
        $this->get($page)->assertSee('locked; saved')->assertDontSee('Add row')->assertSee('(slab 100.00 to under 300.00)');
        $this->post('/daily/finalize-day', ['date' => self::MON])->assertSessionHasErrors();
        $seen = DailyService::dayFingerprint($this->daily->day(self::MON));
        $this->daily->setAttendance($second, self::MON, 'Present');      // a colleague changes the day after it was shown
        $this->post('/daily/finalize-day', ['date' => self::MON, 'expected' => $seen])->assertSessionHasErrors();
        $this->daily->setAttendance($second, self::MON, 'Absent');
        $this->post('/daily/finalize-day', ['date' => self::MON, 'expected' => $seen])->assertSessionHas('success');

        // Payment.
        $this->get("/weekly?date=2026-12-07&employee=$emp")->assertOk()->assertSee('05-Dec-2026 (Sat) to 11-Dec-2026 (Fri)')->assertSee('value="200.50"', false);
        $pay = ['week' => '2026-12-05', 'employee' => $emp, 'payment_date' => '2026-12-12', 'reference' => 'cash'];
        $this->post('/weekly/payments', $pay + ['amount' => '200.51'])->assertSessionHasErrors();
        $this->post('/weekly/payments', $pay + ['amount' => '200.50'])->assertSessionHasNoErrors();
        $this->get("/weekly?date=2026-12-07&employee=$emp")->assertSee('Paid')->assertSee('nothing outstanding');

        // Correction: explicit reason, paid-week acceptance, side-by-side confirmation, overpayment warning.
        $this->get("/daily/$rec/reopen")->assertOk()->assertSee('Week already paid');
        $this->post("/daily/$rec/reopen", ['reason' => 'miscount'])->assertSessionHasErrors();
        $this->post("/daily/$rec/reopen", ['reason' => ' ', 'accept_paid' => 1])->assertSessionHasErrors();
        $this->post("/daily/$rec/reopen", ['reason' => 'miscount', 'accept_paid' => 1])->assertSessionHasNoErrors();
        $this->put("/daily/$rec/entries/$row", ['lt' => '20', 'pieces' => '10'])->assertSessionHasNoErrors();
        $this->get("/daily/$rec/confirm")->assertOk()->assertSeeInOrder(['PREVIOUS finalized values (v1', '270.00', 'NEW values', '20.00', 'WARNING', 'overpaid by Rs. 200.50']);
        $expected = DailyService::fingerprint($this->daily->calculateDraft($rec));
        $this->post("/daily/$rec/finalize", compact('expected'))->assertSessionHasErrors();    // not without the confirmation
        $this->post("/daily/$rec/finalize", compact('expected') + ['confirm_recalculation' => 1])->assertSessionHasNoErrors();
        $this->get($page)->assertSee('Finalized (corrected)');
        $this->get("/daily/$rec/history")->assertOk()->assertSeeInOrder(['Correction', 'Current', 'Original', 'Superseded']);
        $this->get("/weekly?date=2026-12-07&employee=$emp")->assertSee('OVERPAID (after correction)');
        $this->assertSame([$admin->name], DB::table('audit_log')->whereNotNull('user_name')->distinct()->pluck('user_name')->all());
        $this->assertSame(0, DB::table('audit_log')->whereNull('user_name')->count());

        foreach (array_keys($this->reports::KINDS) as $kind) {
            $this->get("/reports?report=$kind&from=2026-12-01&to=2026-12-12&group=Week")->assertOk();
            $csv = $this->get("/reports/export?report=$kind&from=2026-12-01&to=2026-12-12");
            $csv->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        }
    }

    public function test_daily_entry_offers_open_lts_with_the_description_apart_from_the_figures(): void
    {
        $this->actingAs($this->user());
        $emp = $this->employee('Ahad');
        $this->lts->save(null, 'A-20', 'Logo', 500, 1200, true, null);
        $this->lts->save(null, 'A-21', 'Badge', 500, 1200, false, null);
        $this->daily->setAttendance($emp, self::MON, 'Present');

        // app.js searches value and data-about only, never the pieces left or the stitches.
        $this->get('/daily?date='.self::MON."&employee=$emp")->assertOk()->assertSee('data-pick', false)
            ->assertSee('<option value="A-20" data-about="Logo">Logo · 500 left · 1,200 stitches</option>', false)
            ->assertDontSee('A-21');
    }

    public function test_submitting_the_same_form_twice_saves_once(): void
    {
        $this->actingAs($this->user());
        $this->seedRules();
        $rec = $this->present($this->employee('Ahad'));
        $this->lt('20', 200, 1000);
        $form = ['lt' => '20', 'pieces' => '10', '_once' => 'abc123'];
        $this->post("/daily/$rec/entries", $form)->assertSessionHas('success');
        $this->post("/daily/$rec/entries", $form)->assertSessionHas('warning');
        $this->assertSame(1, DB::table('daily_work_entries')->count());
        // After a mistake the same form may be sent again.
        $this->post("/daily/$rec/entries", ['pieces' => 'x', '_once' => 'def'] + $form)->assertSessionHasErrors();
        $this->flushSession();
        $this->post("/daily/$rec/entries", ['_once' => 'def'] + $form)->assertSessionHas('success');
        $this->assertSame(2, DB::table('daily_work_entries')->count());
    }

    /** No N+1: each page runs the same number of queries for 3 employees and for 40. */
    public function test_number_of_queries_does_not_grow_with_the_data(): void
    {
        $this->actingAs($this->user());
        $this->seedRules();
        $this->rules->setPuffy(50);
        $stock = app(StockService::class);
        $grow = function (int $from, int $to) use ($stock) {
            for ($i = $from; $i <= $to; $i++) {
                $e = $this->employee(sprintf('Worker %03d', $i));
                $lt = $this->lt("LT-$i", 10000, 1000 + $i);
                foreach (['2026-11-30', self::MON, self::TUE] as $d) {
                    $rec = $this->present($e, $d);
                    $this->daily->addEntry($rec, $lt, 60, $i % 2 === 0);
                    $this->daily->addEntry($rec, $lt, 5, false);
                    if ($d !== self::TUE) {
                        $this->daily->finalize($rec);
                    }
                }
                $this->payments->recordPayment($e, self::MON, 100, self::MON);
                $item = $stock->saveItem(null, "Item $i", true);
                $stock->addPurchases('2026-11-30', [[$item, 100, 1000]]);
                $stock->addPurchases(self::MON, [[$item, 5000, 2000]]);
                $stock->addIssues(self::MON, [[$item, 200]]);
            }

            return $e;
        };
        $count = function (int $employee): array {
            $result = [];
            $pages = ['/?date=2026-12-07', '/?date=2026-12-08', '/employees', '/lts', "/employees/$employee/work", "/daily?date=2026-12-07&employee=$employee", "/daily?date=2026-12-08&employee=$employee",
                "/weekly?date=2026-12-07&employee=$employee", '/settings', '/stitch-rates', '/bonus-rules', '/stock?date=2026-12-07',
                '/stock/add?date=2026-12-07', '/stock/give', '/stock/items', '/stock/items/new', '/stock/items/'.DB::table('stock_items')->min('id').'/edit', '/stock/purchases/'.DB::table('stock_purchases')->min('id').'/edit', '/stock/issues/'.DB::table('stock_issues')->min('id').'/edit'];
            foreach (array_keys($this->reports::KINDS) as $kind) {
                $pages[] = "/reports?report=$kind&from=2026-10-01&to=2026-12-08";
            }
            foreach ($pages as $page) {
                DB::flushQueryLog();
                DB::enableQueryLog();
                $this->get($page)->assertOk();
                $result[preg_replace('/employee=\d+|employees\/\d+/', 'E', $page)] = count(DB::getQueryLog());
                DB::disableQueryLog();
            }

            return $result;
        };
        $small = $count($grow(1, 3));
        $large = $count($grow(4, 40));
        $this->assertSame($small, $large);
        $this->assertLessThanOrEqual(22, max($large), json_encode($large));
        fwrite(STDERR, "\nQueries per page (identical for 3 and 40 employees): ".json_encode($large, JSON_UNESCAPED_SLASHES)."\n");
    }
}
