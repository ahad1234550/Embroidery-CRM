<?php

namespace App\Services;

use App\Core\BusinessRuleException;
use App\Core\Dates;
use App\Support\DatabaseGuards;
use App\Support\DataVersion;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use SQLite3;
use Throwable;

/**
 * Verified backup and safe restore (spec §14).
 *
 * A backup is one .db file in exactly the desktop application's format (SQLite, schema version 1), so the same file can be
 * restored here or in the Windows program, and a Windows backup can be restored here. One extra table, WebUserNames, keeps
 * "who did it", and three WebStock… tables hold the embroidery stock; the desktop program ignores them all.
 * Login accounts and passwords are never part of a backup.
 *
 * Restore makes a safety backup and replaces the data in a single MySQL transaction: if anything fails, nothing has changed.
 */
final class BackupService
{
    private const SCHEMA_VERSION = 1;

    /** Parents before children; the order in which rows are inserted. Desktop name => MySQL name. */
    private const TABLES = [
        'AppSettings' => 'app_settings',
        'Employees' => 'employees',
        'LtJobs' => 'lt_jobs',
        'StitchRateRules' => 'stitch_rate_rules',
        'BonusRules' => 'bonus_rules',
        'RateRuleChangeHistory' => 'rate_rule_change_history',
        'BonusRuleChangeHistory' => 'bonus_rule_change_history',
        'PuffyPointsHistory' => 'puffy_points_history',
        'DailyBonusRecords' => 'daily_bonus_records',
        'DailyWorkEntries' => 'daily_work_entries',
        'DailyBonusSnapshots' => 'daily_bonus_snapshots',
        'FinalizedWorkSnapshots' => 'finalized_work_snapshots',
        'WeeklyPayments' => 'weekly_payments',
        'AuditLog' => 'audit_log',
        'BackupHistory' => 'backup_history',
    ];

    /** Website-only tables, stored next to the desktop ones. Backups from Windows or from before the stock system have none. */
    private const STOCK_TABLES = ['WebStockItems' => 'stock_items', 'WebStockPurchases' => 'stock_purchases', 'WebStockIssues' => 'stock_issues'];

    private const STOCK_SCHEMA = 'CREATE TABLE WebStockItems (Id INTEGER PRIMARY KEY, Name TEXT NOT NULL, IsActive INTEGER NOT NULL, CreatedAt TEXT NOT NULL, UpdatedAt TEXT NOT NULL);
        CREATE TABLE WebStockPurchases (Id INTEGER PRIMARY KEY, ItemId INTEGER NOT NULL, QuantityX100 INTEGER NOT NULL, PricePaisa INTEGER NOT NULL, PurchaseDate TEXT NOT NULL, UserName TEXT,
            CreatedAt TEXT NOT NULL, UpdatedAt TEXT NOT NULL);
        CREATE TABLE WebStockIssues (Id INTEGER PRIMARY KEY, ItemId INTEGER NOT NULL, QuantityX100 INTEGER NOT NULL, IssueDate TEXT NOT NULL, UserName TEXT,
            CreatedAt TEXT NOT NULL, UpdatedAt TEXT NOT NULL)';

    /** Tables whose user_name is carried in WebUserNames. */
    private const WITH_USER = ['RateRuleChangeHistory', 'BonusRuleChangeHistory', 'PuffyPointsHistory', 'AuditLog', 'BackupHistory'];

    /** Sums compared between file and database after every copy, so no amount can be lost or altered. */
    private const CHECKSUMS = [
        'DailyWorkEntries' => 'Pieces', 'DailyBonusSnapshots' => 'BonusPaisa', 'FinalizedWorkSnapshots' => 'RowPointsX100', 'WeeklyPayments' => 'AmountPaisa',
        'WebStockPurchases' => 'QuantityX100', 'WebStockIssues' => 'QuantityX100',
    ];

    /** Test seam: runs inside the restore transaction, before it is committed. */
    public ?\Closure $beforeCommit = null;

    // ------------------------------------------------------------ backup

    /**
     * Creates and verifies a backup file. Never overwrites an earlier one.
     *
     * @return string full path of the new file
     *
     * @throws BusinessRuleException when no verified backup could be made
     */
    public function create(string $kind = ''): string
    {
        $partial = $final = null;
        try {
            $folder = $this->folder();
            $demo = DB::table('app_settings')->where('key', 'IsDemo')->value('value') === '1';
            $final = $this->uniquePath($folder, 'EmbroideryBackup_'.($demo ? 'DEMO_' : '').($kind === '' ? '' : $kind.'_').now()->format('Y-m-d_Hi'));
            $partial = $folder.'/'.Str::random(20).'.partial';
            $expected = DB::transaction(fn () => $this->writeFile($partial));   // one consistent view of all tables
            $this->inspect($partial);
            if ($this->fileFigures($partial) !== $expected) {
                throw new BusinessRuleException('The backup file was written but failed verification. Please try again.');
            }
            if (file_exists($final) || ! rename($partial, $final)) {
                throw new BusinessRuleException('The backup file could not be saved.');
            }
        } catch (Throwable $e) {
            if ($partial !== null && is_file($partial)) {
                unlink($partial);
            }
            $message = 'Backup FAILED. '.$this->explain($e);
            $this->record('Backup', $final === null ? '(none)' : basename($final), false, $message);
            throw new BusinessRuleException($message);
        }
        $this->record('Backup', basename($final), true, 'Backup saved and verified: '.basename($final).'. It contains data up to this moment only.');

        return $final;
    }

    /** @return list<array{name: string, size: int, time: int}> backup files kept on the server, newest first */
    public function files(): array
    {
        $list = array_map(fn ($f) => ['name' => basename($f), 'size' => (int) filesize($f), 'time' => (int) filemtime($f)], glob($this->folder().'/EmbroideryBackup_*.db') ?: []);
        usort($list, fn ($a, $b) => [$b['time'], $b['name']] <=> [$a['time'], $a['name']]);

        return $list;
    }

    /** Full path of a backup kept on the server, or null. Only plain backup file names are accepted. */
    public function path(string $name): ?string
    {
        if (! preg_match('/^EmbroideryBackup_[A-Za-z0-9_-]+\.db$/D', $name)) {
            return null;
        }
        $path = $this->folder().'/'.$name;

        return is_file($path) ? $path : null;
    }

    /** Deletes the oldest AUTOMATIC backups beyond $keep. Manual backups are never deleted. */
    public function pruneAutomatic(int $keep): int
    {
        $auto = array_values(array_filter($this->files(), fn ($f) => str_contains($f['name'], '_AUTO_')));
        $old = array_slice($auto, max(1, $keep));
        foreach ($old as $f) {
            unlink($this->folder().'/'.$f['name']);
        }

        return count($old);
    }

    /** Uploaded files whose restore was never finished are deleted after an hour: they contain a full copy of somebody's data. */
    public function pruneUploads(): void
    {
        foreach (glob(storage_path('app/private/restore-uploads/*.upload')) ?: [] as $file) {
            if (filemtime($file) < time() - 3600) {
                @unlink($file);
            }
        }
    }

    // ------------------------------------------------------------ inspect

    /**
     * Confirms that a file is an intact Embroidery Bonus backup (from this website or the Windows program).
     *
     * @return array{createdAt: string, employees: int, finalizedDays: int, isDemo: bool, stockItems: int|null} stockItems is null when the file has no stock tables
     */
    public function inspect(string $file): array
    {
        if (! is_file($file)) {
            throw new BusinessRuleException('The backup file was not found.');
        }
        if (file_get_contents($file, false, null, 0, 15) !== 'SQLite format 3') {
            throw new BusinessRuleException('This file is not an Embroidery Bonus backup.');
        }
        try {
            $db = $this->open($file, SQLITE3_OPEN_READONLY);
            try {
                if ($db->querySingle('PRAGMA integrity_check') !== 'ok') {
                    throw new BusinessRuleException('The backup file is damaged (integrity check failed) and cannot be used.');
                }
                $tables = [];
                $result = $db->query("SELECT name FROM sqlite_master WHERE type = 'table'");
                while ($row = $result->fetchArray(SQLITE3_NUM)) {
                    $tables[] = $row[0];
                }
                if (! in_array('AppSettings', $tables, true) || ! in_array('SchemaMigrations', $tables, true)
                    || $db->querySingle("SELECT Value FROM AppSettings WHERE Key = 'DatabaseKind'") !== 'EmbroideryBonus') {
                    throw new BusinessRuleException('This file is not an Embroidery Bonus backup.');
                }
                $version = (int) $db->querySingle('SELECT COALESCE(MAX(Version), 0) FROM SchemaMigrations');
                if ($version > self::SCHEMA_VERSION) {
                    throw new BusinessRuleException("This backup was made by a newer version of the application (schema $version) and cannot be restored here.");
                }
                if ($version < 1 || array_diff(array_keys(self::TABLES), $tables) !== []) {
                    throw new BusinessRuleException('This file is not an Embroidery Bonus backup.');
                }
                $stock = count(array_intersect(array_keys(self::STOCK_TABLES), $tables));
                if ($stock !== 0 && $stock !== count(self::STOCK_TABLES)) {
                    throw new BusinessRuleException('The backup file is damaged (part of the embroidery stock is missing) and cannot be used.');
                }
                if ($db->query('PRAGMA foreign_key_check')->fetchArray() !== false) {
                    throw new BusinessRuleException('The backup file is damaged (linked records are missing) and cannot be used.');
                }

                return [
                    'createdAt' => $db->querySingle("SELECT Value FROM AppSettings WHERE Key = 'BackupCreatedAt'") ?: 'unknown (a copy of the live desktop database)',
                    'employees' => (int) $db->querySingle('SELECT COUNT(*) FROM Employees'),
                    'finalizedDays' => (int) $db->querySingle('SELECT COUNT(*) FROM DailyBonusSnapshots WHERE Superseded = 0'),
                    'isDemo' => $db->querySingle("SELECT Value FROM AppSettings WHERE Key = 'IsDemo'") === '1',
                    'stockItems' => $stock === 0 ? null : (int) $db->querySingle('SELECT COUNT(*) FROM WebStockItems'),
                ];
            } finally {
                $db->close();
            }
        } catch (BusinessRuleException $e) {
            throw $e;
        } catch (Throwable) {
            throw new BusinessRuleException('The backup file is damaged or is not a valid Embroidery Bonus backup.');
        }
    }

    // ------------------------------------------------------------ restore

    /**
     * Replaces all business data with the backup. The caller must already have confirmed this with the user.
     *
     * @return string name of the safety backup that holds the data that was replaced
     */
    public function restore(string $file, string $displayName): string
    {
        $lock = Cache::lock('embroidery-restore', 900);
        if (! $lock->get()) {
            throw new BusinessRuleException('Another restore is already running. Wait for it to finish.');
        }
        try {
            $source = $this->inspect($file);
            $liveIsDemo = DB::table('app_settings')->where('key', 'IsDemo')->value('value') === '1';
            if ($source['isDemo'] !== $liveIsDemo) {
                throw new BusinessRuleException($source['isDemo']
                    ? 'This backup contains DEMO data and cannot be restored over the real database.'
                    : 'This backup contains REAL data and cannot be restored into the DEMO database.');
            }
            $safety = DatabaseGuards::suspended(fn () => DB::transaction(function () use ($file, $displayName) {
                // From here until the end nobody else can save, so the safety backup holds everything that is replaced.
                DataVersion::lockForRestore();
                $safety = basename($this->create('BEFORE-RESTORE'));
                $this->loadFile($file);
                if ($this->databaseFigures() !== $this->fileFigures($file)) {
                    throw new BusinessRuleException('The restored data did not match the backup file.');
                }
                Audit::log('Restore', 'Database', null, 'Restored from '.$displayName);
                if ($this->beforeCommit) {
                    ($this->beforeCommit)();
                }
                DataVersion::change();

                return $safety;
            }));
        } catch (Throwable $e) {
            $message = 'Restore FAILED. Your current data has not been changed. '.$this->explain($e);
            $this->record('Restore', $displayName, false, $message);
            throw new BusinessRuleException($message);
        } finally {
            $lock->release();
        }
        $this->record('Restore', $displayName, true, "Restore completed and verified. The data that was replaced is kept in $safety.");

        return $safety;
    }

    // ------------------------------------------------------------ copying

    /** Writes all tables into a new desktop-format file and returns the figures it must contain. */
    private function writeFile(string $path): array
    {
        $db = $this->open($path, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
        try {
            $db->exec('PRAGMA synchronous = NORMAL; BEGIN');
            $db->exec(file_get_contents(resource_path('sqlite/desktop_schema_v1.sql')));

            // The desktop triggers guard live editing (e.g. no rows on a finalized day), so they go in after the data.
            $triggers = [];
            $result = $db->query("SELECT name, sql FROM sqlite_master WHERE type = 'trigger'");
            while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                $triggers[$row['name']] = $row['sql'];
            }
            foreach (array_keys($triggers) as $name) {
                $db->exec("DROP TRIGGER $name");
            }
            $db->exec('DELETE FROM AppSettings; CREATE TABLE WebUserNames (TableName TEXT NOT NULL, RowId INTEGER NOT NULL, UserId INTEGER, UserName TEXT)');
            $db->exec(self::STOCK_SCHEMA);
            $names = $db->prepare('INSERT INTO WebUserNames VALUES (?, ?, ?, ?)');

            foreach (self::TABLES + self::STOCK_TABLES as $desktop => $mysql) {
                $columns = $this->columns($db, $desktop);
                $insert = $db->prepare("INSERT INTO $desktop (".implode(', ', array_keys($columns)).') VALUES ('.implode(', ', array_fill(0, count($columns), '?')).')');
                $query = DB::table($mysql);
                $rows = $mysql === 'app_settings' ? $query->where('key', '<>', DataVersion::KEY)->orderBy('key')->get() : $query->lazyById(1000);
                foreach ($rows as $row) {
                    $i = 0;
                    foreach ($columns as $column) {
                        $insert->bindValue(++$i, $row->$column);
                    }
                    $insert->execute();
                    $insert->reset();
                    if (in_array($desktop, self::WITH_USER, true) && $row->user_name !== null) {
                        foreach ([$desktop, $row->id, $row->user_id ?? null, $row->user_name] as $k => $v) {
                            $names->bindValue($k + 1, $v);
                        }
                        $names->execute();
                        $names->reset();
                    }
                }
            }
            $stamp = SQLite3::escapeString(Dates::now());
            $db->exec("INSERT INTO SchemaMigrations (Version, Description, AppliedAt) VALUES (1, 'initial', '$stamp');
                       INSERT OR REPLACE INTO AppSettings (Key, Value) VALUES ('BackupCreatedAt', '$stamp')");
            foreach ($triggers as $sql) {
                $db->exec($sql);
            }
            $db->exec('COMMIT');
        } finally {
            $db->close();
        }

        return $this->databaseFigures();
    }

    /** Replaces the contents of every business table. Must run inside a transaction with the guards suspended. */
    private function loadFile(string $path): void
    {
        $db = $this->open($path, SQLITE3_OPEN_READONLY);
        try {
            foreach (array_reverse(self::TABLES + self::STOCK_TABLES) as $mysql) {
                DB::table($mysql)->when($mysql === 'app_settings', fn ($q) => $q->where('key', '<>', DataVersion::KEY))->delete();
            }
            $users = [];
            if ($db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'WebUserNames'")) {
                $result = $db->query('SELECT TableName, RowId, UserId, UserName FROM WebUserNames');
                while ($row = $result->fetchArray(SQLITE3_NUM)) {
                    $users[$row[0]][$row[1]] = [$row[2], $row[3]];
                }
            }
            foreach (self::TABLES + $this->stockTables($db) as $desktop => $mysql) {
                $columns = $this->columns($db, $desktop);
                $result = $db->query('SELECT '.implode(', ', array_keys($columns))." FROM $desktop");
                $batch = [];
                while ($row = $result->fetchArray(SQLITE3_NUM)) {
                    $values = array_combine($columns, $row);
                    if ($mysql === 'app_settings' && in_array($values['key'], ['BackupCreatedAt', DataVersion::KEY], true)) {
                        continue;
                    }
                    if (in_array($desktop, self::WITH_USER, true)) {
                        [$userId, $userName] = $users[$desktop][$values['id']] ?? [null, null];
                        $values['user_name'] = $userName;
                        if ($desktop === 'AuditLog') {
                            $values['user_id'] = $userId;
                        }
                    }
                    $batch[] = $values;
                    if (count($batch) === 500) {
                        DB::table($mysql)->insert($batch);
                        $batch = [];
                    }
                }
                DB::table($mysql)->insert($batch);
            }
        } finally {
            $db->close();
        }
    }

    /** The stock tables, or none when the file does not have them. */
    private function stockTables(SQLite3 $db): array
    {
        return $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'WebStockItems'") ? self::STOCK_TABLES : [];
    }

    /** Desktop column => MySQL column, taken from the fixed schema shipped with the application. */
    private function columns(SQLite3 $db, string $table): array
    {
        $columns = [];
        $result = $db->query("PRAGMA table_info($table)");
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $columns[$row['name']] = Str::snake($row['name']);
        }

        return $columns;
    }

    // ------------------------------------------------------------ verification figures

    /** @return array<string, array{int, int}> row count and checksum per table */
    private function databaseFigures(): array
    {
        $figures = [];
        foreach (self::TABLES + self::STOCK_TABLES as $desktop => $mysql) {
            if ($mysql !== 'app_settings') {
                $sum = isset(self::CHECKSUMS[$desktop]) ? 'COALESCE(SUM('.Str::snake(self::CHECKSUMS[$desktop]).'), 0)' : '0';
                $r = DB::table($mysql)->selectRaw("COUNT(*) AS n, $sum AS s")->first();
                $figures[$desktop] = [(int) $r->n, (int) $r->s];
            }
        }

        return $figures;
    }

    /** @return array<string, array{int, int}> */
    private function fileFigures(string $path): array
    {
        $db = $this->open($path, SQLITE3_OPEN_READONLY);
        try {
            $figures = array_fill_keys(array_keys(self::TABLES + self::STOCK_TABLES), [0, 0]);   // no stock tables = no stock
            unset($figures['AppSettings']);
            foreach (self::TABLES + $this->stockTables($db) as $desktop => $mysql) {
                if ($mysql !== 'app_settings') {
                    $sum = isset(self::CHECKSUMS[$desktop]) ? 'COALESCE(SUM('.self::CHECKSUMS[$desktop].'), 0)' : '0';
                    $r = $db->querySingle("SELECT COUNT(*) AS n, $sum AS s FROM $desktop", true);
                    $figures[$desktop] = [(int) $r['n'], (int) $r['s']];
                }
            }

            return $figures;
        } finally {
            $db->close();
        }
    }

    // ------------------------------------------------------------ helpers

    private function open(string $path, int $flags): SQLite3
    {
        $db = new SQLite3($path, $flags);
        $db->enableExceptions(true);
        $db->busyTimeout(5000);
        $db->exec('PRAGMA trusted_schema = OFF');   // never run code hidden inside an uploaded file

        return $db;
    }

    private function folder(): string
    {
        $folder = config('embroidery.backup_path');
        if (! is_dir($folder) && ! @mkdir($folder, 0770, true) && ! is_dir($folder)) {
            throw new BusinessRuleException('The backup folder could not be created. Check the permissions of the storage folder.');
        }
        if (! is_writable($folder)) {
            throw new BusinessRuleException('The backup folder is read-only. Check the permissions of the storage folder.');
        }

        return $folder;
    }

    private function uniquePath(string $folder, string $stem): string
    {
        for ($i = 1; ; $i++) {
            $path = $folder.'/'.$stem.($i === 1 ? '' : "_$i").'.db';
            if (! file_exists($path)) {
                return $path;
            }
        }
    }

    private function explain(Throwable $e): string
    {
        if ($e instanceof BusinessRuleException) {
            return $e->getMessage();
        }
        Log::error('Backup/restore failure', ['exception' => $e]);
        // Too long, duplicate, invalid or out-of-range value, or a broken rule: say which one.
        if ($e instanceof QueryException && in_array($e->errorInfo[1] ?? 0, [1048, 1062, 1264, 1265, 1292, 1366, 1406, 1452, 3819, 4025], true)) {
            return 'One record in the backup cannot be stored here: '.Str::limit($e->errorInfo[2], 200).'.';
        }
        if (preg_match('/disk is full|no space left/i', $e->getMessage())) {
            return 'The server disk is full. Free some space and try again.';
        }

        return 'The data could not be copied. Details are in the application log.';
    }

    /** History is informational: a problem writing it must never turn a real result into a different one. */
    private function record(string $operation, string $file, bool $ok, string $message): void
    {
        try {
            DB::table('backup_history')->insert(['occurred_at' => Dates::now(), 'operation' => $operation, 'file_path' => $file,
                'succeeded' => $ok, 'verified' => $ok, 'message' => $message, 'user_name' => Audit::userName()]);
        } catch (Throwable $e) {
            Log::error('Backup history could not be written', ['exception' => $e]);
        }
    }
}
