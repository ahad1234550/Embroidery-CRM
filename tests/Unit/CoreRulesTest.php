<?php

namespace Tests\Unit;

use App\Core\AttendanceStats;
use App\Core\BonusSlab;
use App\Core\DailyCalculator;
use App\Core\LtProduction;
use App\Core\Num;
use App\Core\PaymentRules;
use App\Core\RuleMatcher;
use App\Core\RuleValidator;
use App\Core\StitchRate;
use App\Core\WeekPeriod;
use App\Core\WorkRow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The desktop application's core tests with the same fixtures and the same expected results. */
class CoreRulesTest extends TestCase
{
    private const DAY = '2026-12-07';

    private static function rate(int $id, string $name, int $min, ?int $max, int $x100, string $from = '2026-01-01', ?string $to = null, bool $active = true): StitchRate
    {
        return new StitchRate($id, $name, $min, $max, $x100, $from, $to, $active);
    }

    private static function slab(int $id, int $min, ?int $max, int $paisa, string $from = '2026-01-01', ?string $to = null): BonusSlab
    {
        return new BonusSlab($id, $min, $max, $paisa, $from, $to);
    }

    private static function rates(): array
    {
        return [self::rate(1, 'Fixture A', 1, 999, 100), self::rate(2, 'Fixture B', 1000, 1999, 200), self::rate(3, 'Fixture C', 2000, 4999, 350), self::rate(4, 'Fixture D', 5000, null, 525)];
    }

    private static function slabs(): array
    {
        return [self::slab(1, 0, 10000, 0), self::slab(2, 10000, 20000, 20000), self::slab(3, 20000, 30000, 40000), self::slab(4, 30000, null, 60000)];
    }

    private static function row(string $lt, int $stitches, int $pieces, bool $puffy = false): WorkRow
    {
        return new WorkRow(0, 0, $lt, $stitches, $pieces, $puffy);
    }

    // ------------------------------------------------------------ stitch rates

    #[DataProvider('rateBoundaries')]
    public function test_boundary_values_match_the_correct_range(int $stitches, int $expected): void
    {
        $this->assertSame($expected, RuleMatcher::stitchRate(self::rates(), $stitches, self::DAY)[0]->pointsX100);
    }

    public static function rateBoundaries(): array
    {
        return [[1, 100], [999, 100], [1000, 200], [1999, 200], [2000, 350], [4999, 350], [5000, 525], [250000, 525]];
    }

    public function test_missing_rate_is_an_error_not_zero(): void
    {
        [$rule, $error] = RuleMatcher::stitchRate([self::rate(1, 'Only', 1000, 1999, 200)], 2500, self::DAY);
        $this->assertNull($rule);
        $this->assertSame('No stitch rate range covers 2,500 stitches per piece on 07-Dec-2026. Add or correct a range in Stitch Rate System.', $error);
    }

    public function test_inactive_future_and_expired_rules_are_ignored(): void
    {
        $rules = [self::rate(1, 'Inactive', 1, 9999, 900, active: false), self::rate(2, 'Future', 1, 9999, 900, '2026-12-08'), self::rate(3, 'Expired', 1, 9999, 900, to: '2026-12-06')];
        $this->assertNull(RuleMatcher::stitchRate($rules, 1000, self::DAY)[0]);
    }

    public function test_effective_to_date_is_inclusive(): void
    {
        $r = [self::rate(1, 'Ends today', 1, 9999, 200, to: self::DAY)];
        $this->assertNotNull(RuleMatcher::stitchRate($r, 1000, self::DAY)[0]);
        $this->assertNull(RuleMatcher::stitchRate($r, 1000, '2026-12-08')[0]);
    }

    public function test_ambiguous_match_and_zero_stitches_are_reported(): void
    {
        $this->assertStringContainsString('more than one range', RuleMatcher::stitchRate([self::rate(1, 'R1', 1000, 1999, 200), self::rate(2, 'R2', 1500, 2500, 300)], 1600, self::DAY)[1]);
        $this->assertNull(RuleMatcher::stitchRate(self::rates(), 0, self::DAY)[0]);
    }

    // ------------------------------------------------------------ bonus slabs

    #[DataProvider('slabBoundaries')]
    public function test_selects_exactly_one_slab(int $points, int $expected): void
    {
        $this->assertSame($expected, RuleMatcher::bonusSlab(self::slabs(), $points, self::DAY)[0]->bonusPaisa);
    }

    public static function slabBoundaries(): array
    {
        return [[0, 0], [9900, 0], [9999, 0], [10000, 20000], [19900, 20000], [19950, 20000], [20000, 40000], [29900, 40000], [29999, 40000], [30000, 60000], [35000, 60000], [100000000, 60000]];
    }

    public function test_total_outside_all_slabs_is_an_error(): void
    {
        $this->assertStringContainsString('No bonus slab covers 50.00', RuleMatcher::bonusSlab([self::slab(1, 10000, 20000, 20000)], 5000, self::DAY)[1]);
    }

    // ------------------------------------------------------------ validation

    public function test_invalid_rates_are_rejected(): void
    {
        $this->assertFalse(RuleValidator::stitchRate(self::rate(10, 'Bad', 1, 100, -100))->isValid());
        $this->assertFalse(RuleValidator::stitchRate(self::rate(10, 'Bad', 500, 100, 100))->isValid());
        $this->assertFalse(RuleValidator::stitchRate(self::rate(10, ' ', 1, 100, 100))->isValid());
        $this->assertFalse(RuleValidator::stitchRate(self::rate(10, 'Bad', 1, 100, 100, to: '2025-12-31'))->isValid());
        $v = RuleValidator::stitchRate(self::rate(10, 'New', 1999, 2500, 100), self::rates());
        $this->assertStringContainsString('Fixture B', $v->errors[0]);
    }

    public function test_replacement_after_end_date_and_editing_itself_are_allowed(): void
    {
        $old = self::rate(1, 'Old', 1000, 1999, 200, to: '2026-06-30');
        $this->assertTrue(RuleValidator::stitchRate(self::rate(2, 'New', 1000, 1999, 250, '2026-07-01'), [$old])->isValid());
        $this->assertFalse(RuleValidator::stitchRate(self::rate(2, 'New', 1000, 1999, 250, '2026-06-30'), [$old])->isValid());
        $this->assertTrue(RuleValidator::stitchRate(self::rate(2, 'Fixture B', 1000, 1999, 210), self::rates())->isValid());
    }

    public function test_slab_validation(): void
    {
        $this->assertTrue(RuleValidator::bonusSlab(self::slab(10, 40000, 50000, 80000), [self::slab(1, 30000, 40000, 60000)])->isValid());
        $this->assertFalse(RuleValidator::bonusSlab(self::slab(10, 15000, 25000, 30000), self::slabs())->isValid());
        $this->assertFalse(RuleValidator::bonusSlab(self::slab(10, 0, 10000, -500))->isValid());
        $this->assertFalse(RuleValidator::bonusSlab(self::slab(10, 10000, 10000, 500))->isValid());
        $this->assertFalse(RuleValidator::bonusSlab(self::slab(10, -100, 10000, 500))->isValid());
    }

    public function test_gaps_are_reported_as_warnings(): void
    {
        $w = RuleValidator::slabGaps([self::slab(1, 0, 10000, 0), self::slab(2, 15000, 20000, 20000)], self::DAY);
        $this->assertSame(['Daily totals from 100.00 to under 150.00 points have no slab.', 'Daily totals of 200.00 points and above have no slab.'], $w);
        $this->assertSame([], RuleValidator::slabGaps(self::slabs(), self::DAY));
        $this->assertSame([], RuleValidator::stitchGaps(self::rates(), self::DAY));
        $this->assertSame(['Stitch counts below 100 have no rate.', 'Stitch counts 200 – 299 have no rate.', 'Stitch counts above 400 have no rate.'],
            RuleValidator::stitchGaps([self::rate(2, 'b', 300, 400, 1), self::rate(1, 'a', 100, 199, 1)], self::DAY));
    }

    // ------------------------------------------------------------ calculation

    public function test_owner_example_and_lookup_by_stitches_per_piece(): void
    {
        $r = DailyCalculator::calculateRow(self::row('20', 1000, 100), self::rates(), null, self::DAY);
        $this->assertSame([200, 200, 20000, 100000], [$r->stitchRateX100, $r->finalRateX100, $r->rowPointsX100, $r->totalStitches()]);
        $r = DailyCalculator::calculateRow(self::row('21', 500, 50), self::rates(), null, self::DAY);   // not 25,000 total stitches
        $this->assertSame([100, 5000], [$r->finalRateX100, $r->rowPointsX100]);
    }

    public function test_daily_sum_uses_one_slab_and_exact_decimals(): void
    {
        $d = DailyCalculator::calculate(self::DAY, 'Present', [self::row('20', 1000, 100), self::row('21', 500, 50)], self::rates(), null, self::slabs());
        $this->assertSame([150, 25000, 40000, true], [$d->totalPieces, $d->totalPointsX100, $d->bonusPaisa, $d->canFinalize()]);
        $d = DailyCalculator::calculate(self::DAY, 'Present', [self::row('A', 2500, 7), self::row('B', 2500, 7), self::row('C', 2500, 7), self::row('D', 6000, 3)], self::rates(), null, self::slabs());
        $this->assertSame('89.25', Num::points($d->totalPointsX100));
    }

    public function test_missing_rate_missing_slab_and_bad_pieces_block_the_bonus(): void
    {
        $d = DailyCalculator::calculate(self::DAY, 'Present', [self::row('20', 1000, 100), self::row('99', 7000, 10)], [self::rate(1, 'Only', 1000, 1999, 200)], null, self::slabs());
        $this->assertFalse($d->canFinalize());
        $this->assertNull($d->slab);
        $this->assertStringContainsString('LT 99', $d->rows[1]->error);
        $d = DailyCalculator::calculate(self::DAY, 'Present', [self::row('20', 1000, 10)], self::rates(), null, [self::slab(1, 30000, null, 60000)]);
        $this->assertFalse($d->canFinalize());
        $this->assertFalse(DailyCalculator::calculateRow(self::row('20', 1000, 0), self::rates(), null, self::DAY)->isValid());
        $this->assertFalse(DailyCalculator::calculateRow(self::row('20', 1000, -5), self::rates(), null, self::DAY)->isValid());
    }

    public function test_attendance_rules(): void
    {
        $absent = DailyCalculator::calculate(self::DAY, 'Absent', [], self::rates(), null, self::slabs());
        $this->assertTrue($absent->canFinalize());
        $this->assertSame(0, $absent->bonusPaisa);
        $withRows = DailyCalculator::calculate(self::DAY, 'Absent', [self::row('20', 1000, 100)], self::rates(), null, self::slabs());
        $this->assertStringContainsString('marked Absent', $withRows->errors[0]);
        $this->assertStringContainsString('not been recorded', DailyCalculator::calculate(self::DAY, null, [], self::rates(), null, self::slabs())->errors[0]);
        $this->assertSame(1, DailyCalculator::calculate(self::DAY, 'Present', [], self::rates(), null, self::slabs())->slab->id);   // 0.00 points uses its slab
    }

    public function test_new_rule_version_applies_by_work_date_only(): void
    {
        $slabs = [self::slab(1, 0, 10000, 0), self::slab(2, 10000, 20000, 20000, to: self::DAY), self::slab(5, 10000, 20000, 30000, '2026-12-08')];
        $bonus = fn ($day) => DailyCalculator::calculate($day, 'Present', [self::row('20', 1000, 90)], self::rates(), null, $slabs)->bonusPaisa;
        $this->assertSame([20000, 30000], [$bonus(self::DAY), $bonus('2026-12-08')]);
    }

    // ------------------------------------------------------------ Puffy

    public function test_spec_puffy_example(): void
    {
        $ten = [self::rate(1, 'Fixture 10pts', 1, null, 1000)];
        $on = DailyCalculator::calculateRow(self::row('20', 1000, 100, true), $ten, 100, self::DAY);
        $off = DailyCalculator::calculateRow(self::row('20', 1000, 100), $ten, 100, self::DAY);
        $this->assertSame([1000, 100, 1100, 110000], [$on->stitchRateX100, $on->puffyX100, $on->finalRateX100, $on->rowPointsX100]);
        $this->assertSame([0, 1000, 100000], [$off->puffyX100, $off->finalRateX100, $off->rowPointsX100]);
        $d = DailyCalculator::calculate(self::DAY, 'Present', [self::row('a', 1000, 100, true), self::row('b', 1000, 100), self::row('c', 1000, 10, true)], $ten, 100, [self::slab(1, 0, null, 50000)]);
        $this->assertSame(221000, $d->totalPointsX100);
    }

    public function test_puffy_affects_slab_and_is_exact(): void
    {
        $bonus = fn (bool $p) => DailyCalculator::calculate(self::DAY, 'Present', [self::row('20', 1000, 90, $p)], self::rates(), 50, self::slabs())->bonusPaisa;
        $this->assertSame([20000, 40000], [$bonus(false), $bonus(true)]);
        $this->assertSame(11550, DailyCalculator::calculateRow(self::row('20', 1000, 33, true), [self::rate(1, 'F', 1, null, 335)], 15, self::DAY)->rowPointsX100);
    }

    public function test_puffy_without_a_value_is_an_error_but_zero_is_allowed(): void
    {
        $this->assertStringContainsString('no Puffy points value is set', DailyCalculator::calculateRow(self::row('20', 1000, 10, true), self::rates(), null, self::DAY)->error);
        $this->assertTrue(DailyCalculator::calculateRow(self::row('20', 1000, 10), self::rates(), null, self::DAY)->isValid());
        $this->assertTrue(DailyCalculator::calculateRow(self::row('20', 1000, 10, true), self::rates(), 0, self::DAY)->isValid());
        $this->assertFalse(DailyCalculator::calculateRow(self::row('20', 1000, 10, true), self::rates(), -1, self::DAY)->isValid());
        $this->assertFalse(RuleValidator::puffyPoints(-1)->isValid());
        $d = DailyCalculator::calculate(self::DAY, 'Present', [self::row('a', 1000, 10), self::row('b', 1000, 10, true)], self::rates(), null, self::slabs());
        $this->assertFalse($d->canFinalize());
    }

    // ------------------------------------------------------------ LT, weeks, payments, attendance

    public function test_lt_quantities(): void
    {
        $this->assertSame([100, 50, 0], [LtProduction::remaining(200, 100), LtProduction::remaining(100, 50), LtProduction::remaining(100, 120)]);
        $this->assertSame([5000, 3333, 6667, 0], [LtProduction::progressX100(200, 100), LtProduction::progressX100(3, 1), LtProduction::progressX100(3, 2), LtProduction::progressX100(0, 0)]);
        $check = fn (...$a) => LtProduction::validateQuantity(...$a)->errors[0] ?? null;
        $this->assertSame('LT 20 has only 100 piece(s) remaining. You entered 101.', $check('20', true, true, 200, 100, 101));
        $this->assertNull($check('20', true, true, 200, 100, 100));
        $this->assertStringContainsString('does not exist', $check('999', false, false, 0, 0, 5));
        $this->assertStringContainsString('closed', $check('20', true, false, 200, 0, 5));
        $this->assertNotNull($check('20', true, true, 200, 0, 0));
        $this->assertNotNull($check('20', true, true, 200, 0, -3));
    }

    public function test_week_runs_saturday_to_friday(): void
    {
        $w = WeekPeriod::for('2026-12-05');
        $this->assertSame(['2026-12-05', '2026-12-11', '2026-12-12'], [$w->start, $w->end(), $w->usualPaymentDay()]);
        for ($d = 5; $d <= 11; $d++) {
            $this->assertSame('2026-12-05', WeekPeriod::for(sprintf('2026-12-%02d', $d))->start);
        }
        $this->assertSame('2026-12-12', WeekPeriod::for('2026-12-12')->start);
        $this->assertFalse($w->contains('2026-12-12'));
        $this->assertSame('2026-12-26', WeekPeriod::for('2027-01-01')->start);
        $this->assertSame('05-Dec-2026 (Sat) to 11-Dec-2026 (Fri)', (string) $w);
    }

    public function test_stock_week_runs_sunday_to_saturday(): void
    {
        for ($d = 6; $d <= 12; $d++) {
            $this->assertSame('06-Dec-2026 (Sun) to 12-Dec-2026 (Sat)', (string) WeekPeriod::forStock(sprintf('2026-12-%02d', $d)));
        }
        $this->assertSame('2026-11-29', WeekPeriod::forStock('2026-12-05')->start);
        $this->assertSame('2026-12-13', WeekPeriod::forStock('2026-12-13')->start);
        $this->assertSame(['2026-12-27', '2027-01-02'], [WeekPeriod::forStock('2027-01-01')->start, WeekPeriod::forStock('2027-01-01')->end()]);
    }

    public function test_payment_rules(): void
    {
        $this->assertSame(['Paid', 'Partially paid', 'Unpaid', 'Nothing earned', 'OVERPAID (after correction)'],
            [PaymentRules::status(120000, 120000), PaymentRules::status(120000, 80050), PaymentRules::status(120000, 0), PaymentRules::status(0, 0), PaymentRules::status(40000, 60000)]);
        $this->assertFalse(PaymentRules::validatePayment(40001, 120000, 80000)->isValid());
        $this->assertTrue(PaymentRules::validatePayment(40000, 120000, 80000)->isValid());
        $this->assertFalse(PaymentRules::validatePayment(0, 10000, 0)->isValid());
        $this->assertFalse(PaymentRules::validatePayment(-100, 10000, 0)->isValid());
        $this->assertFalse(PaymentRules::validatePayment(100, 40000, 60000)->isValid());
    }

    public function test_attendance_percentage_excludes_unrecorded_days(): void
    {
        $this->assertSame([8000, 6667, null], [AttendanceStats::percentageX100(4, 1), AttendanceStats::percentageX100(2, 1), AttendanceStats::percentageX100(0, 0)]);
    }

    // ------------------------------------------------------------ numbers

    #[DataProvider('goodNumbers')]
    public function test_accepts_unambiguous_numbers(string $text, int $expected): void
    {
        $this->assertSame($expected, Num::parseHundredths($text));
    }

    public static function goodNumbers(): array
    {
        return [['2.50', 250], ['  200 ', 20000], ['1,250.50', 125050], ['Rs. 1,200.00', 120000], ['12,345,678.9', 1234567890], ['-1.25', -125], ['1.500', 150], ['0.07', 7], ['007', 700]];
    }

    #[DataProvider('badNumbers')]
    public function test_refuses_ambiguous_or_invalid_numbers(?string $text): void
    {
        $this->assertNull(Num::parseHundredths($text));
    }

    public static function badNumbers(): array
    {
        return array_map(fn ($v) => [$v], ['2,5', '200,50', '1,25.00', '1.005', 'abc', '', '1e3', '1.2.3', null, '1.', '.5', '9999999999999', '٥', "1\n2"]);
    }

    public function test_whole_numbers_are_strict(): void
    {
        $this->assertSame([1500, 100, -3], [Num::parseWhole('1,500'), Num::parseWhole('100'), Num::parseWhole('-3')]);
        foreach (['1,5', '10.5', '', '3000000000', 'x'] as $bad) {
            $this->assertNull(Num::parseWhole($bad), $bad);
        }
    }

    public function test_formatting_and_rounding(): void
    {
        $this->assertSame(['125.50', '200.00', '1,234,567.05', '-400.00', '-0.05'], array_map(Num::points(...), [12550, 20000, 123456705, -40000, -5]));
        $this->assertSame(['Rs. 200.50', '1200.50', '1,500', '999'], [Num::rupees(20050), Num::plain(120050), Num::whole(1500), Num::whole(999)]);
        $this->assertSame([213, 212, -213], [Num::divideRounded(2125, 10), Num::divideRounded(2124, 10), Num::divideRounded(-2125, 10)]);
    }
}
