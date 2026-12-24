<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Real simultaneous saves from separate PHP processes, as when several people use the website at the same moment. */
class ConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    /** @return array<string, int> how often each outcome occurred */
    private function race(int $processes, string $action, string|int $a, string|int $b): array
    {
        $at = microtime(true) + 1.5;
        $running = [];
        for ($i = 0; $i < $processes; $i++) {
            $p = new Process([PHP_BINARY, base_path('tests/support/race.php'), $action, (string) $at, (string) $a, (string) $b], base_path());
            $p->start();
            $running[] = $p;
        }
        $out = [];
        foreach ($running as $p) {
            $p->wait();
            $out[] = trim($p->getOutput());
        }

        return array_count_values($out);
    }

    public function test_simultaneous_saves_never_break_a_rule(): void
    {
        $this->seedRules();
        $e = $this->employee('Ahad');
        $rec = $this->present($e);

        // Six saves of 60 pieces race for the 100 pieces of one LT: exactly one may succeed.
        $lt = $this->lt('21', 100, 1000);
        $this->assertEquals(['OK' => 1, 'REFUSED' => 5], $this->race(6, 'entry', $rec, $lt));
        $this->assertSame(60, $this->lts->find($lt)->completed);

        // Two people finalize the same day: one snapshot.
        $this->daily->addEntry($rec, $this->lt('22', 1000, 1000), 160, false);   // total 440 → Rs. 600
        $this->assertEquals(['OK' => 1, 'REFUSED' => 5], $this->race(6, 'finalize', $rec, 0));
        $this->assertSame(1, DB::table('daily_bonus_snapshots')->count());

        // Payments of Rs. 400 race for Rs. 600 outstanding: only one fits.
        $this->assertEquals(['OK' => 1, 'REFUSED' => 5], $this->race(6, 'pay', $e, self::MON));
        $this->assertSame(40000, (int) DB::table('weekly_payments')->sum('amount_paisa'));

        // The same person is marked Present by several people at once: one record, no error for anyone.
        $this->assertEquals(['OK' => 6], $this->race(6, 'present', $e, self::TUE));
        $this->assertSame(1, DB::table('daily_bonus_records')->where('work_date', self::TUE)->count());
    }

    /** Nothing a colleague was told is saved may vanish: it is in the safety backup, or it was refused. */
    public function test_saves_during_a_restore_are_kept_or_refused(): void
    {
        \Illuminate\Support\Facades\File::deleteDirectory(config('embroidery.backup_path'));
        $file = $this->backups->create();
        $version = DB::table('app_settings')->where('key', 'DataVersion')->value('value');
        $at = (string) (microtime(true) + 1.5);
        $run = function (string ...$args) use ($at) {
            $p = new Process([PHP_BINARY, base_path('tests/support/race.php'), $args[0], $args[0] === 'restore' ? (string) ((float) $at + 0.15) : $at, $args[1], $args[2]], base_path());
            $p->start();

            return $p;
        };
        $streams = [$run('stream', 'A', $version), $run('stream', 'B', $version), $run('stream', 'C', $version)];
        $restore = $run('restore', $file, '');
        $restore->wait();
        $this->assertSame('OK', trim($restore->getOutput()));
        $confirmed = [];
        foreach ($streams as $p) {
            $p->wait();
            $lines = explode("\n", trim($p->getOutput()));
            $this->assertSame('REFUSED', array_pop($lines));
            array_push($confirmed, ...$lines);
        }
        $this->assertNotEmpty($confirmed);
        $safety = glob(config('embroidery.backup_path').'/*BEFORE-RESTORE*.db');
        $db = new \SQLite3($safety[0], SQLITE3_OPEN_READONLY);
        $r = $db->query('SELECT Name FROM Employees');
        $kept = [];
        while ($row = $r->fetchArray(SQLITE3_NUM)) {
            $kept[] = $row[0];
        }
        $this->assertEqualsCanonicalizing($confirmed, $kept);
        $this->assertSame(0, DB::table('employees')->count());
        \Illuminate\Support\Facades\File::deleteDirectory(config('embroidery.backup_path'));
    }

    public function test_simultaneous_overlapping_rates(): void
    {
        $this->assertEquals(['OK' => 1, 'REFUSED' => 5], $this->race(6, 'rate', 0, 0));
    }
}
