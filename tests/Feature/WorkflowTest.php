<?php

namespace Tests\Feature;

use App\Core\PaymentRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The desktop application's integration tests, run against MySQL with the same numbers. */
class WorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_edit_and_deactivate_keep_history_visible(): void
    {
        $ahad = $this->employee('Ahad');
        $bilal = $this->employee('Bilal');
        $this->present($bilal);
        $this->employees->save($bilal, 'Bilal Khan', null, false, null);

        $this->assertSame(1, $this->employees->list()->total());
        $this->assertSame(2, $this->employees->list(true)->total());
        $this->assertSame('Bilal Khan', $this->summary(self::MON, $bilal)->employeeName);          // his Monday stays visible
        $this->assertSame([$ahad], array_column($this->daily->day(self::TUE), 'employeeId'));       // but not a new date
        $this->refused(fn () => $this->present($bilal, self::TUE), 'inactive');
        $this->databaseRefuses(fn () => DB::table('employees')->delete($bilal));
    }

    public function test_similar_names_blank_names_and_duplicate_codes(): void
    {
        $this->employee('Muhammad Ahad');
        $this->assertCount(1, $this->employees->similar('  muhammad   AHAD '));
        $this->assertCount(1, $this->employees->similar('Ahad'));
        $this->assertCount(0, $this->employees->similar('Bilal'));
        $this->refused(fn () => $this->employee('   '));
        $this->employees->save(null, 'A', 'E1', true, null);
        $this->refused(fn () => $this->employees->save(null, 'B', 'e1', true, null), 'already used');
    }

    // ------------------------------------------------------------ LT quantities (spec §17.B)

    /** @return array{int, int, int} [record, LT 20, LT 21] */
    private function ltSetup(): array
    {
        $this->seedRules();
        $e = $this->employee('Ahad');

        return [$this->present($e), $this->lt('20', 200, 1000), $this->lt('21', 100, 500)];
    }

    public function test_completed_and_remaining_pieces(): void
    {
        [$rec, $lt20, $lt21] = $this->ltSetup();
        $this->daily->addEntry($rec, $lt20, 100, false);
        $this->daily->addEntry($rec, $lt21, 50, false);
        $a = $this->lts->find($lt20);
        $b = $this->lts->find($lt21);
        $this->assertSame([100, 100, 5000], [$a->completed, $a->remaining, $a->progress_x100]);
        $this->assertSame([50, 50], [$b->completed, $b->remaining]);
    }

    public function test_over_allocation_missing_lt_and_bad_quantities_are_rejected(): void
    {
        [$rec, $lt20] = $this->ltSetup();
        $this->daily->addEntry($rec, $lt20, 150, false);
        $this->refused(fn () => $this->daily->addEntry($rec, $lt20, 51, false), 'only 50 piece(s) remaining');
        $this->daily->addEntry($rec, $lt20, 50, false);
        $this->assertSame(0, $this->lts->find($lt20)->remaining);
        $this->refused(fn () => $this->daily->addEntry($rec, 999999, 5, false), 'does not exist');
        $this->refused(fn () => $this->daily->addEntry($rec, $lt20, 0, false));
        $this->refused(fn () => $this->daily->addEntry($rec, $lt20, -5, false));
    }

    public function test_edit_move_and_delete_recalculate_totals(): void
    {
        [$rec, $lt20, $lt21] = $this->ltSetup();
        $e1 = $this->daily->addEntry($rec, $lt21, 60, false);
        $this->daily->addEntry($rec, $lt21, 30, false);
        $this->daily->updateEntry($e1, $lt21, 70, false);
        $this->assertSame(100, $this->lts->find($lt21)->completed);
        $this->refused(fn () => $this->daily->updateEntry($e1, $lt21, 71, false));
        $this->daily->updateEntry($e1, $lt20, 70, true);
        $this->assertSame([30, 70], [$this->lts->find($lt21)->completed, $this->lts->find($lt20)->completed]);
        $this->daily->deleteEntry($e1);
        $this->assertSame(0, $this->lts->find($lt20)->completed);
    }

    public function test_closed_lt_rules(): void
    {
        [$rec, $lt20] = $this->ltSetup();
        $row = $this->daily->addEntry($rec, $lt20, 10, false);
        $this->lts->save($lt20, '20', null, 200, 1000, false, null);
        $this->refused(fn () => $this->daily->addEntry($rec, $lt20, 5, false), 'closed');
        $this->daily->updateEntry($row, $lt20, 8, true);                               // may be reduced
        $this->refused(fn () => $this->daily->updateEntry($row, $lt20, 9, true), 'closed');   // but not increased
        $this->lts->save($lt20, '20', null, 200, 1000, true, null);
        $this->daily->addEntry($rec, $lt20, 5, false);
        $this->assertSame(['Close LT', 'Reopen LT'], DB::table('audit_log')->where('action', 'like', '%LT')->pluck('action')->all());
    }

    public function test_lt_limits_and_unique_numbers(): void
    {
        [$rec, $lt20] = $this->ltSetup();
        $this->daily->addEntry($rec, $lt20, 120, false);
        $this->refused(fn () => $this->lts->save($lt20, '20', null, 119, 1000, true, null), 'less than the 120 pieces');
        $this->refused(fn () => $this->lts->save($lt20, '20', null, 200, 1001, true, null), 'Stitches per piece cannot be changed');
        $this->refused(fn () => $this->lt(' 20 ', 10, 10), 'already exists');
        $this->refused(fn () => $this->lt('X', 0, 10));
        $this->refused(fn () => $this->lt('X', 10, 0));
    }

    // ------------------------------------------------------------ rules

    public function test_overlaps_are_rejected_gaps_warn_and_history_is_kept(): void
    {
        $this->seedRules();
        $this->refused(fn () => $this->rate('Overlap', 1999, 2500, 100), 'overlaps');
        $this->refused(fn () => $this->slab(15000, 25000, 100), 'overlaps');
        $this->assertSame(3, DB::table('rate_rule_change_history')->count());
        $r = $this->rules->stitchRates()[0];
        $r->pointsX100 = 125;
        $this->rules->saveStitchRate($r);
        $h = DB::table('rate_rule_change_history')->orderByDesc('id')->first();
        $this->assertSame('name=Fixture A; stitches=1-999; ppp_x100=100; from=2026-01-01; to=open; active=1', $h->old_values);
        $this->assertSame('name=Fixture A; stitches=1-999; ppp_x100=125; from=2026-01-01; to=open; active=1', $h->new_values);
        $this->assertSame(['Changed', 'Set Puffy points'], [$h->action, (function () {
            $this->rules->setPuffy(150, null);

            return DB::table('audit_log')->orderByDesc('id')->value('action');
        })()]);
    }

    public function test_puffy_setting_starts_unset_then_keeps_history(): void
    {
        $this->assertNull($this->rules->currentPuffy());
        $this->rules->setPuffy(100, 'initial');
        $this->rules->setPuffy(150);
        $this->assertSame(150, $this->rules->currentPuffy());
        $this->assertCount(2, $this->rules->puffyHistory());
        $this->refused(fn () => $this->rules->setPuffy(-1));
    }

    // ------------------------------------------------------------ daily workflow (spec §17.E)

    public function test_two_rows_with_puffy_are_summed_and_one_slab_selected(): void
    {
        [$rec, $lt20, $lt21] = $this->ltSetup();
        $this->rules->setPuffy(100);
        $this->daily->addEntry($rec, $lt20, 100, true);    // (2.00 + 1.00) × 100 = 300.00
        $this->daily->addEntry($rec, $lt21, 50, false);    //  1.00 × 50        =  50.00
        $d = $this->daily->calculateDraft($rec);
        $this->assertSame([300, 30000, 5000, 35000, 60000], [$d->rows[0]->finalRateX100, $d->rows[0]->rowPointsX100, $d->rows[1]->rowPointsX100, $d->totalPointsX100, $d->bonusPaisa]);

        $this->daily->finalize($rec);
        $s = $this->daily->currentSnapshot($rec);
        $this->assertSame([35000, 60000, 30000, null, 1], [$s->totalPointsX100, $s->bonusPaisa, $s->bonusMinX100, $s->bonusMaxX100, $s->version]);
        $w = $s->rows[0];
        $this->assertEquals(['20', 1000, 200, 1, 100, 300, 30000, 'PPP-RANGE-PUFFY-v1'],
            [$w->lt_number, $w->stitches_per_piece, $w->stitch_rate_x100, $w->puffy_used, $w->puffy_points_x100, $w->final_rate_x100, $w->row_points_x100, $w->formula_version]);
        $this->assertEquals([0, 0], [$s->rows[1]->puffy_used, $s->rows[1]->puffy_points_x100]);
    }

    public function test_absent_and_unrecorded_employees(): void
    {
        $this->seedRules();
        [$ahad, $bilal, $sara] = [$this->employee('Ahad'), $this->employee('Bilal'), $this->employee('Sara')];
        $lt = $this->lt('20', 200, 1000);
        $this->daily->addEntry($a = $this->present($ahad), $lt, 60, false);
        $b = $this->daily->setAttendance($bilal, self::MON, 'Absent');

        $this->assertNull($this->summary(self::MON, $sara)->attendance);                // never silently Absent
        $this->assertSame('Not recorded', $this->summary(self::MON, $sara)->status);
        $this->assertSame(20000, $this->summary(self::MON, $ahad)->bonusPaisa);
        $this->refused(fn () => $this->daily->addEntry($b, $lt, 5, false), 'marked Present');
        $this->refused(fn () => $this->daily->setAttendance($ahad, self::MON, 'Absent'), 'Remove them before marking');

        $this->assertSame(['Sara: attendance not recorded.'], $this->daily->finalizeDate(self::MON));
        $this->assertSame(['Absent', 0], [$this->daily->currentSnapshot($b)->attendance, $this->daily->currentSnapshot($b)->bonusPaisa]);

        $this->assertSame(1, $this->daily->markUnrecordedPresent(self::MON));
        $this->assertSame('Present', $this->summary(self::MON, $sara)->attendance);
        $this->daily->clearAttendance($this->summary(self::MON, $sara)->recordId);
        $this->assertNull($this->summary(self::MON, $sara)->attendance);
        $this->refused(fn () => $this->daily->clearAttendance($a), 'has been finalized');
    }

    public function test_missing_rate_and_unset_puffy_block_finalization(): void
    {
        $this->rate('R', 1, 9999, 200);
        $this->slab(0, null, 0);
        $e = $this->employee('Ahad');
        $rec = $this->present($e);
        $row = $this->daily->addEntry($rec, $this->lt('BIG', 10, 50000), 5, false);
        $this->refused(fn () => $this->daily->finalize($rec), 'No stitch rate range covers 50,000');
        $this->assertNull($this->summary(self::MON, $e)->bonusPaisa);
        $this->daily->deleteEntry($row);
        $this->daily->addEntry($rec, $this->lt('1', 10, 100), 5, true);
        $this->refused(fn () => $this->daily->finalize($rec), 'no Puffy points value is set');
    }

    public function test_finalized_day_is_locked(): void
    {
        [$rec, $lt20] = $this->ltSetup();
        $row = $this->daily->addEntry($rec, $lt20, 10, false);
        $this->daily->finalize($rec);
        $emp = (int) $this->daily->record($rec)->employee_id;
        foreach ([fn () => $this->daily->addEntry($rec, $lt20, 1, false), fn () => $this->daily->updateEntry($row, $lt20, 5, false), fn () => $this->daily->deleteEntry($row),
            fn () => $this->present($emp), fn () => $this->daily->finalize($rec)] as $attempt) {
            $this->refused($attempt, 'finalized');
        }
    }

    public function test_puffy_is_independent_per_row_and_snapshots_keep_exact_values(): void
    {
        $rate = $this->rate('R', 1, null, 200);
        $this->slab(0, null, 0);
        $this->rules->setPuffy(75);
        $lt = $this->lt('20', 1000, 1000);
        $rec = $this->present($this->employee('Ahad'));
        $r1 = $this->daily->addEntry($rec, $lt, 10, true);
        $r2 = $this->daily->addEntry($rec, $lt, 10, false);
        $d = $this->daily->calculateDraft($rec);
        $this->assertSame([2750, 2000], [$d->rows[0]->rowPointsX100, $d->rows[1]->rowPointsX100]);
        $this->daily->updateEntry($r2, $lt, 10, true);
        $this->daily->updateEntry($r1, $lt, 10, false);
        $this->daily->finalize($rec);
        $rate->pointsX100 = 999;
        $this->rules->saveStitchRate($rate);
        $this->rules->setPuffy(500);
        $s = $this->daily->currentSnapshot($rec);
        $this->assertEquals([[0, 0, 200], [1, 75, 275]], array_map(fn ($w) => [$w->puffy_used, $w->puffy_points_x100, $w->final_rate_x100], $s->rows));
        $this->assertSame(4750, $s->totalPointsX100);
    }

    // ------------------------------------------------------------ RELEASE-BLOCKING: historical immutability (spec §17.F)

    public function test_finalized_history_survives_rule_changes_and_correction_keeps_the_audit_trail(): void
    {
        $rate = $this->rate('Fixture', 1, null, 200);
        $this->slab(0, 10000, 0);
        $mid = $this->slab(10000, 20000, 20000);
        $this->slab(20000, null, 40000);
        $this->rules->setPuffy(25);
        $emp = $this->employee('Ahad');
        $lt = $this->lt('20', 1000, 1000);

        // Monday: 80 × (2.00 + 0.25) = 180.00 points → Rs. 200.00.
        $mon = $this->present($emp);
        $this->daily->addEntry($mon, $lt, 80, true);
        $this->daily->finalize($mon);
        $before = $this->daily->currentSnapshot($mon);
        $this->assertSame([18000, 20000], [$before->totalPointsX100, $before->bonusPaisa]);
        $weekly = $this->reports->weekly(self::MON)->rows;
        $detail = $this->reports->workDetail(self::MON, self::MON)->rows;

        // Change rate, slab and Puffy in place.
        Carbon::setTestNow('2026-12-08 09:00:00');
        $rate->pointsX100 = 300;
        $this->rules->saveStitchRate($rate);
        $mid->bonusPaisa = 30000;
        $this->rules->saveBonusSlab($mid);
        $this->rules->setPuffy(100);

        $this->assertEquals($before, $this->daily->currentSnapshot($mon));
        $this->assertSame(20000, $this->summary(self::MON, $emp)->bonusPaisa);
        $this->assertSame($weekly, $this->reports->weekly(self::MON)->rows);
        $this->assertSame($detail, $this->reports->workDetail(self::MON, self::MON)->rows);

        // Tuesday uses the new rules: 40 × (3.00 + 1.00) = 160.00 → Rs. 300.00.
        $tue = $this->present($emp, self::TUE);
        $this->daily->addEntry($tue, $lt, 40, true);
        $this->daily->finalize($tue);
        $this->assertSame([16000, 30000], [$this->daily->currentSnapshot($tue)->totalPointsX100, $this->daily->currentSnapshot($tue)->bonusPaisa]);

        // Correction workflow.
        $this->refused(fn () => $this->daily->reopen($mon, '  '), 'Enter a reason');
        $this->daily->reopen($mon, 'Pieces miscounted');
        $this->assertSame('Draft (reopened)', $this->summary(self::MON, $emp)->status);
        $this->daily->updateEntry($this->daily->calculateDraft($mon)->rows[0]->entryId, $lt, 40, false);   // 40 × 3.00 = 120.00
        $this->refused(fn () => $this->daily->finalize($mon), 'reopened for correction');
        $this->assertStringContainsString('reopened for correction', $this->daily->finalizeDate(self::MON)[0]);
        $this->refused(fn () => $this->daily->clearAttendance($mon), 'has been finalized');

        $p = $this->daily->previewCorrection($mon);
        $this->assertSame([1, 18000, 20000, 12000, 30000], [$p['previous']->version, $p['previous']->totalPointsX100, $p['previous']->bonusPaisa, $p['recalculated']->totalPointsX100, $p['recalculated']->bonusPaisa]);
        $this->assertNull($this->daily->previewCorrection($tue));

        $this->daily->finalize($mon, true);
        $s = $this->daily->currentSnapshot($mon);
        $this->assertSame([2, true, 12000, 30000], [$s->version, $s->isCorrection, $s->totalPointsX100, $s->bonusPaisa]);
        $this->assertSame('Finalized (corrected)', $this->summary(self::MON, $emp)->status);
        $h = $this->daily->snapshotHistory($mon);
        $this->assertEquals([[2, 1, 0, 30000], [1, 0, 1, 20000]], $h->map(fn ($v) => [$v->version, $v->is_correction, $v->superseded, $v->bonus_paisa])->all());
        $this->assertSame(1, DB::table('finalized_work_snapshots')->where(['row_points_x100' => 18000, 'puffy_points_x100' => 25, 'stitch_rate_x100' => 200])->count());

        $this->assertSame('Pieces miscounted', DB::table('audit_log')->where('action', 'Reopen')->value('reason'));
        $details = DB::table('audit_log')->where('action', 'Refinalize')->sole()->details;
        foreach (['recalculation confirmed', 'PREVIOUS v1', '180.00 pts, Rs. 200.00', 'LT 20 80 pcs × (2.00 + Puffy 0.25) = 180.00', 'NEW v2', '120.00 pts, Rs. 300.00',
            'LT 20 40 pcs × (3.00 + Puffy 0.00 [not used]) = 120.00'] as $text) {
            $this->assertStringContainsString($text, $details);
        }
    }

    public function test_figures_that_changed_after_review_cannot_be_finalized(): void
    {
        [$rec, $lt20] = $this->ltSetup();
        $this->daily->addEntry($rec, $lt20, 60, false);
        $seen = $this->daily::fingerprint($this->daily->calculateDraft($rec));
        $this->daily->addEntry($rec, $lt20, 1, false);   // a colleague adds a row meanwhile
        $this->refused(fn () => $this->daily->finalize($rec, expected: $seen), 'figures changed');
        $this->daily->finalize($rec, expected: $this->daily::fingerprint($this->daily->calculateDraft($rec)));
        $this->assertTrue($this->daily->currentSnapshot($rec) !== null);
    }

    // ------------------------------------------------------------ weekly payments (spec §17.G)

    private function finalizeDay(int $emp, int $lt, string $date, int $pieces): int
    {
        $rec = $this->present($emp, $date);
        $this->daily->addEntry($rec, $lt, $pieces, false);
        $this->daily->finalize($rec);

        return $rec;
    }

    public function test_weekly_totals_use_saturday_to_friday_and_only_finalized_days(): void
    {
        $this->seedRules();
        $emp = $this->employee('Ahad');
        $lt = $this->lt('20', 10000, 1000);
        $this->finalizeDay($emp, $lt, '2026-12-05', 60);     // Sat 120.00 → 200
        $this->finalizeDay($emp, $lt, '2026-12-11', 120);    // Fri 240.00 → 400
        $this->finalizeDay($emp, $lt, '2026-12-12', 200);    // next week → 600
        $this->daily->addEntry($this->present($emp, '2026-12-09'), $lt, 500, false);   // draft: not earned

        $w = $this->payments->weekly(self::TUE)[0];
        $this->assertSame([60000, 20000, 40000, 2, 1], [$w->earned, $w->dailyBonus[0], $w->dailyBonus[6], $w->presentDays, $w->draftDays]);
        $this->assertSame(60000, $this->payments->weekly('2026-12-12')[0]->earned);
    }

    public function test_partial_full_and_excess_payments(): void
    {
        $this->seedRules();
        $emp = $this->employee('Ahad');
        $this->finalizeDay($emp, $this->lt('20', 10000, 1000), self::MON, 160);   // 320.00 → 600
        $this->payments->recordPayment($emp, self::MON, 25050, '2026-12-12', 'cash');
        $w = $this->payments->weeklyFor($emp, self::MON);
        $this->assertSame([34950, PaymentRules::PARTIALLY_PAID, 'cash'], [$w->outstanding(), $w->status(), $w->lastReference]);
        $this->refused(fn () => $this->payments->recordPayment($emp, self::MON, 34951, self::MON), 'more than the outstanding amount of Rs. 349.50');
        $this->payments->recordPayment($emp, self::MON, 34950, '2026-12-14', null, 'paid Monday');
        $w = $this->payments->weeklyFor($emp, self::MON);
        $this->assertSame([0, PaymentRules::PAID, 60000, '2026-12-14'], [$w->outstanding(), $w->status(), $w->earned, $w->lastPaymentDate]);
        $this->refused(fn () => $this->payments->recordPayment($emp, self::MON, 1, self::MON));
        $this->assertSame(['2026-12-05', '2026-12-05'], $this->payments->payments($emp, self::MON)->pluck('week_start')->all());
    }

    public function test_correction_after_payment_shows_overpaid_and_is_never_netted(): void
    {
        $this->seedRules();
        [$a, $b] = [$this->employee('Ahad'), $this->employee('Bilal')];
        $lt = $this->lt('20', 10000, 1000);
        $ra = $this->finalizeDay($a, $lt, self::MON, 160);   // 600
        $this->finalizeDay($b, $lt, self::MON, 60);          // 200
        $this->payments->recordPayment($a, self::MON, 60000, self::MON);
        $this->daily->reopen($ra, 'miscount');
        $this->daily->updateEntry($this->daily->calculateDraft($ra)->rows[0]->entryId, $lt, 60, false);
        $this->daily->finalize($ra, true);

        $w = $this->payments->weeklyFor($a, self::MON);
        $this->assertSame([PaymentRules::OVERPAID, -40000], [$w->status(), $w->outstanding()]);
        $total = last($this->reports->weekly(self::MON)->rows);
        $this->assertSame(['200.00', 'Overpaid total 400.00'], [$total[13], $total[14]]);   // Bilal's 200 is still owed
        $this->assertSame(20000, $this->reports->dashboard(self::MON)['weekOutstanding']);
        // The weekly screen's TOTAL row shows the same: earned 200 + 200, paid 600, still owed 200, overpaid 400 separately.
        $this->actingAs($this->user())->get('/weekly?date='.self::MON)->assertOk()
            ->assertSeeInOrder(['TOTAL', '120', '240.00', '400.00', 'Rs. 400.00', 'Rs. 600.00', 'Rs. 200.00', 'Overpaid total Rs. 400.00']);
        $total = last($this->reports->outstanding(self::MON, self::MON)->rows);
        $this->assertSame(['200.00', 'Overpaid total 400.00'], [$total[4], $total[5]]);
    }

    // ------------------------------------------------------------ reports (spec §17.H)

    public function test_every_report_handles_an_empty_database(): void
    {
        foreach (array_keys($this->reports::KINDS) as $kind) {
            foreach (['Day', 'Week', 'Month'] as $group) {
                $r = $this->reports->make($kind, '2026-11-01', self::MON, $group);
                $this->assertTrue($r->isEmpty(), $kind);
                $this->assertStringContainsString('(No records for this period)', \App\Services\CsvExporter::toCsv($r));
            }
        }
        $this->reports->dashboard(self::MON);
        $this->refused(fn () => $this->reports->make('attendance', self::TUE, self::MON), "cannot be earlier than the 'from' date");
    }

    public function test_report_totals_match_source_records(): void
    {
        $this->seedRules();
        $this->rules->setPuffy(50);
        [$a, $b, $s] = [$this->employee('Ahad'), $this->employee('Bilal'), $this->employee('Sara')];
        [$lt20, $lt21] = [$this->lt('20', 200, 1000), $this->lt('21', 100, 500)];
        $ra = $this->present($a);
        $this->daily->addEntry($ra, $lt20, 100, true);              // 250.00
        $this->daily->addEntry($ra, $lt21, 50, false);              //  50.00 → 300.00 → 600
        $this->daily->addEntry($this->present($b), $lt21, 30, false);   // 30.00 → 0
        $this->daily->setAttendance($s, self::MON, 'Absent');
        $this->present($s, self::TUE);
        $this->assertSame([], $this->daily->finalizeDate(self::MON));

        $table = fn ($r) => array_map(fn ($row) => array_combine($r->columns, $row), $r->rows);
        $total = last($table($this->reports->daily(self::MON)));
        $this->assertSame(['180', '330.00', '600.00 (finalized)'], [$total['Pieces'], $total['Points'], $total['Daily bonus (Rs.)']]);
        $row = collect($table($this->reports->workDetail(self::MON, self::MON)))->firstWhere('Puffy used', 'Yes');
        $this->assertSame(['2.00', '0.50', '2.50', '250.00'], [$row['Stitch rate'], $row['Puffy points'], $row['Final rate'], $row['Row points']]);
        $att = collect($table($this->reports->attendance(self::MON, self::TUE)))->keyBy('Employee');
        $this->assertSame(['Sara', '1', '1', '0', '50.00%'], array_values($att['Sara']));
        $this->assertSame(['Ahad', '1', '0', '1', '100.00%'], array_values($att['Ahad']));
        $lt = collect($table($this->reports->ltProduction()))->firstWhere('LT number', '21');
        $this->assertSame(['80', '20', '80.00%'], [$lt['Completed'], $lt['Remaining'], $lt['Completion %']]);
        $by = $table($this->reports->employeeByLt(self::MON, self::MON, $a));
        $this->assertSame([['20', '100', '250.00'], ['21', '50', '50.00']], array_map(fn ($x) => [$x['LT number'], $x['Pieces (finalized)'], $x['Points (finalized)']], $by));
        $this->assertSame('600.00', last($this->reports->expense(self::MON, self::MON, 'Day')->rows)[2]);
        $d = $this->reports->dashboard(self::MON);
        $this->assertSame([60000, 60000, 60000, 2, 1, 0], [$d['weekEarned'], $d['weekOutstanding'], $d['bonus'], $d['present'], $d['absent'], $d['notRecorded']]);
    }

    public function test_csv_is_safe(): void
    {
        $r = new \App\Core\Report('Test', 'x', ['Employee', 'Note']);
        $r->add('احمد خان', 'Smith, "Jr"');
        $r->add('Zoë', "line1\nline2");
        $r->add('=HYPERLINK("http://x")', '-400.00');
        $csv = \App\Services\CsvExporter::toCsv($r);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('احمد خان,"Smith, ""Jr"""', $csv);
        $this->assertStringContainsString("Zoë,\"line1\nline2\"", $csv);
        $this->assertStringContainsString("\"'=HYPERLINK(\"\"http://x\"\")\",-400.00", $csv);   // never runs as a formula
    }
}
