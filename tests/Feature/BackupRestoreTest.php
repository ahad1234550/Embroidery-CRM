<?php

namespace Tests\Feature;

use App\Services\CsvExporter;
use App\Services\DemoData;
use App\Services\StockService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use SQLite3;
use Tests\TestCase;

/** Spec §17.I. Uses real commits (not a wrapping transaction), because restore depends on transaction behaviour. */
class BackupRestoreTest extends TestCase
{
    use DatabaseMigrations;

    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = config('embroidery.backup_path');
        $this->assertStringStartsWith('/tmp/', $this->folder);
        File::deleteDirectory($this->folder);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);
        parent::tearDown();
    }

    private function dump(): array
    {
        $all = [];
        foreach (['app_settings', 'employees', 'lt_jobs', 'stitch_rate_rules', 'bonus_rules', 'rate_rule_change_history', 'bonus_rule_change_history', 'puffy_points_history',
            'daily_bonus_records', 'daily_work_entries', 'daily_bonus_snapshots', 'finalized_work_snapshots', 'weekly_payments', 'audit_log',
            'stock_items', 'stock_purchases', 'stock_issues'] as $t) {
            $all[$t] = DB::table($t)->when($t === 'app_settings', fn ($q) => $q->where('key', '<>', 'DataVersion'))->orderBy($t === 'app_settings' ? 'key' : 'id')->get()->map(fn ($r) => (array) $r)->all();
        }

        return $all;
    }

    public function test_backup_is_named_verified_and_never_overwritten(): void
    {
        $this->employee('Ahad');
        $a = $this->backups->create();
        $b = $this->backups->create();
        $this->assertSame(['EmbroideryBackup_2026-12-07_1800.db', 'EmbroideryBackup_2026-12-07_1800_2.db'], [basename($a), basename($b)]);
        $this->assertCount(2, glob($this->folder.'/*'));   // no partial file left behind
        $this->assertSame(['createdAt' => '2026-12-07 18:00:00', 'employees' => 1, 'finalizedDays' => 0, 'isDemo' => false, 'stockItems' => 0], $this->backups->inspect($a));
        $this->assertSame(2, DB::table('backup_history')->where(['succeeded' => 1, 'verified' => 1])->count());
    }

    public function test_full_round_trip_is_identical_including_user_names(): void
    {
        $this->actingAs($this->user());
        app(DemoData::class)->populate(self::MON);
        Carbon::setTestNow('2026-12-07 18:00:00');
        $rec = (int) DB::table('daily_bonus_records')->where(['status' => 'Finalized', 'attendance' => 'Present'])->value('id');
        $this->daily->reopen($rec, 'check احمد');
        $this->daily->finalize($rec, true);
        $stock = app(StockService::class);
        $red = $stock->saveItem(null, 'Red احمد', true);
        $stock->saveItem(null, 'Old', false);
        $stock->addPurchases('2026-12-05', [[$red, 5000, 12050]]);
        $stock->addIssues(self::MON, [[$red, 1250]]);
        $before = $this->dump();
        $file = $this->backups->create();
        $this->assertStringContainsString('EmbroideryBackup_DEMO_', $file);

        $this->employee('Added after backup');
        $this->rules->setPuffy(900);
        $stock->deleteIssue((int) DB::table('stock_issues')->value('id'));
        $stock->addPurchases(self::MON, [[$red, 100, 100]]);
        $users = DB::table('users')->get();
        $safety = $this->backups->restore($file, basename($file));

        $after = $this->dump();
        $restoreEntry = array_pop($after['audit_log']);
        $this->assertSame('Restore', $restoreEntry['action']);
        $this->assertEquals($before, $after);
        $this->assertEquals($users, DB::table('users')->get());                       // accounts are not touched
        $this->assertSame(4, $this->backups->inspect($this->backups->path($safety))['employees']);   // safety copy holds what was replaced

        // The guards are active again and new records continue after the restored ids.
        $this->databaseRefuses(fn () => DB::table('audit_log')->delete());
        $this->databaseRefuses(fn () => DB::table('stock_purchases')->delete());
        $this->assertGreaterThan(max(array_column($before['employees'], 'id')), $this->employee('New'));
    }

    /** A file made by the real Windows program gives exactly the Windows program's reports here. */
    public function test_desktop_backup_gives_the_same_reports_as_the_desktop_program(): void
    {
        $dir = base_path('tests/fixtures/desktop');
        $this->backups->restore("$dir/desktop-backup.db", 'desktop-backup.db');
        Carbon::setTestNow('2026-11-20 12:00:00');
        [$f, $t] = ['2026-09-05', '2026-11-20'];
        $reports = [
            'attendance' => $this->reports->attendance($f, $t), 'lt' => $this->reports->ltProduction(), 'performance' => $this->reports->performance($f, $t),
            'expense-Week' => $this->reports->expense($f, $t, 'Week'), 'outstanding' => $this->reports->outstanding($f, $t), 'weekly-2026-09-12' => $this->reports->weekly('2026-09-12'),
        ];
        foreach ($reports as $name => $report) {
            $this->assertSame(file_get_contents("$dir/$name.csv"), substr(CsvExporter::toCsv($report), 3), $name);
        }
        $this->assertGreaterThan(20, DB::table('daily_bonus_snapshots')->count());
    }

    /** Files from the Windows program, or made before the stock system existed, restore cleanly: the stock is empty afterwards. */
    public function test_backup_without_stock_empties_the_stock_and_keeps_it_in_the_safety_copy(): void
    {
        $this->actingAs($this->user());
        $red = app(StockService::class)->saveItem(null, 'Red', true);
        app(StockService::class)->addPurchases(self::MON, [[$red, 1000, 550]]);
        app(StockService::class)->addIssues(self::MON, [[$red, 300]]);
        $live = $this->dump();
        copy($this->backups->create(), $old = "{$this->folder}/old.db");
        (new SQLite3($old))->exec('DROP TABLE WebStockIssues');
        $this->refused(fn () => $this->backups->restore($old, 'half'), 'part of the embroidery stock is missing');
        (new SQLite3($old))->exec('DROP TABLE WebStockItems; DROP TABLE WebStockPurchases');
        $this->post('/backup/inspect', ['file' => new UploadedFile($old, 'old.db', null, null, true)])->assertRedirect('/backup/confirm');
        $this->get('/backup/confirm')->assertOk()->assertSee('the stock will be EMPTY');
        unlink(session('restore.path'));

        $safety = $this->backups->restore(base_path('tests/fixtures/desktop/desktop-backup.db'), 'desktop-backup.db');
        $this->assertSame([0, 0, 0], [DB::table('stock_items')->count(), DB::table('stock_purchases')->count(), DB::table('stock_issues')->count()]);
        $this->backups->restore($this->backups->path($safety), $safety);
        $after = $this->dump();
        array_pop($after['audit_log']);
        $this->assertEquals($live, $after);
    }

    /** Stock given of an item that is not in the file must stop the restore, not lose the link. */
    public function test_damaged_stock_is_refused(): void
    {
        $red = app(StockService::class)->saveItem(null, 'Red', true);
        app(StockService::class)->addPurchases(self::MON, [[$red, 1000, 550]]);
        app(StockService::class)->addIssues(self::MON, [[$red, 300]]);
        $live = $this->dump();
        copy($this->backups->create(), $f = "{$this->folder}/edited.db");
        (new SQLite3($f))->exec('UPDATE WebStockIssues SET ItemId = 999');
        $this->refused(fn () => $this->backups->restore($f, 'x'), 'has not been changed');
        $this->assertEquals($live, $this->dump());
    }

    public function test_damaged_and_foreign_files_are_rejected_without_touching_live_data(): void
    {
        $this->seedRules();
        $this->employee('Ahad');
        $good = file_get_contents($this->backups->create());
        $bad = ['truncated' => substr($good, 0, intdiv(strlen($good), 2)), 'text' => 'hello', 'empty' => ''];
        $damaged = $good;
        for ($i = 4096; $i < strlen($damaged); $i += 7) {
            $damaged[$i] = "\x5A";
        }
        $bad['corrupt'] = $damaged;
        $live = $this->dump();
        foreach ($bad as $name => $content) {
            file_put_contents($f = "{$this->folder}/$name.db", $content);
            $this->refused(fn () => $this->backups->restore($f, $name), 'Your current data has not been changed');
        }
        $f = "{$this->folder}/other.db";
        (new SQLite3($f))->exec('CREATE TABLE T (x)');
        $this->refused(fn () => $this->backups->restore($f, 'other'), 'not an Embroidery Bonus backup');
        $this->refused(fn () => $this->backups->restore("{$this->folder}/missing.db", 'missing'), 'not found');
        $this->assertEquals($live, $this->dump());
        $this->assertSame(6, DB::table('backup_history')->where(['operation' => 'Restore', 'succeeded' => 0])->count());
    }

    public function test_newer_tampered_and_failing_restores_leave_live_data_unchanged(): void
    {
        $this->seedRules();
        $e = $this->employee('Ahad');
        $rec = $this->present($e);
        $this->daily->addEntry($rec, $this->lt('20', 200, 1000), 100, false);
        $this->daily->finalize($rec);
        $file = $this->backups->create();
        $this->employee('Keep me');
        $live = $this->dump();

        $edit = function (string $sql) use ($file) {
            copy($file, $f = "{$this->folder}/edited.db");
            (new SQLite3($f))->exec($sql);

            return $f;
        };
        $f = $edit("INSERT INTO SchemaMigrations VALUES (999, 'future', 'x')");
        $this->refused(fn () => $this->backups->restore($f, 'x'), 'newer version');
        // A row total that does not follow the formula passes the SQLite checks but not ours.
        $f = $edit('DROP TRIGGER TR_WorkSnap_NoUpdate; PRAGMA ignore_check_constraints = 1; UPDATE FinalizedWorkSnapshots SET RowPointsX100 = 1');
        $this->refused(fn () => $this->backups->restore($f, 'x'), 'has not been changed');
        $f = $edit("UPDATE Employees SET CreatedAt = 'nonsense'");
        $this->refused(fn () => $this->backups->restore($f, 'x'), 'has not been changed');
        // Failure at the very last moment, after everything was replaced.
        $this->backups->beforeCommit = fn () => throw new \RuntimeException('Simulated failure during restore');
        $this->refused(fn () => $this->backups->restore($file, 'x'), 'has not been changed');
        $this->backups->beforeCommit = null;

        $this->assertEquals($live, $this->dump());
        $this->databaseRefuses(fn () => DB::table('daily_bonus_snapshots')->delete());   // guards back on after a failure
        $this->backups->restore($file, 'x');
        $this->assertSame(1, DB::table('employees')->count());
    }

    public function test_demo_and_real_data_never_mix(): void
    {
        $this->employee('Real');
        $real = $this->backups->create();
        $this->refused(fn () => app(DemoData::class)->populate(self::MON), 'empty database');
        copy($real, $demo = "{$this->folder}/demo.db");
        (new SQLite3($demo))->exec("INSERT INTO AppSettings VALUES ('IsDemo', '1')");
        $this->refused(fn () => $this->backups->restore($demo, 'demo'), 'DEMO data');
        DB::table('app_settings')->insert(['key' => 'IsDemo', 'value' => '1']);
        $this->refused(fn () => $this->backups->restore($real, 'real'), 'REAL data');
        $this->assertSame('Real', DB::table('employees')->value('name'));
    }

    public function test_read_only_folder_is_reported(): void
    {
        File::makeDirectory($this->folder, 0755, true);
        chmod($this->folder, 0555);
        try {
            $this->refused(fn () => $this->backups->create(), 'Backup FAILED. The backup folder is read-only');
        } finally {
            chmod($this->folder, 0755);
        }
        $this->assertSame(1, DB::table('backup_history')->where('succeeded', 0)->count());
    }

    public function test_automatic_backups_are_pruned_but_manual_ones_never(): void
    {
        $manual = $this->backups->create();
        touch($manual, time() - 864000);
        config(['embroidery.auto_backup.keep' => 2]);
        for ($i = 0; $i < 4; $i++) {
            Carbon::setTestNow("2026-12-0$i 23:30:00" === '2026-12-00 23:30:00' ? '2026-12-04 23:30:00' : "2026-12-0$i 23:30:00");
            $this->artisan('embroidery:backup --auto')->assertSuccessful();
        }
        $names = array_column($this->backups->files(), 'name');
        $this->assertCount(3, $names);
        $this->assertContains(basename($manual), $names);
    }

    public function test_a_page_opened_before_a_restore_cannot_save_afterwards(): void
    {
        $this->actingAs($this->user());
        $file = $this->backups->create();
        preg_match('/name="_version" value="([^"]+)"/', $this->get('/employees/new')->getContent(), $m);
        $form = ['name' => 'Late', 'is_active' => 1, '_version' => $m[1]];
        $this->post('/employees', $form)->assertSessionHasNoErrors();
        $this->backups->restore($file, 'x');
        $this->post('/employees', ['name' => 'Too late'] + $form)->assertSessionHasErrors();
        $this->assertStringContainsString('backup was restored', session('errors')->first());
        $this->assertSame(0, DB::table('employees')->count());
    }

    public function test_the_reason_for_an_impossible_record_is_named_and_old_uploads_are_deleted(): void
    {
        $this->lt('CAFE', 10, 10);
        $this->lt('X', 10, 10);
        copy($this->backups->create(), $f = "{$this->folder}/accent.db");
        (new SQLite3($f))->exec("UPDATE LtJobs SET LtNumber = 'CAFÉ' WHERE LtNumber = 'X'");   // two numbers for Windows, one for MySQL
        $this->refused(fn () => $this->backups->restore($f, 'x'), 'One record in the backup cannot be stored here');
        $this->assertSame(2, DB::table('lt_jobs')->count());

        File::ensureDirectoryExists($dir = storage_path('app/private/restore-uploads'));
        touch("$dir/old.upload", time() - 7200);
        touch("$dir/new.upload");
        $this->backups->pruneUploads();
        $this->assertSame([false, true], [is_file("$dir/old.upload"), is_file("$dir/new.upload")]);
        unlink("$dir/new.upload");
    }

    public function test_restore_screens_need_the_word_and_the_password(): void
    {
        $this->actingAs($this->user());
        $this->employee('Ahad');
        $this->post('/backup')->assertRedirect('/backup')->assertSessionHas('success');
        $name = $this->backups->files()[0]['name'];
        $this->get("/backup/files/$name")->assertOk()->assertDownload($name);
        $this->employee('Later');

        $this->post('/backup/inspect', ['file' => UploadedFile::fake()->createWithContent('x.db', 'hello')])->assertSessionHasErrors();
        $upload = fn () => new UploadedFile($this->backups->path($name), $name, null, null, true);
        $this->post('/backup/inspect', ['file' => $upload()])->assertRedirect('/backup/confirm');
        $this->get('/backup/confirm')->assertOk()->assertSee('REPLACE ALL CURRENT DATA')->assertSee('2026-12-07 18:00:00');
        $this->post('/backup/restore', ['word' => 'restore', 'password' => 'correct-horse-1'])->assertSessionHasErrors();
        $this->post('/backup/restore', ['word' => 'RESTORE', 'password' => 'wrong'])->assertSessionHasErrors();
        $this->assertSame(2, DB::table('employees')->count());
        $this->post('/backup/restore', ['word' => 'RESTORE', 'password' => 'correct-horse-1'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(['Ahad'], DB::table('employees')->pluck('name')->all());
        $this->assertSame([], glob(storage_path('app/private/restore-uploads/*.upload')));   // the uploaded copy is removed
        $this->post('/backup/restore', ['word' => 'RESTORE', 'password' => 'correct-horse-1'])->assertSessionHasErrors();   // cannot be replayed
    }
}
