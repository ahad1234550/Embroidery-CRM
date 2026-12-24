<?php

namespace App\Support;

use App\Core\BusinessRuleException;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Keeps saving and restoring apart. One row in app_settings holds a "data version" that changes with every restore.
 *
 * Every save locks that row in shared mode (so saves never wait for each other); a restore locks it exclusively. A restore
 * therefore waits for saves in progress, and saves that arrive during a restore wait for it and are then refused, because
 * the page they came from showed the old data and its record numbers may now belong to something else.
 */
final class DataVersion
{
    public const KEY = 'DataVersion';

    /** Runs a change to business data in a transaction (repeated automatically after a deadlock). */
    public static function save(Closure $work): mixed
    {
        return DB::transaction(function () use ($work) {
            $current = DB::table('app_settings')->where('key', self::KEY)->sharedLock()->value('value');
            $seen = request()->input('_version');
            if (is_string($seen) && $seen !== $current) {
                throw new BusinessRuleException('A backup was restored after you opened this page, so nothing was saved. Check the current data and enter it again.');
            }

            return $work();
        }, 3);
    }

    /** Must be the first statement of the restore transaction. */
    public static function lockForRestore(): void
    {
        DB::table('app_settings')->where('key', self::KEY)->lockForUpdate()->value('value');
    }

    public static function change(): void
    {
        DB::table('app_settings')->where('key', self::KEY)->update(['value' => Str::random(16)]);
    }
}
