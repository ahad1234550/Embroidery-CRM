<?php

namespace App\Services;

use App\Core\BusinessRuleException;
use App\Core\DailyCalculator;
use App\Core\DailyResult;
use App\Core\Dates;
use App\Core\DaySnapshot;
use App\Core\DaySummary;
use App\Core\LtProduction;
use App\Core\Num;
use App\Core\WorkRow;
use App\Support\DataVersion;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Daily Bonus & Attendance workflow (spec §9, §10).
 * Drafts are calculated live with the rules for their work date and the current Puffy value.
 * Finalized days are read only from their immutable snapshots.
 */
final class DailyService
{
    private const LOCKED = 'This day is finalized. Reopen it through the correction workflow first.';

    private const CHANGED = 'The figures changed after you opened this screen (another user, or a rule change). Check the new figures and finalize again.';

    private const GONE = 'The daily record no longer exists.';

    public function __construct(private readonly RulesService $rules, private readonly LtService $lts) {}

    // ------------------------------------------------------------ reading

    /**
     * Every employee's day. Uses a fixed number of queries however many employees there are.
     *
     * @return list<DaySummary>
     */
    public function day(string $date, bool $includeInactive = false): array
    {
        return DB::transaction(fn () => $this->loadDay($date, $includeInactive));   // one consistent view of the data
    }

    /** @return list<DaySummary> */
    private function loadDay(string $date, bool $includeInactive): array
    {
        $people = DB::table('employees as e')
            ->leftJoin('daily_bonus_records as r', fn ($j) => $j->on('r.employee_id', '=', 'e.id')->where('r.work_date', $date))
            ->when(! $includeInactive, fn ($q) => $q->where(fn ($w) => $w->where('e.is_active', 1)->orWhereNotNull('r.id')))
            ->orderBy('e.name')->orderBy('e.id')
            ->get(['e.id', 'e.name', 'e.is_active', 'r.id as record_id', 'r.attendance', 'r.status', 'r.correction_count']);

        $draftIds = $people->where('status', 'Draft')->pluck('record_id')->all();
        $finalIds = $people->where('status', 'Finalized')->pluck('record_id')->all();
        $entries = $this->entries($draftIds);
        $ruleSet = $draftIds === [] ? null : $this->rules->ruleSet();
        $snapshots = $finalIds === [] ? collect() : DB::table('daily_bonus_snapshots as s')->whereIn('s.daily_bonus_record_id', $finalIds)->where('s.superseded', 0)
            ->select('s.daily_bonus_record_id', 's.total_pieces', 's.total_points_x100', 's.bonus_paisa')
            ->selectRaw('(SELECT COUNT(*) FROM finalized_work_snapshots f WHERE f.daily_bonus_snapshot_id = s.id) AS row_count')
            ->get()->keyBy('daily_bonus_record_id');

        $list = [];
        foreach ($people as $p) {
            $s = new DaySummary((int) $p->id, $p->name, (bool) $p->is_active);
            $list[] = $s;
            if ($p->record_id === null) {
                $s->problems[] = 'Attendance not recorded.';

                continue;
            }
            $s->recordId = (int) $p->record_id;
            $s->attendance = $p->attendance;
            $s->wasReopened = (int) $p->correction_count > 0;
            if ($p->status === 'Finalized') {
                $snap = $snapshots[$p->record_id];
                $s->isFinalized = true;
                $s->status = $s->wasReopened ? 'Finalized (corrected)' : 'Finalized';
                $s->rowCount = (int) $snap->row_count;
                $s->totalPieces = (int) $snap->total_pieces;
                $s->totalPointsX100 = (int) $snap->total_points_x100;
                $s->bonusPaisa = (int) $snap->bonus_paisa;
            } else {
                $r = DailyCalculator::calculate($date, $p->attendance, $entries[$p->record_id] ?? [], $ruleSet->rates, $ruleSet->puffyX100, $ruleSet->slabs);
                $s->result = $r;
                $s->status = $s->wasReopened ? 'Draft (reopened)' : 'Draft';
                $s->rowCount = count($r->rows);
                $s->totalPieces = $r->totalPieces;
                $s->totalPointsX100 = $r->totalPointsX100;
                $s->bonusPaisa = $r->canFinalize() ? $r->bonusPaisa : null;
                $s->problems = $r->errors;
            }
        }

        return $list;
    }

    /** The day record with its employee's name, or null. */
    public function record(int $recordId): ?object
    {
        return DB::table('daily_bonus_records as r')->join('employees as e', 'e.id', '=', 'r.employee_id')
            ->where('r.id', $recordId)->first(['r.*', 'e.name as employee_name']);
    }

    /** Live calculation of a draft day. */
    public function calculateDraft(int $recordId): DailyResult
    {
        $rec = $this->record($recordId) ?? throw new BusinessRuleException(self::GONE);

        return $this->calculate($rec, $this->rules->ruleSet());
    }

    public function currentSnapshot(int $recordId): ?DaySnapshot
    {
        return $this->snapshot($recordId, superseded: false);
    }

    /** All snapshot versions of a day, newest first, including superseded ones. */
    public function snapshotHistory(int $recordId): Collection
    {
        return DB::table('daily_bonus_snapshots')->where('daily_bonus_record_id', $recordId)->orderByDesc('version')->get();
    }

    /** A fingerprint of a calculation, so a user can only confirm exactly the figures they were shown. */
    public static function fingerprint(DailyResult $r): string
    {
        return hash('sha256', self::describeResult($r));
    }

    /** @param list<DaySummary> $day */
    public static function dayFingerprint(array $day): string
    {
        return hash('sha256', implode("\n", array_map(fn (DaySummary $s) => $s->recordId.':'.($s->result ? self::fingerprint($s->result) : $s->status), array_filter($day, fn ($s) => $s->recordId !== null))));
    }

    // ------------------------------------------------------------ attendance

    /** Records Present or Absent (creating the day record if needed). Returns the record id. */
    public function setAttendance(int $employeeId, string $date, string $attendance): int
    {
        if (! in_array($attendance, ['Present', 'Absent'], true)) {
            throw new BusinessRuleException("Choose Present or Absent. To clear attendance use 'Clear attendance'.");
        }

        return DataVersion::save(function () use ($employeeId, $date, $attendance) {
            // Locking the employee makes two people marking the same person wait for each other.
            $employee = DB::table('employees')->where('id', $employeeId)->lockForUpdate()->first()
                ?? throw new BusinessRuleException('The employee no longer exists.');
            $rec = DB::table('daily_bonus_records')->where('employee_id', $employeeId)->where('work_date', $date)->lockForUpdate()->first();
            if ($rec === null) {
                if (! $employee->is_active) {
                    throw new BusinessRuleException('This employee is inactive. Reactivate the employee before entering new daily records.');
                }

                return DB::table('daily_bonus_records')->insertGetId(['employee_id' => $employeeId, 'work_date' => $date,
                    'attendance' => $attendance, 'status' => 'Draft', 'created_at' => Dates::now(), 'updated_at' => Dates::now()]);
            }
            if ($rec->status === 'Finalized') {
                throw new BusinessRuleException(self::LOCKED);
            }
            if ($attendance === 'Absent') {
                $rows = DB::table('daily_work_entries')->where('daily_bonus_record_id', $rec->id)->count();
                if ($rows > 0) {
                    throw new BusinessRuleException("This employee has $rows work row(s) for this date. Remove them before marking the employee Absent.");
                }
            }
            DB::table('daily_bonus_records')->where('id', $rec->id)->update(['attendance' => $attendance, 'updated_at' => Dates::now()]);

            return (int) $rec->id;
        });
    }

    /** Explicitly marks every active employee without an entry as Present. Returns how many were marked. */
    public function markUnrecordedPresent(string $date): int
    {
        return DataVersion::save(function () use ($date) {
            $ids = DB::table('employees as e')->where('e.is_active', 1)->whereNotExists(fn ($q) => $q->selectRaw('1')->from('daily_bonus_records as r')
                ->whereColumn('r.employee_id', 'e.id')->where('r.work_date', $date))->lockForUpdate()->pluck('e.id');
            $now = Dates::now();
            DB::table('daily_bonus_records')->insert($ids->map(fn ($id) => ['employee_id' => $id, 'work_date' => $date, 'attendance' => 'Present',
                'status' => 'Draft', 'created_at' => $now, 'updated_at' => $now])->all());

            return $ids->count();
        });
    }

    /** Returns a draft day with no work rows to "Not recorded". */
    public function clearAttendance(int $recordId): void
    {
        DataVersion::save(function () use ($recordId) {
            $rec = $this->lockRecord($recordId);
            if ($rec === null) {
                return;
            }
            if ($rec->status === 'Finalized' || $rec->correction_count > 0) {
                throw new BusinessRuleException('Attendance cannot be cleared for a day that has been finalized.');
            }
            if (DB::table('daily_work_entries')->where('daily_bonus_record_id', $recordId)->exists()) {
                throw new BusinessRuleException('Remove the work rows before clearing attendance.');
            }
            DB::table('daily_bonus_records')->where('id', $recordId)->delete();
        });
    }

    // ------------------------------------------------------------ work rows

    public function addEntry(int $recordId, int $ltId, int $pieces, bool $puffy): int
    {
        return DataVersion::save(function () use ($recordId, $ltId, $pieces, $puffy) {
            $rec = $this->requireEditable($recordId);
            if ($rec->attendance !== 'Present') {
                throw new BusinessRuleException('Work rows can only be added for an employee marked Present.');
            }
            $lt = $this->lts->lock([$ltId])[$ltId] ?? null;
            LtProduction::validateQuantity($lt->lt_number ?? (string) $ltId, $lt !== null, $lt->active ?? false,
                $lt->total_pieces ?? 0, $lt->completed ?? 0, $pieces)->throwIfInvalid();

            return DB::table('daily_work_entries')->insertGetId(['daily_bonus_record_id' => $recordId, 'lt_job_id' => $ltId, 'pieces' => $pieces,
                'puffy_used' => $puffy, 'created_at' => Dates::now(), 'updated_at' => Dates::now()]);
        });
    }

    public function updateEntry(int $entryId, int $ltId, int $pieces, bool $puffy): void
    {
        DataVersion::save(function () use ($entryId, $ltId, $pieces, $puffy) {
            $entry = $this->lockEntryForEdit($entryId) ?? throw new BusinessRuleException('The work row no longer exists.');
            $oldLtId = (int) $entry->lt_job_id;
            $oldPieces = (int) $entry->pieces;
            $lt = $this->lts->lock([$oldLtId, $ltId])[$ltId] ?? null;
            $others = $lt === null ? 0 : $lt->completed - ($oldLtId === $ltId ? $oldPieces : 0);
            // A row on an LT that was closed later may be reduced or have Puffy changed, but not increased.
            $usable = $lt !== null && ($lt->active || ($oldLtId === $ltId && $pieces <= $oldPieces));
            LtProduction::validateQuantity($lt->lt_number ?? (string) $ltId, $lt !== null, $usable, $lt->total_pieces ?? 0, $others, $pieces)->throwIfInvalid();
            DB::table('daily_work_entries')->where('id', $entryId)->update(['lt_job_id' => $ltId, 'pieces' => $pieces, 'puffy_used' => $puffy, 'updated_at' => Dates::now()]);
        });
    }

    public function deleteEntry(int $entryId): void
    {
        DataVersion::save(function () use ($entryId) {
            if ($this->lockEntryForEdit($entryId) !== null) {
                DB::table('daily_work_entries')->where('id', $entryId)->delete();
            }
        });
    }

    // ------------------------------------------------------------ finalize / reopen

    /**
     * Finalizes one employee-day, saving immutable snapshots of every input and rule used.
     *
     * A day reopened for correction is recalculated, so it is only finalized again when $confirmRecalculation is true
     * (the user has accepted the previous-versus-new comparison, rule D14). $expected is the fingerprint of the figures
     * the user saw; if anything changed since, finalization is refused.
     */
    public function finalize(int $recordId, bool $confirmRecalculation = false, ?string $expected = null, ?RuleSet $ruleSet = null): void
    {
        DataVersion::save(function () use ($recordId, $confirmRecalculation, $expected, $ruleSet) {
            $rec = $this->lockRecord($recordId) ?? throw new BusinessRuleException(self::GONE);
            if ($rec->status === 'Finalized') {
                throw new BusinessRuleException('This day is already finalized.');
            }
            $previous = $this->snapshot($recordId, superseded: true);
            if ($previous !== null && ! $confirmRecalculation) {
                throw new BusinessRuleException("This day was reopened for correction. Finalize it on its own with 'Finalize selected' ".
                    'to review and confirm the recalculated values against the previous finalized values.');
            }
            $r = $this->calculate($rec, $ruleSet ?? $this->rules->ruleSet());
            if (! $r->canFinalize()) {
                throw new BusinessRuleException($r->errors);
            }
            if ($expected !== null && ! hash_equals(self::fingerprint($r), $expected)) {
                throw new BusinessRuleException(self::CHANGED);
            }

            $version = (int) DB::table('daily_bonus_snapshots')->where('daily_bonus_record_id', $recordId)->max('version') + 1;
            $now = Dates::now();
            $common = ['employee_id' => $rec->employee_id, 'employee_name' => $rec->employee_name, 'work_date' => $rec->work_date,
                'formula_version' => DailyCalculator::FORMULA_VERSION, 'finalized_at' => $now];
            $snapshotId = DB::table('daily_bonus_snapshots')->insertGetId($common + [
                'daily_bonus_record_id' => $recordId, 'version' => $version, 'attendance' => $rec->attendance,
                'total_pieces' => $r->totalPieces, 'total_points_x100' => $r->totalPointsX100,
                'bonus_rule_id' => $r->slab?->id, 'bonus_min_points_x100' => $r->slab?->minX100, 'bonus_max_points_x100' => $r->slab?->maxX100,
                'bonus_paisa' => $r->bonusPaisa, 'is_correction' => $version > 1]);
            DB::table('finalized_work_snapshots')->insert(array_map(fn (WorkRow $w) => $common + [
                'daily_bonus_snapshot_id' => $snapshotId, 'work_entry_id' => $w->entryId, 'lt_job_id' => $w->ltId, 'lt_number' => $w->ltNumber,
                'stitches_per_piece' => $w->stitchesPerPiece, 'pieces' => $w->pieces, 'rate_rule_id' => $w->rule->id,
                'rate_min_stitches' => $w->rule->minStitches, 'rate_max_stitches' => $w->rule->maxStitches, 'stitch_rate_x100' => $w->stitchRateX100,
                'puffy_used' => $w->puffyUsed, 'puffy_points_x100' => $w->puffyX100, 'final_rate_x100' => $w->finalRateX100,
                'row_points_x100' => $w->rowPointsX100], $r->rows));
            DB::table('daily_bonus_records')->where('id', $recordId)->update(['status' => 'Finalized', 'updated_at' => $now]);

            $who = "{$rec->employee_name} {$rec->work_date}";
            if ($previous === null) {
                Audit::log('Finalize', 'DailyBonusRecord', $recordId, "$who v$version: ".self::describeResult($r));
            } else {
                Audit::log('Refinalize', 'DailyBonusRecord', $recordId, "$who — recalculation confirmed by user. PREVIOUS v{$previous->version} (finalized {$previous->finalizedAt}): ".
                    self::describeSnapshot($previous)."  ||  NEW v$version: ".self::describeResult($r));
            }
        });
    }

    /**
     * For a reopened day: the previous finalized snapshot and the recalculation that would replace it.
     * Null when the day has never been finalized before.
     *
     * @return ?array{previous: DaySnapshot, recalculated: DailyResult}
     */
    public function previewCorrection(int $recordId): ?array
    {
        $previous = $this->snapshot($recordId, superseded: true);

        return $previous === null ? null : ['previous' => $previous, 'recalculated' => $this->calculateDraft($recordId)];
    }

    /**
     * Finalizes every draft day on a date, each in its own transaction. Reopened days need individual confirmation.
     *
     * $expected is the fingerprint of the whole day the user saw; each day is then finalized only with exactly those figures.
     *
     * @return list<string> one message per day that could not be finalized; empty = everything is finalized
     */
    public function finalizeDate(string $date, ?string $expected = null): array
    {
        $problems = [];
        $ruleSet = $this->rules->ruleSet();
        $day = $this->day($date);
        if ($expected !== null && ! hash_equals(self::dayFingerprint($day), $expected)) {
            throw new BusinessRuleException(self::CHANGED);
        }
        foreach ($day as $s) {
            if ($s->isFinalized) {
                continue;
            }
            if ($s->recordId === null) {
                $problems[] = $s->employeeName.': attendance not recorded.';

                continue;
            }
            try {
                $this->finalize($s->recordId, expected: self::fingerprint($s->result), ruleSet: $ruleSet);
            } catch (BusinessRuleException $e) {
                foreach ($e->messages as $m) {
                    $problems[] = $s->employeeName.': '.$m;
                }
            }
        }

        return $problems;
    }

    /** Reopens a finalized day for correction. A reason is required; the old snapshot is kept as superseded. */
    public function reopen(int $recordId, ?string $reason): void
    {
        $reason = trim((string) $reason);
        if ($reason === '') {
            throw new BusinessRuleException('Enter a reason for reopening this finalized day.');
        }
        DataVersion::save(function () use ($recordId, $reason) {
            $rec = $this->lockRecord($recordId) ?? throw new BusinessRuleException(self::GONE);
            if ($rec->status !== 'Finalized') {
                throw new BusinessRuleException('This day is not finalized.');
            }
            $snap = $this->currentSnapshot($recordId);
            Audit::log('Reopen', 'DailyBonusRecord', $recordId, "{$rec->employee_name} {$rec->work_date}: was ".Num::points($snap->totalPointsX100).' pts, '.
                Num::rupees($snap->bonusPaisa)." (snapshot v{$snap->version})", $reason);
            $now = Dates::now();
            DB::table('daily_bonus_snapshots')->where('daily_bonus_record_id', $recordId)->where('superseded', 0)->update(['superseded' => 1, 'superseded_at' => $now]);
            DB::table('daily_bonus_records')->where('id', $recordId)
                ->update(['status' => 'Draft', 'correction_count' => $rec->correction_count + 1, 'updated_at' => $now]);
        });
    }

    /** One-line description of a finalized snapshot, including each row's rate and Puffy value. */
    public static function describeSnapshot(DaySnapshot $s): string
    {
        return self::describe($s->attendance, $s->totalPointsX100, Num::rupees($s->bonusPaisa).self::slabText($s->bonusMinX100, $s->bonusMaxX100),
            array_map(fn ($w) => self::describeRow($w->lt_number, (int) $w->pieces, (int) $w->stitch_rate_x100, (int) $w->puffy_points_x100, (bool) $w->puffy_used,
                Num::points((int) $w->row_points_x100)), $s->rows));
    }

    /** One-line description of a calculation, including each row's rate and Puffy value. */
    public static function describeResult(DailyResult $r): string
    {
        return self::describe($r->attendance ?? 'Not recorded', $r->totalPointsX100,
            ($r->canFinalize() ? Num::rupees($r->bonusPaisa) : 'bonus not calculable').self::slabText($r->slab?->minX100, $r->slab?->maxX100),
            array_map(fn (WorkRow $w) => self::describeRow($w->ltNumber, $w->pieces, $w->stitchRateX100, $w->puffyX100, $w->puffyUsed,
                $w->isValid() ? Num::points($w->rowPointsX100) : 'ERROR'), $r->rows));
    }

    public static function slabText(?int $minX100, ?int $maxX100): string
    {
        return $minX100 === null ? '' : ' (slab '.Num::points($minX100).($maxX100 === null ? ' and above' : ' to under '.Num::points($maxX100)).')';
    }

    // ------------------------------------------------------------ internals

    private static function describe(string $attendance, int $pointsX100, string $bonus, array $rows): string
    {
        return "$attendance, ".Num::points($pointsX100)." pts, $bonus".($rows === [] ? '' : '; rows: '.implode('; ', $rows));
    }

    private static function describeRow(string $lt, int $pieces, int $rate, int $puffy, bool $used, string $points): string
    {
        return "LT $lt $pieces pcs × (".Num::points($rate).' + Puffy '.Num::points($puffy).($used ? '' : ' [not used]').") = $points";
    }

    /**
     * Work rows ready for calculation, grouped by day record, in one query.
     *
     * @param  list<int>  $recordIds
     * @return array<int, list<WorkRow>>
     */
    private function entries(array $recordIds): array
    {
        if ($recordIds === []) {
            return [];
        }
        $grouped = [];
        foreach (DB::table('daily_work_entries as w')->join('lt_jobs as l', 'l.id', '=', 'w.lt_job_id')->whereIn('w.daily_bonus_record_id', $recordIds)
            ->orderBy('w.id')->get(['w.*', 'l.lt_number', 'l.description', 'l.stitches_per_piece']) as $w) {
            $grouped[$w->daily_bonus_record_id][] = new WorkRow((int) $w->id, (int) $w->lt_job_id, $w->lt_number, (int) $w->stitches_per_piece,
                (int) $w->pieces, (bool) $w->puffy_used, $w->description ?? '');
        }

        return $grouped;
    }

    private function calculate(object $rec, RuleSet $rules): DailyResult
    {
        return DailyCalculator::calculate($rec->work_date, $rec->attendance, $this->entries([$rec->id])[$rec->id] ?? [], $rules->rates, $rules->puffyX100, $rules->slabs);
    }

    private function snapshot(int $recordId, bool $superseded): ?DaySnapshot
    {
        $s = DB::table('daily_bonus_snapshots')->where('daily_bonus_record_id', $recordId)->where('superseded', $superseded)->orderByDesc('version')->first();

        return $s === null ? null : DaySnapshot::fromRow($s, DB::table('finalized_work_snapshots')->where('daily_bonus_snapshot_id', $s->id)->orderBy('id')->get()->all());
    }

    private function lockRecord(int $recordId): ?object
    {
        return DB::table('daily_bonus_records as r')->join('employees as e', 'e.id', '=', 'r.employee_id')
            ->where('r.id', $recordId)->lockForUpdate()->first(['r.*', 'e.name as employee_name']);
    }

    private function requireEditable(int $recordId): object
    {
        $rec = $this->lockRecord($recordId) ?? throw new BusinessRuleException(self::GONE);
        if ($rec->status === 'Finalized') {
            throw new BusinessRuleException(self::LOCKED);
        }

        return $rec;
    }

    /** Locks the entry's day first (the same order as every other action), then the entry itself. */
    private function lockEntryForEdit(int $entryId): ?object
    {
        $recordId = DB::table('daily_work_entries')->where('id', $entryId)->lockForUpdate()->value('daily_bonus_record_id');
        if ($recordId === null) {
            return null;
        }
        $this->requireEditable((int) $recordId);

        return DB::table('daily_work_entries')->where('id', $entryId)->lockForUpdate()->first();
    }
}
