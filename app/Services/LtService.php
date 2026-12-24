<?php

namespace App\Services;

use App\Core\BusinessRuleException;
use App\Core\Dates;
use App\Core\LtProduction;
use App\Support\DataVersion;
use App\Support\Like;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** LT jobs, with completed and remaining pieces always computed from the accepted work entries. */
final class LtService
{
    public function list(bool $includeClosed = false, ?string $search = null, int $perPage = 50): LengthAwarePaginator
    {
        $page = $this->query()
            ->when(! $includeClosed, fn ($q) => $q->where('l.status', 'Active'))
            ->when(trim((string) $search) !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('l.lt_number', 'like', Like::contains($search))->orWhere('l.description', 'like', Like::contains($search))))
            ->orderBy('l.lt_number')->paginate($perPage)->withQueryString();

        return $page->through(self::withFigures(...));
    }

    public function all(bool $includeClosed): Collection
    {
        return $this->query()->when(! $includeClosed, fn ($q) => $q->where('l.status', 'Active'))
            ->orderBy('l.lt_number')->get()->map(self::withFigures(...));
    }

    public function find(int $id): ?object
    {
        $lt = $this->query()->where('l.id', $id)->first();

        return $lt ? self::withFigures($lt) : null;
    }

    public function findByNumber(string $number): ?object
    {
        $lt = $this->query()->where('l.lt_number', trim($number))->first();

        return $lt ? self::withFigures($lt) : null;
    }

    /**
     * Locks LT rows (in id order, so two users can never deadlock) and returns them with up-to-date completed pieces.
     * Must run inside a transaction.
     *
     * @param  list<int>  $ids
     * @return array<int, object>
     */
    public function lock(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);
        $rows = DB::table('lt_jobs')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $completed = DB::table('daily_work_entries')->whereIn('lt_job_id', $ids)->groupBy('lt_job_id')->sharedLock()
            ->selectRaw('lt_job_id, SUM(pieces) AS pieces')->pluck('pieces', 'lt_job_id');

        return $rows->map(function ($lt) use ($completed) {
            $lt->completed = (int) ($completed[$lt->id] ?? 0);

            return self::withFigures($lt);
        })->all();
    }

    public function save(?int $id, string $number, ?string $description, int $totalPieces, int $stitches, bool $active, ?string $notes): int
    {
        $number = trim($number);
        $errors = [];
        if ($number === '') {
            $errors[] = 'Enter the LT number.';
        }
        if ($totalPieces <= 0) {
            $errors[] = 'Total assigned pieces must be a whole number greater than zero.';
        }
        if ($stitches <= 0) {
            $errors[] = 'Stitches per piece must be a whole number greater than zero.';
        }
        if ($errors !== []) {
            throw new BusinessRuleException($errors);
        }
        $values = ['lt_number' => $number, 'description' => trim((string) $description) ?: null, 'total_pieces' => $totalPieces,
            'stitches_per_piece' => $stitches, 'status' => $active ? 'Active' : 'Closed', 'notes' => $notes ?: null, 'updated_at' => Dates::now()];

        return DataVersion::save(function () use ($id, $number, $totalPieces, $stitches, $active, $values) {
            $old = null;
            if ($id !== null) {
                $old = $this->lock([$id])[$id] ?? throw new BusinessRuleException('The LT no longer exists.');
            }
            if (DB::table('lt_jobs')->where('lt_number', $number)->when($id, fn ($q) => $q->where('id', '<>', $id))->lockForUpdate()->exists()) {
                throw new BusinessRuleException("LT number '$number' already exists.");
            }
            if ($old === null) {
                $id = DB::table('lt_jobs')->insertGetId($values + ['created_at' => Dates::now()]);
                Audit::log('Create', 'LtJob', $id, "LT $number: $totalPieces pcs, $stitches stitches/pc");

                return $id;
            }
            if ($totalPieces < $old->completed) {
                throw new BusinessRuleException("Total pieces cannot be less than the {$old->completed} pieces already completed for LT {$old->lt_number}.");
            }
            // Rule D13: changing stitches would silently change the rate of existing draft rows.
            if ($stitches !== (int) $old->stitches_per_piece && $old->completed > 0) {
                throw new BusinessRuleException('Stitches per piece cannot be changed after work has been entered for this LT.');
            }
            DB::table('lt_jobs')->where('id', $id)->update($values);
            $action = $old->active === $active ? 'Update' : ($active ? 'Reopen LT' : 'Close LT');
            Audit::log($action, 'LtJob', $id, "LT $number: $totalPieces pcs");

            return $id;
        });
    }

    /** Who worked on one LT: employee, date, pieces. */
    public function workByLt(int $ltId): Collection
    {
        return DB::table('daily_work_entries as w')->join('daily_bonus_records as d', 'd.id', '=', 'w.daily_bonus_record_id')
            ->join('employees as e', 'e.id', '=', 'd.employee_id')->where('w.lt_job_id', $ltId)
            ->groupBy('e.id', 'e.name', 'd.work_date', 'd.status')->orderBy('d.work_date')->orderBy('e.name')
            ->selectRaw("e.id AS employee_id, e.name, d.work_date, d.status, SUM(w.pieces) AS pieces, MAX(w.puffy_used) AS puffy")->get();
    }

    /** All LTs one employee worked on, with total pieces per LT. */
    public function ltsByEmployee(int $employeeId): Collection
    {
        return DB::table('daily_work_entries as w')->join('daily_bonus_records as d', 'd.id', '=', 'w.daily_bonus_record_id')
            ->join('lt_jobs as l', 'l.id', '=', 'w.lt_job_id')->where('d.employee_id', $employeeId)
            ->groupBy('l.id', 'l.lt_number', 'l.description')->orderBy('l.lt_number')
            ->selectRaw('l.id, l.lt_number, l.description, SUM(w.pieces) AS pieces, MIN(d.work_date) AS first_date, MAX(d.work_date) AS last_date')->get();
    }

    private function query(): Builder
    {
        return DB::table('lt_jobs as l')->select('l.*')
            ->selectRaw('COALESCE((SELECT SUM(w.pieces) FROM daily_work_entries w WHERE w.lt_job_id = l.id), 0) AS completed');
    }

    private static function withFigures(object $lt): object
    {
        $lt->id = (int) $lt->id;
        $lt->total_pieces = (int) $lt->total_pieces;
        $lt->stitches_per_piece = (int) $lt->stitches_per_piece;
        $lt->completed = (int) $lt->completed;
        $lt->remaining = LtProduction::remaining($lt->total_pieces, $lt->completed);
        $lt->progress_x100 = LtProduction::progressX100($lt->total_pieces, $lt->completed);
        $lt->active = $lt->status === 'Active';

        return $lt;
    }
}
