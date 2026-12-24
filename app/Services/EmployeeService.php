<?php

namespace App\Services;

use App\Core\BusinessRuleException;
use App\Core\Dates;
use App\Support\DataVersion;
use App\Support\Like;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Employees: add, edit, search, deactivate. Employees are never physically deleted. */
final class EmployeeService
{
    public function list(bool $includeInactive = false, ?string $search = null, int $perPage = 50): LengthAwarePaginator
    {
        return DB::table('employees')
            ->when(! $includeInactive, fn ($q) => $q->where('is_active', 1))
            ->when(trim((string) $search) !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', Like::contains($search))->orWhere('code', 'like', Like::contains($search))))
            ->orderBy('name')->orderBy('id')->paginate($perPage)->withQueryString();
    }

    /** Id, name and code of every employee, for drop-down lists. */
    public function options(): Collection
    {
        return DB::table('employees')->orderBy('name')->orderBy('id')->get(['id', 'name', 'code', 'is_active']);
    }

    public function find(int $id): ?object
    {
        return DB::table('employees')->find($id);
    }

    /** Existing employees whose names look like $name, for a duplicate warning. */
    public function similar(string $name, int $excludeId = 0): Collection
    {
        $n = self::normalize($name);
        if ($n === '') {
            return collect();
        }

        return $this->options()->filter(function ($e) use ($n, $excludeId) {
            $other = self::normalize($e->name);

            return (int) $e->id !== $excludeId
                && ($other === $n || (mb_strlen($n) >= 4 && $other !== '' && (str_contains($other, $n) || str_contains($n, $other))));
        })->values();
    }

    public function save(?int $id, string $name, ?string $code, bool $active, ?string $notes): int
    {
        $name = trim($name);
        if ($name === '') {
            throw new BusinessRuleException("Enter the employee's name.");
        }
        $code = trim((string) $code);
        $values = ['name' => $name, 'code' => $code === '' ? null : $code, 'is_active' => $active, 'notes' => $notes ?: null, 'updated_at' => Dates::now()];
        try {
            return DataVersion::save(function () use ($id, $name, $active, $values) {
                if ($id === null) {
                    $id = DB::table('employees')->insertGetId($values + ['created_at' => Dates::now()]);
                    Audit::log('Create', 'Employee', $id, $name);

                    return $id;
                }
                if (! DB::table('employees')->where('id', $id)->lockForUpdate()->exists()) {
                    throw new BusinessRuleException('The employee no longer exists.');
                }
                DB::table('employees')->where('id', $id)->update($values);
                Audit::log($active ? 'Update' : 'Update (inactive)', 'Employee', $id, $name);

                return $id;
            });
        } catch (UniqueConstraintViolationException) {
            throw new BusinessRuleException("Employee code '$code' is already used by another employee.");
        }
    }

    private static function normalize(string $s): string
    {
        return trim(preg_replace('/\s+/u', ' ', mb_strtolower($s)) ?? '');
    }
}
