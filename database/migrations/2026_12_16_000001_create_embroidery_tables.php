<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Embroidery Bonus tables: the same tables and columns as the desktop application's SQLite schema (v1),
 * so a backup file can move between the two (see App\Services\BackupService).
 *
 *   Points  whole-number hundredths, columns ending in _x100   (200.50 pts  -> 20050)
 *   Money   whole-number paisa,      columns ending in _paisa  (Rs. 200.50  -> 20050)
 *   Stitch ranges are inclusive at both ends; bonus slabs are min inclusive / max EXCLUSIVE.
 *
 * Extra columns that exist only here: user_name / user_id (who did it) and current_flag (generated).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_settings', function (Blueprint $t) {
            $t->string('key', 100)->primary();
            $t->text('value')->nullable();
        });

        // ---------------------------------------------------------------- master data
        Schema::create('employees', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('code', 100)->nullable()->unique();
            $t->boolean('is_active')->default(true);
            $t->text('notes')->nullable();
            $this->stamps($t);
            $t->index(['is_active', 'name']);
            $t->index('name');
        });

        Schema::create('lt_jobs', function (Blueprint $t) {
            $t->id();
            $t->string('lt_number', 100)->unique();
            $t->string('description')->nullable();
            $t->unsignedInteger('total_pieces');
            $t->unsignedInteger('stitches_per_piece');
            $t->enum('status', ['Active', 'Closed'])->default('Active');
            $t->text('notes')->nullable();
            $this->stamps($t);
            $t->index(['status', 'lt_number']);
        });
        $this->check('lt_jobs', 'positive', 'total_pieces > 0 AND stitches_per_piece > 0');

        // ---------------------------------------------------------------- configurable rules
        Schema::create('stitch_rate_rules', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->integer('min_stitches');
            $t->integer('max_stitches')->nullable();               // inclusive
            $t->bigInteger('points_per_piece_x100');
            $t->date('effective_from');
            $t->date('effective_to')->nullable();
            $t->boolean('is_active')->default(true);
            $this->stamps($t);
        });
        $this->check('stitch_rate_rules', 'values', 'min_stitches >= 0 AND (max_stitches IS NULL OR max_stitches >= min_stitches) AND points_per_piece_x100 >= 0');
        $this->check('stitch_rate_rules', 'dates', 'effective_to IS NULL OR effective_to >= effective_from');

        Schema::create('bonus_rules', function (Blueprint $t) {
            $t->id();
            $t->bigInteger('min_points_x100');
            $t->bigInteger('max_points_x100')->nullable();         // EXCLUSIVE
            $t->bigInteger('bonus_paisa');
            $t->date('effective_from');
            $t->date('effective_to')->nullable();
            $t->boolean('is_active')->default(true);
            $t->text('notes')->nullable();
            $this->stamps($t);
        });
        $this->check('bonus_rules', 'values', 'min_points_x100 >= 0 AND (max_points_x100 IS NULL OR max_points_x100 > min_points_x100) AND bonus_paisa >= 0');
        $this->check('bonus_rules', 'dates', 'effective_to IS NULL OR effective_to >= effective_from');

        foreach (['rate_rule_change_history', 'bonus_rule_change_history'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('rule_id');
                $t->enum('action', ['Created', 'Changed']);
                $t->text('old_values')->nullable();
                $t->text('new_values');
                $t->dateTime('changed_at')->index();
                $t->string('user_name')->nullable();
            });
        }

        // Append-only: the current Puffy Points value is the latest row; no row = not configured (D11, D12).
        Schema::create('puffy_points_history', function (Blueprint $t) {
            $t->id();
            $t->bigInteger('puffy_points_x100');
            $t->dateTime('changed_at');
            $t->text('notes')->nullable();
            $t->string('user_name')->nullable();
        });
        $this->check('puffy_points_history', 'value', 'puffy_points_x100 >= 0');

        // ---------------------------------------------------------------- daily records
        // One row per employee per date. "Not recorded" = no row; it is never stored as Absent (D7).
        Schema::create('daily_bonus_records', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $t->date('work_date');
            $t->enum('attendance', ['Present', 'Absent']);
            $t->enum('status', ['Draft', 'Finalized'])->default('Draft');
            $t->unsignedInteger('correction_count')->default(0);
            $this->stamps($t);
            $t->unique(['employee_id', 'work_date']);
            $t->index(['work_date', 'employee_id']);
        });

        Schema::create('daily_work_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('daily_bonus_record_id')->constrained('daily_bonus_records')->restrictOnDelete();
            $t->foreignId('lt_job_id')->constrained('lt_jobs')->restrictOnDelete();
            $t->unsignedInteger('pieces');
            $t->boolean('puffy_used')->default(false);
            $this->stamps($t);
            $t->index(['lt_job_id', 'pieces']);                    // covers "completed pieces per LT"
        });
        $this->check('daily_work_entries', 'pieces', 'pieces > 0');

        // ---------------------------------------------------------------- immutable finalization snapshots
        Schema::create('daily_bonus_snapshots', function (Blueprint $t) {
            $t->id();
            $t->foreignId('daily_bonus_record_id')->constrained('daily_bonus_records')->restrictOnDelete();
            $t->unsignedInteger('version');                        // 1 = first finalization, 2+ = corrections
            $t->unsignedBigInteger('employee_id');
            $t->string('employee_name');                           // name at time of finalization
            $t->date('work_date');
            $t->enum('attendance', ['Present', 'Absent']);
            $t->unsignedBigInteger('total_pieces');
            $t->bigInteger('total_points_x100');
            $t->unsignedBigInteger('bonus_rule_id')->nullable();   // null only when Absent (D5)
            $t->bigInteger('bonus_min_points_x100')->nullable();
            $t->bigInteger('bonus_max_points_x100')->nullable();
            $t->bigInteger('bonus_paisa');
            $t->string('formula_version', 50);
            $t->dateTime('finalized_at');
            $t->boolean('is_correction')->default(false);
            $t->boolean('superseded')->default(false);
            $t->dateTime('superseded_at')->nullable();
            // 1 for the current version, NULL for superseded ones: lets a unique index allow one current row per day.
            $t->unsignedTinyInteger('current_flag')->nullable()->virtualAs('IF(superseded = 0, 1, NULL)');
            $t->unique(['daily_bonus_record_id', 'version']);
            $t->unique(['daily_bonus_record_id', 'current_flag'], 'one_current_snapshot_per_day');
            $t->index(['superseded', 'work_date', 'employee_id']);
            $t->index(['employee_id', 'superseded', 'work_date']);
        });
        $this->check('daily_bonus_snapshots', 'bonus', 'bonus_paisa >= 0');

        Schema::create('finalized_work_snapshots', function (Blueprint $t) {
            $t->id();
            $t->foreignId('daily_bonus_snapshot_id')->constrained('daily_bonus_snapshots')->restrictOnDelete();
            $t->unsignedBigInteger('work_entry_id');
            $t->unsignedBigInteger('employee_id');
            $t->string('employee_name');
            $t->date('work_date')->index();
            $t->unsignedBigInteger('lt_job_id')->index();
            $t->string('lt_number', 100);
            $t->unsignedInteger('stitches_per_piece');
            $t->unsignedInteger('pieces');
            $t->unsignedBigInteger('rate_rule_id');
            $t->integer('rate_min_stitches');
            $t->integer('rate_max_stitches')->nullable();
            $t->bigInteger('stitch_rate_x100');
            $t->boolean('puffy_used');
            $t->bigInteger('puffy_points_x100');                   // value applied; 0 when not ticked
            $t->bigInteger('final_rate_x100');
            $t->bigInteger('row_points_x100');
            $t->string('formula_version', 50);
            $t->dateTime('finalized_at');
        });
        $this->check('finalized_work_snapshots', 'values', 'stitch_rate_x100 >= 0 AND puffy_points_x100 >= 0 AND (puffy_used = 1 OR puffy_points_x100 = 0)');
        $this->check('finalized_work_snapshots', 'formula', 'final_rate_x100 = stitch_rate_x100 + puffy_points_x100 AND row_points_x100 = final_rate_x100 * pieces');

        // ---------------------------------------------------------------- weekly payments
        Schema::create('weekly_payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $t->date('week_start');                                // the Saturday that starts the period
            $t->bigInteger('amount_paisa');
            $t->date('payment_date');
            $t->string('reference')->nullable();
            $t->text('notes')->nullable();
            $t->dateTime('created_at');
            $t->index(['employee_id', 'week_start']);
            $t->index(['week_start', 'employee_id']);
        });
        $this->check('weekly_payments', 'amount', 'amount_paisa > 0');
        $this->check('weekly_payments', 'saturday', 'DAYOFWEEK(week_start) = 7');

        // ---------------------------------------------------------------- audit and backup history
        Schema::create('audit_log', function (Blueprint $t) {
            $t->id();
            $t->dateTime('occurred_at')->index();
            $t->string('action', 50);
            $t->string('entity_type', 50);
            $t->unsignedBigInteger('entity_id')->nullable();
            $t->mediumText('details')->nullable();
            $t->text('reason')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('user_name')->nullable();
        });

        Schema::create('backup_history', function (Blueprint $t) {
            $t->id();
            $t->dateTime('occurred_at');
            $t->enum('operation', ['Backup', 'Restore']);
            $t->string('file_path', 500);
            $t->boolean('succeeded');
            $t->boolean('verified');
            $t->text('message')->nullable();
            $t->string('user_name')->nullable();
        });

        DB::table('app_settings')->insert([
            ['key' => 'StitchRateMatchMethod', 'value' => 'Range (inclusive lower and upper stitch count)'],
            ['key' => 'StitchRateLookupBasis', 'value' => 'LT stitches per piece'],
            ['key' => 'BonusSlabMethod', 'value' => 'Single matching slab; lower inclusive, upper exclusive'],
            ['key' => 'FormulaVersion', 'value' => 'PPP-RANGE-PUFFY-v1'],
            ['key' => 'RowFormula', 'value' => 'Final rate = stitch rate + Puffy points (if Puffy Used); row points = final rate x pieces'],
            ['key' => 'Currency', 'value' => 'PKR'],
            ['key' => 'DatabaseKind', 'value' => 'EmbroideryBonus'],
            ['key' => 'DataVersion', 'value' => 'initial'],   // website only, see App\Support\DataVersion
        ]);
    }

    public function down(): void
    {
        foreach (['backup_history', 'audit_log', 'weekly_payments', 'finalized_work_snapshots', 'daily_bonus_snapshots', 'daily_work_entries',
            'daily_bonus_records', 'puffy_points_history', 'bonus_rule_change_history', 'rate_rule_change_history', 'bonus_rules',
            'stitch_rate_rules', 'lt_jobs', 'employees', 'app_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function stamps(Blueprint $t): void
    {
        $t->dateTime('created_at');
        $t->dateTime('updated_at');
    }

    private function check(string $table, string $name, string $condition): void
    {
        DB::statement("ALTER TABLE $table ADD CONSTRAINT chk_{$table}_$name CHECK ($condition)");
    }
};
