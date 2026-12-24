<?php

namespace Tests;

use App\Core\BonusSlab;
use App\Core\BusinessRuleException;
use App\Core\StitchRate;
use App\Models\User;
use App\Services\BackupService;
use App\Services\DailyService;
use App\Services\EmployeeService;
use App\Services\LtService;
use App\Services\PaymentService;
use App\Services\ReportService;
use App\Services\RulesService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Carbon;

/** Rates, slabs and Puffy values created by tests are FIXTURES, not business policy. */
abstract class TestCase extends BaseTestCase
{
    public const MON = '2026-12-07';

    public const TUE = '2026-12-08';

    protected EmployeeService $employees;

    protected LtService $lts;

    protected RulesService $rules;

    protected DailyService $daily;

    protected PaymentService $payments;

    protected ReportService $reports;

    protected BackupService $backups;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.connections.mysql.database') !== 'embroidery_bonus_test') {
            $this->fail('Tests may only run against the embroidery_bonus_test database. Run: php artisan config:clear');
        }
        Carbon::setTestNow('2026-12-07 18:00:00');
        foreach (['employees' => EmployeeService::class, 'lts' => LtService::class, 'rules' => RulesService::class, 'daily' => DailyService::class,
            'payments' => PaymentService::class, 'reports' => ReportService::class, 'backups' => BackupService::class] as $name => $class) {
            $this->$name = app($class);
        }
    }

    protected function employee(string $name, bool $active = true): int
    {
        return $this->employees->save(null, $name, null, $active, null);
    }

    protected function lt(string $number, int $pieces, int $stitches): int
    {
        return $this->lts->save(null, $number, null, $pieces, $stitches, true, null);
    }

    protected function rate(string $name, int $min, ?int $max, int $x100): StitchRate
    {
        $this->rules->saveStitchRate($r = new StitchRate(null, $name, $min, $max, $x100, '2026-01-01'));

        return $r;
    }

    protected function slab(int $min, ?int $max, int $paisa): BonusSlab
    {
        $this->rules->saveBonusSlab($s = new BonusSlab(null, $min, $max, $paisa, '2026-01-01'));

        return $s;
    }

    /** Rates 1–999 → 1.00, 1,000–1,999 → 2.00, 2,000+ → 3.50; slabs of spec §17.D. */
    protected function seedRules(): void
    {
        $this->rate('Fixture A', 1, 999, 100);
        $this->rate('Fixture B', 1000, 1999, 200);
        $this->rate('Fixture C', 2000, null, 350);
        $this->slab(0, 10000, 0);
        $this->slab(10000, 20000, 20000);
        $this->slab(20000, 30000, 40000);
        $this->slab(30000, null, 60000);
    }

    protected function present(int $employee, string $date = self::MON): int
    {
        return $this->daily->setAttendance($employee, $date, 'Present');
    }

    protected function summary(string $date, int $employee): \App\Core\DaySummary
    {
        return collect($this->daily->day($date))->firstWhere('employeeId', $employee);
    }

    protected function refused(callable $work, string $contains = ''): void
    {
        try {
            $work();
        } catch (BusinessRuleException $e) {
            $this->assertStringContainsString($contains, $e->getMessage());

            return;
        }
        $this->fail('Expected the action to be refused'.($contains ? " ($contains)" : '').'.');
    }

    /** The database itself must refuse this, even though the services were bypassed. */
    protected function databaseRefuses(callable $work): void
    {
        try {
            $work();
        } catch (QueryException $e) {
            $this->assertContains($e->errorInfo[1], [1644, 4025, 3819, 1451, 1062, 1264], $e->getMessage());   // trigger, CHECK, foreign key, unique

            return;
        }
        $this->fail('Expected the database to refuse the change.');
    }

    protected function user(string $role = User::ADMIN, array $extra = []): User
    {
        static $n = 0;
        $n++;
        $u = new User(['name' => ucfirst($role)." $n", 'email' => "$role$n@example.test"]);
        $u->forceFill($extra + ['password' => 'correct-horse-1', 'role' => $role, 'is_active' => true, 'must_change_password' => false])->save();

        return $u;
    }
}
