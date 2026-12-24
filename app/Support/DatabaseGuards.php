<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Database-level safety net: the same rules the desktop database enforces with triggers.
 * The services check everything first with friendly messages; these guards hold even when a service is bypassed
 * (for example a manual change in phpMyAdmin). They are lifted only inside a verified restore.
 */
final class DatabaseGuards
{
    private const LOCKED = 'This day is finalized. Reopen it through the correction workflow first.';

    /** @return array<string, array{string, string, string}> name => [timing + table, condition that is refused, message] */
    private static function definitions(): array
    {
        $never = 'TRUE';
        $rateOverlap = 'NEW.is_active = 1 AND EXISTS (SELECT 1 FROM stitch_rate_rules o WHERE o.is_active = 1 %s
            AND NEW.min_stitches <= COALESCE(o.max_stitches, 2147483647) AND o.min_stitches <= COALESCE(NEW.max_stitches, 2147483647)
            AND NEW.effective_from <= COALESCE(o.effective_to, \'9999-12-31\') AND o.effective_from <= COALESCE(NEW.effective_to, \'9999-12-31\'))';
        $slabOverlap = 'NEW.is_active = 1 AND EXISTS (SELECT 1 FROM bonus_rules o WHERE o.is_active = 1 %s
            AND NEW.min_points_x100 < COALESCE(o.max_points_x100, 9223372036854775807) AND o.min_points_x100 < COALESCE(NEW.max_points_x100, 9223372036854775807)
            AND NEW.effective_from <= COALESCE(o.effective_to, \'9999-12-31\') AND o.effective_from <= COALESCE(NEW.effective_to, \'9999-12-31\'))';
        $rateMessage = 'Stitch rate range overlaps an existing active range for the same dates.';
        $slabMessage = 'Bonus slab overlaps an existing active slab for the same dates.';
        $dayStatus = "(SELECT status FROM daily_bonus_records WHERE id = %s.daily_bonus_record_id) = 'Finalized'";
        $completed = '(SELECT COALESCE(SUM(pieces), 0) FROM daily_work_entries WHERE lt_job_id = NEW.lt_job_id %s) + NEW.pieces > (SELECT total_pieces FROM lt_jobs WHERE id = NEW.lt_job_id)';

        $purchased = '(SELECT COALESCE(SUM(quantity_x100), 0) FROM stock_purchases WHERE item_id = %s.item_id %s)';
        $given = '(SELECT COALESCE(SUM(quantity_x100), 0) FROM stock_issues WHERE item_id = %s.item_id %s)';
        $stockMessage = 'More stock would be given than was added for this item.';

        return [
            // rules
            'eb_rate_overlap_ins' => ['INSERT ON stitch_rate_rules', sprintf($rateOverlap, ''), $rateMessage],
            'eb_rate_overlap_upd' => ['UPDATE ON stitch_rate_rules', sprintf($rateOverlap, 'AND o.id <> NEW.id'), $rateMessage],
            'eb_rate_no_delete' => ['DELETE ON stitch_rate_rules', $never, 'Stitch rate rules cannot be deleted. Deactivate the rule or set an end date instead.'],
            'eb_slab_overlap_ins' => ['INSERT ON bonus_rules', sprintf($slabOverlap, ''), $slabMessage],
            'eb_slab_overlap_upd' => ['UPDATE ON bonus_rules', sprintf($slabOverlap, 'AND o.id <> NEW.id'), $slabMessage],
            'eb_slab_no_delete' => ['DELETE ON bonus_rules', $never, 'Bonus slabs cannot be deleted. Deactivate the slab or set an end date instead.'],
            'eb_puffy_no_update' => ['UPDATE ON puffy_points_history', $never, 'Puffy points history cannot be changed. Enter a new value instead.'],
            'eb_puffy_no_delete' => ['DELETE ON puffy_points_history', $never, 'Puffy points history cannot be deleted.'],
            'eb_rate_hist_no_update' => ['UPDATE ON rate_rule_change_history', $never, 'Rule change history cannot be changed.'],
            'eb_rate_hist_no_delete' => ['DELETE ON rate_rule_change_history', $never, 'Rule change history cannot be deleted.'],
            'eb_slab_hist_no_update' => ['UPDATE ON bonus_rule_change_history', $never, 'Rule change history cannot be changed.'],
            'eb_slab_hist_no_delete' => ['DELETE ON bonus_rule_change_history', $never, 'Rule change history cannot be deleted.'],

            // LT quantities, attendance and locking
            'eb_lt_total_upd' => ['UPDATE ON lt_jobs',
                'NEW.total_pieces < OLD.total_pieces AND NEW.total_pieces < (SELECT COALESCE(SUM(pieces), 0) FROM daily_work_entries WHERE lt_job_id = NEW.id)',
                'Total pieces cannot be less than the pieces already completed for this LT.'],
            'eb_work_ins_locked' => ['INSERT ON daily_work_entries', sprintf($dayStatus, 'NEW'), self::LOCKED],
            'eb_work_ins_present' => ['INSERT ON daily_work_entries',
                "(SELECT attendance FROM daily_bonus_records WHERE id = NEW.daily_bonus_record_id) <> 'Present'",
                'Work rows can only be added for an employee marked Present.'],
            'eb_work_ins_lt_active' => ['INSERT ON daily_work_entries',
                "COALESCE((SELECT status FROM lt_jobs WHERE id = NEW.lt_job_id), '') <> 'Active'",
                'This LT does not exist or is closed. Reopen it before adding work.'],
            'eb_work_ins_quantity' => ['INSERT ON daily_work_entries', sprintf($completed, ''), 'Quantity exceeds the remaining pieces for this LT.'],
            'eb_work_upd_locked' => ['UPDATE ON daily_work_entries', sprintf($dayStatus, 'OLD').' OR '.sprintf($dayStatus, 'NEW'), self::LOCKED],
            'eb_work_upd_quantity' => ['UPDATE ON daily_work_entries', sprintf($completed, 'AND id <> OLD.id'), 'Quantity exceeds the remaining pieces for this LT.'],
            'eb_work_del_locked' => ['DELETE ON daily_work_entries', sprintf($dayStatus, 'OLD'), self::LOCKED],
            'eb_day_upd_locked' => ['UPDATE ON daily_bonus_records',
                "OLD.status = 'Finalized' AND (NEW.attendance <> OLD.attendance OR NEW.employee_id <> OLD.employee_id OR NEW.work_date <> OLD.work_date)", self::LOCKED],
            'eb_day_upd_reopen' => ['UPDATE ON daily_bonus_records',
                "OLD.status = 'Finalized' AND NEW.status = 'Draft' AND NEW.correction_count <> OLD.correction_count + 1",
                'Reopening a finalized day must go through the correction workflow.'],
            'eb_day_upd_absent' => ['UPDATE ON daily_bonus_records',
                "NEW.attendance = 'Absent' AND OLD.attendance <> 'Absent' AND EXISTS (SELECT 1 FROM daily_work_entries WHERE daily_bonus_record_id = NEW.id)",
                'Remove this employee\'\'s work rows before marking them Absent.'],
            'eb_day_no_delete' => ['DELETE ON daily_bonus_records', "OLD.status = 'Finalized' OR OLD.correction_count > 0", 'A day that has been finalized cannot be deleted.'],

            // write-once snapshots: the only permitted change is marking a bonus snapshot superseded (0 -> 1)
            'eb_worksnap_no_update' => ['UPDATE ON finalized_work_snapshots', $never, 'Finalized work snapshots cannot be changed.'],
            'eb_worksnap_no_delete' => ['DELETE ON finalized_work_snapshots', $never, 'Finalized work snapshots cannot be deleted.'],
            'eb_bonussnap_upd' => ['UPDATE ON daily_bonus_snapshots',
                'NOT (OLD.superseded = 0 AND NEW.superseded = 1) OR NOT (NEW.id <=> OLD.id AND NEW.daily_bonus_record_id <=> OLD.daily_bonus_record_id
                  AND NEW.version <=> OLD.version AND NEW.employee_id <=> OLD.employee_id AND BINARY NEW.employee_name <=> BINARY OLD.employee_name
                  AND NEW.work_date <=> OLD.work_date AND NEW.attendance <=> OLD.attendance AND NEW.total_pieces <=> OLD.total_pieces
                  AND NEW.total_points_x100 <=> OLD.total_points_x100 AND NEW.bonus_rule_id <=> OLD.bonus_rule_id
                  AND NEW.bonus_min_points_x100 <=> OLD.bonus_min_points_x100 AND NEW.bonus_max_points_x100 <=> OLD.bonus_max_points_x100
                  AND NEW.bonus_paisa <=> OLD.bonus_paisa AND NEW.formula_version <=> OLD.formula_version
                  AND NEW.finalized_at <=> OLD.finalized_at AND NEW.is_correction <=> OLD.is_correction)',
                'Finalized bonus snapshots cannot be changed.'],
            'eb_bonussnap_no_delete' => ['DELETE ON daily_bonus_snapshots', $never, 'Finalized bonus snapshots cannot be deleted.'],

            // payments and audit log
            'eb_payment_no_update' => ['UPDATE ON weekly_payments', $never, 'Payments cannot be edited. Record a correction instead.'],
            'eb_payment_no_delete' => ['DELETE ON weekly_payments', $never, 'Payments cannot be deleted.'],
            'eb_audit_reason' => ['INSERT ON audit_log', "NEW.action = 'Reopen' AND TRIM(COALESCE(NEW.reason, '')) = ''", 'A reason is required to reopen a finalized day.'],
            'eb_audit_no_update' => ['UPDATE ON audit_log', $never, 'Audit log entries cannot be changed.'],
            'eb_audit_no_delete' => ['DELETE ON audit_log', $never, 'Audit log entries cannot be deleted.'],

            // embroidery stock (website only)
            'eb_stock_issue_ins' => ['INSERT ON stock_issues', sprintf($given, 'NEW', '').' + NEW.quantity_x100 > '.sprintf($purchased, 'NEW', ''), $stockMessage],
            'eb_stock_issue_upd' => ['UPDATE ON stock_issues', sprintf($given, 'NEW', 'AND id <> OLD.id').' + NEW.quantity_x100 > '.sprintf($purchased, 'NEW', ''), $stockMessage],
            'eb_stock_purchase_upd' => ['UPDATE ON stock_purchases',
                'NEW.item_id <> OLD.item_id OR '.sprintf($purchased, 'OLD', 'AND id <> OLD.id').' + NEW.quantity_x100 < '.sprintf($given, 'OLD', ''), $stockMessage],
            'eb_stock_purchase_del' => ['DELETE ON stock_purchases', sprintf($purchased, 'OLD', 'AND id <> OLD.id').' < '.sprintf($given, 'OLD', ''), $stockMessage],
        ];
    }

    /** Installs the guards of every table that exists (during a first installation, later migrations add more tables). */
    public static function install(): void
    {
        $tables = DB::table('information_schema.tables')->whereRaw('table_schema = DATABASE()')->selectRaw('table_name AS name')->pluck('name')->all();
        foreach (self::definitions() as $name => [$event, $refuseWhen, $message]) {
            if (! in_array(substr($event, strrpos($event, ' ') + 1), $tables, true)) {
                continue;
            }
            DB::unprepared("DROP TRIGGER IF EXISTS $name");
            DB::unprepared("CREATE TRIGGER $name BEFORE $event FOR EACH ROW BEGIN
                IF @eb_restoring IS NULL AND ($refuseWhen) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '$message'; END IF; END");
        }
    }

    /** For migrations: some shared hosts do not allow triggers, which must not stop the installation. */
    public static function installIfAllowed(): void
    {
        try {
            self::install();
        } catch (QueryException $e) {
            // Error 1419 / 1142 / 1227. The application enforces every rule itself, so it stays correct;
            // Settings / About shows that this second safety net is missing.
            if (! in_array($e->errorInfo[1] ?? 0, [1142, 1227, 1419], true)) {
                throw $e;
            }
            fwrite(STDERR, "\n  WARNING: this MySQL user may not create triggers, so the database guards were not installed.\n".
                "  Ask the host to allow triggers, then run: php artisan embroidery:guards\n\n");
        }
    }

    public static function remove(): void
    {
        foreach (array_keys(self::definitions()) as $name) {
            DB::unprepared("DROP TRIGGER IF EXISTS $name");
        }
    }

    /** @return array{int, int} [installed, expected] */
    public static function status(): array
    {
        $names = array_keys(self::definitions());
        $installed = DB::table('information_schema.triggers')->whereRaw('trigger_schema = DATABASE()')->whereIn('trigger_name', $names)->count();

        return [$installed, count($names)];
    }

    /** Runs a restore with the guards lifted for this database connection only. */
    public static function suspended(callable $work): mixed
    {
        DB::statement('SET @eb_restoring = 1');
        try {
            return $work();
        } finally {
            DB::statement('SET @eb_restoring = NULL');
        }
    }
}
