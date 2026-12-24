<?php

namespace App\Services;

use App\Core\BonusSlab;
use App\Core\BusinessRuleException;
use App\Core\Dates;
use App\Core\Num;
use App\Core\RuleValidator;
use App\Core\StitchRate;
use App\Support\DataVersion;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Stitch-rate ranges, bonus slabs and the Puffy Points setting. Rules are never deleted: deactivate or end-date them. */
final class RulesService
{
    public function ruleSet(): RuleSet
    {
        return new RuleSet($this->stitchRates(), $this->bonusSlabs(), $this->currentPuffy());
    }

    // ------------------------------------------------------------ stitch rates

    /** @return list<StitchRate> */
    public function stitchRates(bool $lock = false): array
    {
        return DB::table('stitch_rate_rules')->orderByDesc('effective_from')->orderBy('min_stitches')->when($lock, fn ($q) => $q->lockForUpdate())
            ->get()->map(StitchRate::fromRow(...))->all();
    }

    /**
     * Validates and saves (a null id inserts).
     *
     * @return list<string> warnings about gaps in today's coverage
     */
    public function saveStitchRate(StitchRate $rule): array
    {
        return DataVersion::save(function () use ($rule) {
            $existing = $this->stitchRates(lock: true);   // two people cannot save overlapping ranges at the same moment
            RuleValidator::stitchRate($rule, $existing)->throwIfInvalid();
            $values = ['name' => trim($rule->name), 'min_stitches' => $rule->minStitches, 'max_stitches' => $rule->maxStitches,
                'points_per_piece_x100' => $rule->pointsX100, 'effective_from' => $rule->effectiveFrom, 'effective_to' => $rule->effectiveTo,
                'is_active' => $rule->isActive, 'updated_at' => Dates::now()];
            $old = self::pick($existing, $rule->id, 'The stitch rate range no longer exists.');
            if ($rule->id === null) {
                $rule->id = DB::table('stitch_rate_rules')->insertGetId($values + ['created_at' => Dates::now()]);
            } else {
                DB::table('stitch_rate_rules')->where('id', $rule->id)->update($values);
            }
            $this->history('rate_rule_change_history', $rule->id, $old ? self::describeRate($old) : null, self::describeRate($rule));

            return RuleValidator::stitchGaps($this->stitchRates(), Dates::today());
        });
    }

    // ------------------------------------------------------------ bonus slabs

    /** @return list<BonusSlab> */
    public function bonusSlabs(bool $lock = false): array
    {
        return DB::table('bonus_rules')->orderByDesc('effective_from')->orderBy('min_points_x100')->when($lock, fn ($q) => $q->lockForUpdate())
            ->get()->map(BonusSlab::fromRow(...))->all();
    }

    /** @return list<string> warnings about gaps in today's coverage */
    public function saveBonusSlab(BonusSlab $slab): array
    {
        return DataVersion::save(function () use ($slab) {
            $existing = $this->bonusSlabs(lock: true);
            RuleValidator::bonusSlab($slab, $existing)->throwIfInvalid();
            $values = ['min_points_x100' => $slab->minX100, 'max_points_x100' => $slab->maxX100, 'bonus_paisa' => $slab->bonusPaisa,
                'effective_from' => $slab->effectiveFrom, 'effective_to' => $slab->effectiveTo, 'is_active' => $slab->isActive,
                'notes' => $slab->notes ?: null, 'updated_at' => Dates::now()];
            $old = self::pick($existing, $slab->id, 'The bonus slab no longer exists.');
            if ($slab->id === null) {
                $slab->id = DB::table('bonus_rules')->insertGetId($values + ['created_at' => Dates::now()]);
            } else {
                DB::table('bonus_rules')->where('id', $slab->id)->update($values);
            }
            $this->history('bonus_rule_change_history', $slab->id, $old ? self::describeSlab($old) : null, self::describeSlab($slab));

            return RuleValidator::slabGaps($this->bonusSlabs(), Dates::today());
        });
    }

    // ------------------------------------------------------------ Puffy Points (rules D11, D12)

    /** The current value in hundredths, or null when it has never been configured. */
    public function currentPuffy(): ?int
    {
        $v = DB::table('puffy_points_history')->orderByDesc('id')->value('puffy_points_x100');

        return $v === null ? null : (int) $v;
    }

    public function setPuffy(int $x100, ?string $notes = null): void
    {
        RuleValidator::puffyPoints($x100)->throwIfInvalid();
        DataVersion::save(function () use ($x100, $notes) {
            $old = $this->currentPuffy();
            DB::table('puffy_points_history')->insert(['puffy_points_x100' => $x100, 'changed_at' => Dates::now(), 'notes' => $notes ?: null,
                'user_name' => Audit::userName()]);
            Audit::log('Set Puffy points', 'Setting', null, ($old === null ? 'not set' : Num::points($old)).' -> '.Num::points($x100), $notes ?: null);
        });
    }

    public function puffyHistory(int $limit = 100): Collection
    {
        return DB::table('puffy_points_history')->orderByDesc('id')->limit($limit)->get();
    }

    // ------------------------------------------------------------ settings

    /** @return array<string, ?string> */
    public function settings(): array
    {
        return DB::table('app_settings')->pluck('value', 'key')->all();
    }

    // ------------------------------------------------------------ helpers

    private function history(string $table, int $ruleId, ?string $old, string $new): void
    {
        DB::table($table)->insert(['rule_id' => $ruleId, 'action' => $old === null ? 'Created' : 'Changed', 'old_values' => $old,
            'new_values' => $new, 'changed_at' => Dates::now(), 'user_name' => Audit::userName()]);
    }

    private static function pick(array $existing, ?int $id, string $missing): ?object
    {
        if ($id === null) {
            return null;
        }
        foreach ($existing as $rule) {
            if ($rule->id === $id) {
                return $rule;
            }
        }
        throw new BusinessRuleException($missing);
    }

    /** Same text format as the desktop application's change history. */
    private static function describeRate(StitchRate $r): string
    {
        return 'name='.trim($r->name)."; stitches={$r->minStitches}-".($r->maxStitches ?? 'up')."; ppp_x100={$r->pointsX100}; from={$r->effectiveFrom}; to=".
            ($r->effectiveTo ?? 'open').'; active='.(int) $r->isActive;
    }

    private static function describeSlab(BonusSlab $s): string
    {
        return "points_x100={$s->minX100}-<".($s->maxX100 ?? 'up')."; bonus_paisa={$s->bonusPaisa}; from={$s->effectiveFrom}; to=".
            ($s->effectiveTo ?? 'open').'; active='.(int) $s->isActive;
    }
}
